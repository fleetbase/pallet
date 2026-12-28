<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Notifications\AdjustmentPending;
use Fleetbase\Pallet\Notifications\PurchaseApprovalRequested;
use Fleetbase\Pallet\Notifications\PurchaseDecided;
use Fleetbase\Pallet\Notifications\TransferReceivedShort;
use Fleetbase\Support\MailPreviews;
use Fleetbase\Support\MailSamples;

/**
 * Pallet's emails, for core's MailPreviews (System admin › Messaging › Previews).
 */
class PalletMailPreviews
{
    public static function register(): void
    {
        // Core releases before the previews do not have the registry
        class_exists(MailPreviews::class) && static::registerSamples();
    }

    protected static function registerSamples(): void
    {
        MailPreviews::register('Pallet', [
            [
                'class'  => PurchaseOrderMail::class,
                'name'   => 'Purchase order',
                'group'  => 'Suppliers and customers',
                'sent'   => 'When a purchase order is sent to a supplier. The same layout carries closing notes, recalls, sales order updates and returns',
                'to'     => 'The supplier or customer',
                'sample' => fn () => new PurchaseOrderMail('Purchase order PO-1042 from Northline Freight', "Hello,\n\nPlease find our purchase order PO-1042 attached. Let us know the date we can expect it.\n\nMaya Chen", [], ['url' => url('sample'), 'label' => 'Confirm the order'], 'maya@northlinefreight.example'),
            ],
            [
                'class'  => PurchaseApprovalRequested::class,
                'name'   => 'Purchase approval needed',
                'group'  => 'Approvals',
                'sent'   => 'When a purchase order waits for someone\'s approval',
                'to'     => 'The approver',
                'sample' => fn () => new PurchaseApprovalRequested(static::purchaseOrder(), static::approval()),
            ],
            [
                'class'  => PurchaseDecided::class,
                'name'   => 'Purchase approved',
                'group'  => 'Approvals',
                'sent'   => 'When an approver decides on a purchase order',
                'to'     => 'The person who asked',
                'sample' => fn () => new PurchaseDecided(static::purchaseOrder(), static::approval(), 'approved'),
            ],
            [
                'class'  => AdjustmentPending::class,
                'name'   => 'Stock adjustment waiting',
                'group'  => 'Approvals',
                'sent'   => 'When a stock adjustment needs approval',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new AdjustmentPending(static::adjustment()),
            ],
            [
                'class'  => TransferReceivedShort::class,
                'name'   => 'Transfer received short',
                'group'  => 'Stock',
                'sent'   => 'When a transfer arrives with fewer units than were sent',
                'to'     => 'The person who requested the transfer',
                'sample' => fn () => new TransferReceivedShort(static::transfer()),
            ],
        ]);
    }

    protected static function purchaseOrder(): PurchaseOrder
    {
        return MailSamples::model(PurchaseOrder::class, [
            'public_id'    => 'po_sample',
            'company_uuid' => MailSamples::COMPANY_UUID,
            'order_number' => 'PO-1042',
            'total'        => 1840,
            'currency'     => 'USD',
        ], ['supplier' => (object) ['name' => 'Harbour Packaging']]);
    }

    protected static function approval(): PurchaseApproval
    {
        // The emails look people up by uuid
        $maya = MailSamples::storedUser()->uuid;

        return MailSamples::model(PurchaseApproval::class, ['requested_by_uuid' => $maya, 'decided_by_uuid' => $maya, 'revision' => 1, 'token' => 'sample', 'message' => 'Needed for the December orders.']);
    }

    protected static function adjustment(): StockAdjustment
    {
        return MailSamples::model(StockAdjustment::class, [
            'number'       => 'ADJ-1042',
            'company_uuid' => MailSamples::COMPANY_UUID,
            'quantity'     => -12,
            'reason'       => 'Damaged',
            'meta'         => ['approval_reason' => 'Adjustments over 10 units need approval.'],
        ], [
            'product'   => (object) ['name' => 'Pallet wrap, 500 mm'],
            'warehouse' => static::warehouse('Tuas warehouse'),
            'createdBy' => MailSamples::user(),
        ]);
    }

    protected static function transfer(): StockTransfer
    {
        return MailSamples::model(StockTransfer::class, [
            'transfer_number' => 'TR-1042',
            'company_uuid'    => MailSamples::COMPANY_UUID,
            'meta'            => ['missing' => 4],
        ], [
            'fromWarehouse' => static::warehouse('Tuas warehouse'),
            'toWarehouse'   => static::warehouse('Changi warehouse'),
            'items'         => collect([(object) ['quantity' => 60]]),
        ]);
    }

    protected static function warehouse(string $name): Warehouse
    {
        return MailSamples::model(Warehouse::class, ['name' => $name]);
    }
}
