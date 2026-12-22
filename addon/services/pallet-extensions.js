import Service, { inject as service } from '@ember/service';

/**
 * What other extensions add to Pallet. Pallet names the places and knows nothing of who fills them.
 *
 * Tabs are menu items, as in Fleet-Ops:
 * ```js
 * menuService.registerMenuItem('pallet:component:product:details', new MenuItem({ title, slug, icon, priority, component: new ExtensionComponent(engine, path) }));
 * ```
 * Everything else a resource's list, document and dialogs can show is one contribution, whose keys are all optional:
 * ```js
 * registryService.register('pallet:product', 'contribution', 'my-extension', {
 *     badges: (product, t) => [{ text, tone, dot }],             // beside the title
 *     menu: (product, t, host) => [{ label, icon, run }],        // in the document's ⋯ menu
 *     views: (counts, t) => [{ id, label, count }],              // above the list; `id` goes to the server as `view`
 *     columns: (t) => [{ id, label, hidden, cell }],
 *     filters: (t, one) => [{ key, label, … }],
 *     bulk: (t, host) => [{ label, icon, single, run }],         // `run(products)`; `single` needs exactly one
 *     exports: (t) => [['key', 'Label']],
 *     activity: (t) => [{ id, label, icon }],                    // groups of the Activity tab
 *     setup: (product, t, host) => [{ id, title, note, isDone, run }],
 *     facts: (subject, t) => [{ name, text }],                   // lines in archive, delete and adjust dialogs
 *     slots: { overview, edit, variants, category: ExtensionComponent },
 * });
 * ```
 * A sales order (`pallet:sales-order`, tabs at `pallet:component:sales-order:details`) asks for the same keys, with these differences:
 * - `badges`, `facts` and `menu` get the order as its document has it; `facts` are the line under its title: [{ text }]
 * - `views`, `columns`, `filters` and `bulk` are its list's, which has the server's counts; `bulk` runs with the orders ticked
 * - `slots`: `conflict` (under the banner, for what two systems disagree on), `overview` and `source` (end of the left, top of the right column
 *   of Overview, `source` for where the order came from), `invoice` (right column of Fulfilment) and `fulfilment` (below it)
 *
 * Settings (`pallet:settings`): `slots: { page }` draws an extension's own settings on the Extensions page of Pallet's settings, with
 * `@with` = `{ settings, canEdit, refusal, reload }`; what it keeps is registered on the server as `Extensions::SETTINGS`. A whole page of
 * its own goes in the menu instead: a MenuItem in `engine:pallet` with `section: 'settings'`.
 *
 * A shipping carrier (`pallet:carrier`) is brought by an extension whose server half registers a driver (`Carriers::register()`, see
 * docs/carriers.md). Everything Pallet draws for it comes from the driver's profile, so the front end needs nothing. What a carrier wants
 * to draw itself is registered under the key of its driver, and only drawn for that carrier (`<PkCarrierSlot>`):
 * ```js
 * registryService.register('pallet:carrier', 'contribution', 'my-carrier', {
 *     key: 'my-carrier',                                          // the key of its CarrierProfile
 *     slots: {
 *         account: ExtensionComponent,   // in the connect form; `@subject` the carrier's profile, `@with` { account }
 *         ship: ExtensionComponent,      // above the rates when an order ships; `@subject` the order, `@with` { options, set(name, value) }:
 *                                        // what it sets reaches its driver as `ShipmentRequest::$options`, and the rates are asked again
 *         booking: ExtensionComponent,   // under a booked shipment's tracking; `@subject` the shipment with its `booking`
 *     },
 * });
 * ```
 *
 * The server's half is registered in `Support/Extensions.php`: SALES_CHANNELS names a channel, SALES_ROWS and SALES_DOCUMENT put `ext.{key}` on
 * the list's rows and the document, SALES_VIEWS and SALES_FILTERS answer the list, SALES_TIMELINE adds events and their group to Activity,
 * SALES_LOCKS keeps fields from being edited, SALES_EXPORT adds columns to the export.
 *
 * Priorities order tabs; an extension's component gets `@kit` (Pallet's components), `@host` (its services) and what the place is about.
 */
export default class PalletExtensionsService extends Service {
    @service('universe/menu-service') menuService;
    @service('universe/registry-service') registryService;
    @service intl;

    t = (key, options) => this.intl.t(key, options);

    /** @param {string} resource `product`, `category`, `warehouse`, `sales-order`… */
    for(resource) {
        return this.registryService?.getRegistry?.(`pallet:${resource}`, 'contribution') ?? [];
    }

    /** Asks every contribution for one key and joins the answers. One that throws is left out, not fatal. */
    collect(resource, key, ...args) {
        return this.for(resource).flatMap((contribution) => {
            try {
                return contribution[key]?.(...args) ?? [];
            } catch (error) {
                console.error(`An extension's "${key}" for Pallet's ${resource} failed`, error);
                return [];
            }
        });
    }

    /** @returns {Array<{ id, label, icon, component }>} */
    tabs(resource) {
        return [...(this.menuService?.getMenuItems?.(`pallet:component:${resource}:details`) ?? [])]
            .sort((one, other) => (one.priority ?? 9) - (other.priority ?? 9))
            .map(({ slug, label, title, intl, icon, component }) => ({ id: slug, label: intl ? this.t(intl) : (label ?? title), icon, component }));
    }

    /** The components that fill one named part of a screen. */
    slot(resource, name) {
        return this.for(resource)
            .map((contribution) => contribution.slots?.[name])
            .filter(Boolean);
    }
}
