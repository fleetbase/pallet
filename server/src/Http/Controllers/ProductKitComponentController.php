<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Support\Kits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A kit's components: which products it is built from and how many of each. A kit
 * holds at most 25 components, never itself, and never a kit that already contains it.
 */
class ProductKitComponentController extends PalletResourceController
{
    public $resource = 'product-kit-component';

    public const MAX_COMPONENTS = 25;

    public function index(string $product)
    {
        $kit = $this->findProduct($product);

        return response()->json(['components' => $this->rows($kit)]);
    }

    public function store(Request $request, string $product)
    {
        $kit       = $this->findProduct($product);
        $component = $this->findProduct((string) $request->input('component'));
        $quantity  = max(1, (int) $request->input('quantity', 1));

        if ($component->uuid === $kit->uuid) {
            return response()->error('A kit cannot contain itself.', 422);
        }
        if (Kits::contains($component->uuid, $kit->uuid)) {
            return response()->error("{$component->name} is a kit that already contains {$kit->name}.", 422);
        }
        if (ProductKitComponent::where('kit_product_uuid', $kit->uuid)->where('component_product_uuid', $component->uuid)->exists()) {
            return response()->error("{$component->name} is already a component; change its quantity instead.", 422);
        }
        if (ProductKitComponent::where('kit_product_uuid', $kit->uuid)->count() >= self::MAX_COMPONENTS) {
            return response()->error('A kit holds at most ' . self::MAX_COMPONENTS . ' components.', 422);
        }

        ProductKitComponent::create([
            'uuid'                   => (string) Str::uuid(),
            'company_uuid'           => session('company'),
            'kit_product_uuid'       => $kit->uuid,
            'component_product_uuid' => $component->uuid,
            'quantity'               => $quantity,
            'sort_order'             => ProductKitComponent::where('kit_product_uuid', $kit->uuid)->max('sort_order') + 1,
        ]);

        if (!$kit->is_kit) {
            $kit->is_kit = true;
            $kit->save();
        }

        return response()->json(['components' => $this->rows($kit)]);
    }

    /** PUT products/{product}/components { ids }: the order they are listed and picked in. */
    public function arrange(Request $request, string $product)
    {
        $kit = $this->findProduct($product);
        DB::transaction(function () use ($request, $kit) {
            foreach (array_values((array) $request->input('ids', [])) as $index => $id) {
                $this->findRow($kit, (string) $id)->forceFill(['sort_order' => $index + 1])->save();
            }
        });

        return response()->json(['components' => $this->rows($kit)]);
    }

    public function update(Request $request, string $product, string $component)
    {
        $kit           = $this->findProduct($product);
        $row           = $this->findRow($kit, $component);
        $row->quantity = max(1, (int) $request->input('quantity', $row->quantity));
        $row->save();

        return response()->json(['components' => $this->rows($kit)]);
    }

    public function destroy(string $product, string $component)
    {
        $kit = $this->findProduct($product);
        $this->findRow($kit, $component)->delete();

        return response()->json(['components' => $this->rows($kit)]);
    }

    /**
     * Each component with what is available of it and how many kits that covers.
     */
    protected function rows(Product $kit): array
    {
        return DB::table('pallet_product_kit_components as k')
            ->join('pallet_products as p', 'p.uuid', '=', 'k.component_product_uuid')
            ->where('k.kit_product_uuid', $kit->uuid)->whereNull('k.deleted_at')->orderBy('k.sort_order')
            ->get(['k.public_id as id', 'p.public_id as product_id', 'p.name', 'p.sku', 'k.quantity', DB::raw(ProductFilter::availableSqlFor('p') . ' as available')])
            ->map(fn ($row) => [
                'id'         => $row->id,
                'product_id' => $row->product_id,
                'name'       => $row->name,
                'sku'        => $row->sku,
                'quantity'   => (int) $row->quantity,
                'available'  => (int) $row->available,
                'builds'     => $row->quantity > 0 ? intdiv(max(0, (int) $row->available), (int) $row->quantity) : 0,
            ])
            ->values()
            ->all();
    }

    protected function findProduct(string $id): Product
    {
        return Product::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->firstOrFail();
    }

    protected function findRow(Product $kit, string $id): ProductKitComponent
    {
        return ProductKitComponent::where('kit_product_uuid', $kit->uuid)
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->firstOrFail();
    }
}
