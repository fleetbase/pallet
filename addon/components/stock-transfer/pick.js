import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';
import { fromField } from '../../utils/local-time';
import { planCount } from '../../utils/pk-open';

const OWN_FLEET = 'Own fleet · Fleet-Ops';

/** Counts what is picked for an approved transfer, then ships it: the held units leave the source's on hand. */
export default class StockTransferPickComponent extends DocStage {
    @tracked picked = {};
    @tracked current = null;
    @tracked accepted = [];
    /** Lines whose figure was typed: what is missing on those is short, not still to come. */
    @tracked typed = [];
    @tracked ship = { packages: '', package_type: 'pallets', by: 'fleet', carrier: '', tracking_number: '', eta: '' };
    ownFleet = OWN_FLEET;

    get isOwn() {
        return this.ship.by === 'fleet';
    }

    pickedOf(item) {
        return item.uuid in this.picked ? this.picked[item.uuid] : item.picked;
    }

    get lines() {
        return this.record.items.map((item) => {
            const picked = this.pickedOf(item);
            const isCounted = picked !== null && picked !== undefined && picked !== '';
            const short = isCounted ? item.quantity - Number(picked) : 0;
            const places = this.record.holds.filter((hold) => hold.item === item.uuid).map((hold) => hold.location ?? this.intl.t('pallet.ui.transfers.unbinned'));
            return {
                ...item,
                picked,
                isCounted,
                short,
                places: [...new Set(places)].join(' · ') || item.location || '—',
                isBad: isCounted && (Number(picked) > item.quantity || Number(picked) < 0),
                state: !isCounted
                    ? { text: this.intl.t('pallet.ui.transfers.to-pick'), tone: 'pk-neu', dot: true }
                    : short > 0
                      ? !this.typed.includes(item.uuid) || this.current === item.uuid
                          ? { text: this.intl.t('pallet.ui.transfers.n-to-go', { n: short }), tone: 'pk-info', dot: true }
                          : { text: this.intl.t('pallet.ui.transfers.short-n', { n: short }), tone: 'pk-warn', dot: true }
                      : short < 0
                        ? { text: this.intl.t('pallet.ui.transfers.more-than-ordered'), tone: 'pk-crit', dot: true }
                        : { text: this.intl.t('pallet.ui.transfers.picked'), tone: 'pk-ok', dot: true },
            };
        });
    }

    get isCounting() {
        return this.lines.some((line) => line.isCounted);
    }

    /** What leaves: what was counted, or everything when nobody counted the pick. */
    get units() {
        return this.lines.reduce((sum, line) => sum + (this.isCounting ? Number(line.picked) || 0 : line.quantity), 0);
    }

    get done() {
        return this.lines.filter((line) => line.isCounted && line.short === 0).length;
    }

    get share() {
        return (this.lines.reduce((sum, line) => sum + (Number(line.picked) || 0), 0) / Math.max(1, this.record.units)) * 100;
    }

    get pickedUnits() {
        return this.lines.reduce((sum, line) => sum + (Number(line.picked) || 0), 0);
    }

    get short() {
        return this.lines.filter((line) => line.isCounted && line.short > 0 && this.typed.includes(line.uuid) && line.uuid !== this.current && !this.accepted.includes(line.uuid));
    }

    get actions() {
        const isBad = this.lines.some((line) => line.isBad);
        return [
            {
                label: this.intl.t('pallet.ui.transfers.ship-n', { n: this.f.num(this.units) }),
                icon: 'truck',
                primary: true,
                run: this.send,
                disabled: Boolean(this.busy) || isBad || this.units === 0,
            },
        ];
    }

    setPicked = (line, event) => {
        const { value } = event.target;
        this.current = line.uuid;
        this.typed = [...new Set([...this.typed, line.uuid])];
        this.picked = { ...this.picked, [line.uuid]: value === '' ? null : Math.max(0, parseInt(value, 10) || 0) };
    };

    leave = () => {
        this.current = null;
    };

    allPicked = () => {
        this.picked = Object.fromEntries(this.record.items.map((item) => [item.uuid, item.quantity]));
        this.current = null;
    };

    accept = (line) => {
        this.accepted = [...this.accepted, line.uuid];
    };

    /** A scan adds one to the line it belongs to. */
    found = ({ kind, record }) => {
        const product = kind === 'product' ? record.uuid : record.product?.uuid;
        const fits = this.lines.filter((line) => line.product?.uuid === product && (kind !== 'lot' || !line.lot || line.lot.split(', ').includes(record.name)));
        const line = fits.find((one) => (Number(one.picked) || 0) < one.quantity) ?? fits[0];
        if (!line) {
            return { text: this.intl.t('pallet.ui.transfers.not-on-this-transfer'), tone: 'pk-crit' };
        }
        const now = (Number(line.picked) || 0) + 1;
        if (now > line.quantity) {
            return { text: this.intl.t('pallet.ui.transfers.line-n-is-complete', { n: line.line }), tone: 'pk-warn' };
        }
        this.picked = { ...this.picked, [line.uuid]: now };
        this.current = line.uuid;
        return { text: this.intl.t('pallet.ui.transfers.line-line-now-of-all', { line: line.line, now, all: line.quantity }), tone: 'pk-ok' };
    };

    count = (line) => planCount(this.flow, { product: line.product, warehouse: this.record.from });

    get payload() {
        return this.lines.map((line) => ({ uuid: line.uuid, picked: line.isCounted ? Number(line.picked) : null }));
    }

    save = async () => {
        if (await this.step('save', `transfers/${this.record.public_id}/pick`, { lines: this.payload }, this.intl.t('pallet.ui.transfers.pick-saved'))) {
            this.picked = {};
        }
    };

    get places() {
        return [...new Set(this.record.holds.map((hold) => hold.location ?? this.intl.t('pallet.ui.transfers.unbinned')))].join(' · ');
    }

    get unplaced() {
        const { points, from, to } = this.record;
        return [!points.from && from?.name, !points.to && to?.name].filter(Boolean).join(', ');
    }

    get facts() {
        const { record, f } = this;
        return [
            { name: this.intl.t('pallet.ui.transfers.lines-done'), value: this.intl.t('pallet.ui.transfers.done-of-all', { done: this.done, all: this.lines.length }) },
            { name: this.intl.t('pallet.ui.transfers.picker'), value: record.picked_by?.name ?? this.intl.t('pallet.ui.transfers.nobody-yet') },
            { name: this.intl.t('pallet.ui.transfers.started'), value: record.picking_since ? f.when(record.picking_since) : '—' },
        ];
    }

    send = async () => {
        const { record, ship, units, f } = this;
        const left = record.units - units;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.transfers.ship-n-units-to-to', { n: f.num(units), to: record.to?.name }),
            body:
                left > 0
                    ? this.intl.t('pallet.ui.transfers.n-units-leave-on-hand-at', { n: f.num(units), from: record.from?.name, to: record.to?.name, left: f.num(left) })
                    : this.intl.t('pallet.ui.transfers.n-units-leave-on-hand-at-2', { n: f.num(units), from: record.from?.name, to: record.to?.name }),
            accept: this.intl.t('pallet.ui.transfers.ship-n', { n: f.num(units) }),
            cancel: this.intl.t('pallet.ui.transfers.not-yet'),
            icon: 'truck',
        });
        if (!isSure) {
            return;
        }
        await this.step(
            'ship',
            `transfers/${record.public_id}/ship`,
            {
                ...(this.isCounting ? { lines: this.payload.map((line) => ({ ...line, picked: line.picked ?? 0 })) } : {}),
                carrier: this.isOwn ? OWN_FLEET : ship.carrier,
                tracking_number: ship.tracking_number,
                eta_at: fromField(ship.eta),
                packages: ship.packages,
                package_type: ship.packages ? ship.package_type : null,
                dispatch: this.isOwn && record.can_dispatch,
            },
            this.intl.t('pallet.ui.transfers.number-shipped', { number: record.number })
        );
    };

    print = (kind) => this.doc.print(kind);
}
