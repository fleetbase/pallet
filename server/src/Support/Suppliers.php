<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who Pallet buys from. A supplier is a vendor whose public id starts with supplier_; what
 * buying needs to know beyond a vendor's fields is in its meta: terms, contacts, hold reason.
 * How well one delivers is in SupplierScore, what it charges in SupplierPrices.
 */
class Suppliers
{
    public const STATUSES = ['active', 'on_hold', 'prospective', 'archived'];
    public const TYPES    = ['manufacturer', 'distributor', 'wholesaler', 'service'];
    public const VIEWS    = ['active', 'preferred', 'open_orders', 'late', 'on_hold', 'prospective', 'archived', 'all'];
    public const TERMS    = ['currency', 'payment_terms', 'incoterms', 'ship_via', 'lead_time_days', 'tax', 'over_receipt', 'min_order', 'free_freight', 'qc_first', 'must_confirm'];
    public const ADDRESS  = ['street1', 'street2', 'building', 'district', 'city', 'province', 'postal_code', 'country'];

    /** Deliveries of a new supplier that are checked when its terms ask for it. */
    public const FIRST_DELIVERIES = 3;

    /** Order statuses nothing more comes of. */
    private const DONE = ['received', 'closed', 'closed_short', 'cancelled'];

    /* ── Finding ────────────────────────────────────────────────────────── */

    public static function query()
    {
        return Supplier::query()->where('vendors.company_uuid', session('company'))->whereRaw('SUBSTR(vendors.public_id, 1, 9) = ?', ['supplier_']);
    }

    /** One of this company's, also a vendor another app made and an order names. */
    public static function find(?string $id): Supplier
    {
        return Supplier::query()->where('vendors.company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** The status as Pallet reads it; other apps keep their own words in the same column. */
    public static function stage(?string $status): string
    {
        return match (strtolower(str_replace('-', '_', (string) $status))) {
            'on_hold', 'blocked', 'do_not_contact' => 'on_hold',
            'prospective', 'pending', 'draft'      => 'prospective',
            'archived', 'inactive', 'disabled'     => 'archived',
            default                                => 'active',
        };
    }

    public static function terms(Supplier $supplier): array
    {
        return (array) data_get($supplier->meta, 'terms', []);
    }

    public static function currency(Supplier $supplier): string
    {
        return strtoupper((string) data_get($supplier->meta, 'terms.currency')) ?: PalletSettings::currency();
    }

    /* ── The list ───────────────────────────────────────────────────────── */

    /**
     * Every supplier with what the list shows of it.
     * ponytail: read whole and sorted here, since on-time is worked out from receipts; page it in SQL past a few thousand suppliers.
     */
    public static function rows(): Collection
    {
        $orders    = self::orders();
        $score     = SupplierScore::summary();
        $preferred = self::preferred();

        return self::query()->get()->map(function ($row) use ($orders, $score, $preferred) {
            $terms = self::terms($row);
            $own   = $orders->get($row->uuid, collect());
            $open  = $own->where('is_open', true);

            return [
                'uuid'         => $row->uuid, 'public_id' => $row->public_id, 'name' => $row->name, 'code' => $row->internal_id, 'email' => $row->email, 'phone' => $row->phone, 'country' => $row->country, 'type' => in_array($row->type, self::TYPES, true) ? $row->type : null,
                'currency'     => self::currency($row), 'payment_terms' => data_get($terms, 'payment_terms'), 'lead_days' => is_numeric($terms['lead_time_days'] ?? null) ? (int) $terms['lead_time_days'] : null,
                'on_time'      => $score[$row->uuid]['on_time'] ?? null, 'deliveries' => $score[$row->uuid]['deliveries'] ?? 0,
                'open_orders'  => (int) $open->sum('orders'), 'late_orders' => (int) $own->sum('late'),
                'open_value'   => $open->where('value', '>', 0)->groupBy('currency')->map(fn ($group, $currency) => ['currency' => $currency ?: self::currency($row), 'value' => (float) $group->sum('value')])->values()->all(),
                'last_order'   => $own->max('last') ? Carbon::parse($own->max('last'))->format('Y-m-d') : null,
                'preferred'    => (int) ($preferred[$row->uuid] ?? 0), 'status' => self::stage($row->status), 'created_at' => $row->created_at?->toIso8601String(),
            ];
        });
    }

    /** What each supplier has been sent, per status and currency. */
    private static function orders(): Collection
    {
        $today = now()->startOfDay()->toDateTimeString();
        $with  = "status in ('sent','confirmed','partial','partially_received','ordered') or (status = 'pending' and line_count > 0)";

        return DB::query()->fromSub(PurchaseDocument::rows()->whereNotNull('pallet_purchase_orders.supplier_uuid')->toBase(), 'o')->groupBy('supplier_uuid', 'currency', 'status', DB::raw('case when line_count > 0 then 1 else 0 end'))
            ->selectRaw("supplier_uuid, currency, status, max(case when line_count > 0 then 1 else 0 end) as has_lines, count(*) as orders, sum(amount) as value, max(coalesce(order_created_at, created_at)) as last, sum(case when ({$with}) and expected_delivery_at < ? then 1 else 0 end) as late", [$today])
            ->get()->map(function ($row) {
                $isDraft      = in_array($row->status, [null, '', 'draft'], true) || ($row->status === 'pending' && !$row->has_lines);
                $row->is_open = !$isDraft && !in_array($row->status, self::DONE, true);
                $row->last    = $isDraft || $row->status === 'cancelled' ? null : $row->last;

                return $row;
            })->groupBy('supplier_uuid');
    }

    /** How many products each supplier is the preferred one for. */
    private static function preferred(): Collection
    {
        return DB::table('pallet_products')->where('company_uuid', session('company'))->whereNull('deleted_at')->whereNotNull('supplier_uuid')->groupBy('supplier_uuid')->selectRaw('supplier_uuid, count(*) as n')->pluck('n', 'supplier_uuid');
    }

    /** @param array<string, mixed> $by country, currency, category, query, ids */
    public static function narrow(Collection $rows, array $by): Collection
    {
        foreach (['country', 'currency', 'type'] as $field) {
            if (!empty($by[$field])) {
                $rows = $rows->filter(fn ($row) => strcasecmp((string) $row[$field], (string) $by[$field]) === 0);
            }
        }
        if (!empty($by['category'])) {
            $sells = self::sells()->where('p.category_uuid', $by['category'])->pluck('p.supplier_uuid', 'p.uuid')->merge(DB::table('pallet_product_suppliers as t')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where('p.category_uuid', $by['category'])->pluck('t.supplier_uuid'))->unique()->flip();
            $rows  = $rows->filter(fn ($row) => $sells->has($row['uuid']));
        }
        if (!empty($by['ids'])) {
            $ids  = array_flip((array) $by['ids']);
            $rows = $rows->filter(fn ($row) => isset($ids[$row['uuid']]));
        }
        $text = mb_strtolower(trim((string) ($by['query'] ?? '')));
        if ($text !== '') {
            $like  = StockControl::like($text);
            $bySku = DB::table('pallet_product_suppliers as t')->join('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->where('p.company_uuid', session('company'))->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where(fn ($where) => $where->where('t.supplier_sku', 'like', $like)->orWhere('p.sku', 'like', $like))->pluck('t.supplier_uuid')
                ->merge(self::sells()->where('p.sku', 'like', $like)->pluck('p.supplier_uuid'))->unique()->flip();
            $rows  = $rows->filter(fn ($row) => $bySku->has($row['uuid']) || collect([$row['name'], $row['code'], $row['email']])->contains(fn ($value) => str_contains(mb_strtolower((string) $value), $text)));
        }

        return $rows->values();
    }

    private static function sells()
    {
        return DB::table('pallet_products as p')->where('p.company_uuid', session('company'))->whereNull('p.deleted_at')->whereNotNull('p.supplier_uuid');
    }

    public static function view(Collection $rows, ?string $view): Collection
    {
        return match ($view) {
            'active', 'on_hold', 'prospective', 'archived' => $rows->where('status', $view),
            'preferred'                                    => $rows->where('preferred', '>', 0)->where('status', '!=', 'archived'),
            'open_orders'                                  => $rows->where('open_orders', '>', 0),
            'late'                                         => $rows->where('late_orders', '>', 0),
            default                                        => $rows,
        };
    }

    /** What the filters offer: only what some supplier has. */
    public static function facets(Collection $rows): array
    {
        $categories = DB::table('pallet_products as p')->join('categories as c', 'c.uuid', '=', 'p.category_uuid')->leftJoin('pallet_product_suppliers as t', fn ($join) => $join->on('t.product_uuid', '=', 'p.uuid')->whereNull('t.deleted_at'))->where('p.company_uuid', session('company'))->whereNull('p.deleted_at')
            ->where(fn ($where) => $where->whereNotNull('p.supplier_uuid')->orWhereNotNull('t.supplier_uuid'))->distinct()->orderBy('c.name')->get(['c.uuid', 'c.name']);

        return ['countries' => $rows->pluck('country')->filter()->unique()->sort()->values(), 'currencies' => $rows->pluck('currency')->filter()->unique()->sort()->values(), 'categories' => $categories];
    }

    /* ── The document ───────────────────────────────────────────────────── */

    public static function show(Supplier $supplier): array
    {
        $terms    = self::terms($supplier);
        $row      = self::rows()->firstWhere('uuid', $supplier->uuid) ?? [];
        $score    = SupplierScore::of($supplier);
        $products = SupplierPrices::products($supplier);
        $open     = self::openOrders($supplier);

        return [
            'uuid'            => $supplier->uuid, 'public_id' => $supplier->public_id, 'name' => $supplier->name, 'code' => $supplier->internal_id, 'tax_number' => $supplier->business_id, 'type' => in_array($supplier->type, self::TYPES, true) ? $supplier->type : null, 'status' => self::stage($supplier->status),
            'email'           => $supplier->email, 'phone' => $supplier->phone, 'website_url' => $supplier->website_url, 'country' => $supplier->country, 'notes' => $supplier->notes, 'hold_reason' => data_get($supplier->meta, 'hold_reason'), 'is_own' => str_starts_with((string) $supplier->public_id, 'supplier_'),
            'terms'           => $terms, 'currency' => self::currency($supplier), 'company_over_receipt' => (float) PalletSettings::get('receiving.over_tolerance', 5), 'contacts' => PurchaseDocument::contacts($supplier),
            'address'         => self::address(self::place($supplier->place_uuid)), 'billing' => data_get($supplier->meta, 'billing_same') ? 'same' : self::address(self::place(data_get($supplier->meta, 'billing_place_uuid'))),
            'figures'         => ['open_orders' => $open->count(), 'open_value' => $row['open_value'] ?? [], 'spend' => SupplierScore::spend($supplier), 'on_time' => $score['on_time'], 'on_time_count' => $score['on_time_count'], 'deliveries' => $score['deliveries'], 'lead' => $score['lead'], 'fill' => $score['fill'], 'damaged' => $score['damaged']],
            'preferred'       => $products->where('is_preferred', true)->count(), 'preferred_products' => $products->where('is_preferred', true)->pluck('product_uuid')->values(), 'payables' => self::payables($supplier),
            'counts'          => ['products' => $products->count(), 'orders' => PurchaseDocument::rows()->where('pallet_purchase_orders.supplier_uuid', $supplier->uuid)->count(), 'documents' => DB::table('files')->where('company_uuid', $supplier->company_uuid)->where('subject_uuid', $supplier->uuid)->whereNull('deleted_at')->count(), 'activity' => count(self::activity($supplier))],
            'archive_refusal' => self::archiveRefusal($supplier, $open), 'created_at' => $supplier->created_at?->toIso8601String(), 'updated_at' => $supplier->updated_at?->toIso8601String(),
        ];
    }

    /** Orders of this supplier that are not finished; a draft is not an order yet. */
    public static function openOrders(Supplier $supplier): Collection
    {
        return PurchaseDocument::rows()->where('pallet_purchase_orders.supplier_uuid', $supplier->uuid)->whereNotIn('pallet_purchase_orders.status', self::DONE)->get()->filter(fn ($order) => Purchasing::stage($order, (int) $order->line_count) !== 'draft')->values();
    }

    /** What is still owed either way. Pallet knows the credits it expects; what is owed comes from whichever extension keeps the books. */
    private static function payables(Supplier $supplier): array
    {
        $credits = DB::table('pallet_supplier_returns')->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->where('status', 'shipped')->groupBy('currency')->selectRaw('currency, sum(value + tax) as value')->get();

        return ['credits' => $credits->map(fn ($row) => ['currency' => $row->currency, 'value' => (float) $row->value])->values(), 'books' => Extensions::collect(Extensions::SUPPLIER_PAYABLES, $supplier)->filter()->first()];
    }

    private static function place(?string $uuid): ?Place
    {
        return $uuid ? Place::where('uuid', $uuid)->first() : null;
    }

    private static function address(?Place $place): ?array
    {
        if (!$place) {
            return null;
        }
        $fields = collect(self::ADDRESS)->mapWithKeys(fn ($key) => [$key => $place->{$key}])->all();
        $text   = implode(', ', array_filter([$place->street1, $place->street2, $place->building, trim("{$place->city} {$place->postal_code}"), $place->province !== $place->city ? $place->province : null, $place->country]));

        return $fields + ['lat' => $place->location?->getLat(), 'lng' => $place->location?->getLng(), 'text' => $text];
    }

    /* ── Writing ────────────────────────────────────────────────────────── */

    /**
     * Names, codes, tax numbers and email domains that another supplier already has.
     *
     * @return array<int, array{uuid: string, id: string, name: string, code: ?string, why: string}>
     */
    public static function alike(array $data, ?string $except = null): array
    {
        $name   = self::plain((string) ($data['name'] ?? ''));
        $code   = mb_strtolower(trim((string) ($data['code'] ?? '')));
        $tax    = preg_replace('/\W+/', '', mb_strtolower((string) ($data['tax_number'] ?? '')));
        $domain = self::domain($data['email'] ?? null);

        return self::query()->get(['uuid', 'public_id', 'name', 'internal_id', 'business_id', 'email'])->reject(fn ($row) => $row->uuid === $except || $row->public_id === $except)->map(function ($row) use ($name, $code, $tax, $domain) {
            $other = self::plain((string) $row->name);
            $near  = 0.0;
            similar_text($name, $other, $near);
            $why = match (true) {
                $code !== '' && $code === mb_strtolower((string) $row->internal_id)                                                       => 'code',
                $tax !== '' && $tax === preg_replace('/\W+/', '', mb_strtolower((string) $row->business_id))                              => 'tax_number',
                mb_strlen($name) > 2 && ($name === $other || $near >= 82 || (mb_strlen($name) > 5 && str_starts_with($other, $name)))     => 'name',
                $domain && $domain === self::domain($row->email)                                                                          => 'email',
                default                                                                                                                   => null,
            };

            return $why ? ['uuid' => $row->uuid, 'id' => $row->public_id, 'name' => $row->name, 'code' => $row->internal_id, 'why' => $why] : null;
        })->filter()->sortBy(fn ($row) => array_search($row['why'], ['code', 'tax_number', 'name', 'email'], true))->take(3)->values()->all();
    }

    /** A company name without the words every company has. */
    private static function plain(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name));

        return trim(preg_replace('/\b(pte|ltd|limited|inc|llc|co|corp|company|gmbh|ab|bv|sa|sdn|bhd|plc|the)\b/u', ' ', $name));
    }

    /** The domain of an address, unless anybody can have one there. */
    private static function domain(mixed $email): ?string
    {
        $domain = mb_strtolower(substr(strrchr((string) $email, '@') ?: '', 1));

        return $domain && !in_array($domain, ['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'yahoo.com', 'icloud.com', 'me.com', 'qq.com', '163.com', 'proton.me', 'protonmail.com'], true) ? $domain : null;
    }

    /** What is wrong with what was typed, per field. */
    public static function issues(array $data, ?Supplier $supplier = null): array
    {
        $issues = [];
        $has    = fn ($key) => array_key_exists($key, $data);
        if ((!$supplier || $has('name')) && trim((string) ($data['name'] ?? '')) === '') {
            $issues['name'] = 'Give the supplier a name.';
        }
        if ($has('email') && $data['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $issues['email'] = 'That is not an email address.';
        }
        if ($has('code') && trim((string) $data['code']) !== '' && self::query()->where('internal_id', trim((string) $data['code']))->when($supplier, fn ($query) => $query->where('uuid', '!=', $supplier->uuid))->exists()) {
            $issues['code'] = 'Another supplier has this code.';
        }
        if ($has('status') && !in_array($data['status'], self::STATUSES, true)) {
            $issues['status'] = 'Choose a status.';
        }
        $terms = (array) ($data['terms'] ?? []);
        foreach (['lead_time_days' => 'Days', 'min_order' => 'An amount', 'free_freight' => 'An amount', 'over_receipt' => 'A percentage'] as $field => $what) {
            $value = $terms[$field] ?? null;
            if ($value !== null && $value !== '' && (!is_numeric($value) || $value < 0)) {
                $issues[$field] = "{$what} of 0 or more.";
            }
        }
        if (!empty($terms['currency']) && !preg_match('/^[A-Za-z]{3}$/', (string) $terms['currency'])) {
            $issues['currency'] = 'A currency has three letters.';
        }

        return $issues;
    }

    /** Makes one, or changes what `$data` names of one, and writes what changed to its trail. */
    public static function save(?Supplier $supplier, array $data): Supplier
    {
        return DB::transaction(function () use ($supplier, $data) {
            $isNew    = !$supplier;
            $supplier = $supplier ?? new Supplier(['company_uuid' => session('company')]);
            $before   = $isNew ? [] : self::values($supplier);
            foreach (['name' => 'name', 'code' => 'internal_id', 'tax_number' => 'business_id', 'type' => 'type', 'email' => 'email', 'phone' => 'phone', 'website_url' => 'website_url', 'country' => 'country', 'notes' => 'notes'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $value = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
                    if ($value !== '' && $value !== null || $column !== 'internal_id') {
                        $supplier->{$column} = $value === '' ? null : $value;
                    }
                }
            }
            $meta = (array) $supplier->meta;
            if (array_key_exists('terms', $data)) {
                $terms         = array_merge((array) ($meta['terms'] ?? []), self::cleanTerms((array) $data['terms']));
                $meta['terms'] = array_filter($terms, fn ($value) => $value !== null && $value !== '');
            }
            if (array_key_exists('contacts', $data)) {
                $meta['contacts'] = self::cleanContacts((array) $data['contacts']);
            } elseif ($isNew && !empty($data['contact_name'])) {
                $meta['contacts'] = [['name' => trim($data['contact_name']), 'role' => 'Orders', 'email' => $supplier->email, 'phone' => $supplier->phone, 'gets_pos' => (bool) $supplier->email]];
            } elseif (!$isNew && array_key_exists('email', $data) && !empty($meta['contacts']) && $supplier->isDirty('email')) {
                // the ordering contact follows the address orders go to
                $meta['contacts'] = array_map(fn ($person) => data_get($person, 'email') === $supplier->getOriginal('email') ? array_merge((array) $person, ['email' => $supplier->email]) : $person, $meta['contacts']);
            }
            foreach (['address' => 'place_uuid', 'billing' => 'billing_place_uuid'] as $key => $slot) {
                if (array_key_exists($key, $data) && is_array($data[$key])) {
                    $place = self::writePlace($slot === 'place_uuid' ? $supplier->place_uuid : ($meta[$slot] ?? null), $supplier, $data[$key]);
                    if ($slot === 'place_uuid') {
                        $supplier->place_uuid = $place?->uuid;
                        $supplier->country    = $place?->country ?: $supplier->country;
                    } else {
                        $meta[$slot] = $place?->uuid;
                    }
                }
            }
            if (array_key_exists('billing_same', $data)) {
                $meta['billing_same'] = (bool) $data['billing_same'];
            }
            $supplier->meta = $meta;
            if ($isNew) {
                $supplier->status = $data['status'] ?? 'active';
                $supplier->save();
                self::note($supplier, 'Created');
            } else {
                if (isset($data['status']) && $data['status'] !== self::stage($supplier->status)) {
                    self::setStatus($supplier, $data['status'], $data['hold_reason'] ?? null);
                } elseif (array_key_exists('hold_reason', $data) && self::stage($supplier->status) === 'on_hold') {
                    $supplier->meta = array_merge((array) $supplier->meta, ['hold_reason' => trim((string) $data['hold_reason']) ?: null]);
                }
                $supplier->save();
                $after   = self::values($supplier);
                $changed = array_keys(array_filter($after, fn ($value, $key) => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH));
                $changed && self::note($supplier, 'Changed', array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }
            if (array_key_exists('preferred', $data)) {
                SupplierPrices::prefer($supplier, array_filter((array) $data['preferred']));
            }

            return $supplier;
        });
    }

    private static function cleanTerms(array $terms): array
    {
        $clean = [];
        foreach (array_intersect_key($terms, array_flip(self::TERMS)) as $key => $value) {
            $clean[$key] = match (true) {
                in_array($key, ['qc_first', 'must_confirm'], true)                    => $value ? true : null,
                $value === null || $value === ''                                      => null,
                $key === 'currency'                                                   => strtoupper((string) $value),
                $key === 'lead_time_days'                                             => (int) $value,
                in_array($key, ['min_order', 'free_freight', 'over_receipt'], true)   => (float) $value,
                default                                                               => mb_substr(trim((string) $value), 0, 120),
            };
        }

        return $clean;
    }

    /** @return array<int, array<string, mixed>> */
    private static function cleanContacts(array $contacts): array
    {
        return collect($contacts)->map(function ($person) {
            $person = collect(['name', 'role', 'email', 'phone'])->mapWithKeys(fn ($key) => [$key => trim((string) data_get($person, $key)) ?: null])->all() + ['gets_pos' => (bool) data_get($person, 'gets_pos')];
            if (!$person['name'] && !$person['email']) {
                throw new \RuntimeException('A contact needs a name or an email address.');
            }
            if ($person['email'] && !filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException("{$person['email']} is not an email address.");
            }
            if ($person['gets_pos'] && !$person['email']) {
                throw new \RuntimeException("{$person['name']} needs an email address to get purchase orders.");
            }

            return $person;
        })->values()->all();
    }

    private static function writePlace(?string $uuid, Supplier $supplier, array $values): ?Place
    {
        $fields = collect($values)->only(self::ADDRESS)->map(fn ($value) => trim((string) $value) ?: null);
        $hasPin = is_numeric($values['lat'] ?? null) && is_numeric($values['lng'] ?? null) && ((float) $values['lat'] || (float) $values['lng']);
        if ($fields->except('country')->filter()->isEmpty() && !$hasPin) {
            return null;
        }
        $place       = self::place($uuid) ?? new Place(['company_uuid' => $supplier->company_uuid, 'type' => 'pallet-supplier', 'location' => new Point(0, 0)]);
        $place->name = $supplier->name;
        foreach ($fields as $key => $value) {
            $place->{$key} = $value;
        }
        if ($hasPin) {
            $place->location = new Point((float) $values['lat'], (float) $values['lng']);
        }
        $place->save();

        return $place;
    }

    /** What the trail compares, in words a person reads. */
    private static function values(Supplier $supplier): array
    {
        $terms = self::terms($supplier);

        return ['name' => $supplier->name, 'code' => $supplier->internal_id, 'type' => $supplier->type, 'tax_number' => $supplier->business_id, 'email' => $supplier->email, 'phone' => $supplier->phone, 'website_url' => $supplier->website_url, 'country' => $supplier->country, 'notes' => $supplier->notes]
            + collect(self::TERMS)->mapWithKeys(fn ($key) => [$key => $terms[$key] ?? null])->all()
            + ['contacts' => implode(', ', array_map(fn ($person) => data_get($person, 'name') ?: data_get($person, 'email'), (array) data_get($supplier->meta, 'contacts', []))) ?: null, 'address' => self::address(self::place($supplier->place_uuid))['text'] ?? null, 'billing' => data_get($supplier->meta, 'billing_same') ? 'same' : (self::address(self::place(data_get($supplier->meta, 'billing_place_uuid')))['text'] ?? null)];
    }

    /* ── Status ─────────────────────────────────────────────────────────── */

    public static function archiveRefusal(Supplier $supplier, ?Collection $open = null): ?string
    {
        $open ??= self::openOrders($supplier);

        return $open->isEmpty() ? null : "{$supplier->name} has {$open->count()} open " . ($open->count() === 1 ? 'order' : 'orders') . ': ' . $open->take(3)->map(fn ($order) => $order->order_number ?: $order->public_id)->implode(', ') . ($open->count() > 3 ? '…' : '') . '. Close or cancel them first.';
    }

    /** On hold stops new orders only; an archived supplier has none open. */
    public static function setStatus(Supplier $supplier, string $status, ?string $reason = null): Supplier
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \RuntimeException('Choose a status.');
        }
        $was = self::stage($supplier->status);
        if ($status === 'archived' && $was !== 'archived' && ($refusal = self::archiveRefusal($supplier))) {
            throw new \RuntimeException($refusal);
        }
        $reason           = $status === 'on_hold' ? (trim((string) $reason) ?: null) : null;
        $supplier->status = $status;
        $supplier->meta   = array_merge((array) $supplier->meta, ['hold_reason' => $reason]);
        $supplier->save();
        $was !== $status && self::note($supplier, 'Status', ['status' => $was], ['status' => $status], $reason);

        return $supplier;
    }

    /** Why nothing may be ordered from it, or null. On hold is said where orders are submitted. */
    public static function orderRefusal(?Supplier $supplier): ?string
    {
        return match ($supplier ? self::stage($supplier->status) : 'active') {
            'prospective' => "{$supplier->name} is prospective, so nothing can be ordered from it yet. Make it active first.",
            'archived'    => "{$supplier->name} is archived, so nothing can be ordered from it.",
            default       => null,
        };
    }

    public static function note(Supplier $supplier, string $action, array $before = [], array $after = [], ?string $reason = null, array $meta = []): void
    {
        Audit::create(['company_uuid' => $supplier->company_uuid, 'created_by_uuid' => session('user'), 'performed_by_uuid' => session('user'), 'auditable_uuid' => $supplier->uuid, 'auditable_type' => Supplier::class, 'event_type' => 'supplier', 'action' => $action, 'reason' => $reason, 'old_values' => $before ?: null, 'new_values' => $after ?: null, 'meta' => $meta ?: null, 'completed_at' => now()]);
    }

    /** What happened to it and to its orders, newest first. @return array<int, array<string, mixed>> */
    public static function activity(Supplier $supplier): array
    {
        $orders = DB::table('pallet_purchase_orders')->where('company_uuid', $supplier->company_uuid)->where('supplier_uuid', $supplier->uuid)->whereNull('deleted_at')->get(['uuid', 'public_id', 'order_number'])->keyBy('uuid');
        $events = Audit::where(fn ($where) => $where->where(fn ($own) => $own->where('auditable_type', Supplier::class)->where('auditable_uuid', $supplier->uuid))->orWhere(fn ($order) => $order->where('auditable_type', PurchaseOrder::class)->whereIn('auditable_uuid', $orders->keys())->where('type', '!=', 'changes')))
            ->orderByDesc('id')->limit(200)->get()->map(function ($audit) use ($orders) {
                $order = $orders->get($audit->auditable_uuid);

                return ['id' => $audit->uuid, 'at' => $audit->created_at?->toIso8601String(), 'by' => StockControl::person($audit->performed_by_uuid)['name'] ?? null, 'kind' => $order ? 'orders' : 'supplier', 'action' => $audit->event_type === 'po_received' ? 'Received' : $audit->action, 'before' => (array) $audit->old_values, 'after' => $order ? [] : (array) $audit->new_values, 'reason' => $audit->reason, 'order' => $order ? ['id' => $order->public_id, 'number' => $order->order_number ?: $order->public_id] : null, 'meta' => $order ? null : $audit->meta];
            })->all();
        if (!collect($events)->contains(fn ($event) => $event['kind'] === 'supplier' && $event['action'] === 'Created')) {
            $events[] = ['id' => "{$supplier->uuid}-made", 'at' => $supplier->created_at?->toIso8601String(), 'by' => null, 'kind' => 'supplier', 'action' => 'Created', 'before' => [], 'after' => [], 'reason' => null, 'order' => null, 'meta' => null];
        }

        return $events;
    }

    /* ── Orders without a supplier ──────────────────────────────────────── */

    /** Open orders that name nobody and hold only what this supplier sells. */
    public static function unassigned(Supplier $supplier): Collection
    {
        $sells = ProductSupplier::where('supplier_uuid', $supplier->uuid)->pluck('product_uuid')->merge(Product::where('company_uuid', $supplier->company_uuid)->where('supplier_uuid', $supplier->uuid)->pluck('uuid'))->unique();
        if ($sells->isEmpty() || self::orderRefusal($supplier) || Purchasing::isOnHold($supplier)) {
            return collect();
        }

        return PurchaseOrder::without(['supplier', 'warehouse'])->with('items.product')->where('company_uuid', $supplier->company_uuid)->whereNull('supplier_uuid')->whereNotIn('status', self::DONE)->orderBy('id')->get()
            ->filter(fn ($order) => $order->items->isNotEmpty() && $order->items->every(fn ($item) => $sells->contains($item->product_uuid)))->values();
    }

    /** @return array<int, string> the numbers of the orders that name it now */
    public static function assign(Supplier $supplier, array $ids): array
    {
        $orders = self::unassigned($supplier)->filter(fn ($order) => in_array($order->uuid, $ids, true));
        if ($orders->count() !== count(array_unique($ids))) {
            throw new \RuntimeException('One of these orders has changed since. Look at the list again.');
        }

        return DB::transaction(fn () => $orders->map(function ($order) use ($supplier) {
            $order->fill(['supplier_uuid' => $supplier->uuid])->save();
            Purchasing::log($order, "Supplier set to {$supplier->name}", 'changes', ['supplier' => $supplier->name]);

            return $order->order_number ?: $order->public_id;
        })->values()->all());
    }
}
