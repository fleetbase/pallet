<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Pallet\Models\CustomerTerm;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Customers made and corrected from Pallet. A customer is a Fleet-Ops contact of type
 * `customer`, made through Fleet-Ops' own model, so it is the same customer everywhere in
 * Fleetbase (and gets what Fleet-Ops gives every customer, such as its account). Without
 * Fleet-Ops there is nowhere to keep one, and this says so.
 */
class Customers
{
    /** Why a customer cannot be kept here, or null. */
    public static function unavailable(): ?string
    {
        return class_exists(Contact::class) && Schema::hasTable('contacts') ? null : 'Customers are kept in Fleet-Ops, which is not installed on this server. Install Fleet-Ops to add customers.';
    }

    /** @param array{name?: string, email?: string, phone?: string, note?: string, address?: array} $data */
    public static function create(array $data): array
    {
        $values = self::values($data);
        self::unique($values);

        return DB::transaction(function () use ($values, $data) {
            $contact = self::keep(fn () => Contact::create(['company_uuid' => session('company'), 'type' => 'customer'] + $values));
            self::address($contact, (array) ($data['address'] ?? []));

            return SalesDocument::customer($contact->refresh(), null);
        });
    }

    /** Name, email, phone and note; an address given is added to the ones the customer has. */
    public static function update(string $uuid, array $data): array
    {
        if ($why = self::unavailable()) {
            throw new \RuntimeException($why);
        }
        $contact = Contact::withOnly([])->where('company_uuid', session('company'))->where('type', 'customer')->where(fn ($where) => $where->where('uuid', $uuid)->orWhere('public_id', $uuid))->first();
        if (!$contact) {
            throw new \RuntimeException('That customer could not be found.');
        }
        $values = self::values($data);
        self::unique($values, $contact->uuid);

        return DB::transaction(function () use ($contact, $values, $data) {
            self::keep(fn () => $contact->fill($values)->save());
            self::address($contact, (array) ($data['address'] ?? []));

            return SalesDocument::customer($contact->refresh(), CustomerTerm::where('company_uuid', session('company'))->where('customer_uuid', $contact->uuid)->first());
        });
    }

    /** What may be written on a customer, checked. */
    private static function values(array $data): array
    {
        if ($why = self::unavailable()) {
            throw new \RuntimeException($why);
        }
        $name  = trim((string) ($data['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $phone = trim((string) ($data['phone'] ?? ''));
        $note  = trim((string) ($data['note'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('Give the customer a name.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException("{$email} is not an email address.");
        }
        if ($phone !== '' && !preg_match('/^\+?[0-9 ()\-.]{5,24}$/', $phone)) {
            throw new \RuntimeException('Write the phone number with digits only, starting with + and the country code if it is abroad.');
        }

        return ['name' => Str::limit($name, 180, ''), 'email' => $email ?: null, 'phone' => $phone ?: null] + (self::has('notes') ? ['notes' => $note ?: null] : []);
    }

    private static function has(string $column): bool
    {
        return Schema::hasColumn('contacts', $column);
    }

    /** One customer for an email address: two would get each other's orders. */
    private static function unique(array $values, ?string $except = null): void
    {
        if (!$values['email']) {
            return;
        }
        $other = Contact::withOnly([])->where('company_uuid', session('company'))->where('type', 'customer')->where('email', $values['email'])->when($except, fn ($query) => $query->where('uuid', '!=', $except))->first();
        if ($other) {
            throw new \RuntimeException("{$other->name} already has the address {$values['email']}. Pick that customer, or use another address.");
        }
    }

    /** Fleet-Ops refuses some customers itself (an address that is a team member's of another organization); its sentence is passed on. */
    private static function keep(callable $write)
    {
        try {
            return $write();
        } catch (QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            throw $refused;
        } catch (\Throwable $refused) {
            throw new \RuntimeException('The customer could not be saved. ' . Str::limit($refused->getMessage(), 200));
        }
    }

    /** `{ name, line, line2, city, postcode, country }`: kept as a place of the customer's, its first becoming its own. */
    private static function address($contact, array $address): void
    {
        $line = trim((string) ($address['line'] ?? ''));
        if ($line === '' || !class_exists(Place::class) || !Schema::hasTable('places')) {
            return;
        }
        $text  = fn (string $key) => trim((string) ($address[$key] ?? '')) ?: null;
        $place = Place::create([
            'company_uuid' => session('company'), 'owner_uuid' => $contact->uuid, 'owner_type' => Contact::class, 'name' => $text('name') ?? $contact->name, 'street1' => $line, 'street2' => $text('line2'),
            'city'         => $text('city'), 'postal_code' => $text('postcode'), 'country' => $text('country'), 'phone' => $contact->phone, 'location' => new Point(0, 0),
        ]);
        if (self::has('place_uuid') && !$contact->place_uuid) {
            $contact->forceFill(['place_uuid' => $place->uuid])->saveQuietly();
        }
    }
}
