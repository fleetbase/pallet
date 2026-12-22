<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Someone was named in a comment on a warehouse. */
class WarehouseMention extends Notification
{
    public static string $name = 'Mentioned on a warehouse';

    public static string $description = 'Someone mentioned you in a comment on a warehouse.';

    public static string $package = 'pallet';

    public function __construct(public Warehouse $warehouse, public string $content, public string $author)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'subject' => ($this->author ?: 'Someone') . " mentioned you on {$this->warehouse->name}",
            'message' => Str::limit($this->content, 240),
            'id'      => $this->warehouse->public_id,
            'type'    => 'pallet.warehouse_mention',
            'route'   => 'console.pallet.facilities.warehouses.index.details',
        ];
    }
}
