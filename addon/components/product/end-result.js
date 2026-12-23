import PkComponent, { tracked } from '../../utils/pk-component';

/** What deleting many did: each product checked on its own, the refused ones with the reason and Archive as the way on. */
export default class ProductEndResultComponent extends PkComponent {
    @tracked archived = null;

    get result() {
        return this.args.args.result;
    }

    get rows() {
        const kept = this.result.rows.filter((row) => row.outcome !== 'changed').map((row) => ({ ...row, isRefused: true }));
        return [...kept, ...this.result.rows.filter((row) => row.outcome === 'changed')];
    }

    get refused() {
        return this.rows.filter((row) => row.isRefused);
    }

    get deleted() {
        return this.rows.length - this.refused.length;
    }

    get title() {
        return this.intl.t('pallet.ui.productflows.deleted-count-of-total-products', { count: this.deleted, total: this.rows.length });
    }

    get archiveLabel() {
        return this.refused.length === 1
            ? this.intl.t('pallet.ui.productflows.archive-sku-instead', { sku: this.refused[0].sku ?? this.refused[0].name })
            : this.intl.t('pallet.ui.productflows.archive-those-count-instead', { count: this.refused.length });
    }

    archive = async () => {
        const result = await this.act('archive', () => this.api.post('products/bulk/end', { ids: this.refused.map((row) => row.uuid), action: 'archive' }));
        if (result) {
            this.archived = result;
            this.api.changed('products', 'categories');
        }
    };

    get archiveNote() {
        const { rows } = this.archived;
        const kept = rows.filter((row) => row.outcome !== 'changed');
        const done = this.intl.t('pallet.ui.productflows.archived-count-products', { count: rows.length - kept.length });
        return [rows.length > kept.length && done, ...kept.map((row) => `${row.name}: ${row.reason}`)].filter(Boolean).join(' ');
    }

    seeDeleted = () => {
        this.args.close();
        this.flow.dialog('product/deleted', {}, { width: 720, label: this.intl.t('pallet.ui.productflows.deleted-products') });
    };

    download = () => {
        const cell = (value) =>
            `"${String(value ?? '')
                .replace(/^([=+\-@])/, "'$1")
                .replaceAll('"', '""')}"`;
        const rows = [
            [
                this.intl.t('pallet.ui.productflows.product'),
                this.intl.t('pallet.ui.productflows.sku'),
                this.intl.t('pallet.ui.productflows.result'),
                this.intl.t('pallet.ui.productflows.why'),
            ],
            ...this.rows.map((row) => [row.name, row.sku, row.isRefused ? this.intl.t('pallet.ui.productflows.refused') : this.intl.t('pallet.ui.productflows.deleted'), row.reason]),
        ];
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([rows.map((row) => row.map(cell).join(',')).join('\r\n')], { type: 'text/csv' }));
        link.download = 'deleted-products.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };
}
