import f from './pk-format';

const STATES = { expected: 'pk-info', received: 'pk-warn', inspecting: 'pk-warn', to_credit: 'pk-vio', closed: 'pk-neu', cancelled: 'pk-crit' };
const GRADES = { A: 'pk-ok', B: 'pk-warn', C: 'pk-crit' };

/** How a return reads on every screen that shows one. */
export default class ReturnWords {
    constructor(intl) {
        this.intl = intl;
    }

    state = ({ status }) => {
        const names = {
            expected: this.intl.t('pallet.ui.fulfil.expected'),
            received: this.intl.t('pallet.ui.fulfil.received'),
            inspecting: this.intl.t('pallet.ui.fulfil.inspecting'),
            to_credit: this.intl.t('pallet.ui.fulfil.to-credit'),
            closed: this.intl.t('pallet.ui.fulfil.closed'),
            cancelled: this.intl.t('pallet.ui.fulfil.cancelled'),
        };
        return { text: names[status] ?? f.label(status), tone: STATES[status] ?? 'pk-neu', dot: true };
    };

    method = (method) =>
        ({ drop_off: this.intl.t('pallet.ui.fulfil.drop-off'), fleetops: this.intl.t('pallet.ui.fulfil.fleet-ops-pickup'), carrier: this.intl.t('pallet.ui.fulfil.carrier-label') })[
            method
        ] ?? f.label(method);

    settle = (how) =>
        ({ credit_note: this.intl.t('pallet.ui.fulfil.credit-note'), refund: this.intl.t('pallet.ui.fulfil.refund'), replace: this.intl.t('pallet.ui.fulfil.replace') })[how] ?? f.label(how);

    get reasons() {
        return [
            ['not_needed', this.intl.t('pallet.ui.fulfil.not-needed')],
            ['damaged_in_transit', this.intl.t('pallet.ui.fulfil.damaged-in-transit')],
            ['faulty', this.intl.t('pallet.ui.fulfil.faulty')],
            ['wrong_item', this.intl.t('pallet.ui.fulfil.wrong-item')],
            ['late', this.intl.t('pallet.ui.fulfil.came-too-late')],
            ['other', this.intl.t('pallet.ui.fulfil.other')],
        ].map(([id, name]) => ({ id, name }));
    }

    get conditions() {
        return [
            ['unopened', this.intl.t('pallet.ui.fulfil.unopened')],
            ['opened', this.intl.t('pallet.ui.fulfil.opened')],
            ['damaged', this.intl.t('pallet.ui.fulfil.damaged')],
            ['leaking', this.intl.t('pallet.ui.fulfil.leaking')],
            ['unknown', this.intl.t('pallet.ui.fulfil.not-said')],
        ].map(([id, name]) => ({ id, name }));
    }

    get grades() {
        return [
            ['A', this.intl.t('pallet.ui.fulfil.a-as-new')],
            ['B', this.intl.t('pallet.ui.fulfil.b-used-or-box-damaged')],
            ['C', this.intl.t('pallet.ui.fulfil.c-broken')],
        ].map(([id, name]) => ({ id, name }));
    }

    grade = (grade, remark) => (grade ? { text: [grade, remark].filter(Boolean).join(' · '), tone: GRADES[grade] } : { text: '—' });

    get dispositions() {
        return [
            ['restock', this.intl.t('pallet.ui.fulfil.restock')],
            ['quarantine', this.intl.t('pallet.ui.fulfil.quarantine')],
            ['scrap', this.intl.t('pallet.ui.fulfil.scrap')],
            ['supplier', this.intl.t('pallet.ui.fulfil.return-to-supplier')],
        ].map(([id, name]) => ({ id, name }));
    }

    went = ({ disposition, to }) => {
        const place = to?.name;
        return (
            {
                restock: place ? this.intl.t('pallet.ui.fulfil.restock-place', { place }) : this.intl.t('pallet.ui.fulfil.restocked'),
                quarantine: place ? this.intl.t('pallet.ui.fulfil.quarantine-place', { place }) : this.intl.t('pallet.ui.fulfil.quarantine'),
                scrap: this.intl.t('pallet.ui.fulfil.scrapped'),
                supplier: this.intl.t('pallet.ui.fulfil.back-to-the-supplier'),
            }[disposition] ?? '—'
        );
    };
}
