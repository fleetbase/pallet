<?php

namespace Fleetbase\Pallet\Models;

/**
 * AuditEventType — Constants for WMS operational audit event categories.
 *
 * These constants define the machine-readable `event_type` values used in the
 * pallet_audits table. They are used for filtering, grouping, and displaying
 * audit trail entries in the frontend.
 *
 * Usage:
 *   AuditEventType::STOCK_ADJUSTMENT  // 'stock_adjustment'
 *   AuditEventType::CYCLE_COUNT       // 'cycle_count'
 *   AuditEventType::PO_RECEIVED       // 'po_received'
 *   AuditEventType::SO_FULFILLED      // 'so_fulfilled'
 *   AuditEventType::STOCK_TRANSFER    // 'stock_transfer'
 *   AuditEventType::INVENTORY_CREATED // 'inventory_created'
 *   AuditEventType::INVENTORY_UPDATED // 'inventory_updated'
 *   AuditEventType::BATCH_CREATED     // 'batch_created'
 *   AuditEventType::BATCH_EXPIRED     // 'batch_expired'
 *   AuditEventType::MANUAL            // 'manual'
 */
class AuditEventType
{
    /**
     * A stock quantity was manually adjusted (positive or negative).
     * Typically triggered by StockAdjustment creation.
     */
    public const STOCK_ADJUSTMENT = 'stock_adjustment';

    /**
     * A cycle count was completed and approved.
     * Triggered by CycleCount::approve().
     */
    public const CYCLE_COUNT = 'cycle_count';

    /**
     * A purchase order was received into inventory.
     * Triggered by PurchaseOrderController::receive().
     */
    public const PO_RECEIVED = 'po_received';

    /**
     * A purchase order was submitted, approved, sent, confirmed or changed.
     */
    public const PURCHASE_ORDER = 'purchase_order';

    /**
     * A sales order was fulfilled and dispatched.
     * Triggered by SalesOrderController::fulfill().
     */
    public const SO_FULFILLED = 'so_fulfilled';

    /**
     * Anything else that happened to a sales order: saved, allocated, decided, cancelled.
     */
    public const SALES_ORDER = 'sales_order';

    /**
     * A stock transfer between warehouse locations was completed.
     * Triggered by StockTransfer completion.
     */
    public const STOCK_TRANSFER = 'stock_transfer';

    /**
     * A wave was released and pick lists were allocated.
     */
    public const WAVE_RELEASED = 'wave_released';

    /**
     * Stock changed location inside a warehouse: put away, moved, or moved back.
     */
    public const STOCK_MOVED = 'stock_moved';

    /**
     * Units were kept for somebody, pinned to a pick list, or let go.
     */
    public const RESERVATION = 'reservation';

    /**
     * A lot was inspected, held, released, recalled, split or given an expiry date.
     */
    public const LOT = 'lot';

    /**
     * Kits were built from their components or taken apart again.
     */
    public const KIT_BUILD = 'kit_build';

    /**
     * A new inventory record was created (initial stock intake).
     * Triggered by InventoryController::store().
     */
    public const INVENTORY_CREATED = 'inventory_created';

    /**
     * An inventory record was updated (e.g. expiry date, location change).
     * Triggered by InventoryController::update().
     */
    public const INVENTORY_UPDATED = 'inventory_updated';

    /**
     * A new batch was created and linked to inventory.
     * Triggered by BatchController::store().
     */
    public const BATCH_CREATED = 'batch_created';

    /**
     * A batch was marked as expired.
     * Triggered by Batch expiry detection.
     */
    public const BATCH_EXPIRED = 'batch_expired';

    /** A location or zone was created, changed, blocked, retired or restored. */
    public const LOCATION = 'location';

    /**
     * A manually created audit note with no specific system trigger.
     */
    public const MANUAL = 'manual';

    /**
     * Returns all defined event type constants as an associative array.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return [
            'stock_adjustment'  => self::STOCK_ADJUSTMENT,
            'cycle_count'       => self::CYCLE_COUNT,
            'po_received'       => self::PO_RECEIVED,
            'purchase_order'    => self::PURCHASE_ORDER,
            'so_fulfilled'      => self::SO_FULFILLED,
            'sales_order'       => self::SALES_ORDER,
            'stock_transfer'    => self::STOCK_TRANSFER,
            'stock_moved'       => self::STOCK_MOVED,
            'reservation'       => self::RESERVATION,
            'lot'               => self::LOT,
            'kit_build'         => self::KIT_BUILD,
            'wave_released'     => self::WAVE_RELEASED,
            'inventory_created' => self::INVENTORY_CREATED,
            'inventory_updated' => self::INVENTORY_UPDATED,
            'batch_created'     => self::BATCH_CREATED,
            'batch_expired'     => self::BATCH_EXPIRED,
            'location'          => self::LOCATION,
            'manual'            => self::MANUAL,
        ];
    }

    /**
     * Returns all event type values as a flat array.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_values(self::all());
    }
}
