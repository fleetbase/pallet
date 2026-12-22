<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a supplier sells and for how much. A price list comes from a spreadsheet: it is read into
 * a change set, its columns are mapped, every change is shown, and only then applied. A list that
 * starts later waits beside the prices of today; when one ends, what was last paid takes over.
 */
class SupplierPrices
{
    public const FIELDS = ['supplier_sku', 'sku', 'pack', 'price', 'break', 'moq', 'lead_time', 'ignore'];

    /** What people call a column, as whole words. */
    private const NAMES = [
        'supplier_sku' => ['supplier sku', 'item code', 'item no', 'item number', 'item', 'part no', 'part number', 'article', 'article no', 'code', 'product code', 'vendor sku', 'catalog no', 'ref'],
        'sku'          => ['sku', 'our sku', 'our code', 'our part no', 'your sku', 'customer sku', 'customer code', 'your code'],
        'pack'         => ['pack', 'uom', 'unit', 'pack size', 'packing', 'case', 'case size', 'qty per case', 'units per pack'],
        'price'        => ['price', 'unit price', 'cost', 'unit cost', 'net price', 'list price', 'new price'],
        'moq'          => ['moq', 'min qty', 'minimum', 'min order', 'minimum order', 'minimum quantity', 'min order qty', 'minimum order quantity', 'from qty'],
        'lead_time'    => ['lead time', 'lead', 'lead days', 'lead time days', 'delivery', 'delivery days', 'days'],
    ];

    private const PACKS = ['cs' => 'Case', 'ca' => 'Case', 'ctn' => 'Carton', 'bx' => 'Box', 'bg' => 'Bag', 'pk' => 'Pack', 'plt' => 'Pallet', 'rl' => 'Roll', 'ea' => 'Each', 'pc' => 'Each', 'pcs' => 'Each', 'each' => 'Each', 'unit' => 'Each'];

    /* ── What it sells ──────────────────────────────────────────────────── */

    /** Every product it supplies, also one that only names it the old way, without terms of its own. */
    public static function products(Supplier $supplier, ?string $text = null): Collection
    {
        self::rollOver($supplier->uuid);
        $terms    = ProductSupplier::where('supplier_uuid', $supplier->uuid)->get()->keyBy('product_uuid');
        $products = Product::without(['category', 'supplier', 'variants', 'files'])->where('company_uuid', $supplier->company_uuid)->where(fn ($where) => $where->whereIn('uuid', $terms->keys())->orWhere('supplier_uuid', $supplier->uuid))->orderBy('name')->get();
        // somebody else's terms were saved for it since, so the old name on the product no longer says who sells it
        $taken  = ProductSupplier::whereIn('product_uuid', $products->pluck('uuid')->diff($terms->keys()))->pluck('product_uuid')->flip();
        $paid   = self::paid($supplier, $products->pluck('uuid'));
        $needle = mb_strtolower(trim((string) $text));

        return $products->reject(fn ($product) => !$terms->has($product->uuid) && $taken->has($product->uuid))->map(function ($product) use ($terms, $paid, $supplier) {
            $row  = $terms->get($product->uuid);
            $next = (array) data_get($row?->meta, 'next');

            return [
                'id'         => $row?->uuid ?? 'new', 'product_uuid' => $product->uuid, 'product_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'photo' => $product->photo_url, 'supplier_sku' => $row?->supplier_sku,
                'pack_size'  => $row?->pack_size, 'pack_name' => data_get($row?->meta, 'pack_name'), 'moq' => $row?->min_order_quantity, 'lead_days' => $row?->lead_time_days, 'notes' => $row?->notes,
                'price'      => $row?->unit_cost !== null ? (float) $row->unit_cost : ($row ? null : ((float) $product->unit_cost ?: null)), 'currency' => $row?->currency ?: ($row ? Suppliers::currency($supplier) : ($product->currency ?: Suppliers::currency($supplier))), 'breaks' => $row ? $row->breaks() : [],
                'last_cost'  => data_get($row?->meta, 'last_cost') !== null ? (float) data_get($row->meta, 'last_cost') : ($paid[$product->uuid] ?? null), 'is_preferred' => $row ? (bool) $row->is_preferred : $product->supplier_uuid === $supplier->uuid,
                'price_list' => $row?->price_list, 'valid_from' => $row?->valid_from?->format('Y-m-d'), 'valid_to' => $row?->valid_to?->format('Y-m-d'), 'past_list' => data_get($row?->meta, 'past_list'),
                'next'       => $next ? ['name' => $next['price_list'] ?? null, 'price' => isset($next['unit_cost']) ? (float) $next['unit_cost'] : null, 'currency' => $next['currency'] ?? null, 'valid_from' => $next['valid_from'] ?? null] : null,
            ];
        })->when($needle !== '', fn ($rows) => $rows->filter(fn ($row) => collect([$row['name'], $row['sku'], $row['supplier_sku']])->contains(fn ($value) => str_contains(mb_strtolower((string) $value), $needle))))->values();
    }

    /** What was last paid this supplier for each product, per unit and after its discount. */
    private static function paid(Supplier $supplier, Collection $products): Collection
    {
        return DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->where('o.supplier_uuid', $supplier->uuid)->whereIn('i.product_uuid', $products)->whereNull('i.deleted_at')->whereNull('o.deleted_at')->where('i.quantity_received', '>', 0)->where('i.unit_cost', '>', 0)
            ->orderByRaw('coalesce(i.received_at, o.created_at)')->orderBy('i.id')->get(['i.product_uuid', 'i.unit_cost', 'i.discount'])->mapWithKeys(fn ($row) => [$row->product_uuid => round((float) $row->unit_cost * (1 - (float) $row->discount / 100), 4)]);
    }

    /** The list in force, the one that comes next and the ones before. */
    public static function lists(Supplier $supplier, Collection $products): array
    {
        $current = $products->whereNotNull('price_list')->sortBy(fn ($row) => $row['valid_to'] ?? '9999')->first();
        $next    = $products->whereNotNull('next')->sortBy('next.valid_from')->first();
        $past    = $products->whereNotNull('past_list')->sortByDesc('past_list.valid_to')->first();

        return [
            'current' => $current ? ['name' => $current['price_list'], 'valid_from' => $current['valid_from'], 'valid_to' => $current['valid_to'], 'days' => $current['valid_to'] ? (int) now()->startOfDay()->diffInDays(Carbon::parse($current['valid_to']), false) : null, 'products' => $products->where('price_list', $current['price_list'])->count()] : null,
            'next'    => $next ? $next['next'] + ['products' => $products->where('next.name', $next['next']['name'])->count()] : null,
            'ended'   => !$current && $past ? $past['past_list'] : null,
            'history' => ChangeSet::where('company_uuid', $supplier->company_uuid)->where('type', 'price_list')->where('status', 'applied')->where('meta->supplier_uuid', $supplier->uuid)->latest('id')->limit(20)->get(['uuid', 'label', 'summary', 'meta', 'created_by_uuid', 'created_at', 'updated_at'])
                ->map(fn ($set) => ['id' => $set->uuid, 'file' => $set->label, 'name' => data_get($set->meta, 'name'), 'valid_from' => data_get($set->meta, 'valid_from'), 'valid_to' => data_get($set->meta, 'valid_to'), 'currency' => data_get($set->meta, 'currency'), 'summary' => $set->summary, 'by' => StockControl::person($set->created_by_uuid)['name'] ?? null, 'at' => $set->updated_at?->toIso8601String()])->all(),
        ];
    }

    /** Terms typed by hand for one product; makes the row when there is none. */
    public static function write(Supplier $supplier, Product $product, array $data): ProductSupplier
    {
        return DB::transaction(function () use ($supplier, $product, $data) {
            $row = self::rowOf($supplier, $product);
            foreach (['supplier_sku' => 'supplier_sku', 'pack_size' => 'pack_size', 'moq' => 'min_order_quantity', 'price' => 'unit_cost', 'currency' => 'currency', 'lead_days' => 'lead_time_days', 'notes' => 'notes'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $value          = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
                    $row->{$column} = $value === '' ? null : $value;
                }
            }
            if (array_key_exists('pack_name', $data)) {
                $row->meta = array_merge((array) $row->meta, ['pack_name' => trim((string) $data['pack_name']) ?: null]);
            }
            if (array_key_exists('breaks', $data)) {
                $row->price_breaks = self::cleanBreaks((array) $data['breaks'], (float) $row->unit_cost);
            }
            $row->save();
            if (array_key_exists('is_preferred', $data)) {
                $data['is_preferred'] ? ($row->is_preferred || $row->prefer()) : ($row->is_preferred && self::unprefer($row));
            }

            return $row;
        });
    }

    /** @return array<int, array{from: int, price: float}>|null each starts later and costs less than the one before */
    private static function cleanBreaks(array $breaks, float $price): ?array
    {
        $clean = collect($breaks)->map(fn ($one) => ['from' => (int) data_get($one, 'from'), 'price' => (float) data_get($one, 'price')])->filter(fn ($one) => $one['from'] > 0 && $one['price'] > 0)->sortBy('from')->values();
        if ($clean->unique('from')->count() !== $clean->count()) {
            throw new \RuntimeException('Two price breaks start at the same quantity.');
        }
        foreach ($clean as $one) {
            if ($price > 0 && $one['price'] >= $price) {
                throw new \RuntimeException("The price from {$one['from']} units is not lower than the one before it.");
            }
            $price = $one['price'];
        }

        return $clean->all() ?: null;
    }

    /** The row for a product, made when there is none. A product that only had the old single supplier keeps it as its first row. */
    private static function rowOf(Supplier $supplier, Product $product): ProductSupplier
    {
        $row = ProductSupplier::where('product_uuid', $product->uuid)->where('supplier_uuid', $supplier->uuid)->first();
        if ($row) {
            return $row;
        }
        $isFirst = !ProductSupplier::where('product_uuid', $product->uuid)->exists();
        if ($isFirst && $product->supplier_uuid && $product->supplier_uuid !== $supplier->uuid) {
            ProductSupplier::create(['company_uuid' => $product->company_uuid, 'product_uuid' => $product->uuid, 'supplier_uuid' => $product->supplier_uuid, 'currency' => $product->currency, 'is_preferred' => true]);
            $isFirst = false;
        }
        $row = ProductSupplier::create(['company_uuid' => $supplier->company_uuid, 'created_by_uuid' => session('user'), 'product_uuid' => $product->uuid, 'supplier_uuid' => $supplier->uuid, 'currency' => Suppliers::currency($supplier)]);
        $isFirst && $row->prefer();

        return $row;
    }

    public static function remove(ProductSupplier $row): void
    {
        DB::transaction(function () use ($row) {
            $row->is_preferred && self::unprefer($row);
            $row->delete();
        });
    }

    /** Another supplier of the product takes its place, or nobody. */
    private static function unprefer(ProductSupplier $row): void
    {
        $row->fill(['is_preferred' => false])->save();
        $next = ProductSupplier::where('product_uuid', $row->product_uuid)->where('uuid', '!=', $row->uuid)->orderBy('created_at')->first();
        $next ? $next->prefer() : Product::where('uuid', $row->product_uuid)->first()?->update(['supplier_uuid' => null]);
    }

    /** Make a supplier the preferred one for exactly these products. */
    public static function prefer(Supplier $supplier, array $products): void
    {
        foreach (self::products($supplier) as $one) {
            $wanted = in_array($one['product_uuid'], $products, true);
            if ($wanted !== $one['is_preferred']) {
                $row = self::rowOf($supplier, Product::where('uuid', $one['product_uuid'])->firstOrFail());
                $wanted ? $row->prefer() : self::unprefer($row);
            }
        }
    }

    /* ── Lists that start and end ───────────────────────────────────────── */

    /** Puts lists that start today in force and lets go of the ones that ended. @return int rows changed */
    public static function rollOver(?string $supplier = null): int
    {
        $today = now()->format('Y-m-d');
        $done  = 0;
        $query = fn () => ProductSupplier::query()->when($supplier, fn ($query) => $query->where('supplier_uuid', $supplier));
        foreach ($query()->where('meta', 'like', '%"next"%')->get() as $row) {
            $next = (array) data_get($row->meta, 'next');
            if ($next && ($next['valid_from'] ?? '') <= $today) {
                self::putInForce($row, $next);
                $done++;
            }
        }
        foreach ($query()->whereNotNull('valid_to')->whereDate('valid_to', '<', $today)->get() as $row) {
            $meta              = (array) $row->meta;
            $meta['past_list'] = ['name' => $row->price_list, 'valid_to' => $row->valid_to->format('Y-m-d'), 'price' => (float) $row->unit_cost];
            $paid              = (float) ($meta['last_cost'] ?? 0);
            $row->fill(['meta' => $meta, 'unit_cost' => $paid > 0 ? $paid : $row->unit_cost, 'price_breaks' => null, 'price_list' => null, 'valid_from' => null, 'valid_to' => null])->save();
            $done++;
        }

        return $done;
    }

    private static function putInForce(ProductSupplier $row, array $list): void
    {
        $meta = array_diff_key((array) $row->meta, ['next' => 1, 'past_list' => 1]);
        if (!empty($list['pack_name'])) {
            $meta['pack_name'] = $list['pack_name'];
        }
        $row->fill(['meta' => $meta] + array_intersect_key($list, array_flip(['unit_cost', 'price_breaks', 'price_list', 'valid_from', 'valid_to', 'currency', 'pack_size', 'min_order_quantity', 'lead_time_days', 'supplier_sku'])))->save();
    }

    /* ── A price list from a file ───────────────────────────────────────── */

    public static function start(Supplier $supplier, UploadedFile $file): ChangeSet
    {
        $read  = ProductImport::read($file);
        $from  = now();
        $saved = (array) data_get($supplier->meta, 'price_columns');

        return ChangeSet::create([
            'company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'type' => 'price_list', 'label' => $file->getClientOriginalName(), 'status' => 'draft', 'rows' => $read['rows'],
            'meta'         => ['supplier_uuid' => $supplier->uuid, 'headers' => $read['headers'], 'mapping' => self::match($read['headers'], $saved), 'is_remembered' => (bool) array_intersect($read['headers'], array_keys($saved)), 'currency' => Suppliers::currency($supplier), 'valid_from' => $from->format('Y-m-d'), 'valid_to' => null, 'name' => $from->format('Y') . '-H' . ($from->month > 6 ? 2 : 1), 'choices' => []],
        ]);
    }

    public static function session(Supplier $supplier, string $id): ChangeSet
    {
        return ChangeSet::where('company_uuid', session('company'))->where('type', 'price_list')->where('status', 'draft')->where('uuid', $id)->where('meta->supplier_uuid', $supplier->uuid)->firstOrFail();
    }

    /** @return array<int, ?string> */
    private static function match(array $headers, array $saved): array
    {
        $used = [];

        return array_map(function ($header) use ($saved, &$used) {
            $name  = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($header)));
            $field = $saved[$header] ?? collect(self::NAMES)->search(fn ($names) => in_array($name, $names, true));
            $field = $field ?: (preg_match('/\d{2,}/', $name) && preg_match('/price|qty|from|\+/', strtolower($header)) ? 'break' : null);
            if (!$field || ($field !== 'break' && $field !== 'ignore' && isset($used[$field]))) {
                return null;
            }
            $used[$field] = true;

            return $field;
        }, $headers);
    }

    /** Columns, dates, currency and the products chosen for rows that matched nothing. */
    public static function adjust(ChangeSet $session, array $data): ChangeSet
    {
        $meta = (array) $session->meta;
        if (isset($data['mapping'])) {
            $meta['mapping'] = array_map(fn ($field) => in_array($field, self::FIELDS, true) ? $field : null, array_slice(array_replace(array_fill(0, count($meta['headers']), null), array_values((array) $data['mapping'])), 0, count($meta['headers'])));
            $twice           = array_filter(array_count_values(array_filter($meta['mapping'], fn ($field) => $field && !in_array($field, ['ignore', 'break'], true))), fn ($many) => $many > 1);
            if ($twice) {
                throw new \RuntimeException('Two columns are mapped to the same field.');
            }
        }
        foreach (['valid_from', 'valid_to'] as $key) {
            if (array_key_exists($key, $data)) {
                $meta[$key] = $data[$key] ? Carbon::parse($data[$key])->format('Y-m-d') : null;
            }
        }
        $meta['valid_from'] = $meta['valid_from'] ?: now()->format('Y-m-d');
        if ($meta['valid_to'] && $meta['valid_to'] < $meta['valid_from']) {
            throw new \RuntimeException('The list ends before it starts.');
        }
        foreach (['currency' => fn ($value) => strtoupper($value), 'name' => fn ($value) => mb_substr(trim($value), 0, 60)] as $key => $clean) {
            if (!empty($data[$key])) {
                $meta[$key] = $clean((string) $data[$key]);
            }
        }
        if (isset($data['choices'])) {
            $meta['choices'] = array_filter(array_replace((array) ($meta['choices'] ?? []), (array) $data['choices']));
        }
        $session->fill(['meta' => $meta])->save();

        return $session;
    }

    /** What the list would change, product by product. Writes nothing. */
    public static function review(Supplier $supplier, ChangeSet $session): array
    {
        $meta    = (array) $session->meta;
        $mapping = array_filter((array) $meta['mapping'], fn ($field) => $field && $field !== 'ignore');
        $items   = self::items($supplier, $session, $mapping);
        $rows    = $items->flatMap(fn ($item) => $item['changes'])->values();

        return [
            'id'      => $session->uuid, 'file' => $session->label, 'name' => $meta['name'], 'valid_from' => $meta['valid_from'], 'valid_to' => $meta['valid_to'], 'currency' => $meta['currency'], 'is_remembered' => $meta['is_remembered'] ?? false, 'row_count' => count((array) $session->rows),
            'columns' => array_map(fn ($header, $index) => ['header' => $header, 'sample' => collect((array) $session->rows)->pluck($index)->first(fn ($cell) => trim((string) $cell) !== ''), 'field' => $meta['mapping'][$index] ?? null], $meta['headers'], array_keys($meta['headers'])),
            'missing' => array_values(array_filter([in_array('price', $mapping, true) ? null : 'price', array_intersect(['supplier_sku', 'sku'], $mapping) ? null : 'supplier_sku'])),
            'changes' => $rows->take(500)->all(), 'change_count' => $rows->count(),
            'counts'  => ['changed' => $items->where('status', 'changed')->count(), 'new' => $items->where('status', 'new')->count(), 'unmatched' => $items->where('status', 'unmatched')->count(), 'skipped' => $items->where('status', 'skipped')->count(), 'wrong' => $items->where('status', 'wrong')->count(), 'same' => $items->where('status', 'same')->count()],
            'absent'  => max(0, ProductSupplier::where('supplier_uuid', $supplier->uuid)->whereNotIn('product_uuid', $items->pluck('product_uuid')->filter())->count()),
            'open'    => Suppliers::openOrders($supplier)->count(),
        ];
    }

    /** The file as one item per product, or per row that matched none. */
    private static function items(Supplier $supplier, ChangeSet $session, array $mapping): Collection
    {
        $meta     = (array) $session->meta;
        $currency = $meta['currency'];
        $terms    = ProductSupplier::where('supplier_uuid', $supplier->uuid)->get();
        $products = Product::without(['category', 'supplier', 'variants', 'files'])->where('company_uuid', $supplier->company_uuid)->get(['id', 'uuid', 'public_id', 'name', 'sku', 'supplier_uuid'])->keyBy('uuid');
        $byTheirs = $terms->filter(fn ($row) => $row->supplier_sku)->keyBy(fn ($row) => mb_strtolower($row->supplier_sku));
        $byOurs   = $products->filter(fn ($product) => $product->sku)->keyBy(fn ($product) => mb_strtolower($product->sku));
        $choices  = (array) ($meta['choices'] ?? []);
        $found    = [];
        foreach ((array) $session->rows as $index => $cells) {
            $values = self::read($cells, $mapping, (array) $meta['headers'], $currency);
            $theirs = $values['supplier_sku'] ?? null;
            $ours   = $values['sku'] ?? null;
            $by     = match (true) {
                isset($choices[$index])                                                      => 'choice',
                $theirs && isset($byTheirs[mb_strtolower($theirs)])                          => 'supplier_sku',
                $ours && isset($byOurs[mb_strtolower($ours)])                                => 'sku',
                $theirs && isset($byOurs[mb_strtolower($theirs)])                            => 'sku',
                default                                                                      => null,
            };
            $product = match ($by) {
                'choice'       => $choices[$index] === 'skip' ? null : $choices[$index],
                'supplier_sku' => $byTheirs[mb_strtolower($theirs)]->product_uuid,
                'sku'          => ($byOurs[mb_strtolower((string) $ours)] ?? $byOurs[mb_strtolower((string) $theirs)])->uuid,
                default        => null,
            };
            $key = $product && $products->has($product) ? $product : "row:{$index}";
            if (isset($found[$key])) {
                // the same article again with another quantity is a price break
                $found[$key]['again'][] = $values;
                continue;
            }
            $found[$key] = ['row' => $index, 'by' => $by, 'product_uuid' => $product && $products->has($product) ? $product : null, 'values' => $values, 'again' => [], 'is_skipped' => ($choices[$index] ?? null) === 'skip'];
        }
        $terms = $terms->keyBy('product_uuid');

        return collect($found)->map(fn ($item) => self::compare(self::fold($item), $item['product_uuid'] ? $products[$item['product_uuid']] : null, $terms->get($item['product_uuid']), $currency))->values();
    }

    private static function read(array $cells, array $mapping, array $headers, string $currency): array
    {
        $values = ['breaks' => [], 'wrong' => null];
        foreach ($mapping as $column => $field) {
            $raw = trim((string) ($cells[$column] ?? ''));
            if ($raw === '') {
                continue;
            }
            $number = in_array($field, ['price', 'break', 'moq', 'lead_time'], true) ? ProductImport::number($raw) : null;
            if (in_array($field, ['price', 'break', 'moq', 'lead_time'], true) && ($number === null || $number < 0)) {
                $values['wrong'] ??= ['field' => $field, 'value' => $raw];
                continue;
            }
            switch ($field) {
                case 'price':
                    $values['price'] = round($number * 10 ** ProductImport::decimals($currency), 4);
                    break;
                case 'break':
                    preg_match('/\d[\d,.]*/', $headers[$column] ?? '', $from);
                    if ($from) {
                        $values['breaks'][] = ['from' => (int) preg_replace('/\D/', '', $from[0]), 'price' => round($number * 10 ** ProductImport::decimals($currency), 4)];
                    }
                    break;
                case 'moq':
                    $values['moq'] = (int) ceil($number);
                    break;
                case 'lead_time':
                    $values['lead_time'] = (int) ceil($number);
                    break;
                case 'pack':
                    $values['pack'] = self::pack($raw);
                    break;
                default:
                    $values[$field] = $raw;
            }
        }

        return $values;
    }

    /** "CS50", "Case of 50", "EA": the name of a pack and how many are in it. */
    public static function pack(string $raw): array
    {
        preg_match('/\d+/', $raw, $size);
        preg_match('/[a-z]+/i', $raw, $word);
        $word = strtolower($word[0] ?? '');
        $size = (int) ($size[0] ?? 1) ?: 1;

        return ['name' => self::PACKS[$word] ?? ($word !== '' ? ucfirst($word) : ($size > 1 ? 'Pack' : 'Each')), 'size' => $size];
    }

    /** Rows of one article with different quantities become its price and its breaks. */
    private static function fold(array $item): array
    {
        $all   = collect([$item['values'], ...$item['again']])->filter(fn ($row) => isset($row['price']))->sortBy(fn ($row) => $row['moq'] ?? 0)->values();
        $first = $all->first();
        if ($item['again'] && $first) {
            $breaks         = $all->slice(1)->filter(fn ($row) => ($row['moq'] ?? 0) > ($first['moq'] ?? 0))->map(fn ($row) => ['from' => $row['moq'], 'price' => $row['price']])->values()->all();
            $item['values'] = array_merge($item['values'], $first, ['breaks' => array_merge($first['breaks'], $breaks)]);
        }
        $price                    = $item['values']['price'] ?? null;
        $item['values']['breaks'] = collect($item['values']['breaks'])->filter(fn ($one) => $one['from'] > 0 && $one['price'] > 0 && $one['price'] !== $price)->unique('from')->sortBy('from')->values()->all();

        return $item;
    }

    /** One line per thing that changes, with what it is now. */
    private static function compare(array $item, ?Product $product, ?ProductSupplier $now, string $currency): array
    {
        $values = $item['values'];
        $line   = fn (string $field, $was, $new, string $result, ?float $percent = null) => ['row' => $item['row'], 'supplier_sku' => $values['supplier_sku'] ?? null, 'product' => $product ? ['uuid' => $product->uuid, 'id' => $product->public_id, 'name' => $product->name] : null, 'field' => $field, 'now' => $was, 'new' => $new, 'result' => $result, 'percent' => $percent, 'by' => $item['by'], 'now_currency' => $now?->currency ?: $currency];
        $price  = $values['price'] ?? null;
        $end    = fn (string $status, array $changes) => $item + ['status' => $status, 'changes' => $changes];
        if ($item['is_skipped']) {
            return $end('skipped', [$line('new', null, $price, 'skipped')]);
        }
        if ($values['wrong']) {
            return $end('wrong', [$line($values['wrong']['field'], null, $values['wrong']['value'], 'wrong')]);
        }
        if ($price === null && !array_intersect_key($values, ['moq' => 1, 'lead_time' => 1, 'pack' => 1])) {
            return $end('same', []);
        }
        if (!$product) {
            return $end('unmatched', [$line('new', null, $price, 'unmatched')]);
        }
        if (!$now) {
            return $end('new', [$line('new', null, $price, 'new')]);
        }
        $changes = [];
        $isSame  = !$now->currency || $now->currency === $currency;
        if ($price !== null && (round((float) $now->unit_cost, 2) !== round($price, 2) || !$isSame)) {
            $changes[] = $line('price', $now->unit_cost !== null ? (float) $now->unit_cost : null, $price, 'changed', $isSame && (float) $now->unit_cost > 0 ? round(($price / (float) $now->unit_cost - 1) * 100, 1) : null);
        }
        if ($values['breaks'] && $values['breaks'] != $now->breaks()) {
            $changes[] = $line('breaks', count($now->breaks()), count($values['breaks']), 'changed');
        }
        foreach (['moq' => 'min_order_quantity', 'lead_time' => 'lead_time_days'] as $field => $column) {
            if (isset($values[$field]) && (int) $now->{$column} !== $values[$field]) {
                $changes[] = $line($field, $now->{$column}, $values[$field], 'changed');
            }
        }
        if (isset($values['pack']) && max(1, (int) $now->pack_size) !== $values['pack']['size']) {
            $changes[] = $line('pack', ['name' => data_get($now->meta, 'pack_name'), 'size' => (int) $now->pack_size ?: null], $values['pack'], 'changed');
        }
        if (!empty($values['supplier_sku']) && $item['by'] !== 'supplier_sku' && $values['supplier_sku'] !== $now->supplier_sku) {
            $changes[] = $line('supplier_sku', $now->supplier_sku, $values['supplier_sku'], 'changed');
        }

        return $end($changes ? 'changed' : 'same', $changes);
    }

    /** Applies the list, or keeps it beside today's prices until it starts. */
    public static function apply(Supplier $supplier, ChangeSet $session, bool $skip = false): array
    {
        $review = self::review($supplier, $session);
        if ($review['missing']) {
            throw new \RuntimeException(in_array('price', $review['missing'], true) ? 'Say which column is the price.' : 'Say which column is the supplier SKU.');
        }
        if (!$skip && $review['counts']['unmatched'] + $review['counts']['wrong'] > 0) {
            throw new \RuntimeException('Choose a product for every row, or skip the ones without.');
        }

        return DB::transaction(function () use ($supplier, $session, $review) {
            $meta    = (array) $session->meta;
            $mapping = array_filter((array) $meta['mapping'], fn ($field) => $field && $field !== 'ignore');
            $isLater = $meta['valid_from'] > now()->format('Y-m-d');
            $before  = [];
            $count   = 0;
            foreach (self::items($supplier, $session, $mapping)->whereIn('status', ['changed', 'new', 'same'])->whereNotNull('product_uuid') as $item) {
                $values = $item['values'];
                $row    = self::rowOf($supplier, Product::where('uuid', $item['product_uuid'])->firstOrFail());
                $list   = array_filter([
                    'unit_cost'          => $values['price'] ?? $row->unit_cost, 'currency' => $meta['currency'], 'price_list' => $meta['name'], 'valid_from' => $meta['valid_from'], 'pack_size' => $values['pack']['size'] ?? null, 'pack_name' => $values['pack']['name'] ?? null,
                    'min_order_quantity' => $values['moq'] ?? null, 'lead_time_days' => $values['lead_time'] ?? null, 'supplier_sku' => $values['supplier_sku'] ?? null,
                ], fn ($value) => $value !== null) + ['valid_to' => $meta['valid_to'], 'price_breaks' => $values['breaks'] ?: null];
                $before[] = ['product_uuid' => $row->product_uuid, 'unit_cost' => $row->unit_cost, 'currency' => $row->currency, 'price_list' => $row->price_list];
                $isLater ? $row->fill(['meta' => array_merge((array) $row->meta, ['next' => $list])])->save() : self::putInForce($row, $list);
                $count++;
            }
            $summary = ['changed' => $review['counts']['changed'], 'new' => $review['counts']['new'], 'same' => $review['counts']['same'], 'skipped' => $review['counts']['unmatched'] + $review['counts']['wrong'] + $review['counts']['skipped'], 'products' => $count, 'is_later' => $isLater];
            $session->fill(['status' => 'applied', 'summary' => $summary, 'meta' => $meta + ['before' => $before]])->save();
            $supplier->fill(['meta' => array_merge((array) $supplier->meta, ['price_columns' => array_filter(array_combine($meta['headers'], $meta['mapping']))])])->save();
            Suppliers::note($supplier, 'Price list', [], ['price_list' => $meta['name'], 'valid_from' => $meta['valid_from'], 'valid_to' => $meta['valid_to']], null, $summary);

            return $summary + ['name' => $meta['name'], 'valid_from' => $meta['valid_from']];
        });
    }
}
