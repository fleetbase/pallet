import PkComponent, { tracked } from '../../utils/pk-component';
import HoldWords from '../../utils/hold-words';
import { allocateHold, openDocument } from '../../utils/pk-open';

/** A hold with its trail, and the way to let all or part of it go. `@args.id`. */
export default class InventoryHoldReleaseComponent extends PkComponent {
    words = new HoldWords(this.intl);
    @tracked record = null;
    @tracked part = null;
    @tracked reason = '';
    @tracked other = '';

    constructor() {
        super(...arguments);
        this.load();
        this.listen(['holds'], () => this.load());
    }

    async load() {
        await Promise.resolve();
        const record = await this.read('record', () => this.api.get(`holds/${this.args.args.id}`));
        if (record && !this.isDestroying && !this.reason && record.state === 'stale') {
            this.reason = 'Order already fulfilled';
        }
    }

    get isLive() {
        return ['active', 'expiring', 'stale', 'allocated'].includes(this.record?.state);
    }

    get canAllocate() {
        return ['active', 'expiring'].includes(this.record?.state) && !this.record.owned;
    }

    get badges() {
        return [this.words.state(this.record), this.words.type(this.record)];
    }

    get sub() {
        const { record } = this;
        return [record?.public_id, record?.product?.name, record?.warehouse?.name].filter(Boolean).join(' · ');
    }

    get facts() {
        const { record, f } = this;
        return [
            { name: this.intl.t('pallet.ui.reservations.quantity'), value: f.num(record.quantity) },
            { name: this.intl.t('pallet.ui.reservations.reserved'), value: f.date(record.created_at), note: record.created_by?.name },
            { name: this.intl.t('pallet.ui.reservations.expires'), value: this.words.expires(record) },
            record.order
                ? { name: this.intl.t('pallet.ui.reservations.order'), value: f.label(record.order.status), note: record.order.customer }
                : { name: this.intl.t('pallet.ui.reservations.against'), value: this.words.against(record.against) },
        ];
    }

    get story() {
        const { order, quantity, backing } = this.record;
        const said = order
            ? order.fulfilled_at
                ? this.intl.t('pallet.ui.reservations.order-was-fulfilled-at-but-this', { order: order.number, at: this.f.when(order.fulfilled_at) })
                : this.intl.t('pallet.ui.reservations.order-is-status-but-this-reservation', { order: order.number, status: this.f.label(order.status).toLowerCase() })
            : this.intl.t('pallet.ui.reservations.its-order-is-gone-but-this');
        return `${said} ${
            backing
                ? this.intl.t('pallet.ui.reservations.the-stock-still-keeps-n-of', { n: this.f.num(backing), all: this.f.num(quantity) })
                : this.intl.t('pallet.ui.reservations.the-stock-keeps-nothing-aside-for')
        }`;
    }

    /* ── Letting go ─────────────────────────────────────────────────────── */

    get units() {
        return this.part === null ? this.record.quantity : Number(this.part) || 0;
    }

    get isPart() {
        return this.part !== null;
    }

    setAll = () => {
        this.part = null;
    };

    setPart = () => {
        this.part ??= 1;
    };

    typePart = (event) => {
        this.part = Math.min(this.record.quantity, Math.max(0, parseInt(event.target.value, 10) || 0));
    };

    get freed() {
        return Math.min(this.units, this.record.backing);
    }

    get change() {
        return this.freed ? this.intl.t('pallet.ui.reservations.n-back-to-available', { n: this.f.num(this.freed) }) : this.intl.t('pallet.ui.reservations.n-0-already-free');
    }

    get after() {
        return this.record.stock ? this.f.num(this.record.stock.available + this.freed) : '—';
    }

    get why() {
        return this.reason === 'Other' ? this.other.trim() : this.reason;
    }

    get isReady() {
        return Boolean(this.why) && this.units > 0 && !this.record.owned;
    }

    release = async () => {
        const record = await this.act('release', () => this.api.post(`holds/${this.record.public_id}/release`, { quantity: this.units, reason: this.why }));
        if (record) {
            this.api.changed('holds', 'stock', 'locations', 'products');
            const { units, freed } = record.done;
            this.flow.toast({
                text: freed
                    ? this.intl.t('pallet.ui.reservations.n-released-freed-back-to-available', { n: units, freed })
                    : this.intl.t('pallet.ui.reservations.n-released-they-were-free-already', { n: units }),
            });
            this.args.close(record);
        }
    };

    allocate = () => {
        this.args.close();
        allocateHold(this.flow, { id: this.record.public_id });
    };

    openAgainst = () => {
        this.args.close();
        openDocument(this, this.record.against);
    };

    /* ── The job that ends them ─────────────────────────────────────────── */

    get job() {
        const { last, next, stale } = this.record.job;
        const { f } = this;
        return [
            next
                ? {
                      id: 'next',
                      icon: 'clock',
                      title: this.intl.t('pallet.ui.reservations.number-expires-when', { number: next.number, when: f.when(next.at) }),
                      note: this.intl.t('pallet.ui.reservations.n-of-product-return-to-available', { n: f.num(next.quantity), product: next.product ?? '—' }),
                  }
                : { id: 'next', icon: 'clock', title: this.intl.t('pallet.ui.reservations.no-hold-expires-next'), note: this.intl.t('pallet.ui.reservations.none-of-the-holds-that-are') },
            last
                ? {
                      id: 'last',
                      icon: 'refresh',
                      title: this.intl.t('pallet.ui.reservations.last-run-at-released-n', { at: f.when(last.at), n: last.released }),
                      note: this.intl.t('pallet.ui.reservations.runs-every-5-minutes'),
                  }
                : {
                      id: 'last',
                      icon: 'refresh',
                      title: this.intl.t('pallet.ui.reservations.it-has-not-run-in-the'),
                      note: this.intl.t('pallet.ui.reservations.it-runs-every-5-minutes-once'),
                  },
            stale.length
                ? {
                      id: 'stale',
                      icon: 'warning',
                      title: this.intl.t('pallet.ui.reservations.n-stale-holds-found', { n: stale.length }),
                      note: this.intl.t('pallet.ui.reservations.numbers-shown-as-stale-never-released', { numbers: stale.join(', ') }),
                  }
                : { id: 'stale', icon: 'check', title: this.intl.t('pallet.ui.reservations.no-stale-holds'), note: this.intl.t('pallet.ui.reservations.every-hold-still-has-something-to') },
        ];
    }
}
