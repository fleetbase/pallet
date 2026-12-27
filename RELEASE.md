> v0.2.1 ~ "Pallet no longer stops other packages' order listeners"

---
## Fixed

**Pallet's model listeners no longer stop the listeners registered after them.** Pallet listens for Fleet-Ops order updates (to post a shipment its driver collects or delivers) and for its own receipts, stock transfers, cycle counts and purchase order lines. Each of those listeners returned `false` whenever it had nothing to do, and also when it had queued its work. Laravel then skips every listener after it on the same event.

From Fleetbase v0.10.0, where Pallet ships with the platform, that meant an `Order` `updated` observer registered after Pallet's, such as one in another extension, did not run when an order's status changed.

- The six listeners return nothing now, so every listener on the event runs.
- `ModelListenersDoNotHaltTest` fires each event and checks a later listener still runs.

---
## Upgrading

- No migrations and no new settings.
- Fleetbase installs: take the Fleetbase release that includes Pallet 0.2.1.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
