import PkDocBase from '../../utils/pk-doc';
import { tracked } from '../../utils/pk-component';
import CountWords from '../../utils/count-words';

/** A count from planned to posted. The part in the middle follows its state and hands its buttons to the head. */
export default class CycleCountDocumentComponent extends PkDocBase {
    icon = 'clipboard';
    topic = 'counts';
    listRoute = 'operations.cycle-counts';
    route = 'operations.cycle-counts.details';
    words = new CountWords(this.intl);

    @tracked stage = null;

    async load() {
        await this.read('record', async () => this.first() ?? this.api.get(`counts/${this.id}`));
    }

    take(record) {
        this.record = record;
        this.api.changed('counts', 'stock', 'locations', 'adjustments');
    }

    get title() {
        return this.record?.number ?? '';
    }

    get mode() {
        const { state } = this.record ?? {};
        if (state === 'recount') {
            return 'recount';
        }
        return ['review', 'posted', 'rejected'].includes(state) ? 'review' : 'assign';
    }

    get badges() {
        const { record } = this;
        return record
            ? [
                  this.words.state(record),
                  this.words.type(record),
                  ...(record.is_blind ? [{ text: this.intl.t('pallet.ui.counts.blind'), tone: 'pk-neu' }] : []),
                  ...(this.stage?.badges ?? []),
              ]
            : [];
    }

    get facts() {
        const { record, f } = this;
        if (!record) {
            return [];
        }
        return [
            { text: record.warehouse?.name ?? '—' },
            { text: this.words.scope(record.scope) },
            { text: this.intl.t('pallet.ui.counts.n-lines', { n: record.lines }) },
            {
                text:
                    record.source === 'programme'
                        ? this.intl.t('pallet.ui.counts.planned-by-the-programme')
                        : this.intl.t('pallet.ui.counts.planned-by-name', { name: record.planned_by?.name ?? '—' }),
            },
            ...(record.due_at ? [{ text: this.intl.t('pallet.ui.counts.due-at', { at: f.when(record.due_at) }) }] : []),
        ];
    }

    get actions() {
        return this.stage?.actions ?? [];
    }

    get isOpen() {
        return ['planned', 'assigned', 'counting', 'recount', 'review'].includes(this.record?.state);
    }

    get menu() {
        const { record } = this;
        if (!record) {
            return [];
        }
        return [
            ...(this.canCount ? [{ label: this.intl.t('pallet.ui.counts.open-the-count-screen'), icon: 'scan', run: this.openScreen }] : []),
            { label: this.intl.t('pallet.ui.counts.copy-number'), icon: 'copy', run: () => this.copy(record.number) },
            ...(this.isOpen
                ? [
                      { rule: true },
                      {
                          label: record.state === 'review' ? this.intl.t('pallet.ui.counts.reject-count') : this.intl.t('pallet.ui.counts.cancel-count'),
                          icon: 'ban',
                          danger: true,
                          run: this.reject,
                      },
                  ]
                : []),
        ];
    }

    get canCount() {
        const { state, stage } = this.record ?? {};
        return ['planned', 'assigned', 'counting', 'recount'].includes(state) && stage !== 'recount_pending';
    }

    get figures() {
        const { record, f } = this;
        const { figures } = record ?? {};
        if (!figures) {
            return [];
        }
        return [
            { label: this.intl.t('pallet.ui.counts.lines'), value: f.num(figures.lines) },
            { label: this.intl.t('pallet.ui.counts.matched'), value: f.num(figures.matched) },
            { label: this.intl.t('pallet.ui.counts.accuracy'), value: f.pct(record.accuracy), note: this.intl.t('pallet.ui.counts.by-line') },
            { label: this.intl.t('pallet.ui.counts.net-value'), value: this.words.worth(figures.net, record.currency), note: f.signed(figures.units) },
            {
                label: this.intl.t('pallet.ui.counts.absolute'),
                value: this.words.worth(figures.absolute, record.currency),
                note: this.intl.t('pallet.ui.counts.n-off', { n: f.pct(figures.off) }),
            },
        ];
    }

    openScreen = () => this.openRoute('operations.cycle-counts.count', this.record.public_id);

    reject = () =>
        this.flow.dialog(
            'cycle-count/reject',
            { record: this.record },
            { width: 480, label: this.intl.t('pallet.ui.counts.reject-count'), onClose: (record) => record && this.take(record) }
        );
}
