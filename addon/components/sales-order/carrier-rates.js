import PkComponent, { tracked } from '../../utils/pk-component';

/**
 * What connected carriers charge for some cartons, to choose one from. Every account is asked on its own, so a slow
 * carrier holds nobody up and one that fails says so beside the others' rates.
 *
 * - `@path` where to ask (`shipments/order/{id}/rates`, or `shipments/{id}/rates` for a shipment that is there)
 * - `@accounts` the accounts to ask, as the ship sheet has them; without, the server asks them all in one go
 * - `@body` a function that gives what is asked for: `{ packages, ship_on, insured, options }`
 * - `@stamp` any text that changes when the answer would: the rates are dropped when it does
 * - `@chosen` the id of the rate that is chosen, `@onChoose(rate | null)`
 * - `@other` true where a carrier can also be typed by hand; `@auto` asks at once
 * - `@abroad` true when it leaves the country: who pays the duties and why it is exported are asked, and go with every request
 */
export default class SalesOrderCarrierRatesComponent extends PkComponent {
    @tracked quotes = [];
    @tracked failures = [];
    @tracked pending = 0;
    @tracked isAsked = false;
    @tracked order = 'price';
    @tracked only = '';
    @tracked incoterm = 'DAP';
    @tracked reason = 'sale';

    run = 0;

    constructor() {
        super(...arguments);
        if (this.args.auto) {
            this.start();
        }
    }

    async start() {
        await Promise.resolve();
        this.ask();
    }

    get carriers() {
        const names = new Map();
        this.quotes.forEach((rate) => names.set(rate.carrier_key, rate.carrier));
        return [...names].map(([id, name]) => ({ id, name }));
    }

    /** Two accounts of one carrier can give the same service at two prices: then the account is named. */
    get hasAccounts() {
        return new Set(this.quotes.map((rate) => rate.account.id)).size > this.carriers.length;
    }

    get columns() {
        return this.hasAccounts ? 7 : 6;
    }

    get rates() {
        const { f, order } = this;
        const last = Number.MAX_SAFE_INTEGER;
        const rank = (rate) => (order === 'arrival' ? [rate.arrives_at ?? '9', rate.price ?? last] : [rate.price ?? last, rate.arrives_at ?? '9']);
        return this.quotes
            .filter((rate) => !this.only || rate.carrier_key === this.only)
            .map((rate) => ({
                ...rate,
                isOn: rate.id === this.args.chosen,
                at: rate.arrives_at
                    ? rate.kind === 'courier'
                        ? f.when(rate.arrives_at)
                        : f.date(rate.arrives_at)
                    : rate.transit_days === null
                      ? '—'
                      : this.intl.t('pallet.ui.carriers.n-days', { n: rate.transit_days }),
                cost: rate.price === null ? this.intl.t('pallet.ui.carriers.charged-afterwards') : f.money(rate.price, rate.currency),
                gives:
                    rate.kind === 'courier'
                        ? this.intl.t('pallet.ui.carriers.driver-live-tracking')
                        : rate.has_labels
                          ? rate.is_tracked
                              ? this.intl.t('pallet.ui.carriers.label-tracking')
                              : this.intl.t('pallet.ui.carriers.label')
                          : rate.is_tracked
                            ? this.intl.t('pallet.ui.carriers.tracking-2')
                            : '—',
            }))
            .sort((one, other) => {
                const [a, b] = [rank(one), rank(other)];
                return a[0] === b[0] ? (a[1] < b[1] ? -1 : a[1] > b[1] ? 1 : 0) : a[0] < b[0] ? -1 : 1;
            });
    }

    get problems() {
        return this.failures.map((failure, id) => ({
            id,
            name: [failure.account?.carrier, failure.account?.name].filter((part, index, all) => part && all.indexOf(part) === index).join(' · '),
            text: failure.message,
        }));
    }

    get isOther() {
        return !this.args.chosen;
    }

    get incoterms() {
        const named = { DAP: this.intl.t('pallet.ui.carriers.the-receiver-pays-them-dap'), DDP: this.intl.t('pallet.ui.carriers.you-pay-them-ddp') };
        return ['DAP', 'DDP', 'EXW', 'FCA', 'CPT', 'CIP', 'DPU'].map((id) => ({ id, name: named[id] ?? id }));
    }

    get reasons() {
        const named = {
            sale: this.intl.t('pallet.ui.carriers.sale'),
            gift: this.intl.t('pallet.ui.carriers.gift'),
            sample: this.intl.t('pallet.ui.carriers.sample'),
            return: this.intl.t('pallet.ui.carriers.return'),
            repair: this.intl.t('pallet.ui.carriers.repair'),
            personal: this.intl.t('pallet.ui.carriers.personal-belongings'),
            other: this.intl.t('pallet.ui.carriers.other'),
        };
        return Object.keys(named).map((id) => ({ id, name: named[id] }));
    }

    /** A price depends on who pays the duties: the rates that were given are not for the new choice. */
    setIncoterm = (event) => {
        this.incoterm = event.target.value;
        this.clear();
    };

    setReason = (event) => {
        this.reason = event.target.value;
        this.clear();
    };

    setOrder = (event) => (this.order = event.target.value);
    setOnly = (event) => (this.only = event.target.value);
    choose = (rate) => this.args.onChoose?.(rate);

    /** What was asked for changed: the rates are not for it any more. */
    clear = async () => {
        this.run += 1;
        // told by the template while it draws: what it drew is changed a moment later
        await Promise.resolve();
        if (this.isDestroying) {
            return;
        }
        this.quotes = [];
        this.failures = [];
        this.pending = 0;
        this.isAsked = false;
        this.args.onChoose?.(null);
    };

    ask = async () => {
        const run = ++this.run;
        const { path, accounts } = this.args;
        const asked = accounts?.length ? accounts : [null];
        this.quotes = [];
        this.failures = [];
        this.only = '';
        this.isAsked = true;
        this.pending = asked.length;
        this.args.onChoose?.(null);
        await Promise.all(
            asked.map(async (account) => {
                try {
                    const customs = this.args.abroad ? { incoterm: this.incoterm, export_reason: this.reason } : {};
                    const body = await this.api.post(path, { ...this.args.body(), ...customs, ...(account ? { account: account.id } : {}) });
                    if (run === this.run && !this.isDestroying) {
                        this.quotes = [...this.quotes, ...body.rates];
                        this.failures = [...this.failures, ...body.failures];
                    }
                } catch (error) {
                    if (run === this.run && !this.isDestroying) {
                        this.failures = [...this.failures, { account, message: this.api.message(error) }];
                    }
                } finally {
                    if (run === this.run && !this.isDestroying) {
                        this.pending -= 1;
                    }
                }
            })
        );
        // the cheapest that arrives in time is offered; nothing is bought before somebody says so
        if (run === this.run && !this.isDestroying && !this.args.chosen) {
            const first = this.rates.find((rate) => !rate.is_late) ?? this.rates[0];
            first && this.choose(first);
        }
    };
}
