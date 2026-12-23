<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\Receipt;
use Illuminate\Notifications\Notification;

/** A delivery holds more than the tolerance allows, and somebody who may take it is asked. */
class ReceiptOverTolerance extends Notification
{
    public static string $name = 'Receipt over the tolerance';

    public static string $description = 'A delivery holds more than was ordered and needs somebody to accept it.';

    public static string $package = 'pallet';

    public function __construct(public Receipt $receipt, public string $product, public int $over)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $order = $this->receipt->purchaseOrder;

        return [
            'subject' => "Over-receipt waiting · {$order?->order_number}",
            'message' => "{$this->product}: {$this->over} more than ordered, above the tolerance. Open {$this->receipt->number} to take or refuse them.",
            'id'      => $order?->public_id,
            'type'    => 'pallet.receipt_over_tolerance',
            'route'   => 'console.pallet.orders.purchase-orders.details',
        ];
    }
}
