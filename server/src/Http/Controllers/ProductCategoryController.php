<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Category;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Support\Extensions;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pallet's own categories: core categories kept apart by `for = pallet_product`, up to
 * three levels deep. Each can carry a SKU prefix, the defaults new products start with,
 * a label template, and whatever another extension keeps with it.
 */
class ProductCategoryController extends Controller
{
    public const FOR      = 'pallet_product';
    public const DEPTH    = 3;
    public const SETTINGS = ['sku_prefix', 'label_template', 'defaults'];

    /** @return string[] */
    protected static function settingKeys(): array
    {
        return [...self::SETTINGS, ...Extensions::collect(Extensions::CATEGORY_SETTINGS)];
    }

    public function index()
    {
        return response()->json(['categories' => $this->rows()]);
    }

    public function store(Request $request)
    {
        $name = trim((string) $request->input('name'));
        if ($name === '') {
            return response()->error('A category needs a name.', 422);
        }
        $parent = $request->input('parent_uuid') ? $this->category((string) $request->input('parent_uuid')) : null;
        if ($parent && $this->level($parent->uuid) >= self::DEPTH) {
            return response()->error('Categories go three levels deep.', 422);
        }
        if ($this->siblings($parent?->uuid)->contains(fn ($sibling) => strcasecmp($sibling->name, $name) === 0)) {
            return response()->error("There is already a category called {$name} here.", 422);
        }

        $category = Category::create([
            'company_uuid' => session('company'),
            'owner_uuid'   => session('company'),
            'owner_type'   => 'company',
            'name'         => $name,
            'description'  => $request->input('description'),
            'parent_uuid'  => $parent?->uuid,
            'for'          => self::FOR,
            'order'        => $this->siblings($parent?->uuid)->count(),
            'meta'         => $this->settings($request),
        ]);

        return response()->json(['category' => $this->rows()->firstWhere('uuid', $category->uuid), 'categories' => $this->rows()]);
    }

    public function change(Request $request, string $id)
    {
        $category = $this->category($id);
        if ($request->has('name') && $this->siblings($category->parent_uuid)->contains(fn ($sibling) => $sibling->uuid !== $category->uuid && strcasecmp($sibling->name, trim((string) $request->input('name'))) === 0)) {
            return response()->error('There is already a category with that name here.', 422);
        }
        if ($request->has('name')) {
            $name = trim((string) $request->input('name'));
            if ($name === '') {
                return response()->error('A category needs a name.', 422);
            }
            $category->name = $name;
        }
        if ($request->has('description')) {
            $category->description = $request->input('description');
        }
        $category->meta = array_merge((array) $category->meta, $this->settings($request));
        $category->save();

        return response()->json(['categories' => $this->rows()]);
    }

    /** POST product-categories/{id}/move { parent_uuid, position }: reorder or nest. */
    public function move(Request $request, string $id)
    {
        $category = $this->category($id);
        $parent   = $request->input('parent_uuid') ? $this->category((string) $request->input('parent_uuid')) : null;
        $inside   = self::withDescendants($category->uuid);
        if ($parent && in_array($parent->uuid, $inside)) {
            return response()->error('A category cannot go inside itself.', 422);
        }
        $height = max(array_map(fn ($uuid) => $this->level($uuid), $inside)) - $this->level($category->uuid) + 1;
        if (($parent ? $this->level($parent->uuid) : 0) + $height > self::DEPTH) {
            return response()->error('Categories go three levels deep.', 422);
        }

        DB::transaction(function () use ($category, $parent, $request) {
            $order = $this->siblings($parent?->uuid)->reject(fn ($sibling) => $sibling->uuid === $category->uuid)->values();
            $at    = max(0, min($order->count(), (int) $request->input('position', $order->count())));
            $order->splice($at, 0, [$category]);
            foreach ($order as $index => $sibling) {
                Category::where('uuid', $sibling->uuid)->update(['order' => $index, 'parent_uuid' => $parent?->uuid]);
            }
        });

        return response()->json(['categories' => $this->rows()]);
    }

    /**
     * Delete a category, saying where what is in it goes: `children` to the parent or
     * another category, `products` to another category or none. `dry_run` returns the
     * same figures without doing it.
     */
    public function remove(Request $request, string $id)
    {
        $category = $this->category($id);
        $inside   = self::withDescendants($category->uuid);
        $children = $this->siblings($category->uuid);
        $count    = Product::where('company_uuid', session('company'))->where('category_uuid', $category->uuid)->count();
        // deleting the subcategories too takes everything under this one, with their products where its own go
        $wipe     = $request->input('children_to') === 'delete';
        $childTo  = in_array($request->input('children_to', 'parent'), ['parent', 'delete', null], true) ? $category->parent_uuid : $this->target($request->input('children_to'), $inside);
        $prodTo   = in_array($request->input('products_to', 'none'), ['none', null], true) ? null : $this->target($request->input('products_to'), $wipe ? $inside : [$category->uuid]);
        $gone     = $wipe ? $inside : [$category->uuid];

        if ($childTo !== $category->parent_uuid && $childTo && $children->isNotEmpty() && $this->level($childTo) + 1 > self::DEPTH) {
            return response()->error('Those subcategories would be too deep there.', 422);
        }
        $result = [
            'products'    => $count,
            'under'       => Product::where('company_uuid', session('company'))->whereIn('category_uuid', array_diff($inside, [$category->uuid]))->count(),
            'children'    => $children->map(fn ($child) => ['uuid' => $child->uuid, 'name' => $child->name, 'products' => Product::where('company_uuid', session('company'))->whereIn('category_uuid', self::withDescendants($child->uuid))->count()])->values(),
            'deleted'     => count($gone),
            'products_to' => $prodTo ? Category::where('uuid', $prodTo)->value('name') : null,
            'children_to' => $childTo ? Category::where('uuid', $childTo)->value('name') : null,
        ];
        if ($request->boolean('dry_run')) {
            return response()->json($result);
        }

        DB::transaction(function () use ($category, $childTo, $prodTo, $wipe, $gone) {
            if (!$wipe) {
                Category::where('parent_uuid', $category->uuid)->update(['parent_uuid' => $childTo]);
            }
            Product::where('company_uuid', session('company'))->whereIn('category_uuid', $gone)->update(['category_uuid' => $prodTo]);
            Category::where('company_uuid', session('company'))->whereIn('uuid', $gone)->get()->each->delete();
        });

        return response()->json($result + ['categories' => $this->rows()]);
    }

    /** POST product-categories/{id}/merge { into }: everything in it moves to another, then it goes. */
    public function merge(Request $request, string $id)
    {
        $category = $this->category($id);
        $into     = $this->target((string) $request->input('into'), self::withDescendants($category->uuid));
        $request->merge(['children_to' => $into, 'products_to' => $into]);

        return $this->remove($request, $category->uuid);
    }

    /** A category and everything under it. @return array<int, string> */
    public static function withDescendants(string $id): array
    {
        $all  = Category::where('for', self::FOR)->where('company_uuid', session('company'))->get(['uuid', 'public_id', 'parent_uuid']);
        $root = $all->first(fn ($category) => $category->uuid === $id || $category->public_id === $id);
        if (!$root) {
            return [];
        }
        $found = [$root->uuid];
        for ($index = 0; $index < count($found); $index++) {
            $found = array_merge($found, $all->where('parent_uuid', $found[$index])->pluck('uuid')->reject(fn ($uuid) => in_array($uuid, $found))->all());
        }

        return $found;
    }

    protected function rows(): Collection
    {
        $all    = Category::where('for', self::FOR)->where('company_uuid', session('company'))->orderBy('order')->orderBy('name')->get();
        $counts = Product::where('company_uuid', session('company'))->whereNotNull('category_uuid')->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'archived'))->selectRaw('category_uuid, COUNT(*) as count')->groupBy('category_uuid')->toBase()->pluck('count', 'category_uuid');
        $walk   = function (?string $parent, int $level) use (&$walk, $all, $counts): Collection {
            return $all->filter(fn ($category) => $parent ? $category->parent_uuid === $parent : (!$category->parent_uuid || !$all->contains('uuid', $category->parent_uuid)))->values()
                ->flatMap(function ($category) use ($walk, $level, $counts) {
                    $under = $level < 8 ? $walk($category->uuid, $level + 1) : collect();
                    $own   = (int) ($counts[$category->uuid] ?? 0);

                    return collect([[
                        'id'             => $category->public_id,
                        'uuid'           => $category->uuid,
                        'name'           => $category->name,
                        'description'    => $category->description,
                        'parent_uuid'    => $category->parent_uuid,
                        'level'          => $level,
                        'order'          => (int) $category->order,
                        'count'          => $own,
                        'total'          => $own + $under->sum('count'),
                        'products_total' => $own + $under->sum('count'),
                        'children'       => $under->where('parent_uuid', $category->uuid)->count(),
                    ] + Arr::only((array) $category->meta, self::settingKeys()) + array_fill_keys(self::settingKeys(), null)])->concat($under);
                });
        };

        return $walk(null, 1)->values();
    }

    protected function settings(Request $request): array
    {
        return array_intersect_key($request->only(self::settingKeys()), $request->all());
    }

    protected function siblings(?string $parent): Collection
    {
        return Category::where('for', self::FOR)->where('company_uuid', session('company'))->when($parent, fn ($query) => $query->where('parent_uuid', $parent), fn ($query) => $query->whereNull('parent_uuid'))->orderBy('order')->orderBy('name')->get();
    }

    protected function level(?string $uuid): int
    {
        $level = 0;
        while ($uuid && $level < 10) {
            $level++;
            $uuid = Category::where('uuid', $uuid)->value('parent_uuid');
        }

        return $level;
    }

    protected function target(?string $id, array $except): string
    {
        $target = $this->category((string) $id);
        abort_if(in_array($target->uuid, $except), 422, 'Choose a category that is staying.');

        return $target->uuid;
    }

    protected function category(string $id): Category
    {
        return Category::where('for', self::FOR)->where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
