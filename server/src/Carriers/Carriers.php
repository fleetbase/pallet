<?php

namespace Fleetbase\Pallet\Carriers;

/**
 * The carriers that extensions brought. Pallet has none of its own: with nothing registered, a shipment's
 * carrier, service, tracking number and cost are typed by hand, as they always could be.
 *
 *     Carriers::register(new AcmePost());            // in an extension's service provider
 *     Carriers::register(AcmePost::class);           // or its class, made when it is first needed
 */
class Carriers
{
    /** @var array<string, CarrierDriver|class-string<CarrierDriver>> by key, or by class until it is made */
    protected static array $drivers = [];

    /** Registering a key again replaces it, so a provider that boots twice registers once. */
    public static function register(CarrierDriver|string $driver): void
    {
        if (is_string($driver)) {
            if (!is_subclass_of($driver, CarrierDriver::class)) {
                throw new \InvalidArgumentException("{$driver} is not a carrier driver.");
            }
            static::$drivers["class:{$driver}"] = $driver;

            return;
        }
        static::$drivers[$driver->profile()->key] = $driver;
    }

    /** @return array<string, CarrierDriver> by key, in the order of their names */
    public static function all(): array
    {
        foreach (static::$drivers as $at => $driver) {
            if (is_string($driver)) {
                unset(static::$drivers[$at]);
                try {
                    $made                                   = app($driver);
                    static::$drivers[$made->profile()->key] = $made;
                } catch (\Throwable $failed) {
                    // one extension's broken driver does not take the others away
                    report($failed);
                }
            }
        }
        uasort(static::$drivers, fn (CarrierDriver $one, CarrierDriver $other) => strcasecmp($one->profile()->name, $other->profile()->name));

        return static::$drivers;
    }

    public static function get(?string $key): ?CarrierDriver
    {
        return $key === null ? null : (static::all()[$key] ?? null);
    }

    public static function has(?string $key): bool
    {
        return static::get($key) !== null;
    }

    public static function any(): bool
    {
        return static::all() !== [];
    }

    /** @return CarrierProfile[] */
    public static function profiles(): array
    {
        return array_values(array_map(fn (CarrierDriver $driver) => $driver->profile(), static::all()));
    }

    /** Takes carriers away, for tests. */
    public static function forget(?string $key = null): void
    {
        if ($key === null) {
            static::$drivers = [];
        } else {
            unset(static::$drivers[$key]);
        }
    }
}
