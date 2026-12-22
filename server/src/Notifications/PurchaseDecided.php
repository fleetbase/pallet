<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** What the approvers said, for who asked them. */
class PurchaseDecided extends Notification
{
    public static string $name = 'Purchase order decided';

    public static string $description = 'A purchase order you submitted was approved or rejected.';

    public static string $package = 'pallet';

    public function __construct(public PurchaseOrder $order, public ?PurchaseApproval $step, public string $answer)
    {
    }

    public function via($notifiable): array
    {
        $rule = PalletSettings::get('notifications.purchase_approval', [], $this->order->company_uuid);

        return array_values(array_filter([data_get($rule, 'console', true) ? 'database' : null, data_get($rule, 'email', false) && $notifiable->email ? 'mail' : null]));
    }

    protected function subject(): string
    {
        return (StockControl::person($this->step?->decided_by_uuid)['name'] ?? 'Somebody') . " {$this->answer} {$this->order->order_number}";
    }

    protected function line(): string
    {
        return $this->step?->comment ?: ($this->answer === 'approved' ? 'It can be sent to the supplier now.' : 'It is a draft again.');
    }

    public function toArray($notifiable): array
    {
        return ['subject' => $this->subject(), 'message' => $this->line(), 'id' => $this->order->public_id, 'type' => 'pallet.purchase_decided', 'route' => 'console.pallet.orders.purchase-orders.details'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())->subject($this->subject())->line($this->line())->line('Open it in Pallet › Orders › Purchase orders.');
    }
}
