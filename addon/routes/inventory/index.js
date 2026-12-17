import Route from '@ember/routing/route';

/** The list reads its own rows (see `Inventory::List`), so opening a stock row over it never waits for them. */
export default class InventoryIndexRoute extends Route {}
