import PkComponent, { tracked } from '../utils/pk-component';

/**
 * A field a scanner types into. `@onFound(found, code)` gets what the code is (`{ kind, record }`); it may give back
 * `{ text, tone }` to show at the right. `@warehouse` is where the scanning happens, `@label` what to scan.
 */
export default class PkScanComponent extends PkComponent {
    @tracked code = '';
    @tracked last = null;
    @tracked answer = null;

    type = (event) => {
        this.code = event.target.value;
    };

    read = async (event) => {
        event.preventDefault();
        const code = this.code.trim();
        if (!code) {
            return;
        }
        this.code = '';
        this.last = code;
        this.answer = null;
        const found = await this.act('scan', () => this.api.get('scan', { code, warehouse: this.args.warehouse }));
        if (!found || this.isDestroying) {
            return;
        }
        this.answer = found.kind ? ((await this.args.onFound(found, code)) ?? null) : { text: found.message, tone: 'pk-crit' };
    };
}
