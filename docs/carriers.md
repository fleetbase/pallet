# Carriers in Pallet

Pallet ships with no carrier. A carrier (a parcel network that prints labels, or a courier that sends a driver) is brought by **another extension**, which registers a *driver* with Pallet. Pallet then offers that carrier everywhere: on the Carriers page of its settings, in the ship sheet, on shipments, on returns, in tracking. Pallet's own code names no carrier, and an organization without a carrier extension sees Pallet exactly as before, with an empty Carriers page.

This document is the contract. With it and nothing else you can write a carrier extension.

The contract itself is not Pallet's: it is Fleetbase's carrier framework, in `fleetbase/core-api` under `Fleetbase\Carriers`, so that one driver and one connected account serve every module that books with carriers. A driver registers with `Fleetbase\Carriers\Carriers` and never names Pallet. What this document says "Pallet" does with a driver is what Pallet, as one of those modules, does: ship sales orders. Two things were added to the contract for modules that dispatch rather than ship, and Pallet ignores both: a request may name several drop-offs (`ShipmentRequest::$stops`, capability `MULTI_STOP`), and tracking may say where the driver is (`Tracking::$position`, capability `LIVE_POSITION`).

Where things are:

| What | Where |
|---|---|
| The contract (interface, value objects) | `fleetbase/core-api`: `src/Carriers/` |
| Accounts and their keys, the webhook address | `fleetbase/core-api`: `Fleetbase\Carriers\Accounts`, `Webhooks`, table `carrier_accounts` |
| The registry | `Fleetbase\Carriers\Carriers` |
| What Pallet keeps about an account (on or off, default, warehouses) | `server/src/Support/CarrierAccounts.php` |
| Rates, booking, labels, void, pickup, return labels | `server/src/Support/CarrierShipping.php` |
| Tracking by poll and by webhook | `server/src/Support/CarrierTracking.php` |
| Scheduled poll | `pallet:track-shipments` (every 5 minutes) |
| A complete driver to copy | `server/tests/Carriers/FakeParcelCarrier.php`, `FakeCourier.php` |
| Tests of all of it | `server/tests/CarriersTest.php` |

## 1. The two kinds

| | `CarrierProfile::PARCEL` | `CarrierProfile::COURIER` |
|---|---|---|
| What it is | A network that carries labelled parcels (for example DHL Express) | Somebody who sends a driver now (for example Lalamove) |
| A booking gives | A label per parcel and tracking numbers | A status, a driver, an ETA, a live tracking link; no label |
| Stock leaves Pallet | When the label is bought | When the driver has it (the first `in_transit`), unless the organization set stock to leave at once |
| Usually needs | Weights, sometimes sizes, postcodes | Both addresses on the map, phone numbers |
| Asked for tracking | Every 2 hours (6 with webhooks) | Every 10 minutes (30 with webhooks) |

Nothing else differs: the same interface, the same flow, the same screens.

## 2. Registering

### Server

In your extension's service provider, guarded so the extension still boots without Pallet:

```php
use Fleetbase\Carriers\Carriers;

public function boot()
{
    if (class_exists(Carriers::class)) {
        Carriers::register(\Acme\Swift\Pallet\SwiftCarrier::class);
    }
}
```

`Carriers::register()` takes a class name (made by the container on first use, so its constructor may ask for services) or an object. Registering twice replaces the first, so a provider that boots twice registers once. The key in the driver's profile is what identifies it, for ever: shipments and accounts store it.

Other calls: `Carriers::all()` (key → driver, by name), `get($key)`, `has($key)`, `any()`, `profiles()`, `forget($key = null)` (tests).

### Front end

**Nothing is needed.** Every screen is drawn from the profile: the connect form from its fields, the rates from its rates, the booking from what it answered.

Only if your carrier needs its own piece of screen, register it in your engine's `addon/extension.js`, under the same key as the driver:

```js
registryService.register('pallet:carrier', 'contribution', 'acme-swift', {
    key: 'acme-swift',
    slots: {
        account: new ExtensionComponent('@acme/swift-engine', 'pallet-account'),   // in the connect form
        ship: new ExtensionComponent('@acme/swift-engine', 'pallet-ship'),         // above the rates in the ship sheet
        booking: new ExtensionComponent('@acme/swift-engine', 'pallet-booking'),   // under a booked shipment's tracking
    },
});
```

| Slot | Drawn | `@subject` | `@with` |
|---|---|---|---|
| `account` | In the connect form, under the credentials | The carrier's profile | `{ account }` (null when new) |
| `ship` | In the ship sheet when a connected account of this carrier can take the order | The order | `{ options, set(name, value) }` |
| `booking` | On a shipment this carrier booked | The shipment, with `booking` | |

What `ship` sets with `set('vehicle', 'van')` reaches your driver as `ShipmentRequest::$options` (`['vehicle' => 'van']`) in `rates()` and again in `book()`; the rates are asked again when it changes. Each carrier only gets its own options. Slots get `@kit` and `@host` like every other Pallet extension component (see `addon/services/pallet-extensions.js`).

## 3. The driver

Implement `Fleetbase\Carriers\CarrierDriver`. Extend `BaseCarrier`, which refuses everything optional politely, and write only what your carrier can do.

```php
interface CarrierDriver
{
    public function profile(): CarrierProfile;
    public function test(Account $account): ?string;
    public function connected(Account $account): void;
    public function disconnected(Account $account): void;
    public function sharedCredentials(string $companyUuid): array;
    public function rates(Account $account, ShipmentRequest $request): array;
    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking;
    public function cancel(Account $account, Booking $booking): void;
    public function track(Account $account, Booking $booking): Tracking;
    public function webhook(Account $account, WebhookRequest $request): WebhookResult;
    public function returnLabel(Account $account, ShipmentRequest $request, ?string $service = null): Booking;
    public function find(Account $account, string $reference): ?Booking;
    public function schedulePickup(Account $account, Address $from, array $bookings, Carbon $readyFrom, Carbon $readyUntil, ?string $note = null): Pickup;
    public function cancelPickup(Account $account, Pickup $pickup, Booking $booking): void;
    public function validateAddress(Account $account, Address $address): AddressCheck;
    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string;
}
```

| Method | Called when | Needs capability | Must |
|---|---|---|---|
| `profile()` | Often; keep it cheap and constant | | Return the same key always |
| `test()` | An account is saved, and on "Test connection" | | Make one cheap authenticated call. Return a line to show ("Account 1234 · Singapore") or null. Throw `CarrierException::credentials()` when the keys are wrong |
| `connected()` | After an enabled account is saved and its test passed | | Optional: register the account's `webhookUrl` with the carrier. Must be safe to call again. Throwing marks the account as not working; for "connected, but" throw `CarrierException::notice('…')`: the account stays connected and shows the note |
| `disconnected()` | An account is turned off or removed | | Optional: unregister the webhook. Failures are ignored |
| `sharedCredentials()` | The Carriers page is opened; an account that uses them is used | | Return credentials another product of yours already keeps for this organization (see section 11), or `[]` |
| `rates()` | "Get rates" | `RATES` | Return `Rate[]`, or `[]` when there is no service. Never book anything |
| `book()` | A rate is chosen and the person says ship | `BOOK` | Book, and return a `Booking`. **Idempotent on `$request->reference`**: called again with the same reference it returns the same booking and buys nothing new |
| `find()` | Before a shipment is booked again whose first `book()` was never answered | | Return the booking you keep under that reference, or null (the default) when there is none or the carrier cannot be asked by it. See "When the carrier does not answer" in section 9 |
| `cancel()` | "Void the booking", a return label is voided | `CANCEL` | Cancel with the carrier or throw why not. Cancelling what is cancelled already is not an error |
| `track()` | "Ask the carrier", the scheduled job | `TRACK` | Return where the booking stands, with the events you know |
| `webhook()` | The carrier calls the account's address | `WEBHOOKS` | **Verify the signature first**, then say which bookings it is about |
| `returnLabel()` | "Make a return label" | `RETURNS` | Like `book()`, with `from` the customer and `to` the warehouse. Idempotent on the reference |
| `schedulePickup()` | "Ask for a pickup" | `PICKUP` | Book a collection for these bookings. Each `Booking` comes with its `request`: the parcels with weights and sizes, the addresses |
| `cancelPickup()` | "Cancel the pickup", and when a booking with a pickup is voided | `PICKUP_CANCEL` | Take the collection back, or throw why not. When it throws during a void, the void stands and the person is told which collection is left |
| `validateAddress()` | Not called by a screen yet (see section 13) | `ADDRESS` | |
| `trackingUrl()` | A booking came back without a tracking link | | The public page for a number, or null |

Pallet never calls a method whose capability the profile does not list.

### BaseCarrier's helpers

- `$this->http($account)`: Laravel's HTTP client with the profile's timeout and JSON. Always use a timeout: a carrier that hangs must not hang a request.
- `$this->minor($amount, $currency)` / `$this->major($amount, $currency)`: between a carrier's decimal amounts and Pallet's minor units, right for currencies with 0 and 3 decimals.
- `BaseCarrier::decimals($currency)`.

## 4. The profile

```php
new CarrierProfile(
    key: 'acme-swift',                 // a-z, 0-9 and dashes, 2 to 49 characters; never changes
    name: 'Acme Swift',                // shown everywhere
    kind: CarrierProfile::PARCEL,      // or COURIER
    capabilities: [Capability::RATES, Capability::BOOK, Capability::LABELS, Capability::TRACK],
    fields: [ /* Field[] : the connect form, section 5 */ ],
    services: [['code' => 'express', 'name' => 'Express']],   // for the account's usual service and return labels
    countries: ['SG', 'MY'],           // ISO-2 where it collects; empty: anywhere
    requires: [Requirement::PARCEL_WEIGHT, Requirement::TO_POSTCODE],
    labelFormats: [Label::PDF, Label::ZPL],   // the first is the usual one
    labelSizes: ['4x6', ['code' => 'A4_TPL_7', 'name' => 'A4']],   // a bare code, or a code with the name to show
    hasSandbox: true,                  // the connect form offers "Test mode"
    logo: 'https://…/logo.svg',        // a URL the browser can load; optional
    description: 'One line under its name on the Carriers page.',
    help: 'One line at the top of the connect form.',
    helpUrl: 'https://…',              // "Where to find these keys"
    timeout: 15,                       // seconds for $this->http()
);
```

### Capabilities (`Capability::`)

| Constant | Value | Means | Without it |
|---|---|---|---|
| `RATES` | `rates` | `rates()` gives prices before booking | One unpriced line per account with its usual service ("Charged afterwards"); the booking brings the price |
| `BOOK` | `book` | `book()` | The carrier is not offered for shipping |
| `LABELS` | `labels` | A booking has a label per parcel | No label buttons; right for couriers |
| `CANCEL` | `cancel` | `cancel()` | The person cancels with the carrier and says so in Pallet |
| `TRACK` | `track` | `track()` | No "Ask the carrier", not polled |
| `WEBHOOKS` | `webhooks` | `webhook()`; the account has an address | No address shown; polled more often |
| `PICKUP` | `pickup` | `schedulePickup()` | No "Ask for a pickup" |
| `PICKUP_CANCEL` | `pickup_cancel` | `cancelPickup()` | No "Cancel the pickup"; a voided booking says its collection is still booked |
| `RETURNS` | `returns` | `returnLabel()` | Not offered on returns |
| `ADDRESS` | `address_validation` | `validateAddress()` | |
| `PROOF` | `proof_of_delivery` | Tracking carries who signed, a photo | |
| `CUSTOMS` | `customs` | Takes parcels across a border | Refused for another country, in words |
| `MULTI_PARCEL` | `multi_parcel` | Several parcels in one booking | Refused for more than one carton, in words |

### Requirements (`Requirement::`)

Pallet checks these **before** it calls you, and refuses in a sentence that says what is missing and where to add it ("CTN-0004 has no weight. Add it at the pack station."). List what you truly need; you are then never asked in vain.

`PARCEL_WEIGHT`, `PARCEL_DIMENSIONS`, `FROM_POSTCODE`, `FROM_CITY`, `FROM_PHONE`, `FROM_POINT`, `TO_CITY`, `TO_POSTCODE`, `TO_PHONE`, `TO_EMAIL`, `TO_POINT`.

A street and a country on both addresses, and at least one parcel, are always required.

## 5. Accounts and credentials

An organization can connect several accounts with one carrier. Each has a name, credentials, test mode, a usual service, a label format and size, the warehouses it ships from (none: all), on/off, and one account of the organization is the default (listed first).

### The connect form

```php
Field::text('account_number', 'Account number')->required()->placeholder('123456789')->help('Nine digits, on your invoice.'),
Field::secret('api_secret', 'API secret')->required(),
Field::select('region', 'Region', ['eu' => 'Europe', 'ap' => 'Asia Pacific'])->default('eu'),
Field::toggle('saturday', 'Deliver on Saturdays'),
Field::number('markup', 'Markup'),
```

| Type | Drawn as | Stored |
|---|---|---|
| `text` | Text input | Trimmed string |
| `secret` | Password input | String; **never sent back to a browser** |
| `select` | Select of its options | One of the option keys |
| `toggle` | Checkbox | Boolean |
| `number` | Number input | Number or null |

Do not add a "sandbox" field: set `hasSandbox: true` and read `$account->isSandbox`.

### What Pallet does with them

- All values of an account (secret or not) are stored as one JSON document encrypted with the application key (`Crypt`), in `carrier_accounts.credentials`. The model hides the column.
- After saving, a secret is never returned. The browser gets `secrets: { api_secret: true }`, only whether one is kept. Saving the form with an empty secret keeps the stored one.
- Saving an enabled account calls `test()` and stores the answer (`status` `connected` or `failed`, with the carrier's own sentence). A failed account is saved and shown as not working; it is still asked for rates, where it will say the same.
- A `CarrierException::credentials()` from any call marks the account as not working.
- Removing an account deletes its credentials at once. Shipments it booked keep their carrier, tracking and labels.

### What your driver gets: `Account`

| Property | |
|---|---|
| `id` | The account's public id (`carrier_account_…`) |
| `carrier` | Your key |
| `companyUuid` | The organization |
| `name` | As the person named it |
| `credentials` | Every field by key, in the clear, defaults filled in. `credential($key, $default)` |
| `isSandbox` | Test mode |
| `options` | `default_service`, `label_format`, `label_size`. `option($key, $default)` |
| `webhookUrl` | Where the carrier may call for this account, or null without `WEBHOOKS` |
| `timeout` | From the profile |

Never log `credentials`, and never put them in an exception message: messages reach the screen.

### Permissions

No new permission. Reading the page: anybody signed in. Connecting, changing, testing, removing an account: `pallet update setting`. Getting rates, booking, voiding, tracking, pickup: `pallet ship sales-order`. Return labels: `pallet return sales-order`.

## 6. The value objects

All are immutable (`readonly`). **Money is always an integer in minor units** (cents) with an ISO currency beside it. Weights are kilograms, lengths centimetres, times `Carbon`.

### `ShipmentRequest` (what is to be carried)

| Property | Type | |
|---|---|---|
| `reference` | string | **The idempotency key.** The shipment's uuid (or `uuid-1`, `uuid-2` after a booking was voided and made again; `quote-…` while only asking for rates). Send it to the carrier as your client reference |
| `number` | string | The order's number, to print on the label. It is the order's, not the shipment's: an order shipped in two parts has two bookings with one number, so tell bookings apart by `reference` |
| `from`, `to` | `Address` | Warehouse and customer; swapped for a return |
| `parcels` | `Parcel[]` | One per carton |
| `currency` | string | The order's |
| `shipOn` | ?Carbon | The ship date |
| `insured` | ?int | Value to insure, minor units |
| `service` | ?string | The service wanted: the rate's when booking, the account's usual one otherwise |
| `labelFormat`, `labelSize` | ?string | The account's choice, else the profile's first |
| `readyFrom`, `readyUntil` | ?Carbon | A collection window, when one was given |
| `proof` | ?string | `photo` or `signature`, when asked for |
| `note` | ?string | The customer's note on the order |
| `isReturn` | bool | |
| `options` | array | What your `ship` slot set (section 2) |
| `incoterm` | ?string | Who pays duties and taxes, when the request crosses a border: `DAP` (the receiver; the default), `DDP` (the sender), or another of `ShipmentRequest::INCOTERMS`. Null inside one country. The ship sheet asks for it when the order leaves the country |
| `exportReason` | ?string | `sale` (the default), `gift`, `sample`, `return`, `repair`, `personal`, `other`. Null inside one country; `return` on a return label |

`isInternational()`, `weight()` (kg of all parcels, null if one has none), `value()` (minor units of all).

### `Address`

`name`, `company`, `line1`, `line2`, `city`, `state`, `postcode`, `country` (ISO-2), `phone`, `email`, `lat`, `lng`, `timezone` (the warehouse's). `hasPoint()`, `line()`, `toArray()`, `Address::fromArray()`.

### `Parcel` and `ParcelItem`

`Parcel`: `reference` (`CTN-0004`; echo it on the label so Pallet ties the label to its carton), `weight`, `length`, `width`, `height`, `value`, `description`, `items`. `hasDimensions()`, `volume()` (cm³).

`ParcelItem`: `name`, `quantity`, `sku`, `unitValue`, `weight`, `hsCode`, `origin`, `description`. `hsCode`, `origin` and `description` come from the product's `meta.hs_code`, `meta.country_of_origin` and `meta.customs_description` and are null when the product has none (use `name` for a missing description). Return labels carry them too: a carrier with `CUSTOMS` must refuse in words when it needs them and they are missing.

### `Rate` (one priced service)

```php
new Rate(
    service: 'express',            // your code; comes back in book()
    serviceName: 'Express 12:00',  // shown
    amount: 2450, currency: 'SGD', // what the organization pays
    id: 'quotation-8817',          // the carrier's own quote id, when it has one
    arrivesAt: $carbon,            // or transitDays: 2
    isTracked: true,
    expiresAt: $carbon,            // a quote that runs out: Pallet refuses to book it after
    note: 'Includes fuel surcharge',
    meta: ['stops' => […]],        // anything you need again in book(); never sent to the browser
);
```

Pallet keeps every rate it was given on the server for 30 minutes and hands the browser only an id of its own. `book()` gets the rate **as you made it**, `meta` included, whatever the browser sent. A price is never taken from the browser.

### `Booking` (what the carrier answered)

```php
new Booking(
    reference: 'SHIP-99812',       // the carrier's own id: what track() and cancel() need
    trackingNumber: '1Z999…',      // the main one; null for a courier
    trackingUrl: 'https://…',      // or implement trackingUrl()
    labels: [new Label(Label::PDF, $bytes, null, 'CTN-0004', '1Z999…')],
    amount: 2450, currency: 'SGD', // what it really cost; null: the rate's price stands
    service: 'express',
    arrivesAt: $carbon,
    status: TrackingStatus::PENDING,
    driver: null,                  // a courier: ['name' => …, 'phone' => …, 'vehicle' => …, 'plate' => …, 'photo_url' => …]
    meta: ['shipment_id' => …],    // kept, handed back in track() and cancel(); never sent to the browser
    parcels: ['CTN-0004' => '1Z999…'], // a tracking number per parcel, when the label is one file for all of them
);
```

`trackingNumbers()` is the main number, every parcel's and every label's. A parcel's number is written on its carton whether it came on a `Label` or in `parcels`, and an update that names it finds the shipment.

`request` is not yours to give: Pallet fills it with the `ShipmentRequest` when it hands a booking to `schedulePickup()` and `cancelPickup()`. Times (`arrivesAt`) keep their zone: give a Carbon with the carrier's offset.

### `Label`

`format` (`Label::PDF`, `ZPL`, `PNG`), `content` (the **raw bytes**, not base64) or `url` (when the carrier only hosts it), `parcel` (the parcel's `reference`), `trackingNumber`, `kind` (`Label::LABEL`, `CUSTOMS`, `MANIFEST`, and for papers that come later `PROOF`, `WAYBILL`). Pallet stores the file, serves it to people who may see the shipment, and can send a ZPL label straight to one of the organization's label printers.

### `Tracking`, `TrackingEvent`, `TrackingStatus`

```php
new Tracking(
    status: TrackingStatus::IN_TRANSIT,
    events: [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Departed facility', $carbon, 'PL', 'Singapore', null, 'evt-1')],
    arrivesAt: $carbon,
    driver: […], proof: ['signed_by' => 'A. Tan', 'photo_url' => …, 'signature_url' => …, 'note' => …],
    trackingUrl: null,
    reference: 'SHIP-99812', trackingNumber: '1Z999…',   // webhooks: which booking this is about
    amount: null, currency: null,                          // when the final cost is only known later
    newReference: null,                                    // the carrier replaced the booking by another: its reference from now on
    documents: [],                                         // Label[] the carrier has now and had not at booking: new Label(Label::PDF, $bytes, kind: Label::PROOF)
);
```

| Status | Means | Pallet does |
|---|---|---|
| `pending` | Booked, not moving | |
| `in_transit` | The carrier has it | A shipment that waited for collection posts its stock |
| `out_for_delivery` | | The same |
| `delivered` | | The same, then marks the shipment delivered (what "Mark as delivered" does by hand) |
| `exception` | Something is wrong | Shows it; the shipment stays shipped |
| `returned` | On its way back | Shows it. Final |
| `cancelled` | The carrier called it off | The booking counts as voided; the shipment can be booked again or cancelled. Final |

`delivered`, `returned` and `cancelled` are final: a later event is kept and changes nothing. Events are kept once: give `TrackingEvent::$id` when the carrier has one, else Pallet tells them apart by time, code, status and text. Return all events you know each time; Pallet adds only new ones.

Three things Pallet does so a driver need not:

- **Time zones.** Give every time as a Carbon with the offset the carrier gave it in (`Carbon::parse('2026-12-01T16:05:00+08:00')`). Pallet stores the same moment.
- **Order.** Calls arrive in any order. A status is only taken when its newest event is not older than the event the shipment's status came from; older events are still kept in the list. Give events their real times and do not hold anything back.
- **Replaced bookings.** A courier that cancels an order and makes another in its place sends the cancel first. Pass it on as `cancelled`; when the replacement arrives, answer `new Tracking($status, $events, reference: $oldId, newReference: $newId)`. Pallet brings the booking back under the new reference. Only a booking the carrier itself cancelled comes back, never one a person voided, and not once the shipment was cancelled or booked again.

`documents` are kept once each, however often you give them, and show beside the labels. `driver` uses `photo_url` (a `photo` key is read as the same).

### The rest

`SharedCredentials(id, label, credentials, isSandbox)`, `WebhookRequest(method, headers, body, query, ip)` with `header($name)` (case-insensitive) and `json($key)`, `WebhookResult::updates(Tracking[])` / `WebhookResult::answer($body, $status)`, `Pickup(reference, from, until, note)`, `AddressCheck(isValid, messages, suggestion)`.

## 7. The life of a shipment

```
Get rates → choose → book → label / driver → tracked → delivered
                        ↘ refused: nothing shipped        ↘ exception / returned
                 void ↩ (before delivery)
```

1. **Rates.** The ship sheet asks every connected account that the order's warehouse may use, each in its own request, so a slow carrier holds nobody up. For each: requirements are checked, then `rates()`. A failure is shown beside the others' rates with your message; it never blocks them.
2. **Choose.** Rates are sorted by price or arrival and can be filtered by carrier. "Other carrier, booked by you" stays: carrier and tracking number typed by hand, no driver involved.
3. **Book.** Pallet creates the shipment, commits, and only then calls `book()`, outside any database transaction. On success it stores your reference, tracking numbers, cost, labels and status, and tells other extensions (`booked`). When the carrier does not answer, the shipment stays and waits to be booked again (section 9). When it refuses, Pallet takes the shipment back: the cartons wait packed, no stock has moved, and your message is shown.
4. **Stock.** A parcel carrier's shipment posts at once. A courier's waits ("waiting for a driver") and posts on the first `in_transit`, unless the organization set stock to leave at once.
5. **Labels.** One button per label on the shipment; ZPL labels can go to a label printer. A courier has none: the shipment shows status, driver and ETA.
6. **Tracking.** By poll and by webhook (section 8). Every status change lands on the shipment and on the sales order's Activity.
7. **Delivered.** Completes the shipment as "Mark as delivered" does.
8. **Void.** `cancel()` is called first; only when it succeeds is anything changed. Then: a shipment that has not left is cancelled; one that left and can still be undone is undone; one that left longer ago stays shipped, without a booking, and can be booked again. Without `CANCEL` the person cancels with the carrier and tells Pallet. A booked shipment cannot be undone or cancelled around its booking.
9. **Book again.** A shipment whose carrier was typed, or whose booking was voided or cancelled by the carrier, can be booked with a connected carrier from its card. The reference then ends in `-1`, `-2`, …, so the carrier sees a new booking.
10. **Returns.** A return that is expected can get a label from any connected account with `RETURNS`; weight (and size, if required) are asked there. Return labels are stored and can be voided; they are not polled for tracking.

### What is stored

On `pallet_shipments`: `carrier_key`, `carrier_account_uuid`, `carrier_kind`, `carrier_reference`, `carrier_state` (`booking`, `booked`, `voided`, `failed`), `carrier_status`, `carrier_status_at`, `tracked_at`, `carrier_data` (rate, what was asked incl. incoterm, tracking numbers, a number per parcel, driver, proof, pickup, your `meta`). The existing `carrier`, `service`, `price`, `currency`, `tracking_number`, `tracking_url`, `expected_at` are filled from the booking, so everything that reads a shipment today keeps working. Labels: `pallet_carrier_documents`. Events: `pallet_carrier_events`.

## 8. Tracking

### Poll

- On demand: "Ask the carrier" on the shipment.
- Scheduled: `pallet:track-shipments` every five minutes. It asks only about booked shipments that are not final and not older than 45 days, the longest unasked first, at most 40 a run and for at most 45 seconds, and does nothing when no carrier is installed. One carrier failing never stops the others.

### Webhook

Each account of a carrier with `WEBHOOKS` has its own address:

```
https://<api host>/carriers/<carrier key>/webhook/<account public id>
```

It is shown in the account's form and given to you as `Account::$webhookUrl` (register it in `connected()` if the carrier has an API for that). The account is in the address, so you know whose secret to check **before** trusting the body. GET, POST, PUT and PATCH are accepted, nobody is signed in, and the route is throttled.

```php
public function webhook(Account $account, WebhookRequest $request): WebhookResult
{
    $signature = hash_hmac('sha256', $request->body, $account->credential('webhook_secret'));
    if (!hash_equals($signature, (string) $request->header('X-Swift-Signature'))) {
        throw CarrierException::signature();              // → 401, nothing changed
    }
    if ($challenge = $request->json('challenge')) {
        return WebhookResult::answer(['challenge' => $challenge]);   // carriers that check the address first
    }

    return WebhookResult::updates([
        new Tracking($this->status($request->json('status')), [/* TrackingEvent */], reference: $request->json('shipment_id')),
    ]);
}
```

Pallet finds the shipment by `Tracking::$reference` (your booking reference) or, failing that, `trackingNumber`, among the bookings of that organization and carrier only. An update about a booking it does not know is ignored. Answers: 200 with `{status: ok, updated: n}` (or what `answer()` gave), 401 for `signature()`, 400 for another `CarrierException`, 404 for an unknown or disabled account, 500 if the driver broke. Use the raw `body` for the signature, never re-encoded JSON.

### A listener of your own

Some carriers take one webhook address for a whole API key, while several accounts, or several products, want the updates. Then give the carrier a route of **your extension**, verify the signature there, and hand Fleetbase each update yourself:

```php
Webhooks::push('acme-swift', $companyUuid, new Tracking($status, $events, reference: $orderId));   // how many modules took it; 0 when nobody has such a booking
```

It does what the account's address does after `webhook()`: matches the booking of that organization and carrier, keeps the new events, lets the shipment follow. Leave `WEBHOOKS` out of the profile if the account's own address is never used, and Pallet will not show it.

To check the signature you need the account's keys. Ask for the account by the id that is in `Account::$id` (put it in the address you give the carrier):

```php
$account = Accounts::account('acme-swift', $accountId);   // Fleetbase\Carriers\Accounts: ?Account, with credentials; null when there is none or it is turned off
```

### For other extensions

`Extensions::SHIPMENT_EVENTS` listeners get `(Shipment $shipment, string $event)`. Besides `shipped`, `delivered` and `undone` there are now `booked` (cost in `price`/`currency`, `tracking_number`, `tracking_url` are set), `voided` and `tracking` (`carrier_status` moved). This is how a billing extension can charge shipping on, and how a store can show customers the tracking link, without Pallet knowing either. Ignore events you do not know.

## 9. Errors

Throw `CarrierException`; its message is shown to the person exactly as written, prefixed with your carrier's name. Write it for them: what is wrong and what to do.

| Factory | Kind | Use for | Pallet |
|---|---|---|---|
| `CarrierException::refused('The receiver’s postcode is not served.')` | `refused` | The carrier said no to this request | Shows it |
| `::credentials('Your key was revoked.')` | `credentials` | 401/403 from the carrier | Shows it, marks the account not working |
| `::unavailable()` | `unavailable` | Timeout, 5xx, rate limit | Shows it; `isRetriable()`. From `book()`: the shipment is kept and booked again (below) |
| `::notice('…')` | `notice` | Only from `connected()`: the account works, with something its owner should know | Keeps the account connected and shows the note beside it |
| `::unsupported('Return labels')` | `unsupported` | A method you do not implement | BaseCarrier does this for you |
| `::signature()` | `signature` | A webhook whose signature does not match | 401 |

The second argument, `context`, is for your own logs and never shown.

Anything else that escapes your driver (a bug, an unexpected response) is reported to the log and shown only as "Acme Swift could not be reached", so nothing internal reaches the screen. Catch transport errors yourself and turn them into `unavailable()`.

Rules that keep bookings honest:

- **Never report success you do not have.** If the carrier's answer is unclear, throw `unavailable()`.
- **When the carrier does not answer** a `book()` (you threw `unavailable()`, or anything that is not a `CarrierException` escaped), nobody knows whether it took the shipment. Pallet keeps the shipment, waiting, with nothing out of stock, and tells the person to book it again from the shipment. That next try first calls `find($account, $reference)`: return the booking if the carrier can be asked by your reference and has it, and nothing is booked twice. When `find()` answers null, `book()` is called again **with the same reference**. A plain refusal (`refused`, `credentials`) still takes the shipment back.
- **`book()` must be idempotent.** Send `$request->reference` as the carrier's idempotency key or client reference; if the carrier has neither, look the reference up before creating.
- **Never call a carrier in `profile()`.**
- **Amounts in minor units**, in the currency the carrier charges; Pallet shows each rate in its own currency and does not convert.

## 10. Testing

Pallet's tests bring two drivers that call nobody: `Fleetbase\Pallet\Tests\Carriers\FakeParcelCarrier` and `FakeCourier`. They are the reference implementation: copy one to start.

```php
beforeEach(function () {
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);   // accounts are encrypted
    Carriers::forget();
    CarrierAccounts::flush();
    Carriers::register(SwiftCarrier::class);
    Http::fake(['api.swift.test/*' => Http::response([...])]);
});

$account = CarrierAccounts::save(['carrier' => 'acme-swift', 'values' => ['account_number' => '1', 'api_secret' => 's']]);
$found   = CarrierShipping::rates($order, Shipping::ready($order));          // ['rates' => […], 'failures' => […], 'asked' => 1]
$shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => $found['rates'][0]['id']]);
CarrierTracking::poll($shipment);
CarrierTracking::webhook('acme-swift', $account->public_id, new WebhookRequest('POST', ['x-swift-signature' => $sig], $body));
CarrierShipping::void($shipment);
```

Test at least: a good and a wrong key in `test()`; rates for one and several parcels; `book()` twice with one reference gives one booking; a refusal's message; `cancel()`; every status your carrier has mapped to a `TrackingStatus`; a webhook with a good and a forged signature. Run Pallet's own with `pest --filter="carriers:"`.

In the console, connect a sandbox account on **Pallet → Settings → Carriers**, pack an order, and ship it.

## 11. One extension for Fleet-Ops and Pallet

A carrier extension is one package that serves every product that is installed, and none that is not. For a courier that Fleet-Ops also uses as an integrated vendor:

```
swift/
  server/src/
    Api/SwiftClient.php              ← the carrier's API: auth, quotes, orders, cancel, webhooks. Knows neither product
    Pallet/SwiftCarrier.php          ← implements Pallet's CarrierDriver with the client
    FleetOps/SwiftVendor.php         ← Fleet-Ops' integrated-vendor bridge with the same client
    Providers/SwiftServiceProvider.php
```

```php
public function boot()
{
    if (class_exists(\Fleetbase\Carriers\Carriers::class)) {
        \Fleetbase\Carriers\Carriers::register(Pallet\SwiftCarrier::class);
    }
    if (class_exists(\Fleetbase\FleetOps\Support\IntegratedVendors::class)) {
        // register with Fleet-Ops (see the note on Fleet-Ops below)
    }
}
```

- **One client, two adapters.** Everything about the carrier's API lives in the client. The adapters only translate: Pallet's `ShipmentRequest` to the client's order, Fleet-Ops' order to the same.
- **One set of credentials.** An organization that already connected the carrier in Fleet-Ops should not type the keys again. The Pallet driver's `sharedCredentials($companyUuid)` returns them:

  ```php
  public function sharedCredentials(string $companyUuid): array
  {
      if (!class_exists(\Fleetbase\FleetOps\Models\IntegratedVendor::class)) {
          return [];
      }

      return \Fleetbase\FleetOps\Models\IntegratedVendor::where('company_uuid', $companyUuid)->where('provider', 'swift')->get()
          ->map(fn ($vendor) => new SharedCredentials("fleetops:{$vendor->uuid}", 'The Fleet-Ops connection', ['api_key' => $vendor->credentials['api_key'], 'api_secret' => $vendor->credentials['api_secret']], (bool) $vendor->sandbox))
          ->all();
  }
  ```

  The connect form then offers "Use The Fleet-Ops connection" beside "Type them in". The Pallet account stores only the id (`credentials_source`); the keys are read each time, so rotating them in one place is enough. Pallet never learns where they came from.
- **Webhooks.** Each product gives the carrier its own address; one carrier account often takes one webhook only. Then register one, and let the extension's own listener hand the update to both products.
- **Never assume the other product.** Guard every reference with `class_exists`.

**Fleet-Ops today.** Its integrated vendors are a fixed list inside Fleet-Ops (`IntegratedVendors::$supported`), with no call for an extension to add one, the logo read from Fleet-Ops' own assets, no route that receives a vendor's status callbacks, and credentials stored unencrypted. Until Fleet-Ops gets a registration point, an extension can only serve Pallet, or add itself to that public static list from its provider. This is a gap in Fleet-Ops, not in this contract.

## 12. A complete minimal extension

A parcel carrier with rates, labels, tracking and voiding.

```
swift/
  composer.json                       "fleetbase/swift-api", requires fleetbase/core-api; provider in extra.laravel.providers
  extension.json                      name, version, "engine": "package.json", "api": "composer.json"
  package.json                        "@acme/swift-engine" (only needed for front-end slots; a carrier needs none)
  server/
    src/
      Providers/SwiftServiceProvider.php
      Api/SwiftClient.php
      Pallet/SwiftCarrier.php
    tests/SwiftCarrierTest.php
```

`server/src/Providers/SwiftServiceProvider.php`

```php
<?php

namespace Acme\Swift\Providers;

use Acme\Swift\Pallet\SwiftCarrier;
use Fleetbase\Carriers\Carriers;
use Illuminate\Support\ServiceProvider;

class SwiftServiceProvider extends ServiceProvider
{
    public function boot()
    {
        if (class_exists(Carriers::class)) {
            Carriers::register(SwiftCarrier::class);
        }
    }
}
```

`server/src/Pallet/SwiftCarrier.php`

```php
<?php

namespace Acme\Swift\Pallet;

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\BaseCarrier;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Field;
use Fleetbase\Carriers\Label;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\Requirement;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

class SwiftCarrier extends BaseCarrier
{
    private const STATUSES = ['created' => TrackingStatus::PENDING, 'transit' => TrackingStatus::IN_TRANSIT, 'courier' => TrackingStatus::OUT_FOR_DELIVERY, 'delivered' => TrackingStatus::DELIVERED, 'failed' => TrackingStatus::EXCEPTION, 'returning' => TrackingStatus::RETURNED, 'cancelled' => TrackingStatus::CANCELLED];

    public function profile(): CarrierProfile
    {
        return new CarrierProfile(
            key: 'acme-swift',
            name: 'Acme Swift',
            kind: CarrierProfile::PARCEL,
            capabilities: [Capability::RATES, Capability::BOOK, Capability::LABELS, Capability::CANCEL, Capability::TRACK, Capability::MULTI_PARCEL],
            fields: [Field::text('account_number', 'Account number')->required(), Field::secret('api_key', 'API key')->required()],
            services: [['code' => 'express', 'name' => 'Express'], ['code' => 'economy', 'name' => 'Economy']],
            requires: [Requirement::PARCEL_WEIGHT, Requirement::TO_POSTCODE],
            labelFormats: [Label::PDF, Label::ZPL],
            hasSandbox: true,
        );
    }

    /** One place for every call: the base address, the key, and turning the carrier's failures into Pallet's. */
    private function call(Account $account, string $method, string $path, array $data = []): Response
    {
        $host = $account->isSandbox ? 'https://sandbox.api.swift.test' : 'https://api.swift.test';
        try {
            $response = $this->http($account)->withToken($account->credential('api_key'))->{$method}($host . $path, $data);
        } catch (ConnectionException $failed) {
            throw CarrierException::unavailable(previous: $failed);
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw CarrierException::credentials('Acme Swift did not accept the API key.');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw CarrierException::unavailable();
        }
        if ($response->failed()) {
            throw CarrierException::refused((string) ($response->json('error.message') ?? 'The request was refused.'), ['status' => $response->status()]);
        }

        return $response;
    }

    private function payload(Account $account, ShipmentRequest $request): array
    {
        return [
            'account'   => $account->credential('account_number'),
            'reference' => $request->reference,
            'from'      => $request->from->toArray(),
            'to'        => $request->to->toArray(),
            'parcels'   => array_map(fn (Parcel $parcel) => ['ref' => $parcel->reference, 'kg' => $parcel->weight, 'cm' => [$parcel->length, $parcel->width, $parcel->height]], $request->parcels),
        ];
    }

    public function test(Account $account): ?string
    {
        return 'Account ' . $this->call($account, 'get', '/v1/account')->json('number');
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        return array_map(
            fn (array $quote) => new Rate($quote['service'], $quote['name'], $this->minor($quote['price'], $quote['currency']), $quote['currency'], $quote['id'], Carbon::parse($quote['eta']), expiresAt: Carbon::parse($quote['valid_until'])),
            $this->call($account, 'post', '/v1/quotes', $this->payload($account, $request))->json('quotes', [])
        );
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        // the carrier makes one shipment per idempotency key, however often this is sent
        $made = $this->call($account, 'post', '/v1/shipments', $this->payload($account, $request) + ['service' => $rate->service, 'quote' => $rate->id, 'label' => $request->labelFormat ?? Label::PDF, 'idempotency_key' => $request->reference])->json();

        return new Booking(
            reference: $made['id'],
            trackingNumber: $made['tracking_number'],
            labels: array_map(fn (array $label) => new Label($label['format'], base64_decode($label['data']), null, $label['ref'], $label['tracking_number']), $made['labels']),
            amount: $this->minor($made['price'], $made['currency']),
            currency: $made['currency'],
            service: $rate->service,
            arrivesAt: Carbon::parse($made['eta']),
        );
    }

    public function cancel(Account $account, Booking $booking): void
    {
        $this->call($account, 'delete', "/v1/shipments/{$booking->reference}");
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        $found = $this->call($account, 'get', "/v1/shipments/{$booking->reference}/tracking")->json();

        return new Tracking(
            self::STATUSES[$found['status']] ?? TrackingStatus::IN_TRANSIT,
            array_map(fn (array $event) => new TrackingEvent(self::STATUSES[$event['status']] ?? TrackingStatus::IN_TRANSIT, $event['text'], Carbon::parse($event['at']), $event['code'] ?? null, $event['place'] ?? null, null, $event['id'] ?? null), $found['events']),
            isset($found['eta']) ? Carbon::parse($found['eta']) : null,
        );
    }

    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string
    {
        return 'https://swift.test/track/' . rawurlencode($trackingNumber);
    }
}
```

That is the whole extension. Installed beside Pallet, "Acme Swift" appears on the Carriers page; connected, it is asked for rates in the ship sheet, books, prints its labels and is tracked.

## 13. What the framework does not do yet

- `validateAddress()` is in the contract and no screen calls it.
- Rates are shown in each carrier's own currency and sorted by their numbers; nothing is converted.
- Return labels are not polled for tracking.
- A pickup is asked for one shipment at a time.
- Incoterm and reason for export are chosen per shipment; there is no organization-wide default yet.
- A proof of delivery is kept when `track()` or a webhook brings it in `documents`; Pallet does not ask for one on its own.
- Pallet's public API does not expose shipments, so no carrier field was added to it.
