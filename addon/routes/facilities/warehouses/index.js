import Route from '@ember/routing/route';

/** The list reads its own rows (see `Warehouse::List`), so opening a warehouse over it never waits for them. */
export default class WarehousesIndexRoute extends Route {}
