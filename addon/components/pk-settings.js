import { currencies } from '@fleetbase/ember-ui/utils/get-currency';
import { registerDestructor } from '@ember/destroyable';
import { format } from 'date-fns';
import PkComponent, { tracked, service } from '../utils/pk-component';
import { setHomeCurrency } from '../utils/pk-format';
import { fulfilSettings, makeDefaultWarehouse } from '../utils/pk-open';

/** The sections Pallet keeps itself; any other section of the stored settings belongs to an extension. */
const OWN = [
    'general',
    'warehouses',
    'reservations',
    'counts',
    'adjustments',
    'reorder',
    'numbers',
    'purchasing',
    'sales',
    'receiving',
    'fulfilment',
    'labels',
    'catalog',
    'scanner',
    'notifications',
];
const DATE_FORMATS = ['MMM d, yyyy HH:mm', 'd MMM yyyy HH:mm', 'dd/MM/yyyy HH:mm', 'MM/dd/yyyy hh:mm a', 'yyyy-MM-dd HH:mm'];
const UNITS = ['each', 'box', 'case', 'pack', 'pair', 'pallet', 'roll', 'kg', 'm', 'litre'];

const at = (object, key) => key.split('.').reduce((value, part) => value?.[part], object);
const withValue = (object, key, value) => {
    const [head, ...rest] = key.split('.');
    return { ...(object ?? {}), [head]: rest.length ? withValue(object?.[head], rest.join('.'), value) : value };
};
const same = (one, other) => JSON.stringify(one ?? null) === JSON.stringify(other ?? null);
const clone = (value) => JSON.parse(JSON.stringify(value ?? null));

/**
 * One page of Pallet's settings (`@page`, the last part of its route under `settings`). The rail beside it and the
 * unsaved-changes bar are the console's own (ember-ui's settings pages): the bar runs `saveSettings` and
 * `discardSettings` of the page's controller (`@store`), which keeps what was read and what was typed while the
 * person moves between pages, and hands both back to the page that is drawn.
 *
 * Every row names the key it keeps in `PalletSettings::DEFAULTS`. A key nothing reads yet (not in the server's
 * `applied`) says so beside its label. Areas with a screen of their own are opened from here, not drawn twice.
 */
export default class PkSettingsComponent extends PkComponent {
    @service shell;

    @tracked fresh = null;
    @tracked warehouses = null;
    @tracked adding = {};

    codes = [...new Set(currencies.filter((currency) => !currency.hidden).map((currency) => currency.code))].sort();
    zones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];

    constructor() {
        super(...arguments);
        const { store } = this.args;
        store.screen = this;
        registerDestructor(this, () => store.screen === this && (store.screen = null));
        this.listen(['settings', 'warehouses'], this.refresh);
        this.refresh();
    }

    /* ── What is kept ───────────────────────────────────────────────────── */

    get body() {
        return this.args.store.body;
    }

    get draft() {
        return this.args.store.draft;
    }

    get isLocked() {
        return !this.body?.can_edit || Boolean(this.busy);
    }

    /** The server's own sentence for somebody who may only read. */
    get refusal() {
        return this.body && !this.body.can_edit ? (this.body.refusal ?? this.intl.t('pallet.ui.settings.you-need-permission-to-update-pallets')) : null;
    }

    isUsed(key) {
        return (this.body?.applied ?? []).some((used) => key === used || key.startsWith(`${used}.`));
    }

    /** Reads the settings again, keeping what was typed and not saved, on this page and the others. */
    refresh = async () => {
        const body = await this.read('fresh', () => this.api.get('settings'));
        if (body && !this.isDestroying) {
            this.take(body);
        }
        this.read('warehouses', async () => (await this.api.get('warehouses/table', { limit: 200 })).data ?? []);
    };

    /** Takes what the server holds now. Unsaved edits stay, except those of `forget` (rows just saved or discarded). */
    take(body, forget = []) {
        const { store } = this.args;
        const before = store.body?.settings;
        let draft = clone(body.settings);
        if (before && store.draft) {
            this.everyRow
                .filter((row) => !forget.includes(row.key) && !same(this.clean(row, at(store.draft, row.key)), this.clean(row, at(before, row.key))))
                .forEach((row) => (draft = withValue(draft, row.key, at(store.draft, row.key))));
        }
        store.body = body;
        store.draft = draft;
    }

    /** A value as it is stored: what is typed is text until then. */
    clean(row, value) {
        switch (row.kind) {
            case 'number':
                return value === '' || value === null || value === undefined || Number.isNaN(Number(value)) ? null : Number(value);
            case 'text': {
                const text = String(value ?? '').trim();
                return text === '' ? null : text;
            }
            case 'select':
                return value === '' || value === undefined ? null : value;
            case 'toggle':
                return Boolean(value);
            case 'chips':
                return [...new Set((value ?? []).map((text) => String(text).trim()).filter(Boolean))];
            case 'lists':
                return (value ?? [])
                    .map(({ name, discount }) => ({ name: String(name ?? '').trim(), discount: Math.min(100, Math.max(0, Number(discount) || 0)) }))
                    .filter((list) => list.name);
            default:
                return value ?? null;
        }
    }

    isChanged = (row) => !same(this.clean(row, at(this.draft, row.key)), this.clean(row, at(this.body.settings, row.key)));

    write(key, value) {
        this.args.store.draft = withValue(this.draft, key, value);
        this.error = null;
    }

    /* ── The pages ──────────────────────────────────────────────────────── */

    example(pattern) {
        const now = new Date();
        return String(pattern ?? '')
            .replace('{yyyy}', format(now, 'yyyy'))
            .replace('{yy}', format(now, 'yy'))
            .replace('{mm}', format(now, 'MM'))
            .replace('{dd}', format(now, 'dd'))
            .replace(/\{seq(?::(\d+))?\}/, (_, width) => '1'.padStart(Number(width ?? 1), '0'));
    }

    get pages() {
        const days = this.intl.t('pallet.ui.settings.days');
        const units = this.intl.t('pallet.ui.settings.units');
        const hours = this.intl.t('pallet.ui.settings.hours');
        const pick = (pairs) => pairs.map(([id, label]) => ({ id, label }));
        const number = (key, label, sub, rest = {}) => ({ kind: 'number', key, label, sub, min: 0, ...rest });
        const toggle = (key, label, sub) => ({ kind: 'toggle', key, label, sub });
        const select = (key, label, sub, options, rest = {}) => ({ kind: 'select', key, label, sub, options, ...rest });
        const text = (key, label, sub, rest = {}) => ({ kind: 'text', key, label, sub, maxlength: 60, ...rest });
        const link = (id, label, sub, action, run, value = null) => ({ kind: 'link', id, label, sub, action, run, value });
        const pattern = (key, label) =>
            text(key, label, this.intl.t('pallet.ui.settings.like-example', { example: this.example(at(this.draft, key)) }), {
                isMono: true,
                isRequired: true,
                placeholder: this.body.defaults.numbers[key.split('.')[1]],
            });
        const settings = this.body.settings;
        const organization = this.body.company_currency;
        const zone = settings.general.timezone;
        const uom = settings.general.unit_of_measure;
        const capacity = settings.warehouses.capacity_unit;
        const defaultWarehouse = (this.warehouses ?? []).find((warehouse) => warehouse.uuid === settings.general.default_warehouse_uuid);

        return {
            general: {
                title: this.intl.t('pallet.ui.settings.general'),
                sections: [
                    {
                        id: 'defaults',
                        title: this.intl.t('pallet.ui.settings.defaults'),
                        rows: [
                            link(
                                'general.default_warehouse_uuid',
                                this.intl.t('pallet.ui.settings.default-warehouse'),
                                this.intl.t('pallet.ui.settings.used-when-an-order-an-adjustment'),
                                this.intl.t('pallet.ui.settings.change'),
                                this.changeDefault,
                                settings.general.default_warehouse_uuid ? (defaultWarehouse?.name ?? '…') : this.intl.t('pallet.ui.settings.none-asks-each-time')
                            ),
                            select('general.own_currency', this.intl.t('pallet.ui.settings.currency'), this.intl.t('pallet.ui.settings.for-amounts-on-a-record-that'), [
                                { id: '', label: this.intl.t('pallet.ui.settings.same-as-the-organization-code', { code: organization }) },
                                ...this.codes.filter((code) => code !== organization).map((code) => ({ id: code, label: code })),
                            ]),
                            select(
                                'general.unit_of_measure',
                                this.intl.t('pallet.ui.settings.unit-of-measure'),
                                this.intl.t('pallet.ui.settings.what-a-new-product-is-counted'),
                                [...new Set([...UNITS, uom].filter(Boolean))].map((unit) => ({ id: unit, label: unit }))
                            ),
                        ],
                    },
                    {
                        id: 'time',
                        title: this.intl.t('pallet.ui.settings.dates-and-time'),
                        rows: [
                            select(
                                'general.date_format',
                                this.intl.t('pallet.ui.settings.date-format'),
                                this.intl.t('pallet.ui.settings.how-a-date-and-a-time'),
                                [...new Set([...DATE_FORMATS, settings.general.date_format].filter(Boolean))].map((id) => ({ id, label: format(new Date(), id) }))
                            ),
                            select('general.timezone', this.intl.t('pallet.ui.settings.time-zone'), this.intl.t('pallet.ui.settings.the-day-it-is-at-a'), [
                                { id: '', label: this.intl.t('pallet.ui.settings.the-one-at-the-warehouses-address') },
                                ...[...new Set([...this.zones, zone].filter(Boolean))].map((id) => ({ id, label: id.replace(/_/g, ' ') })),
                            ]),
                        ],
                    },
                ],
            },
            numbering: {
                title: this.intl.t('pallet.ui.settings.numbering'),
                sections: [
                    {
                        id: 'numbers',
                        title: this.intl.t('pallet.ui.settings.document-numbers'),
                        tip: this.intl.t('pallet.ui.settings.year-short-month-and-day-are', { year: '{yyyy}', short: '{yy}', month: '{mm}', day: '{dd}', counter: '{seq:4}' }),
                        rows: [
                            link(
                                'numbers.purchase_order',
                                this.intl.t('pallet.ui.settings.purchase-orders'),
                                this.intl.t('pallet.ui.settings.set-with-the-other-purchasing-settings'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => this.openRoute('orders.purchasing', { queryParams: { page: 'numbering' } }),
                                settings.numbers.purchase_order
                            ),
                            pattern('numbers.sales_order', this.intl.t('pallet.ui.settings.sales-orders')),
                            pattern('numbers.transfer', this.intl.t('pallet.ui.settings.transfers')),
                            pattern('numbers.cycle_count', this.intl.t('pallet.ui.settings.cycle-counts')),
                        ],
                    },
                ],
            },
            notifications: {
                title: this.intl.t('pallet.ui.settings.notifications'),
                sections: [
                    {
                        id: 'events',
                        kind: 'notify',
                        title: this.intl.t('pallet.ui.settings.who-is-told'),
                        note: this.intl.t('pallet.ui.settings.to-is-saved-not-used-yet'),
                        events: [
                            ['low_stock', this.intl.t('pallet.ui.settings.stock-is-low')],
                            ['po_late', this.intl.t('pallet.ui.settings.a-purchase-order-is-late')],
                            ['lot_expiring', this.intl.t('pallet.ui.settings.a-lot-is-about-to-expire')],
                            ['transfer_short', this.intl.t('pallet.ui.settings.a-transfer-arrived-short')],
                            ['adjustment_pending', this.intl.t('pallet.ui.settings.an-adjustment-waits-for-approval')],
                            ['purchase_approval', this.intl.t('pallet.ui.settings.a-purchase-order-waits-for-approval')],
                        ].map(([id, label]) => ({
                            id,
                            label,
                            console: toggle(`notifications.${id}.console`, this.intl.t('pallet.ui.settings.name-in-the-console', { name: label })),
                            email: toggle(`notifications.${id}.email`, this.intl.t('pallet.ui.settings.name-by-email', { name: label })),
                            to: select(
                                `notifications.${id}.to`,
                                this.intl.t('pallet.ui.settings.name-to', { name: label }),
                                null,
                                pick([
                                    ['warehouse_managers', this.intl.t('pallet.ui.settings.warehouse-managers')],
                                    ['approvers', this.intl.t('pallet.ui.settings.whoever-can-approve')],
                                    ['assignee', this.intl.t('pallet.ui.settings.whoever-it-is-assigned-to')],
                                    ['requester', this.intl.t('pallet.ui.settings.whoever-asked')],
                                ])
                            ),
                        })),
                    },
                ],
            },
            warehouses: {
                title: this.intl.t('pallet.ui.settings.warehouses'),
                sections: [
                    {
                        id: 'storing',
                        title: this.intl.t('pallet.ui.settings.storing'),
                        rows: [
                            select(
                                'warehouses.put_away',
                                this.intl.t('pallet.ui.settings.put-away'),
                                this.intl.t('pallet.ui.settings.where-received-stock-is-sent'),
                                pick([
                                    ['suggest', this.intl.t('pallet.ui.settings.suggest-a-location')],
                                    ['manual', this.intl.t('pallet.ui.settings.the-receiver-chooses')],
                                ])
                            ),
                            select(
                                'warehouses.unbinned',
                                this.intl.t('pallet.ui.settings.stock-without-a-location'),
                                this.intl.t('pallet.ui.settings.whether-stock-may-sit-in-a'),
                                pick([
                                    ['allow_flag', this.intl.t('pallet.ui.settings.allow-and-flag-it')],
                                    ['allow', this.intl.t('pallet.ui.settings.allow')],
                                    ['block', this.intl.t('pallet.ui.settings.do-not-allow')],
                                ])
                            ),
                            text('warehouses.location_naming', this.intl.t('pallet.ui.settings.location-names'), this.intl.t('pallet.ui.settings.how-a-generated-location-is-named'), {
                                isMono: true,
                                isRequired: true,
                                placeholder: this.body.defaults.warehouses.location_naming,
                            }),
                            select(
                                'warehouses.capacity_unit',
                                this.intl.t('pallet.ui.settings.capacity-counted-in'),
                                this.intl.t('pallet.ui.settings.the-word-beside-a-locations-capacity'),
                                [...new Set(['units', 'cases', 'pallets', capacity].filter(Boolean))].map((unit) => ({ id: unit, label: unit }))
                            ),
                        ],
                    },
                ],
            },
            reservations: {
                title: this.intl.t('pallet.ui.settings.reservations'),
                sections: [
                    {
                        id: 'holds',
                        title: this.intl.t('pallet.ui.settings.holds'),
                        rows: [
                            number('reservations.hold_expiry_hours', this.intl.t('pallet.ui.settings.hold-expiry'), this.intl.t('pallet.ui.settings.a-new-hold-is-released-after'), {
                                unit: hours,
                                min: 1,
                                max: 2160,
                                isNullable: true,
                                placeholder: this.intl.t('pallet.ui.settings.never'),
                            }),
                            ...(this.openHolds && settings.reservations.hold_expiry_hours
                                ? [
                                      link(
                                          'holds',
                                          this.intl.t('pallet.ui.settings.count-open-holds-have-no-expiry', { count: this.openHolds }),
                                          this.intl.t('pallet.ui.settings.made-before-an-expiry-was-set'),
                                          this.intl.t('pallet.ui.settings.give-them-this-expiry'),
                                          this.applyExpiry
                                      ),
                                  ]
                                : []),
                            select(
                                'reservations.allocate',
                                this.intl.t('pallet.ui.settings.stock-held-first'),
                                this.intl.t('pallet.ui.settings.which-stock-a-new-hold-takes'),
                                pick([
                                    ['oldest_first', this.intl.t('pallet.ui.settings.oldest-first')],
                                    ['expiring_first', this.intl.t('pallet.ui.settings.expiring-first')],
                                    ['newest_first', this.intl.t('pallet.ui.settings.newest-first')],
                                ])
                            ),
                            select(
                                'reservations.on_fulfil',
                                this.intl.t('pallet.ui.settings.when-an-order-ships'),
                                this.intl.t('pallet.ui.settings.what-becomes-of-its-hold'),
                                pick([
                                    ['release', this.intl.t('pallet.ui.settings.release-the-hold')],
                                    ['keep', this.intl.t('pallet.ui.settings.keep-it-until-delivery')],
                                ])
                            ),
                            toggle(
                                'reservations.release_stale',
                                this.intl.t('pallet.ui.settings.release-stale-holds'),
                                this.intl.t('pallet.ui.settings.holds-past-their-expiry-are-released')
                            ),
                        ],
                    },
                ],
            },
            counts: {
                title: this.intl.t('pallet.ui.settings.counts'),
                sections: [
                    {
                        id: 'counting',
                        title: this.intl.t('pallet.ui.settings.counting'),
                        rows: [
                            number('counts.every_days', this.intl.t('pallet.ui.settings.count-every'), this.intl.t('pallet.ui.settings.how-long-a-location-may-go'), {
                                unit: days,
                                min: 1,
                                max: 3650,
                                placeholder: '30',
                            }),
                            number('counts.tolerance', this.intl.t('pallet.ui.settings.tolerance'), this.intl.t('pallet.ui.settings.a-difference-within-this-needs-no'), {
                                unit: '%',
                                max: 100,
                                step: 'any',
                                placeholder: '2',
                            }),
                            toggle('counts.blind', this.intl.t('pallet.ui.settings.blind-counts'), this.intl.t('pallet.ui.settings.counters-do-not-see-how-many')),
                            select(
                                'counts.who_counts',
                                this.intl.t('pallet.ui.settings.who-counts'),
                                this.intl.t('pallet.ui.settings.how-a-count-finds-its-counter'),
                                pick([
                                    ['rotate', this.intl.t('pallet.ui.settings.take-turns')],
                                    ['assigned', this.intl.t('pallet.ui.settings.whoever-it-is-assigned-to')],
                                    ['anyone', this.intl.t('pallet.ui.settings.anyone')],
                                ])
                            ),
                            toggle(
                                'counts.count_unbinned',
                                this.intl.t('pallet.ui.settings.count-stock-without-a-location'),
                                this.intl.t('pallet.ui.settings.a-count-also-lists-stock-that')
                            ),
                        ],
                    },
                    {
                        id: 'programme',
                        title: this.intl.t('pallet.ui.settings.programme'),
                        rows: [
                            link(
                                'counts.programme',
                                this.intl.t('pallet.ui.settings.count-programme'),
                                this.intl.t('pallet.ui.settings.how-often-each-class-of-product'),
                                this.intl.t('pallet.ui.settings.open'),
                                this.openProgramme,
                                settings.counts.programme?.on ? this.intl.t('pallet.ui.settings.on') : this.intl.t('pallet.ui.settings.off')
                            ),
                        ],
                    },
                ],
            },
            adjustments: {
                title: this.intl.t('pallet.ui.settings.adjustments'),
                sections: [
                    {
                        id: 'rules',
                        title: this.intl.t('pallet.ui.settings.rules'),
                        rows: [
                            link(
                                'adjustments.rules',
                                this.intl.t('pallet.ui.settings.approval-and-reasons'),
                                this.intl.t('pallet.ui.settings.limits-holds-while-waiting-and-what'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => this.openRoute('inventory.adjustment-settings')
                            ),
                            toggle('adjustments.lock_direct', this.intl.t('pallet.ui.settings.only-through-adjustments'), this.intl.t('pallet.ui.settings.a-quantity-cannot-be-typed-over')),
                        ],
                    },
                ],
            },
            reorder: {
                title: this.intl.t('pallet.ui.settings.reorder'),
                sections: [
                    {
                        id: 'reorder',
                        title: this.intl.t('pallet.ui.settings.reordering'),
                        rows: [
                            number('reorder.reorder_point', this.intl.t('pallet.ui.settings.reorder-point'), this.intl.t('pallet.ui.settings.for-a-product-that-has-none'), {
                                unit: units,
                                isNullable: true,
                                placeholder: this.intl.t('pallet.ui.settings.none'),
                            }),
                            number('reorder.reorder_quantity', this.intl.t('pallet.ui.settings.reorder-quantity'), this.intl.t('pallet.ui.settings.how-many-to-suggest-for-such'), {
                                unit: units,
                                isNullable: true,
                                placeholder: this.intl.t('pallet.ui.settings.none'),
                            }),
                            select(
                                'reorder.suggest_from',
                                this.intl.t('pallet.ui.settings.suggest-from'),
                                this.intl.t('pallet.ui.settings.what-makes-a-product-show-up'),
                                pick([
                                    ['reorder_point_and_backorders', this.intl.t('pallet.ui.settings.reorder-point-and-backorders')],
                                    ['reorder_point', this.intl.t('pallet.ui.settings.reorder-point')],
                                    ['backorders', this.intl.t('pallet.ui.settings.backorders')],
                                ])
                            ),
                        ],
                    },
                ],
            },
            catalog: {
                title: this.intl.t('pallet.ui.settings.catalog'),
                sections: [
                    {
                        id: 'products',
                        title: this.intl.t('pallet.ui.settings.new-products'),
                        rows: [
                            select(
                                'catalog.new_status',
                                this.intl.t('pallet.ui.settings.status'),
                                this.intl.t('pallet.ui.settings.what-a-new-product-starts-as'),
                                pick([
                                    ['active', this.intl.t('pallet.ui.settings.active')],
                                    ['draft', this.intl.t('pallet.ui.settings.draft')],
                                ])
                            ),
                            text('catalog.sku_pattern', this.intl.t('pallet.ui.settings.sku-pattern'), this.intl.t('pallet.ui.settings.how-a-sku-is-made-up'), {
                                isMono: true,
                                isRequired: true,
                                placeholder: this.body.defaults.catalog.sku_pattern,
                            }),
                        ],
                    },
                ],
            },
            labels: {
                title: this.intl.t('pallet.ui.settings.labels'),
                sections: [
                    {
                        id: 'labels',
                        title: this.intl.t('pallet.ui.settings.labels-and-barcodes'),
                        rows: [
                            select(
                                'labels.product_label',
                                this.intl.t('pallet.ui.settings.product-label'),
                                this.intl.t('pallet.ui.settings.the-size-a-products-label-starts'),
                                this.labelSizes(settings.labels.product_label)
                            ),
                            select(
                                'labels.location_label',
                                this.intl.t('pallet.ui.settings.location-label'),
                                this.intl.t('pallet.ui.settings.the-size-a-locations-label-starts'),
                                this.labelSizes(settings.labels.location_label)
                            ),
                            select(
                                'labels.barcode',
                                this.intl.t('pallet.ui.settings.barcode'),
                                this.intl.t('pallet.ui.settings.the-kind-of-barcode-printed-on'),
                                pick([
                                    ['code128', 'Code 128'],
                                    ['ean13', 'EAN-13'],
                                    ['qr', this.intl.t('pallet.ui.settings.qr-code')],
                                ])
                            ),
                            text('labels.barcode_prefix', this.intl.t('pallet.ui.settings.barcode-prefix'), this.intl.t('pallet.ui.settings.the-first-digits-of-a-barcode'), {
                                isMono: true,
                                maxlength: 11,
                                placeholder: '200',
                            }),
                        ],
                    },
                ],
            },
            scanner: {
                title: this.intl.t('pallet.ui.settings.scanner'),
                sections: [
                    {
                        id: 'scanner',
                        title: this.intl.t('pallet.ui.settings.handhelds'),
                        rows: [
                            toggle('scanner.picker_pins', this.intl.t('pallet.ui.settings.picker-pins'), this.intl.t('pallet.ui.settings.a-picker-enters-a-pin-before')),
                            toggle('scanner.lock_warehouse', this.intl.t('pallet.ui.settings.stay-in-one-warehouse'), this.intl.t('pallet.ui.settings.a-handheld-works-in-the-warehouse')),
                        ],
                    },
                ],
            },
            purchasing: {
                title: this.intl.t('pallet.ui.settings.purchasing'),
                sections: [
                    {
                        id: 'purchasing',
                        title: this.intl.t('pallet.ui.settings.purchasing'),
                        rows: [
                            link(
                                'purchasing.approval',
                                this.intl.t('pallet.ui.settings.approvals'),
                                this.intl.t('pallet.ui.settings.who-approves-an-order-from-what'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => this.openRoute('orders.purchasing', { queryParams: { page: 'approvals' } })
                            ),
                            link(
                                'purchasing.number',
                                this.intl.t('pallet.ui.settings.numbering-and-taxes'),
                                this.intl.t('pallet.ui.settings.the-order-number-pattern-and-the'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => this.openRoute('orders.purchasing', { queryParams: { page: 'numbering' } })
                            ),
                            link(
                                'purchasing.paper',
                                this.intl.t('pallet.ui.settings.pdf-and-email'),
                                this.intl.t('pallet.ui.settings.what-a-supplier-reads-on-the'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => this.openRoute('orders.purchasing', { queryParams: { page: 'paper' } })
                            ),
                        ],
                    },
                ],
            },
            receiving: {
                title: this.intl.t('pallet.ui.settings.receiving'),
                sections: [
                    {
                        id: 'receipts',
                        title: this.intl.t('pallet.ui.settings.receipts'),
                        rows: [
                            select(
                                'receiving.short_receipts',
                                this.intl.t('pallet.ui.settings.a-short-receipt'),
                                this.intl.t('pallet.ui.settings.what-becomes-of-the-units-that'),
                                pick([
                                    ['keep_open', this.intl.t('pallet.ui.settings.keep-the-order-open')],
                                    ['close_short', this.intl.t('pallet.ui.settings.close-the-line-short')],
                                ])
                            ),
                            number('receiving.over_tolerance', this.intl.t('pallet.ui.settings.over-receipt'), this.intl.t('pallet.ui.settings.how-far-over-the-order-a'), {
                                unit: '%',
                                max: 100,
                                step: 'any',
                                placeholder: '5',
                            }),
                            select(
                                'receiving.default_putaway',
                                this.intl.t('pallet.ui.settings.received-stock-goes-to'),
                                this.intl.t('pallet.ui.settings.where-a-receipt-puts-stock-until'),
                                pick([
                                    ['suggested', this.intl.t('pallet.ui.settings.the-suggested-location')],
                                    ['receiving', this.intl.t('pallet.ui.settings.the-receiving-area')],
                                ])
                            ),
                            toggle('receiving.blind', this.intl.t('pallet.ui.settings.blind-receiving'), this.intl.t('pallet.ui.settings.receivers-do-not-see-how-many')),
                            number(
                                'receiving.auto_close_days',
                                this.intl.t('pallet.ui.settings.close-orders-after'),
                                this.intl.t('pallet.ui.settings.days-after-everything-came-with-nothing'),
                                { unit: days, min: 1, max: 365, isNullable: true, placeholder: this.intl.t('pallet.ui.settings.never') }
                            ),
                        ],
                    },
                    {
                        id: 'quality',
                        title: this.intl.t('pallet.ui.settings.quality-and-cost'),
                        rows: [
                            toggle(
                                'receiving.qc_quarantine',
                                this.intl.t('pallet.ui.settings.quarantine-new-stock'),
                                this.intl.t('pallet.ui.settings.received-stock-waits-in-quarantine-until')
                            ),
                            number('receiving.min_shelf_days', this.intl.t('pallet.ui.settings.shelf-life-on-arrival'), this.intl.t('pallet.ui.settings.days-a-lot-must-still-have'), {
                                unit: days,
                                max: 3650,
                                isNullable: true,
                                placeholder: this.intl.t('pallet.ui.settings.any'),
                            }),
                            select(
                                'receiving.landed_by',
                                this.intl.t('pallet.ui.settings.landed-costs-shared-by'),
                                this.intl.t('pallet.ui.settings.how-freight-and-duty-are-spread'),
                                pick([
                                    ['value', this.intl.t('pallet.ui.settings.value')],
                                    ['quantity', this.intl.t('pallet.ui.settings.quantity')],
                                    ['weight', this.intl.t('pallet.ui.settings.weight')],
                                    ['volume', this.intl.t('pallet.ui.settings.volume')],
                                    ['manual', this.intl.t('pallet.ui.settings.by-hand')],
                                ])
                            ),
                            {
                                kind: 'chips',
                                key: 'receiving.damage_reasons',
                                label: this.intl.t('pallet.ui.settings.damage-reasons'),
                                sub: this.intl.t('pallet.ui.settings.what-a-receiver-can-pick-for'),
                                placeholder: this.intl.t('pallet.ui.settings.add-a-reason'),
                                isStacked: true,
                            },
                        ],
                    },
                ],
            },
            sales: {
                title: this.intl.t('pallet.ui.settings.sales'),
                sections: [
                    {
                        id: 'orders',
                        title: this.intl.t('pallet.ui.settings.orders'),
                        rows: [
                            select(
                                'sales.short_rule',
                                this.intl.t('pallet.ui.settings.when-stock-is-short'),
                                this.intl.t('pallet.ui.settings.what-happens-to-units-nobody-has'),
                                pick([
                                    ['ask', this.intl.t('pallet.ui.settings.ask-each-time')],
                                    ['backorder', this.intl.t('pallet.ui.settings.backorder-them')],
                                    ['cancel', this.intl.t('pallet.ui.settings.cancel-them')],
                                ])
                            ),
                            number('sales.min_shelf_days', this.intl.t('pallet.ui.settings.shelf-life-when-shipped'), this.intl.t('pallet.ui.settings.days-a-lot-must-have-left'), {
                                unit: days,
                                max: 3650,
                                placeholder: '30',
                            }),
                            number('sales.reserve_limit', this.intl.t('pallet.ui.settings.reserve-limit'), this.intl.t('pallet.ui.settings.units-one-person-may-reserve-for'), {
                                unit: units,
                                isNullable: true,
                                placeholder: this.intl.t('pallet.ui.settings.no-limit'),
                            }),
                            number('sales.reply_hours', this.intl.t('pallet.ui.settings.substitute-reply-time'), this.intl.t('pallet.ui.settings.how-long-a-customer-has-to'), {
                                unit: hours,
                                min: 1,
                                max: 720,
                                placeholder: '48',
                            }),
                        ],
                    },
                    {
                        id: 'price-lists',
                        kind: 'lists',
                        key: 'sales.price_lists',
                        title: this.intl.t('pallet.ui.settings.price-lists'),
                        tip: this.intl.t('pallet.ui.settings.a-price-list-takes-a-percentage'),
                        label: this.intl.t('pallet.ui.settings.price-lists'),
                        rows: [],
                    },
                ],
            },
            fulfilment: {
                title: this.intl.t('pallet.ui.settings.packing-and-shipping'),
                sections: [
                    {
                        id: 'fulfilment',
                        title: this.intl.t('pallet.ui.settings.packing-and-shipping'),
                        rows: [
                            link(
                                'fulfilment',
                                this.intl.t('pallet.ui.settings.stations-boxes-and-returns'),
                                this.intl.t('pallet.ui.settings.pack-stations-boxes-the-weight-check'),
                                this.intl.t('pallet.ui.settings.open'),
                                () => fulfilSettings(this.flow),
                                this.intl.t('pallet.ui.settings.count-stations', { count: settings.fulfilment.stations.length })
                            ),
                        ],
                    },
                ],
            },
            extensions: { title: this.intl.t('pallet.ui.settings.extensions'), sections: [] },
        };
    }

    labelSizes(now) {
        return [...new Set(['100x50', '50x25', '70x40', '100x150', now].filter(Boolean))].map((id) => ({ id, label: `${id.replace('x', ' × ')} mm` }));
    }

    /** Every row that keeps a value, on every page: what `take` carries over. */
    get everyRow() {
        return this.body ? Object.values(this.pages).flatMap((page) => this.rowsOf(page)) : [];
    }

    rowsOf(page) {
        return (page?.sections ?? []).flatMap((part) => {
            if (part.kind === 'notify') {
                return part.events.flatMap((event) => [event.console, event.email, event.to]);
            }
            return part.kind === 'lists' ? [part] : part.rows.filter((row) => row.kind !== 'link');
        });
    }

    get page() {
        return this.body && this.draft ? (this.pages[this.args.page] ?? null) : null;
    }

    /** Known before anything is read, so the window is named once and rightly. */
    get title() {
        return {
            general: this.intl.t('pallet.ui.settings.general'),
            numbering: this.intl.t('pallet.ui.settings.numbering'),
            notifications: this.intl.t('pallet.ui.settings.notifications'),
            warehouses: this.intl.t('pallet.ui.settings.warehouses'),
            reservations: this.intl.t('pallet.ui.settings.reservations'),
            counts: this.intl.t('pallet.ui.settings.counts'),
            adjustments: this.intl.t('pallet.ui.settings.adjustments'),
            reorder: this.intl.t('pallet.ui.settings.reorder'),
            catalog: this.intl.t('pallet.ui.settings.catalog'),
            labels: this.intl.t('pallet.ui.settings.labels'),
            scanner: this.intl.t('pallet.ui.settings.scanner'),
            purchasing: this.intl.t('pallet.ui.settings.purchasing'),
            receiving: this.intl.t('pallet.ui.settings.receiving'),
            sales: this.intl.t('pallet.ui.settings.sales'),
            fulfilment: this.intl.t('pallet.ui.settings.packing-and-shipping'),
            extensions: this.intl.t('pallet.ui.settings.extensions'),
        }[this.args.page];
    }

    get isLoading() {
        return !this.page && !this.loadError;
    }

    /** The page as it is drawn: every row with what is typed and whether anything reads it. */
    get view() {
        const { page } = this;
        if (!page) {
            return null;
        }
        const show = (row) => {
            const value = row.key && row.kind !== 'link' ? at(this.draft, row.key) : row.value;
            return {
                ...row,
                id: row.key ?? row.id,
                value: row.kind === 'toggle' ? Boolean(value) : (value ?? (row.kind === 'chips' || row.kind === 'lists' ? [] : '')),
                isUnused: Boolean(row.key) && row.kind !== 'link' && !this.isUsed(row.key),
            };
        };
        return page.sections.map((part) => ({
            ...show(part),
            id: part.id,
            rows: (part.rows ?? []).map(show),
            events: (part.events ?? []).map((event) => {
                const cells = { console: show(event.console), email: show(event.email), to: show(event.to) };
                return { ...event, ...cells, isUnused: cells.console.isUnused && cells.email.isUnused };
            }),
        }));
    }

    get isExtensions() {
        return this.args.page === 'extensions' && Boolean(this.page);
    }

    /** What other extensions keep with Pallet's settings (`Extensions::SETTINGS`), as it is stored. */
    get extensionSections() {
        const say = (value) => {
            if (typeof value === 'boolean') {
                return value ? this.intl.t('pallet.ui.settings.on') : this.intl.t('pallet.ui.settings.off');
            }
            if (value === null || value === undefined || value === '') {
                return '—';
            }
            return typeof value === 'object' ? this.intl.t('pallet.ui.settings.count-kept', { count: Object.keys(value).length }) : String(value);
        };
        return Object.entries(this.body?.settings ?? {})
            .filter(([id, values]) => !OWN.includes(id) && values && typeof values === 'object')
            .map(([id, values]) => ({ id, title: this.f.label(id), rows: Object.entries(values).map(([key, value]) => ({ key, name: this.f.label(key), text: say(value) })) }));
    }

    /** What an extension's own settings component gets as `@with`. */
    get forExtensions() {
        return { settings: this.body?.settings, canEdit: Boolean(this.body?.can_edit), refusal: this.refusal, reload: this.refresh };
    }

    get openHolds() {
        return this.body?.counts?.open_holds_without_expiry ?? 0;
    }

    /* ── Typing ─────────────────────────────────────────────────────────── */

    /** Another page of the settings: what the last one was refused for is not about this one. */
    pageChanged = () => {
        this.error = null;
        this.adding = {};
    };

    type = (row, event) => this.write(row.key, event.target.value);
    setValue = (row, value) => this.write(row.key, value);

    typeNew = (row, event) => (this.adding = { ...this.adding, [row.key]: event.target.value });
    /** Enter adds through the button, whose click the unsaved-changes bar counts. */
    enterNew = (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            event.target.parentElement.querySelector('button')?.click();
        }
    };
    addChip = (row) => {
        const text = String(this.adding[row.key] ?? '').trim();
        if (text) {
            this.write(row.key, [...new Set([...(at(this.draft, row.key) ?? []), text])]);
            this.adding = { ...this.adding, [row.key]: '' };
        }
    };
    dropChip = (row, index) =>
        this.write(
            row.key,
            (at(this.draft, row.key) ?? []).filter((_, place) => place !== index)
        );

    addList = (part) => this.write(part.key, [...(at(this.draft, part.key) ?? []), { name: '', discount: 0 }]);
    dropList = (part, index) =>
        this.write(
            part.key,
            (at(this.draft, part.key) ?? []).filter((_, place) => place !== index)
        );
    typeList = (part, index, field, event) =>
        this.write(
            part.key,
            (at(this.draft, part.key) ?? []).map((list, place) => (place === index ? { ...list, [field]: event.target.value } : list))
        );

    /* ── What opens elsewhere ───────────────────────────────────────────── */

    changeDefault = () => makeDefaultWarehouse(this.flow, {}, { onClose: () => !this.isDestroying && this.refresh() });

    openProgramme = async () => {
        const programme = await this.act('open', () => this.api.get('counts/programme'));
        if (programme && !this.isDestroying) {
            this.flow.sheet(
                'cycle-count/programme',
                { programme },
                { width: 640, label: this.intl.t('pallet.ui.settings.count-programme'), onClose: () => !this.isDestroying && this.refresh() }
            );
        }
    };

    applyExpiry = async () => {
        const hours = this.body.settings.reservations.hold_expiry_hours;
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.settings.give-open-holds-this-expiry'),
            body: this.intl.t('pallet.ui.settings.count-open-holds-without-an-expiry', { count: this.openHolds, hours }),
            accept: this.intl.t('pallet.ui.settings.set-the-expiry'),
            icon: 'clock',
        });
        if (isSure && (await this.act('apply', () => this.api.post('settings/apply-hold-expiry')))) {
            this.api.changed('reservations', 'settings');
            this.flow.toast({ text: this.intl.t('pallet.ui.settings.the-open-holds-now-expire') });
        }
    };

    /* ── Saving ─────────────────────────────────────────────────────────── */

    get changedRows() {
        return this.page ? this.rowsOf(this.page).filter(this.isChanged) : [];
    }

    /** Outside the canvas nothing draws the unsaved-changes bar, so the page shows its own. */
    get hasOwnBar() {
        return !this.shell.isCanvas && this.changedRows.length > 0;
    }

    /** Saves what changed on this page, and only that. A refusal is thrown on, so the bar keeps the changes. */
    save = async () => {
        const rows = this.changedRows;
        const empty = rows.find((row) => !row.isNullable && (row.kind === 'number' || row.isRequired) && this.clean(row, at(this.draft, row.key)) === null);
        if (empty) {
            this.error = this.intl.t('pallet.ui.settings.name-cannot-be-empty', { name: empty.label });
            throw new Error(this.error);
        }
        if (!rows.length) {
            return;
        }
        let settings = {};
        rows.forEach((row) => (settings = withValue(settings, row.key, this.clean(row, at(this.draft, row.key)))));
        const body = await this.act('save', () => this.api.put('settings', { settings }));
        if (!body || body === true) {
            throw new Error(this.error ?? 'not saved');
        }
        this.take(
            body,
            rows.map((row) => row.key)
        );
        setHomeCurrency(body.settings.general.currency);
        this.api.changed('settings');
        this.flow.toast({ text: this.intl.t('pallet.ui.settings.name-settings-saved', { name: this.title }) });
    };

    saveHere = (event) => {
        event?.preventDefault();
        return this.save().catch(() => null);
    };

    discard = () => {
        this.error = null;
        this.adding = {};
        this.take(
            this.body,
            this.rowsOf(this.page).map((row) => row.key)
        );
    };
}
