<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\PurchaseOrder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Someone was named in a comment on a purchase order. */
class PurchaseMention extends Notification
{
    public static string $name = 'Mentioned on a purchase order';

    public static string $description = 'Someone mentioned you in a comment on a purchase order.';

    public static string $package = 'pallet';

    public function __construct(public PurchaseOrder $order, public string $content, public string $author)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'subject' => ($this->author ?: 'Someone') . " mentioned you on {$this->order->order_number}",
            'message' => Str::limit($this->content, 240),
            'id'      => $this->order->public_id,
            'type'    => 'pallet.purchase_mention',
            'route'   => 'console.pallet.orders.purchase-orders.details',
        ];
    }
}
