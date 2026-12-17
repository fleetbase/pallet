<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\SalesApproval;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Notifications\Notification;

/** A sales order waits for somebody: units reserved over the limit, or an order over the customer's credit. Told again, to who asked, once decided. */
class SalesApprovalRequested extends Notification
{
    public static string $name = 'Sales order needs a decision';

    public static string $description = 'Somebody asked you to approve a reservation or a credit limit on a sales order, or decided what you asked.';

    public static string $package = 'pallet';

    public function __construct(public SalesOrder $order, public SalesApproval $ask)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $what = $this->ask->kind === 'credit' ? "{$this->order->order_number} over the credit limit" : "reserving {$this->ask->units} units for {$this->order->order_number}";
        $who  = StockControl::person($this->ask->status === 'waiting' ? $this->ask->requested_by_uuid : $this->ask->decided_by_uuid)['name'] ?? 'Somebody';

        return [
            'subject' => ['waiting' => 'Approval needed', 'approved' => 'Approved', 'rejected' => 'Not approved'][$this->ask->status] . " · {$this->order->order_number}",
            'message' => $this->ask->status === 'waiting' ? "{$who} asks you to approve {$what}." . ($this->ask->why ? " \"{$this->ask->why}\"" : '') : "{$who} {$this->ask->status} {$what}." . ($this->ask->reason ? " \"{$this->ask->reason}\"" : ''),
            'id'      => $this->order->public_id,
            'type'    => 'pallet.sales_approval',
            'route'   => 'console.pallet.orders.sales-orders.details',
        ];
    }
}
