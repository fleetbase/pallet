<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\CycleCount;
use Illuminate\Notifications\Notification;

/** Tells somebody they were asked to count. */
class CountAssigned extends Notification
{
    public static string $name = 'Cycle Count Assigned';

    public static string $description = 'When you are asked to count stock.';

    public static string $package = 'pallet';

    public function __construct(public CycleCount $count)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $lines = $this->count->items()->where('assigned_to_uuid', $notifiable->uuid)->count();

        return [
            'subject' => "Count to do · {$this->count->count_number}",
            'message' => "{$lines} " . ($lines === 1 ? 'line' : 'lines') . ' to count at ' . ($this->count->warehouse?->name ?? 'the warehouse') . ($this->count->scheduled_at ? ', ' . $this->count->scheduled_at->format('M j') : '') . '.',
            'id'      => $this->count->public_id,
            'type'    => 'pallet.count_assigned',
            'route'   => 'console.pallet.operations.cycle-counts.details',
        ];
    }
}
