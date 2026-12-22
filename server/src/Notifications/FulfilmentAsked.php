<?php

namespace Fleetbase\Pallet\Notifications;

use Illuminate\Notifications\Notification;

/** Picking or shipping stopped at something only somebody with permission to approve sales orders decides. In the console only. */
class FulfilmentAsked extends Notification
{
    public static string $name = 'Picking or shipping needs a decision';

    public static string $description = 'A stop came up short, or a shipment could not post, and somebody asked you what to do.';

    public static string $package = 'pallet';

    public function __construct(public string $subject, public string $message, public string $recordId, public string $route)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return ['subject' => $this->subject, 'message' => $this->message, 'id' => $this->recordId, 'type' => 'pallet.fulfilment', 'route' => $this->route];
    }
}
