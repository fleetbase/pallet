import PkComponent, { tracked } from '../../utils/pk-component';
import FulfilWords from '../../utils/fulfil-words';

/** Looks at a pending wave again, says what changed since it was made, and releases its pick lists. */
export default class WaveReleaseComponent extends PkComponent {
    words = new FulfilWords(this.intl);
    @tracked plan = null;
    @tracked answer = 'without';

    constructor() {
        super(...arguments);
        this.load();
    }

    load = () => this.read('plan', () => this.api.get(`picking/waves/${this.id}/releasing`));

    get id() {
        return this.args.args.wave.public_id;
    }

    get number() {
        return this.plan?.number ?? this.args.args.wave.number;
    }

    get lists() {
        return (this.plan?.lists ?? []).map((list) => ({
            ...list,
            zoneName: list.zones.length > 1 ? list.zones.map((zone) => zone.code).join(', ') : this.words.zone(list.zones[0]),
            route: !list.from ? this.intl.t('pallet.ui.fulfil.no-location-2') : list.from === list.to ? list.from : `${list.from} → ${list.stops > 2 ? '… → ' : ''}${list.to}`,
        }));
    }

    /** An order that is gone from the wave, or whose units are not what they were. */
    get changes() {
        return (this.plan?.changes ?? []).map((change) => {
            const { number, units, now, text, by } = change;
            const at = this.f.time(change.at);
            const told = {
                on_hold: by ? this.intl.t('pallet.ui.fulfil.number-was-put-on-hold-at', { number, at, by }) : this.intl.t('pallet.ui.fulfil.number-was-put-on-hold', { number }),
                units: this.intl.t('pallet.ui.fulfil.number-can-have-now-units-now', { number, now, units }),
                on_a_list: this.intl.t('pallet.ui.fulfil.number-is-on-another-pick-list', { number }),
                undecided: this.intl.t('pallet.ui.fulfil.number-is-short-and-waits-for', { number }),
                no_stock: this.intl.t('pallet.ui.fulfil.number-has-nothing-left-to-pick', { number }),
                ended: this.intl.t('pallet.ui.fulfil.number-is-no-longer-open', { number }),
            }[change.kind];
            const gone = now === 0 && change.kind !== 'units' ? this.intl.t('pallet.ui.fulfil.its-units-units-are-not-on', { units }) : null;
            return { ...change, told: [told ?? this.intl.t('pallet.ui.fulfil.number-no-longer-fits', { number }), text && `${text}.`, gone].filter(Boolean).join(' ') };
        });
    }

    get gone() {
        return this.changes.filter((change) => change.kind !== 'units');
    }

    get goneNames() {
        return this.gone.map((change) => change.number).join(', ');
    }

    get answers() {
        const isHeld = this.gone.some((change) => change.kind === 'on_hold');
        return [
            {
                id: 'without',
                label:
                    this.gone.length > 1
                        ? this.intl.t('pallet.ui.fulfil.release-without-them')
                        : this.gone.length
                          ? this.intl.t('pallet.ui.fulfil.release-without-it')
                          : this.intl.t('pallet.ui.fulfil.release-with-what-there-is-now'),
                note: this.gone.length ? this.intl.t('pallet.ui.fulfil.its-stops-are-dropped') : this.intl.t('pallet.ui.fulfil.the-lists-below'),
            },
            {
                id: 'wait',
                label: isHeld ? this.intl.t('pallet.ui.fulfil.wait-until-the-hold-clears') : this.intl.t('pallet.ui.fulfil.wait'),
                note: this.intl.t('pallet.ui.fulfil.wave-stays-pending'),
            },
            { id: 'rerun', label: this.intl.t('pallet.ui.fulfil.re-run-the-rules'), note: this.intl.t('pallet.ui.fulfil.may-pick-up-other-orders') },
        ].map((one) => ({ ...one, isOn: one.id === this.answer }));
    }

    get question() {
        const { gone } = this;
        if (!gone.length) {
            return this.intl.t('pallet.ui.fulfil.what-would-you-like-to-do');
        }
        return gone.every((change) => change.kind === 'on_hold')
            ? this.intl.t('pallet.ui.fulfil.n-names-are-on-hold', { n: gone.length, names: this.goneNames })
            : this.intl.t('pallet.ui.fulfil.n-names-cannot-be-picked', { n: gone.length, names: this.goneNames });
    }

    get isAssigned() {
        return this.lists.length > 0 && this.lists.every((list) => list.picker);
    }

    get isBlocked() {
        return !this.plan || Boolean(this.busy || this.plan.refusal) || (this.answer === 'without' && !this.lists.length);
    }

    go = async () => {
        if (this.changes.length && this.answer === 'wait') {
            this.args.close();
            return;
        }
        const wave = await this.act('release', () => this.api.post(`picking/waves/${this.id}/release`, { answer: this.changes.length ? this.answer : null }));
        if (wave) {
            this.api.changed('waves', 'picks', 'sales-orders', 'reservations', 'stock');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-released-n-pick-lists', { number: wave.number, n: wave.lists }) });
            this.args.close(wave);
        } else {
            // what the server saw may be newer than what is on the screen
            this.load();
        }
    };
}
