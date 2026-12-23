import PkComponent, { tracked } from '../../utils/pk-component';

/** Turning a kind of tracking on or off, with what happens to every row that already holds stock. */
export default class ProductTrackingComponent extends PkComponent {
    @tracked plan = null;
    @tracked rest = 'now';
    @tracked given = {};

    constructor() {
        super(...arguments);
        this.load();
    }

    get options() {
        return this.args.args;
    }

    get product() {
        return this.options.product;
    }

    async load() {
        const { flag, value } = this.options;
        const plan = await this.read('plan', () => this.api.post(`products/${this.product.uuid}/tracking`, { flag, value, dry_run: true }));
        if (plan && this.isLot) {
            const today = new Date().toISOString().slice(0, 10);
            this.given = Object.fromEntries(plan.rows.filter((row) => row.needs).map((row) => [row.uuid, { number: `${this.initials(row.warehouse)}-LEGACY-${today}` }]));
        }
    }

    initials = (name) => (name ?? '').split(/\s+/).map((word) => word[0]).join('').toUpperCase() || 'ROW'; // prettier-ignore

    get isLot() {
        return this.options.flag === 'is_lot_tracked' && this.options.value;
    }

    get isExpiry() {
        return this.options.flag === 'is_perishable' && this.options.value;
    }

    get isSerial() {
        return this.options.flag === 'is_serialized' && this.options.value;
    }

    /** Whether rows are asked for something, so the table and its choice show. */
    get asks() {
        return this.isLot || this.isExpiry || this.isSerial;
    }

    get rows() {
        return (this.plan?.rows ?? []).map((row) => ({ ...row, given: this.given[row.uuid] ?? {} }));
    }

    get missing() {
        return this.rows.filter((row) => row.needs);
    }

    get missingUnits() {
        return this.missing.reduce((sum, row) => sum + row.on_hand, 0);
    }

    get title() {
        const { flag, value } = this.options;
        const { name } = this.product;
        const titles = {
            is_lot_tracked: value
                ? this.intl.t('pallet.ui.productedit.turn-on-lot-tracking-for-name', { name })
                : this.intl.t('pallet.ui.productedit.turn-off-lot-tracking-for-name', { name }),
            is_perishable: value ? this.intl.t('pallet.ui.productedit.make-name-perishable', { name }) : this.intl.t('pallet.ui.productedit.make-name-not-perishable', { name }),
            is_serialized: value
                ? this.intl.t('pallet.ui.productedit.turn-on-serial-numbers-for-name', { name })
                : this.intl.t('pallet.ui.productedit.turn-off-serial-numbers-for-name', { name }),
            requires_quality_check: value
                ? this.intl.t('pallet.ui.productedit.check-the-quality-of-name-on', { name })
                : this.intl.t('pallet.ui.productedit.stop-checking-the-quality-of-name', { name }),
        };
        return titles[flag];
    }

    get sub() {
        const { units } = this.plan ?? {};
        if (!units) {
            return this.intl.t('pallet.ui.productedit.no-stock-yet-so-no-rows');
        }
        const count = this.f.num(units);
        if (this.isLot) {
            return this.intl.t('pallet.ui.productedit.count-units-already-in-stock-every', { count });
        }
        if (this.isExpiry) {
            return this.intl.t('pallet.ui.productedit.count-units-already-in-stock-every-2', { count });
        }
        return this.isSerial
            ? this.intl.t('pallet.ui.productedit.count-units-already-in-stock-every-3', { count })
            : this.intl.t('pallet.ui.productedit.count-units-already-in-stock-their', { count });
    }

    get effect() {
        const { flag, value } = this.options;
        const effects = {
            is_lot_tracked: value ? this.intl.t('pallet.ui.productedit.receipts-transfers-and-counts-will-ask') : this.intl.t('pallet.ui.productedit.lots-stay-as-history-new-receipts'),
            is_perishable: value ? this.intl.t('pallet.ui.productedit.receipts-will-ask-for-an-expiry') : this.intl.t('pallet.ui.productedit.expiry-dates-stay-on-the-rows'),
            is_serialized: value ? this.intl.t('pallet.ui.productedit.receipts-will-ask-for-a-serial') : this.intl.t('pallet.ui.productedit.serials-stay-as-history-new-receipts'),
            requires_quality_check: value ? this.intl.t('pallet.ui.productedit.it-applies-to-new-receipts-only') : this.intl.t('pallet.ui.productedit.new-receipts-go-straight-into-stock'),
        };
        return effects[flag];
    }

    get ordersNote() {
        const { sales = 0, purchases = 0, transfers = 0 } = this.plan?.orders ?? {};
        const parts = [
            sales && this.intl.t('pallet.ui.productedit.count-sales-orders', { count: sales }),
            purchases && this.intl.t('pallet.ui.productedit.count-purchase-orders', { count: purchases }),
            transfers && this.intl.t('pallet.ui.productedit.count-transfers', { count: transfers }),
        ].filter(Boolean);
        return parts.length ? this.intl.t('pallet.ui.productedit.open-now-and-affected-list', { list: parts.join(', ') }) : this.intl.t('pallet.ui.productedit.nothing-is-open-on-orders-so');
    }

    give = (row, key, event) => {
        this.given = { ...this.given, [row.uuid]: { ...this.given[row.uuid], [key]: event.target.value } };
        this.error = null;
    };

    get isReady() {
        if (!this.plan || (this.isSerial && this.missing.length)) {
            return false;
        }
        return this.rest === 'block' || this.missing.every((row) => (this.isLot ? row.given.number?.trim() : row.given.expires_at));
    }

    get accept() {
        if (!this.options.value) {
            return this.intl.t('pallet.ui.productedit.turn-off');
        }
        return this.missing.length && this.rest === 'now' && !this.isSerial
            ? this.isLot
                ? this.intl.t('pallet.ui.productedit.turn-on-and-assign-count-lots', { count: this.missing.length })
                : this.intl.t('pallet.ui.productedit.turn-on-and-save-dates')
            : this.intl.t('pallet.ui.productedit.turn-on');
    }

    save = async () => {
        const { flag, value } = this.options;
        const isBlocking = this.rest === 'block';
        const done = await this.act('save', () =>
            this.api.post(`products/${this.product.uuid}/tracking`, { flag, value, lots: isBlocking ? {} : this.given, rest: isBlocking ? 'block' : null })
        );
        if (done) {
            this.api.changed('products', 'stock');
            this.flow.toast({
                text: done.blocked
                    ? this.intl.t('pallet.ui.productedit.label-is-on-count-rows-are', { label: this.options.label, count: done.blocked })
                    : value
                      ? this.intl.t('pallet.ui.productedit.label-is-on-for-name', { label: this.options.label, name: this.product.name })
                      : this.intl.t('pallet.ui.productedit.label-is-off-for-name', { label: this.options.label, name: this.product.name }),
            });
            this.args.close(done);
        }
    };
}
