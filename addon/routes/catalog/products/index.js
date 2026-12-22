import Route from '@ember/routing/route';

/** The list reads its own rows (see `Product::List`), so opening a product over it never waits for them. */
export default class ProductsIndexRoute extends Route {}
