import PkComponent, { tracked } from '../utils/pk-component';

/** What a change to many did: how many changed, and each one that did not with the reason. */
export default class PkBulkResultComponent extends PkComponent {
    @tracked undone = null;

    finishedAt = new Date();

    get result() {
        return this.args.args.result;
    }

    get summary() {
        return this.result.summary;
    }

    get total() {
        return this.result.rows.length;
    }

    get others() {
        return this.result.rows.filter((row) => row.outcome !== 'changed');
    }

    get isClean() {
        return !this.others.length;
    }

    /** Names in the report as a spreadsheet reads them: quoted, and never starting a formula. */
    download = () => {
        const cell = (value) =>
            `"${String(value ?? '')
                .replace(/^([=+\-@])/, "'$1")
                .replaceAll('"', '""')}"`;
        const rows = [['Product', 'SKU', 'Result', 'Why'], ...this.result.rows.map((row) => [row.name, row.sku, row.outcome, row.reason])];
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([rows.map((row) => row.map(cell).join(',')).join('\r\n')], { type: 'text/csv' }));
        link.download = 'report.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    undo = async () => {
        const undone = await this.act('undo', () => this.api.post(`change-sets/${this.result.change_set.id}/undo`));
        if (undone) {
            this.undone = undone;
            this.api.changed(...(this.args.args.topics ?? []));
        }
    };
}
