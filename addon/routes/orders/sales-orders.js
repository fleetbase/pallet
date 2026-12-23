import Route from '@ember/routing/route';

/** The list reads its own rows (see `SalesOrder::List`), so opening an order over it never waits for them. */
export default class SalesOrdersRoute extends Route {}
