> v0.2.0 ~ "Pallet joins Fleetbase: warehouses, inventory, purchasing and sales orders"

---
## New

**Pallet is part of Fleetbase.** This is the first public release of Pallet bundled with Fleetbase: warehouse management, inventory, purchasing and order fulfilment, rebuilt for the console's window UI.

**Products.** A list with views, filters and bulk actions (with undo); each product opens in one sheet with a section rail (Overview, Stock by warehouse, Variants, Pricing, Measurements, Media, Custom fields, Metadata). Variants and a variant generator, kits, Pallet's own categories, suppliers with terms, import and export, labels, merge, archive and restore.

**Warehouses, zones and locations.** A warehouse list, map and document with capacity, receiving, staff, rules, labels and activity. A Layout tab draws the floor from its zones and bins, coloured by occupancy or temperature control, and a floor plan of zones, racks and docks can be drawn and saved. Locations can be blocked, moved, merged, split and labelled.

**Stock.** Views by product, location or lot; adjustments with approval and reversal; scan-first put-away and moves; a stock ledger with reconcile; transfers from draft to discrepancies; low and expired stock lists. Stock stays true as it ships, moves and is received: shipping takes the order's own holds and never another order's, and stock rows that hold units cannot be deleted.

**Lots and quality.** Lots with splitting, recall and trace (recall notices go to every customer a trace finds), quality inspections and holds. An expired lot is not picked, allocated or held unless its product allows it.

**Purchasing.** Purchase orders read as documents with their lifecycle and next step: create, reorder from low stock, approval, send with a supplier link, revisions, numbering and PDFs. Scan-first receiving with over-receipts, discrepancies, returns to the supplier, landed costs, close short and cancel. Suppliers with price lists, performance, hold and archive. Cycle counts with recounts and a counting programme.

**Sales orders, order to return.** Create with live availability, allocate with a preview, and decide each short line (backorder, substitute, transfer, part ship). Waves with saved rules, pick lists in walking order, scan-first picking, packing with cartons, a scale check, slips and labels. Ship with a carrier, by pick-up, or with Fleet-Ops (stock posts when the driver collects). Returns are received, inspected to restock, quarantine or scrap, then credited. New customers can be created from the order.

**Carriers.** Pallet books with Fleetbase's carrier framework (core-api 2.1): rates from every connected account, booking, labels, tracking numbers, pickups and return labels, with tracking by webhook or a scheduled check. Settings > Carriers chooses which accounts Pallet uses, the default and the warehouses that ship with each. Pallet ships no carrier of its own; carriers come from extensions.

**Label printers.** Product, location and lot labels print to a network printer as ZPL or download as ZPL.

**In the window UI.** Pallet's pages sit in the dock flyout as sections; documents (purchase and sales orders, transfers, waves, pick lists, cycle counts) open in windows; forms and records are sheets; lists use the console's shared table with pinned columns; the dashboard follows Today / Week / Month. Pallet's settings (general, numbering, notifications, warehouses, reservations, counts, adjustments, reorder, catalog, labels, scanner, purchasing, receiving, sales, fulfilment, carriers, extensions) sit under the dock's settings rail.

**For other extensions.** Extensions can add sales channels, carriers, menu pages, views, columns, locks, document cards and what a shipment or credit writes elsewhere. Storefront and Ledger use this when installed; Pallet requires neither, and neither requires Pallet.

---
## Faster

- The dashboard's KPI tiles share one metrics request.

---
## Fixed

- Pallet uses the organization's currency unless it has its own, and its own currency saves on its own.
- Create sheets close again and reopen with a fresh record after a cancel; Add Inventory opens again.
- Money fields use the standard money input (amounts in minor units), and custom fields use the platform's custom fields.
- The warehouse page no longer fails once permissions are installed.

---
## Upgrading

- **Run the migrations** (`php artisan migrate`): `add_position_to_pallet_bin_locations`, `extend_pallet_catalog`, `warehouse_document`, `locations`, `stock_on_hand`, `product_tabs`, `stock_control`, `product_editing`, `purchasing`, `receiving`, `sales`, `fulfilment` and `carriers`.
- **Permissions** are now Fleetbase's own (administrators have them all). Install them with `php artisan fleetbase:create-permissions`, which deploys already run. Approver roles, approval chains and "not your own order" are gone; amount limits only decide whether approval is needed.
- **Requires** fleetbase/core-api **^2.1.0** (the carrier framework), `@fleetbase/ember-core` and `@fleetbase/ember-ui` **^0.5.0**, and console **>=0.10.0**. Works with Fleet-Ops 0.7 and 0.8.
- Install from Packagist as `fleetbase/pallet-api` and from npm as `@fleetbase/pallet-engine`.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
