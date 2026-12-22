<?php

namespace Fleetbase\Pallet\Auth\Schemas;

/**
 * What somebody can be allowed to do in Pallet. `fleetbase:create-permissions` installs these, with the
 * PalletFullAccess and PalletReadOnly policies; people get them from their role, a policy or directly, in IAM.
 * Every resource also has create, update, delete, view, list and see.
 */
class Pallet
{
    /**
     * The permission schema Name.
     */
    public string $name = 'pallet';

    /**
     * The permission schema Policy Name.
     */
    public string $policyName = 'Pallet';

    /**
     * Guards these permissions should apply to.
     */
    public array $guards = ['sanctum'];

    /**
     * The permission schema resources.
     */
    public array $resources = [
        ['name' => 'product', 'actions' => ['import', 'export', 'archive', 'restore', 'merge']],
        ['name' => 'warehouse', 'actions' => ['archive']],
        ['name' => 'warehouse-zone', 'actions' => []],
        ['name' => 'bin-location', 'actions' => ['retire']],
        ['name' => 'inventory', 'actions' => ['move', 'export']],
        ['name' => 'stock-adjustment', 'actions' => ['approve', 'reverse']],
        ['name' => 'stock-transfer', 'actions' => ['approve', 'ship', 'receive']],
        ['name' => 'stock-transaction', 'actions' => ['export']],
        ['name' => 'cycle-count', 'actions' => ['count', 'approve']],
        ['name' => 'batch', 'actions' => ['inspect', 'quarantine', 'recall']],
        ['name' => 'inventory-reservation', 'actions' => ['release']],
        ['name' => 'supplier', 'actions' => ['import', 'export']],
        ['name' => 'purchase-order', 'actions' => ['approve', 'send', 'receive', 'accept-over-receipt-for', 'reverse-receipt-for', 'close', 'cancel', 'export']],
        ['name' => 'sales-order', 'actions' => ['approve', 'allocate', 'pick', 'pack', 'ship', 'return', 'cancel', 'export']],
        ['name' => 'wave', 'actions' => []],
        ['name' => 'pick-list', 'actions' => []],
        ['name' => 'audit', 'actions' => ['export'], 'remove_actions' => ['create', 'update', 'delete']],
        ['name' => 'setting', 'actions' => [], 'remove_actions' => ['create', 'delete']],
    ];
}
