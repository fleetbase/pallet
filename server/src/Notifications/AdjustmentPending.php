<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A stock adjustment is over the limit and waits for somebody who may approve it. */
class AdjustmentPending extends Notification
{
    public static string $name = 'Stock adjustment waiting';

    public static string $description = 'A stock adjustment is over the limit and needs approval.';

    public static string $package = 'pallet';

    public function __construct(public StockAdjustment $adjustment)
    {
    }

    public function via($notifiable): array
    {
        $rule = PalletSettings::get('notifications.adjustment_pending', [], $this->adjustment->company_uuid);

        return array_values(array_filter([data_get($rule, 'console', true) ? 'database' : null, data_get($rule, 'email', false) ? 'mail' : null]));
    }

    protected function line(): string
    {
        $one    = $this->adjustment;
        $change = ($one->quantity > 0 ? '+' : '') . $one->quantity;

        return "{$change} {$one->product?->name} at {$one->warehouse?->name}" . ($one->reason ? " ({$one->reason})" : '') . ($one->createdBy ? ", asked by {$one->createdBy->name}" : '') . '.';
    }

    public function toArray($notifiable): array
    {
        return [
            'subject' => "Adjustment waiting · {$this->adjustment->number}",
            'message' => $this->line(),
            'id'      => $this->adjustment->public_id,
            'type'    => 'pallet.adjustment_pending',
            'route'   => 'console.pallet.inventory.adjustments',
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())->subject("Adjustment waiting · {$this->adjustment->number}")->line($this->line())->line((string) data_get($this->adjustment->meta, 'approval_reason'))->line('Approve or reject it in Pallet › Inventory › Adjustments.');
    }
}
