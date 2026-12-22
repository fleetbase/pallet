import DocStage from '../../utils/doc-stage';
import { tracked } from '../../utils/pk-component';

/**
 * Settles what did not match: one answer for each difference, and what they would write before anything is posted.
 * A transfer that closed short before receiving was recorded properly is settled here too (`kind: 'old'`).
 */
export default class StockTransferResolveComponent extends DocStage {
    @tracked answers = {};
    @tracked note = '';
    @tracked preview = null;

    get isOld() {
        return this.record.open[0]?.kind === 'old';
    }

    get cards() {
        return this.record.open.map((difference) => {
            const item = this.record.items.find((one) => one.uuid === difference.item);
            const title = {
                short: this.intl.t('pallet.ui.transfers.line-n-product-units-short', { n: difference.line, product: item.product?.name, units: difference.quantity }),
                over: this.intl.t('pallet.ui.transfers.line-n-product-units-over', { n: difference.line, product: item.product?.name, units: difference.quantity }),
                damaged: this.intl.t('pallet.ui.transfers.line-n-product-units-damaged', { n: difference.line, product: item.product?.name, units: difference.quantity }),
                old: this.intl.t('pallet.ui.transfers.where-did-the-units-product-go', { product: item.product?.name, units: difference.quantity }),
            }[difference.kind];
            return { ...difference, item, title, tone: difference.kind === 'over' ? 'pk-warn' : 'pk-crit', choices: this.choices(difference, item) };
        });
    }

    choices({ kind, quantity: n, likely }, item) {
        const { from, to, order, tracking_number: tracking } = this.record;
        const place = item.location ?? this.intl.t('pallet.ui.transfers.unbinned');
        const lists = {
            short: () => [
                { id: 'loss', name: this.intl.t('pallet.ui.transfers.write-off-as-transit-loss'), note: this.intl.t('pallet.ui.transfers.an-adjustment-in-transit-reason-lost') },
                {
                    id: 'return',
                    name: this.intl.t('pallet.ui.transfers.still-at-from', { from: from.name }),
                    note: this.intl.t('pallet.ui.transfers.never-loaded-n-go-back-on', { n, place }),
                },
                { id: 'open', name: this.intl.t('pallet.ui.transfers.keep-open'), note: this.intl.t('pallet.ui.transfers.another-delivery-is-coming-the-line') },
                {
                    id: 'claim',
                    name: this.intl.t('pallet.ui.transfers.claim-from-the-carrier'),
                    note: this.intl.t('pallet.ui.transfers.write-off-now-and-note-a', { what: order?.tracking ?? tracking ?? this.intl.t('pallet.ui.transfers.this-shipment') }),
                },
            ],
            over: () => [
                {
                    id: 'correct',
                    name: this.intl.t('pallet.ui.transfers.from-shipped-more-than-recorded', { from: from.name }),
                    note: this.intl.t('pallet.ui.transfers.count-correction-of-n-at-place', { n, place, to: to.name }),
                },
                {
                    id: 'found',
                    name: this.intl.t('pallet.ui.transfers.accept-as-found-at-to', { to: to.name }),
                    note: this.intl.t('pallet.ui.transfers.to-keeps-its-n-from-is', { n, to: to.name, from: from.name }),
                },
                {
                    id: 'back',
                    name: this.intl.t('pallet.ui.transfers.send-back'),
                    note: this.intl.t('pallet.ui.transfers.makes-a-return-transfer-to-from', { n, to: to.name, from: from.name }),
                },
            ],
            damaged: () => [
                {
                    id: 'quarantine',
                    name: this.intl.t('pallet.ui.transfers.quarantine-at-to', { to: to.name }),
                    note: this.intl.t('pallet.ui.transfers.stays-out-of-available-for-inspection'),
                },
                { id: 'write_off', name: this.intl.t('pallet.ui.transfers.write-off-as-damaged'), note: this.intl.t('pallet.ui.transfers.adjustment-at-to-reason-damaged', { to: to.name }) },
                { id: 'supplier', name: this.intl.t('pallet.ui.transfers.return-to-supplier'), note: this.intl.t('pallet.ui.transfers.held-for-the-supplier-the-return') },
            ],
            old: () => [
                ...likely.map((found) => ({
                    id: 'link',
                    adjustment: found.uuid,
                    name: this.intl.t('pallet.ui.transfers.link-to-the-date-adjustment', { date: this.f.date(found.at) }),
                    note: [
                        this.intl.t('pallet.ui.transfers.number-change-at-toby-marks-n', {
                            number: found.number,
                            change: this.f.signed(found.quantity),
                            to: to.name,
                            by: found.by ? ` · ${found.by}` : '',
                            n,
                        }),
                        found.reason && `“${found.reason}”`,
                    ]
                        .filter(Boolean)
                        .join('. '),
                    isLikely: found.names_it,
                })),
                {
                    id: 'receive',
                    name: this.intl.t('pallet.ui.transfers.receive-n-now', { n }),
                    note: likely.length ? this.intl.t('pallet.ui.transfers.would-count-them-twice-if-that') : this.intl.t('pallet.ui.transfers.puts-n-on-hand-at-to', { n, to: to.name }),
                },
                {
                    id: 'loss',
                    name: this.intl.t('pallet.ui.transfers.write-off-n-as-transit-loss', { n }),
                    note: likely.length ? this.intl.t('pallet.ui.transfers.if-the-adjustment-was-for-something') : this.intl.t('pallet.ui.transfers.they-never-arrived'),
                },
            ],
        };
        return lists[kind]().map((choice) => ({ ...choice, value: `${choice.id}:${choice.adjustment ?? ''}` }));
    }

    isOn = (card, choice) => {
        const answer = this.answers[card.key];
        return answer?.answer === choice.id && (answer.adjustment ?? null) === (choice.adjustment ?? null);
    };

    choose = (card, choice) => {
        this.answers = { ...this.answers, [card.key]: { answer: choice.id, adjustment: choice.adjustment ?? null } };
        this.error = null;
        this.read('preview', () => this.api.post(`transfers/${this.record.public_id}/resolve`, { answers: this.answers, dry_run: true }));
    };

    get answered() {
        return Object.keys(this.answers).length;
    }

    get writes() {
        const reasons = {
            loss: this.intl.t('pallet.ui.transfers.transit-loss'),
            never_loaded: this.intl.t('pallet.ui.transfers.never-loaded'),
            open: this.intl.t('pallet.ui.transfers.stays-open'),
            count: this.intl.t('pallet.ui.transfers.count-correction'),
            found: this.intl.t('pallet.ui.transfers.found-kept'),
            return_transfer: this.intl.t('pallet.ui.transfers.return-transfer'),
            quarantine: this.intl.t('pallet.ui.transfers.quarantine'),
            damaged: this.intl.t('pallet.ui.transfers.damaged'),
            supplier: this.intl.t('pallet.ui.transfers.for-the-supplier'),
            link: this.intl.t('pallet.ui.transfers.link-only'),
            receive: this.intl.t('pallet.ui.transfers.transfer-in'),
        };
        return (this.preview?.writes ?? []).map((write) => ({
            ...write,
            place:
                write.where === 'transit'
                    ? this.intl.t('pallet.ui.transfers.in-transit')
                    : [this.codeOf(write.warehouse), write.where ?? this.intl.t('pallet.ui.transfers.unbinned')].filter(Boolean).join(' · '),
            what: reasons[write.reason] ?? this.f.label(write.reason),
            balanceText: write.balance === null ? '—' : this.f.num(write.balance),
            tone: write.change < 0 ? 'pk-t-crit' : write.change > 0 ? 'pk-t-ok' : 'pk-muted',
        }));
    }

    codeOf(name) {
        const { from, to } = this.record;
        return [from, to].find((place) => place?.name === name)?.code || name;
    }

    positive = (value) => Math.abs(value ?? 0);

    get canPost() {
        return Boolean(this.preview?.complete) && !this.preview.refusal && !this.busy;
    }

    get willClose() {
        return this.preview?.after.state === 'completed';
    }

    get actions() {
        const n = this.record.open.length;
        return [
            ...(this.record.state === 'discrepancy' && !this.isOld && this.record.items.some((item) => item.outstanding > 0)
                ? [{ label: this.intl.t('pallet.ui.transfers.receive-more'), icon: 'inbox', run: this.doc.receive }]
                : []),
            {
                label: this.isOld
                    ? this.intl.t('pallet.ui.transfers.resolve')
                    : this.preview && !this.willClose
                      ? this.intl.t('pallet.ui.transfers.resolve-n', { n })
                      : this.intl.t('pallet.ui.transfers.resolve-n-and-close', { n }),
                icon: 'check',
                primary: true,
                run: this.resolve,
                disabled: !this.canPost,
            },
        ];
    }

    resolve = async () => {
        const isSure = await this.flow.confirm({
            title: this.isOld ? this.intl.t('pallet.ui.transfers.resolve-number', { number: this.record.number }) : this.intl.t('pallet.ui.transfers.post-these-answers'),
            body: this.writes.some((write) => write.change)
                ? this.intl.t('pallet.ui.transfers.n-changes-to-stock-will-be', { n: this.writes.filter((write) => write.change).length })
                : this.intl.t('pallet.ui.transfers.no-quantity-changes-the-transfer-is'),
            accept: this.intl.t('pallet.ui.transfers.resolve'),
            cancel: this.intl.t('pallet.ui.transfers.not-yet'),
        });
        if (
            isSure &&
            (await this.step(
                'resolve',
                `transfers/${this.record.public_id}/resolve`,
                { answers: this.answers, note: this.note },
                this.intl.t('pallet.ui.transfers.number-resolved', { number: this.record.number })
            ))
        ) {
            this.answers = {};
            this.preview = null;
        }
    };
}
