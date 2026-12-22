<?php

namespace Fleetbase\Pallet\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Category;
use Fleetbase\Models\Model;
use Fleetbase\Pallet\Support\ProductFields;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;

/**
 * What one bulk change or import did, record by record, so it can be reported, downloaded
 * and undone.
 *
 * @property string                      $uuid
 * @property ?string                     $public_id
 * @property string                      $type
 * @property ?string                     $label
 * @property string                      $status
 * @property ?array                      $summary
 * @property ?array                      $rows
 * @property ?array                      $meta
 * @property ?\Illuminate\Support\Carbon $undo_until
 * @property ?\Illuminate\Support\Carbon $undone_at
 * @property ?string                     $company_uuid
 */
class ChangeSet extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;

    /** @var string */
    protected $table = 'pallet_change_sets';

    /** @var string */
    protected $payloadKey = 'change_set';

    /** @var string */
    protected $publicIdType = 'change_set';

    /** @var array<int, string> */
    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'type',
        'label',
        'status',
        'summary',
        'rows',
        'meta',
        'undo_until',
        'undone_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'summary'    => Json::class,
        'rows'       => Json::class,
        'meta'       => Json::class,
        'undo_until' => 'datetime',
        'undone_at'  => 'datetime',
    ];

    /** Hours a change set can be undone for. */
    public const UNDO_HOURS = 24;

    public function getCanUndoAttribute(): bool
    {
        return $this->status === 'applied' && $this->undo_until && $this->undo_until->isFuture();
    }

    /**
     * Put products back as they were: created ones are removed while they hold no stock,
     * changed ones get their old values unless someone edited those fields since.
     *
     * @return array{undone: int, kept: array<int, array{name: string, reason: string}>}
     */
    public function undo(): array
    {
        if ($this->type === 'stock_move') {
            return \Illuminate\Support\Facades\DB::transaction(function () {
                // a location the move retired or blocked afterwards is open again first
                foreach ((array) data_get($this->meta, 'finished', []) as $done) {
                    \Fleetbase\Pallet\Support\LocationChanges::unfinish($done);
                }

                return \Fleetbase\Pallet\Support\StockMoves::undo($this);
            });
        }
        if (str_starts_with((string) $this->type, 'location')) {
            return \Fleetbase\Pallet\Support\LocationChanges::undo($this);
        }

        $undone = 0;
        $kept   = [];
        foreach ((array) $this->rows as $row) {
            if (data_get($row, 'outcome') !== 'changed' && data_get($row, 'outcome') !== 'created') {
                continue;
            }
            $product = Product::withTrashed()->where('company_uuid', $this->company_uuid)->where('uuid', data_get($row, 'uuid'))->first();
            if (!$product) {
                continue;
            }
            if ($row['outcome'] === 'created') {
                if ($product->trashed()) {
                    continue;
                }
                // undo_until counts from the end of the import, so a later save or a movement is someone's work
                $made = $this->undo_until?->copy()->subHours(self::UNDO_HOURS);
                if ($made && $product->updated_at?->gt($made)) {
                    $kept[] = ['name' => $product->name, 'reason' => 'it was edited since'];
                    continue;
                }
                if (StockTransaction::where('product_uuid', $product->uuid)->exists()) {
                    $kept[] = ['name' => $product->name, 'reason' => 'its stock has moved'];
                    continue;
                }
                try {
                    $product->delete();
                    $undone++;
                } catch (\Exception $e) {
                    $kept[] = ['name' => $product->name, 'reason' => 'it has stock now'];
                }
                continue;
            }
            if (data_get($row, 'deleted')) {
                $product->restoreWithRows();
                $undone++;
                continue;
            }
            $current = $product->only(array_keys((array) data_get($row, 'after', [])));
            $edited  = collect((array) data_get($row, 'after'))->contains(fn ($value, $key) => json_encode(static::plain($value)) !== json_encode(static::plain($current[$key] ?? null)));
            if ($edited) {
                $kept[] = ['name' => $product->name, 'reason' => 'it was edited since'];
                continue;
            }
            $product->forceFill((array) data_get($row, 'before', []))->save();
            if ($own = (array) data_get($row, 'custom_before', [])) {
                ProductFields::save($product, $own);
            }
            $undone++;
        }

        // categories an import made go too, the deepest first, unless something is in them now
        foreach (array_reverse((array) data_get($this->meta, 'categories', [])) as $uuid) {
            if (!Product::where('category_uuid', $uuid)->exists() && !Category::where('parent_uuid', $uuid)->exists()) {
                Category::where('company_uuid', $this->company_uuid)->where('uuid', $uuid)->delete();
            }
        }

        $this->status    = 'undone';
        $this->undone_at = now();
        $this->save();

        return ['undone' => $undone, 'kept' => $kept];
    }

    /** A value as it compares, whatever the column casts it to: "45.0000" is 45. */
    public static function plain(mixed $value): mixed
    {
        return is_numeric($value) ? (float) $value : (is_array($value) ? array_values($value) : ($value === '' ? null : $value));
    }
}
