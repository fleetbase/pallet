<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A purchase order waits for somebody who may approve it. */
class PurchaseApprovalRequested extends Notification
{
    public static string $name = 'Purchase order waiting';

    public static string $description = 'A purchase order needs your approval before it can be sent.';

    public static string $package = 'pallet';

    public function __construct(public PurchaseOrder $order, public PurchaseApproval $step, public bool $again = false)
    {
    }

    public function via($notifiable): array
    {
        $rule = PalletSettings::get('notifications.purchase_approval', [], $this->order->company_uuid);

        return array_values(array_filter([data_get($rule, 'console', true) ? 'database' : null, data_get($rule, 'email', false) && $notifiable->email ? 'mail' : null]));
    }

    protected function line(): string
    {
        $who   = StockControl::person($this->step->requested_by_uuid)['name'] ?? 'Somebody';
        $total = PurchaseDocument::money((float) $this->order->total, $this->order->currency);
        $what  = $this->step->revision > 1 ? "revision {$this->step->revision} of {$this->order->order_number}" : $this->order->order_number;

        return "{$who} asks you to approve {$what}: {$total}" . ($this->order->supplier ? " from {$this->order->supplier->name}" : '') . '.' . ($this->step->message ? " \"{$this->step->message}\"" : '');
    }

    protected function subject(): string
    {
        return ($this->again ? 'Still waiting' : 'Approval needed') . " · {$this->order->order_number}";
    }

    public function toArray($notifiable): array
    {
        return ['subject' => $this->subject(), 'message' => $this->line(), 'id' => $this->order->public_id, 'type' => 'pallet.purchase_approval', 'route' => 'console.pallet.orders.purchase-orders.details'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage())->subject($this->subject())->line($this->line());
        if (PalletSettings::get('purchasing.approval.by_email', false, $this->order->company_uuid) && $this->step->token) {
            $mail->action('Review and decide', url(config('pallet.api.routing.prefix', 'pallet') . '/purchase-approvals/' . $this->step->token));
        }

        return $mail->line('Or open it in Pallet › Orders › Purchase orders.');
    }
}
