import PkDocBase from '../../utils/pk-doc';
import FulfilWords from '../../utils/fulfil-words';
import { printPaper } from '../../utils/fulfil-paper';
import { releaseWave, assignPicks } from '../../utils/pk-open';

/** A wave while it runs: its pick lists, its orders and what went wrong on the way. */
export default class WaveDocumentComponent extends PkDocBase {
    icon = 'waves';
    topic = 'waves';
    alsoOn = ['picks'];
    listRoute = 'operations.waves';
    route = 'operations.waves.details';
    words = new FulfilWords(this.intl);

    async load() {
        const model = this.first();
        await Promise.resolve();
        if (model) {
            this.record = model;
        }
        await this.read('record', () => this.api.get(`picking/waves/${this.id}`));
    }

    get title() {
        return this.record?.number ?? '';
    }

    get badges() {
        return this.record ? [this.words.wave(this.record), { text: this.words.grouping(this.record.grouping), tone: 'pk-neu' }] : [];
    }

    get facts() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        const at = f.when(record.released_at);
        return [
            ...(record.name ? [{ text: record.name }] : []),
            { text: f.text(record.warehouse) },
            {
                text: record.released_at
                    ? record.released_by
                        ? this.intl.t('pallet.ui.fulfil.released-at-by-by', { at, by: record.released_by })
                        : this.intl.t('pallet.ui.fulfil.released-at', { at })
                    : this.intl.t('pallet.ui.fulfil.made-at', { at: f.when(record.created_at) }),
            },
        ];
    }

    get open() {
        return (this.record?.pick_lists ?? []).filter((list) => ['to_pick', 'in_progress', 'paused', 'asked'].includes(list.state));
    }

    get actions() {
        const { record } = this;
        const note = record?.refusal ?? undefined;
        if (!record) {
            return [];
        }
        if (record.state === 'pending') {
            return [{ label: this.intl.t('pallet.ui.fulfil.release'), icon: 'play', primary: true, disabled: Boolean(note), note, run: () => releaseWave(this.flow, { wave: record }) }];
        }
        return ['released', 'in_progress'].includes(record.state)
            ? [
                  {
                      label: this.intl.t('pallet.ui.fulfil.complete-wave'),
                      primary: !this.open.length,
                      disabled: Boolean(note || this.busy) || this.open.length > 0,
                      note: note ?? (this.open.length ? this.intl.t('pallet.ui.fulfil.n-pick-lists-are-still-open', { n: this.open.length }) : undefined),
                      run: this.complete,
                  },
              ]
            : [];
    }

    get menu() {
        const { record } = this;
        return record
            ? [
                  { label: this.intl.t('pallet.ui.fulfil.print-the-wave'), icon: 'printer', run: this.print },
                  { label: this.intl.t('pallet.ui.fulfil.copy-number'), icon: 'copy', run: () => this.copy(record.number) },
                  ...(!record.picked && ['pending', 'released', 'empty', 'in_progress'].includes(record.state)
                      ? [{ rule: true }, { label: this.intl.t('pallet.ui.fulfil.cancel-wave'), icon: 'ban', danger: true, disabled: Boolean(record.refusal), run: this.cancel }]
                      : []),
              ]
            : [];
    }

    get figures() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        const places = record.exceptions?.flatMap((row) => row.replaced.map((one) => one.location).filter(Boolean)) ?? [];
        return [
            { label: this.intl.t('pallet.ui.fulfil.orders'), value: f.num(record.orders), note: record.left_out ? this.intl.t('pallet.ui.fulfil.n-left-out', { n: record.left_out }) : '' },
            { label: this.intl.t('pallet.ui.fulfil.lists'), value: f.num(record.lists), note: this.intl.t('pallet.ui.fulfil.n-done', { n: f.num(record.done ?? 0) }) },
            {
                label: this.intl.t('pallet.ui.fulfil.units'),
                value: `${f.num(record.picked)} / ${f.num(record.units)}`,
                note: record.units ? f.pct(Math.floor((record.picked / record.units) * 100)) : '',
            },
            {
                label: this.intl.t('pallet.ui.fulfil.short'),
                value: f.num(record.short ?? 0),
                tone: record.short ? 'pk-t-warn' : '',
                note: places.length ? this.intl.t('pallet.ui.fulfil.replaced-from-places', { places: [...new Set(places)].join(', ') }) : '',
            },
            {
                label: record.released_at ? this.intl.t('pallet.ui.fulfil.started') : this.intl.t('pallet.ui.fulfil.starts'),
                value: record.released_at ? f.time(record.started_at ?? record.released_at) : record.scheduled_at ? f.time(record.scheduled_at) : this.intl.t('pallet.ui.fulfil.now'),
                note: record.cut_off_at ? this.intl.t('pallet.ui.fulfil.cut-off-at', { at: f.time(record.cut_off_at) }) : '',
            },
        ];
    }

    get lists() {
        return (this.record?.pick_lists ?? []).map((list) => ({
            ...list,
            zoneName: this.words.zone(list.zone),
            share: list.units ? (list.picked / list.units) * 100 : 0,
            barTone: list.state === 'done' ? 'pk-ok' : list.state === 'short' ? 'pk-warn' : 'pk-info',
            status: this.words.list(list),
            trouble: list.asked
                ? this.intl.t('pallet.ui.fulfil.n-waiting-for-a-decision', { n: list.asked })
                : list.short
                  ? list.replaced >= list.short
                      ? this.intl.t('pallet.ui.fulfil.short-n-replaced', { n: list.short })
                      : this.intl.t('pallet.ui.fulfil.short-n', { n: list.short })
                  : null,
        }));
    }

    get orders() {
        return (this.record?.sales_orders ?? []).map((order) => ({
            ...order,
            // a stage without a colour of its own reads as plain words, so what needs somebody stands out
            next: order.is_dropped
                ? { text: order.on_hold ? this.intl.t('pallet.ui.fulfil.on-hold-left-out') : this.intl.t('pallet.ui.fulfil.left-out'), tone: 'pk-warn', dot: true }
                : order.stage === 'picking' || !order.stage
                  ? { text: this.words.stage(order.stage).text, muted: true }
                  : this.words.stage(order.stage),
        }));
    }

    get exceptions() {
        return (this.record?.exceptions ?? []).map(this.words.exception);
    }

    openList = (list) => this.openRoute('operations.pick-lists.details', list.public_id);
    openOrder = (order) => this.openRoute('orders.sales-orders.details', order.id);

    reassign = () => assignPicks(this.flow, { lists: this.open, wave: this.record }, { onClose: (done) => done && this.load() });

    complete = async () => {
        const wave = await this.act('complete', () => this.api.post(`picking/waves/${this.id}/complete`));
        if (wave) {
            this.record = wave;
            this.api.changed('waves', 'picks');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-is-done', { number: wave.number }) });
        }
    };

    cancel = async () => {
        const yes = await this.flow.confirm({
            title: this.intl.t('pallet.ui.fulfil.cancel-number', { number: this.record.number }),
            body: this.intl.t('pallet.ui.fulfil.its-pick-lists-go-away-and'),
            accept: this.intl.t('pallet.ui.fulfil.cancel-wave'),
            cancel: this.intl.t('pallet.ui.fulfil.keep-it'),
            danger: true,
        });
        if (yes && (await this.act('cancel', () => this.api.post(`picking/waves/${this.id}/cancel`)))) {
            this.api.changed('waves', 'picks', 'sales-orders', 'reservations');
            this.flow.toast({ text: this.intl.t('pallet.ui.fulfil.number-cancelled', { number: this.record.number }) });
            this.close();
        }
    };

    print = () => {
        const { record, f } = this;
        return printPaper({
            title: record.number,
            kind: this.intl.t('pallet.ui.fulfil.wave'),
            code: record.number,
            facts: [record.name, record.warehouse, this.words.grouping(record.grouping), record.cut_off_at && this.intl.t('pallet.ui.fulfil.cut-off-at', { at: f.when(record.cut_off_at) })],
            columns: [
                { label: this.intl.t('pallet.ui.fulfil.pick-list'), width: 30, mono: true },
                { label: this.intl.t('pallet.ui.fulfil.zone'), width: 44 },
                { label: this.intl.t('pallet.ui.fulfil.picker'), width: 44 },
                { label: this.intl.t('pallet.ui.fulfil.stops'), width: 18, right: true },
                { label: this.intl.t('pallet.ui.fulfil.units'), width: 20, right: true },
                { label: this.intl.t('pallet.ui.fulfil.done'), width: 18, box: true },
            ],
            rows: this.lists.map((list) => [list.number, list.zoneName, list.picker?.name ?? '', f.num(list.stops), f.num(list.units), '']),
        });
    };
}
