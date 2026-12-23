import Route from '@ember/routing/route';

/** The list reads its own rows (see `Supplier::List`), so opening a supplier over it never waits for them. */
export default class SuppliersIndexRoute extends Route {}
