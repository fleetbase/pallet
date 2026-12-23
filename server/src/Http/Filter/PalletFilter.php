<?php

namespace Fleetbase\Pallet\Http\Filter;

use Fleetbase\Http\Filter\Filter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Base filter for every tenant-owned Pallet resource.
 *
 * Two things this exists to guarantee:
 *
 * 1. A company clause is ALWAYS present. Fleetbase applies `queryForInternal()` /
 *    `queryForPublic()` from `Filter::apply()`, but only when `Http::isInternalRequest()`
 *    or `Http::isPublicRequest()` says so. `isPublicRequest()` is `Str::startsWith($uri, 'v1/')`,
 *    which never matches Pallet's consumable routes because they live under the package
 *    prefix (`pallet/v1/...`). Relying on those heuristics would leave the public API
 *    unscoped, so the clause is applied here unconditionally instead.
 *
 * 2. The column is table-qualified. Several Pallet listings join or alias their base
 *    table (the inventory summary groups by product), and a bare `company_uuid` is
 *    ambiguous in those queries.
 *
 * Scoping is fail-closed: with no company in session the clause matches nothing rather
 * than everything.
 */
abstract class PalletFilter extends Filter
{
    /**
     * Guards against applying the company clause more than once when both this class's
     * apply() and one of the queryFor* hooks run for the same request.
     */
    protected bool $companyScopeApplied = false;

    public function apply(Builder $builder): Builder
    {
        $builder       = parent::apply($builder);
        $this->builder = $builder;

        $this->scopeToCompany();

        return $this->builder;
    }

    /** Point the filter at a query directly, to use one of its conditions on its own. */
    public function on(Builder $builder): static
    {
        $this->builder = $builder;

        return $this;
    }

    public function queryForInternal()
    {
        $this->scopeToCompany();
    }

    public function queryForPublic()
    {
        $this->scopeToCompany();
    }

    /**
     * Restrict the query to the authenticated company.
     */
    protected function scopeToCompany(): void
    {
        if ($this->companyScopeApplied) {
            return;
        }

        $this->companyScopeApplied = true;

        $this->builder->where($this->qualifyCompanyColumn(), $this->session->get('company'));
    }

    /**
     * The sidebar's warehouse scope, for every list whose records belong to a warehouse:
     * their own warehouse_uuid, or either end of a transfer. A resource with no warehouse
     * (products, suppliers) ignores it, so the scope can be sent to every list. Filters
     * with their own rule (stock, zones, locations, docks, movements) override this.
     */
    public function warehouse(?string $warehouse)
    {
        if (!$warehouse) {
            return;
        }

        $table   = $this->builder->getModel()->getTable();
        $columns = array_values(array_filter(['warehouse_uuid', 'from_warehouse_uuid', 'to_warehouse_uuid'], fn ($column) => Schema::hasColumn($table, $column)));
        if (!$columns) {
            return;
        }

        $this->builder->where(function ($query) use ($columns, $table, $warehouse) {
            foreach ($columns as $column) {
                $query->orWhere("{$table}.{$column}", $warehouse);
            }
        });
    }

    /**
     * Table-qualified company column for the model under query.
     */
    protected function qualifyCompanyColumn(): string
    {
        return $this->builder->getModel()->getTable() . '.company_uuid';
    }
}
