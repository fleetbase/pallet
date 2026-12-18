<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Carriers\Capability;
use Fleetbase\Pallet\Carriers\CarrierException;
use Fleetbase\Pallet\Carriers\Carriers;
use Fleetbase\Pallet\Carriers\Tracking;
use Fleetbase\Pallet\Carriers\TrackingEvent;
use Fleetbase\Pallet\Carriers\TrackingStatus;
use Fleetbase\Pallet\Carriers\WebhookRequest;
use Fleetbase\Pallet\Models\CarrierAccount;
use Fleetbase\Pallet\Models\CarrierEvent;
use Fleetbase\Pallet\Models\Shipment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where a carrier says a booked shipment is. The carrier is asked when somebody wants to know and by a job that
 * asks a few at a time; a carrier that sends updates calls its account's own address. Either way the events land
 * on the shipment, its status follows, and what Pallet does by hand it does here: a shipment that waited for
 * collection posts when the carrier has it, and one the carrier delivered is delivered.
 */
class CarrierTracking
{
    /** Minutes between two questions about the same shipment: a courier moves within the hour, a parcel within days. */
    public const EVERY = ['courier' => 10, 'parcel' => 120];
    /** When the carrier sends updates itself, asking is only a net under them. */
    public const EVERY_WITH_WEBHOOKS = ['courier' => 30, 'parcel' => 360];
    /** A booking nobody heard of for this many days is not asked about any more. */
    public const GIVE_UP_DAYS = 45;

    /* ── Asking ───────────────────────────────────────────────────────── */

    /** Asks the carrier now. */
    public static function poll(Shipment $shipment, bool $isAsked = true): Shipment
    {
        $isAsked && Fulfilment::allow('ship sales-order');
        $driver = Carriers::get($shipment->carrier_key);
        if (!CarrierShipping::isBooked($shipment) || !$driver?->profile()->can(Capability::TRACK)) {
            throw new \RuntimeException($driver ? "{$shipment->carrier} cannot be asked where {$shipment->number} is." : "The extension for {$shipment->carrier} is not installed any more.");
        }
        $account = CarrierAccount::where('company_uuid', $shipment->company_uuid)->where('uuid', $shipment->carrier_account_uuid)->first() ?? throw new \RuntimeException("The account {$shipment->number} was booked with has been removed.");
        try {
            $tracking = $driver->track(CarrierAccounts::context($account), CarrierShipping::booking($shipment));
        } catch (CarrierException $refused) {
            $shipment->forceFill(['tracked_at' => now()])->save();
            throw new \RuntimeException("{$shipment->carrier}: {$refused->getMessage()}", 0, $refused);
        } catch (\Throwable $failed) {
            report($failed);
            $shipment->forceFill(['tracked_at' => now()])->save();
            throw new \RuntimeException("{$shipment->carrier} could not be reached. Try again in a moment.", 0, $failed);
        }
        $shipment->forceFill(['tracked_at' => now()])->save();

        return self::apply($shipment, $tracking, 'poll');
    }

    /**
     * Booked shipments whose carrier it is time to ask, the longest unasked first.
     *
     * @return Collection<int, Shipment>
     */
    public static function due(int $limit = 40): Collection
    {
        if (!CarrierAccounts::ready()) {
            return collect();
        }
        $due = collect();
        foreach (Carriers::all() as $key => $driver) {
            $profile = $driver->profile();
            if (!$profile->can(Capability::TRACK)) {
                continue;
            }
            $every = ($profile->can(Capability::WEBHOOKS) ? self::EVERY_WITH_WEBHOOKS : self::EVERY)[$profile->kind];
            $due   = $due->concat(Shipment::where('carrier_key', $key)->where('carrier_state', 'booked')->whereNotNull('carrier_reference')->whereIn('status', ['waiting', 'shipped'])->where(fn ($where) => $where->whereNull('carrier_status')->orWhereNotIn('carrier_status', TrackingStatus::FINAL))
                ->where('created_at', '>=', now()->subDays(self::GIVE_UP_DAYS))->where(fn ($where) => $where->whereNull('tracked_at')->orWhere('tracked_at', '<=', now()->subMinutes($every)))->orderByRaw('tracked_at is not null')->orderBy('tracked_at')->limit($limit)->get());
        }

        return $due->sortBy(fn (Shipment $shipment) => $shipment->tracked_at?->timestamp ?? 0)->take($limit)->values();
    }

    /**
     * The job: asks about what is due, for at most `$seconds`, and never lets one carrier's failure stop the rest.
     *
     * @return array{asked: int, changed: int, failed: int}
     */
    public static function sweep(int $limit = 40, int $seconds = 45): array
    {
        $started = microtime(true);
        $before  = session('company');
        $counts  = ['asked' => 0, 'changed' => 0, 'failed' => 0];
        try {
            foreach (self::due($limit) as $shipment) {
                if (microtime(true) - $started > $seconds) {
                    break;
                }
                session(['company' => $shipment->company_uuid]);
                $was = $shipment->carrier_status;
                $counts['asked']++;
                try {
                    self::poll($shipment, false)->carrier_status !== $was && $counts['changed']++;
                } catch (\Throwable) {
                    $counts['failed']++;
                }
            }
        } finally {
            session(['company' => $before]);
        }

        return $counts;
    }

    /* ── Told ─────────────────────────────────────────────────────────── */

    /**
     * A carrier called an account's address. Its driver checks the signature and says which bookings it is about.
     *
     * @return array{0: int, 1: array|string} the status to answer with, and the body
     */
    public static function webhook(string $carrier, string $accountId, WebhookRequest $request): array
    {
        $driver  = Carriers::get($carrier);
        $account = CarrierAccounts::ready() ? CarrierAccount::where('carrier', $carrier)->where('public_id', $accountId)->first() : null;
        if (!$driver || !$account || !$account->is_enabled || !$driver->profile()->can(Capability::WEBHOOKS)) {
            return [404, ['error' => 'There is no such carrier account.']];
        }
        $before = session('company');
        session(['company' => $account->company_uuid]);
        try {
            $result = $driver->webhook(CarrierAccounts::context($account), $request);
            $done   = 0;
            foreach ($result->updates as $update) {
                $shipment = $update instanceof Tracking ? self::match((string) $account->company_uuid, $carrier, $update) : null;
                if ($shipment) {
                    self::apply($shipment, $update, 'webhook');
                    $done++;
                }
            }

            return [$result->status, $result->body ?? ['status' => 'ok', 'updated' => $done]];
        } catch (CarrierException $refused) {
            return [$refused->kind === CarrierException::SIGNATURE ? 401 : 400, ['error' => $refused->getMessage()]];
        } catch (\Throwable $failed) {
            report($failed);

            return [500, ['error' => 'The update could not be taken.']];
        } finally {
            session(['company' => $before]);
        }
    }

    /**
     * For a carrier's extension that takes the carrier's calls at an address of its own (one address for several
     * products, say) and has checked the signature itself: hands Pallet an update for one organization's booking.
     * Null when Pallet has no such booking, which is not an error: it may be another product's.
     */
    public static function push(string $carrier, string $companyUuid, Tracking $update): ?Shipment
    {
        if (!CarrierAccounts::ready() || !($shipment = self::match($companyUuid, $carrier, $update))) {
            return null;
        }
        $before = session('company');
        session(['company' => $companyUuid]);
        try {
            return self::apply($shipment, $update, 'webhook');
        } finally {
            session(['company' => $before]);
        }
    }

    /**
     * The shipment an update is about: by the booking's reference, else by a tracking number of it. An update that
     * replaces a booking (`newReference`) also finds one the carrier itself cancelled, to bring it back.
     */
    private static function match(string $companyUuid, string $carrier, Tracking $update): ?Shipment
    {
        $mine = fn () => Shipment::where('company_uuid', $companyUuid)->where('carrier_key', $carrier)->where('carrier_state', 'booked');
        if ($update->reference && ($found = $mine()->where('carrier_reference', $update->reference)->orderByDesc('id')->first())) {
            return $found;
        }
        if ($update->reference && $update->newReference) {
            $gone = Shipment::where('company_uuid', $companyUuid)->where('carrier_key', $carrier)->where('carrier_state', 'voided')->where('status', '!=', 'cancelled')->where('carrier_reference', $update->reference)->orderByDesc('id')->first();
            if ($gone && self::isReplaceable($gone)) {
                return $gone;
            }
        }
        if (!$update->trackingNumber) {
            return null;
        }

        return $mine()->where('tracking_number', $update->trackingNumber)->orderByDesc('id')->first()
            ?? $mine()->whereNotIn('status', ['delivered', 'cancelled'])->orderByDesc('id')->limit(500)->get()->first(fn (Shipment $shipment) => in_array($update->trackingNumber, (array) data_get($shipment->carrier_data, 'tracking_numbers'), true));
    }

    /* ── What it changes ──────────────────────────────────────────────── */

    /** A moment as the database keeps one: in the application's zone, whatever zone the carrier gave it in. */
    public static function local(?Carbon $at): ?Carbon
    {
        return $at?->copy()->setTimezone(config('app.timezone') ?: 'UTC');
    }

    /** A driver as it is kept: with `photo_url`, whichever of `photo` and `photo_url` the carrier's driver gave. */
    public static function person(?array $driver): ?array
    {
        if (!$driver) {
            return null;
        }
        $kept = ['photo_url' => $driver['photo_url'] ?? $driver['photo'] ?? null] + array_diff_key($driver, ['photo' => 1]);

        return array_filter($kept, fn ($value) => $value !== null && $value !== '') ?: null;
    }

    /** A booking the carrier called off itself and nobody has dealt with since: the carrier may still replace it. */
    private static function isReplaceable(Shipment $shipment): bool
    {
        return $shipment->carrier_state === 'voided' && $shipment->status !== 'cancelled' && data_get($shipment->carrier_data, 'voided_by') === 'carrier';
    }

    /** Keeps what is new of an answer and lets the shipment follow it. */
    public static function apply(Shipment $shipment, Tracking $tracking, string $source): Shipment
    {
        $isBack = $tracking->newReference && self::isReplaceable($shipment);
        if ($shipment->carrier_state !== 'booked' && !$isBack) {
            return $shipment;
        }
        $was   = $shipment->carrier_status;
        $known = CarrierEvent::where('shipment_uuid', $shipment->uuid)->pluck('fingerprint')->flip();
        $last  = null;
        foreach (collect($tracking->events)->filter(fn ($event) => $event instanceof TrackingEvent)->sortBy(fn (TrackingEvent $event) => $event->occurredAt->timestamp)->values() as $event) {
            $print = sha1($shipment->uuid . '|' . ($event->id ?? implode('|', [$event->occurredAt->timestamp, $event->code, $event->status, $event->description, $event->trackingNumber])));
            $last  = $event;
            if (isset($known[$print])) {
                continue;
            }
            $known[$print] = true;
            CarrierEvent::create(['company_uuid' => $shipment->company_uuid, 'shipment_uuid' => $shipment->uuid, 'carrier' => $shipment->carrier_key, 'status' => $event->status, 'code' => $event->code, 'description' => mb_substr($event->description, 0, 1000), 'location' => $event->location, 'tracking_number' => $event->trackingNumber, 'occurred_at' => self::local($event->occurredAt), 'source' => $source, 'fingerprint' => $print]);
        }
        $data = (array) $shipment->carrier_data;
        // calls arrive in any order: what the carrier said earlier than the status it has now changes nothing
        $seen   = data_get($data, 'status_event_at');
        $isLate = !$isBack && $last && $seen && $last->occurredAt->lt(Carbon::parse($seen));
        // nothing comes after delivered, returned or cancelled: a late scan is kept and changes nothing. Only a
        // booking the carrier cancelled to replace it comes back, under the new reference.
        $status = !$isBack && (TrackingStatus::isFinal($was) || $isLate) ? $was : $tracking->status;
        $new    = $isLate ? [] : array_filter(['driver' => self::person($tracking->driver), 'proof' => $tracking->proof]);
        if ($last && !$isLate && ($status !== $was || $last->status === $status)) {
            $new['status_event_at'] = self::local($last->occurredAt)->toIso8601String();
        }
        $shipment->fill(array_filter($isLate ? [] : [
            'carrier_status' => $status, 'carrier_status_at' => $status !== $was ? ($last?->status === $status ? self::local($last->occurredAt) : now()) : null, 'expected_at' => self::local($tracking->arrivesAt), 'tracking_url' => $tracking->trackingUrl,
            'carrier_reference' => $tracking->newReference, 'price' => $tracking->amount, 'currency' => $tracking->amount !== null && $tracking->currency ? strtoupper($tracking->currency) : null,
        ], fn ($value) => $value !== null) + ($isBack ? ['carrier_state' => 'booked', 'meta' => array_merge((array) $shipment->meta, ['is_bought' => true])] : []) + ['carrier_data' => array_merge(array_diff_key($data, $isBack ? ['voided_by' => 1] : []), $new)])->save();
        $tracking->documents && CarrierShipping::keepNew($tracking->documents, $shipment);
        if ($isBack) {
            self::note($shipment, $status, "{$shipment->carrier} replaced the booking: it is now {$tracking->newReference}", $source);
            Selling::log($shipment->salesOrder, 'Carrier replaced the booking', 'status', ['shipment' => $shipment->number, 'carrier' => $shipment->carrier, 'reference' => $tracking->newReference, 'status' => $status]);

            return self::follow($shipment, $status);
        }
        if ($status === $was) {
            return $shipment;
        }
        if (!$last || $last->status !== $status) {
            self::note($shipment, $status, self::words($status, (string) $shipment->carrier), $source);
        }
        Selling::log($shipment->salesOrder, 'Carrier update', 'status', array_filter(['shipment' => $shipment->number, 'carrier' => $shipment->carrier, 'status' => $status, 'text' => $last?->status === $status ? $last->description : null, 'location' => $last?->status === $status ? $last->location : null, 'tracking' => $shipment->tracking_number]));

        return self::follow($shipment, $status);
    }

    /** What Pallet does itself when a carrier's status changes. */
    private static function follow(Shipment $shipment, string $status): Shipment
    {
        $hasIt = in_array($status, [TrackingStatus::IN_TRANSIT, TrackingStatus::OUT_FOR_DELIVERY, TrackingStatus::DELIVERED], true);
        try {
            if ($hasIt && !$shipment->posted_at && $shipment->status === 'waiting') {
                // stock that waited for the collection leaves now
                $shipment = Shipping::post($shipment);
            }
            if ($status === TrackingStatus::DELIVERED && $shipment->posted_at && !$shipment->delivered_at) {
                $shipment = Shipping::delivered($shipment, false);
            }
            if ($status === TrackingStatus::CANCELLED) {
                // the carrier called it off itself: it can be booked again, or cancelled here
                $shipment->fill(['carrier_state' => 'voided', 'meta' => array_merge((array) $shipment->meta, ['is_bought' => false]), 'carrier_data' => array_merge((array) $shipment->carrier_data, ['voided_by' => 'carrier'])])->save();
            }
        } catch (\RuntimeException $stopped) {
            report($stopped);
        }
        Shipping::tell($shipment->refresh(), 'tracking');

        return $shipment;
    }

    /** An event Pallet writes itself: the booking, a status the carrier gave without an event. */
    public static function note(Shipment $shipment, string $status, string $description, string $source): void
    {
        CarrierEvent::create(['company_uuid' => $shipment->company_uuid, 'shipment_uuid' => $shipment->uuid, 'carrier' => $shipment->carrier_key, 'status' => $status, 'description' => $description, 'occurred_at' => now(), 'source' => $source, 'fingerprint' => sha1($shipment->uuid . '|' . $source . '|' . $status . '|' . $description . '|' . now()->timestamp)]);
    }

    public static function words(string $status, string $carrier): string
    {
        return [
            TrackingStatus::PENDING   => "Booked with {$carrier}", TrackingStatus::IN_TRANSIT => "{$carrier} has it", TrackingStatus::OUT_FOR_DELIVERY => 'Out for delivery', TrackingStatus::DELIVERED => 'Delivered',
            TrackingStatus::EXCEPTION => "{$carrier} reports a problem", TrackingStatus::RETURNED => 'On its way back', TrackingStatus::CANCELLED => "Cancelled by {$carrier}",
        ][$status] ?? $status;
    }

    /** A shipment's events, newest first. */
    public static function events(Shipment $shipment, int $limit = 60): array
    {
        return CarrierEvent::where('shipment_uuid', $shipment->uuid)->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (CarrierEvent $event) => ['id' => $event->uuid, 'status' => $event->status, 'text' => $event->description, 'code' => $event->code, 'location' => $event->location, 'tracking_number' => $event->tracking_number, 'at' => StockControl::at($event->occurred_at), 'source' => $event->source])->values()->all();
    }
}
