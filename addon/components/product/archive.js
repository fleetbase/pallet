import ProductEnding from '../../utils/product-ending';

/** Archiving, with what it does to lists, stock, orders, holds and other extensions said first. */
export default class ProductArchiveComponent extends ProductEnding {
    get facts() {
        return this.extensions.collect('product', 'facts', this.product, this.extensions.t, 'archive');
    }

    get orders() {
        return this.orderList.join(', ');
    }

    get liveHolds() {
        return this.state.holds - this.state.stale_holds.length;
    }

    archive = async () => {
        this.isGone = true;
        const done = await this.act('archive', () => this.api.post(`products/${this.product.uuid}/archive`));
        if (!done) {
            this.isGone = false;
            return;
        }
        const { api, flow, product } = this;
        const undo = () =>
            api
                .post(`products/${product.uuid}/restore`)
                .then(() => api.changed('products', 'categories'))
                .catch((error) => flow.toast({ text: api.message(error), tone: 'crit' }));
        api.changed('products', 'categories', ...(done.released ? ['reservations', 'stock'] : []));
        flow.toast({
            text: this.intl.t('pallet.ui.productflows.archived-name-find-it-under-archived', { name: product.name }),
            action: { label: this.intl.t('pallet.ui.productflows.undo'), fn: undo },
        });
        this.args.close(true);
    };
}
