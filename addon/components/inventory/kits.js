import PkListBase from '../../utils/pk-list';
import { withStock } from '../../utils/pk-stock';

const TONES = { draft: 'pk-neu', picked: 'pk-info', built: 'pk-ok', broken: 'pk-warn' };

/** Kits built from their components and broken back into them, each a document of its own. */
export default class InventoryKitsComponent extends withStock(PkListBase) {
    key = 'kits';
    endpoint = 'kit-builds';
    topics = ['kits', 'stock'];

    async loadCounts() {
        this.read('counts', () => this.api.get('kit-builds/counts'));
    }

    get tabs() {
        const { counts } = this;
        return [
            { id: 'all', label: this.intl.t('pallet.ui.kits.all'), count: counts.all },
            { id: 'open', label: this.intl.t('pallet.ui.kits.to-build'), count: counts.open },
            { id: 'built', label: this.intl.t('pallet.ui.kits.built'), count: counts.built },
            { id: 'broken', label: this.intl.t('pallet.ui.kits.broken'), count: counts.broken },
        ];
    }

    stateText = (row) =>
        ({
            draft: this.intl.t('pallet.ui.kits.draft'),
            picked: this.intl.t('pallet.ui.kits.picked'),
            built: this.intl.t('pallet.ui.kits.built'),
            broken: this.intl.t('pallet.ui.kits.broken'),
        })[row.state];

    get columns() {
        const text =
            (key, more = {}) =>
            (row) => ({ text: row[key] || '—', muted: !row[key], ...more });
        return [
            { id: 'number', label: this.intl.t('pallet.ui.kits.number'), cell: (row) => ({ text: row.number, mono: true, strong: true }) },
            { id: 'kit', label: this.intl.t('pallet.ui.kits.kit'), cell: text('kit') },
            { id: 'sku', label: this.intl.t('pallet.ui.kits.sku'), cell: text('sku', { mono: true }) },
            { id: 'warehouse', label: this.intl.t('pallet.ui.kits.warehouse'), cell: text('warehouse') },
            { id: 'location', label: this.intl.t('pallet.ui.kits.location'), cell: text('location', { mono: true }) },
            { id: 'quantity', label: this.intl.t('pallet.ui.kits.kits'), align: 'r', cell: (row) => ({ text: this.f.signed(row.kind === 'break' ? -row.quantity : row.quantity) }) },
            { id: 'cost', label: this.intl.t('pallet.ui.kits.unit-cost'), align: 'r', cell: (row) => ({ text: this.f.money(row.unit_cost, row.currency), muted: row.unit_cost === null }) },
            { id: 'by', label: this.intl.t('pallet.ui.kits.by'), cell: text('by') },
            { id: 'at', label: this.intl.t('pallet.ui.kits.when'), cell: (row) => ({ text: this.f.when(row.at) }) },
            { id: 'status', label: this.intl.t('pallet.ui.kits.status'), cell: (row) => ({ text: this.stateText(row), tone: TONES[row.state], dot: true }) },
        ];
    }

    open(row) {
        this.state.open = row.public_id;
    }

    openKit = (row) => this.openRoute('catalog.products.index.details', row.kit_id);

    make = (kind) =>
        this.flow.sheet(
            'inventory/kit-editor',
            { kind },
            {
                width: 780,
                label: kind === 'break' ? this.intl.t('pallet.ui.kits.break-kits') : this.intl.t('pallet.ui.kits.build-kits'),
                onClose: (build) => build && (this.state.open = build.public_id),
            }
        );
}
