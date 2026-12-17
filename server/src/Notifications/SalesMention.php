<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\SalesOrder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Someone was named in a comment on a sales order. */
class SalesMention extends Notification
{
    public static string $name = 'Mentioned on a sales order';

    public static string $description = 'Someone mentioned you in a comment on a sales order.';

    public static string $package = 'pallet';

    public function __construct(public SalesOrder $order, public string $content, public string $author)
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
            'type'    => 'pallet.sales_mention',
            'route'   => 'console.pallet.orders.sales-orders.details',
        ];
    }
}
