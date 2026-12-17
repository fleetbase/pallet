<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Support\Collection;

/**
 * What other extensions add to Pallet's server. Pallet names the places and knows nothing of who fills them; another
 * extension registers in its service provider:
 *
 *     Extensions::add(Extensions::PRODUCT_GROUPS, 'my-group', fn (Builder $query) => $query->whereNull('…'));
 *
 * Adding under a key that is taken replaces it, so a provider that boots twice registers once.
 */
class Extensions
{
    /** key → fn (Builder $products): a view or rail group of the product list, counted with the others. */
    public const PRODUCT_GROUPS = 'product.groups';

    /** parameter → fn (Builder $products, string $value): a filter of the product list. */
    public const PRODUCT_FILTERS = 'product.filters';

    /** key → fn (Product $product): array of events for the Activity tab: kind, group, id, message, by, at. */
    public const PRODUCT_TIMELINE = 'product.timeline';

    /** column → ['label' => string, 'value' => fn (Product $product)]: a column the product export offers. */
    public const PRODUCT_EXPORT = 'product.export';

    /** key → string[]: keys an extension keeps in a product's meta, which a copy leaves behind. */
    public const PRODUCT_META = 'product.meta';

    /** key → string[]: keys a category may carry for an extension. */
    public const CATEGORY_SETTINGS = 'category.settings';

    /** section → array of defaults: settings an extension keeps with Pallet's. */
    public const SETTINGS = 'settings';

    /** @var array<string, array<string, mixed>> */
    protected static array $added = [];

    public static function add(string $place, string $key, mixed $what): void
    {
        static::$added[$place][$key] = $what;
    }

    /** @return array<string, mixed> */
    public static function all(string $place): array
    {
        return static::$added[$place] ?? [];
    }

    public static function get(string $place, ?string $key): mixed
    {
        return $key === null ? null : (static::$added[$place][$key] ?? null);
    }

    /** Asks everything added at a place and joins the answers. One that fails is reported and left out. */
    public static function collect(string $place, mixed ...$args): Collection
    {
        return collect(static::all($place))->flatMap(function ($what) use ($args) {
            try {
                return $what instanceof \Closure ? ($what(...$args) ?? []) : (array) $what;
            } catch (\Throwable $e) {
                report($e);

                return [];
            }
        })->values();
    }

    /** Takes away what was added, for tests. */
    public static function forget(?string $place = null): void
    {
        $place ? static::$added[$place] = [] : static::$added = [];
    }
}
