<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A transfer was received with units missing: they left one warehouse and are in no
 * warehouse until someone says what happened. Sent to whoever requested the transfer,
 * in the console and by email as Settings › Notifications says.
 */
class TransferReceivedShort extends Notification
{
    public static string $name = 'Transfer received short';

    public static string $description = 'A stock transfer arrived with fewer units than were shipped.';

    public static string $package = 'pallet';

    public function __construct(public StockTransfer $transfer)
    {
    }

    public function via($notifiable): array
    {
        $rule = PalletSettings::get('notifications.transfer_short', [], $this->transfer->company_uuid);

        return array_values(array_filter([
            data_get($rule, 'console', true) ? 'database' : null,
            data_get($rule, 'email', false) ? 'mail' : null,
        ]));
    }

    protected function facts(): array
    {
        $shipped  = (int) $this->transfer->items()->sum('quantity');
        $missing  = (int) data_get($this->transfer->meta, 'missing', 0);
        $from     = $this->transfer->fromWarehouse?->name ?? 'the source warehouse';
        $to       = $this->transfer->toWarehouse?->name ?? 'the destination';
        $number   = $this->transfer->transfer_number;

        return compact('shipped', 'missing', 'from', 'to', 'number');
    }

    public function toArray($notifiable): array
    {
        $f = $this->facts();

        return [
            'subject' => "Transfer received short · {$f['number']}",
            'message' => "{$f['number']} arrived at {$f['to']} with " . ($f['shipped'] - $f['missing']) . " of {$f['shipped']}; {$f['missing']} " . ($f['missing'] === 1 ? 'unit is' : 'units are') . ' in no warehouse until resolved.',
            'id'      => $this->transfer->public_id,
            'type'    => 'pallet.transfer_received_short',
            'route'   => 'console.pallet.operations.transfers.details',
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $f = $this->facts();

        return (new MailMessage())
            ->subject("Transfer received short · {$f['number']}")
            ->line("{$f['missing']} " . ($f['missing'] === 1 ? 'unit' : 'units') . " left {$f['from']} and did not arrive.")
            ->line("Transfer {$f['number']} was received at {$f['to']} with " . ($f['shipped'] - $f['missing']) . " of {$f['shipped']}. Until it is resolved, {$f['missing']} units are in no warehouse.")
            ->line('You get this because you requested the transfer. Change it in Pallet › Settings › Notifications.');
    }
}
