import PkComponent from '../../utils/pk-component';
import { barcodeBars } from '../../utils/product-labels';

const WIDE = 0.64; // how wide a letter of the label's type is, against its height

/**
 * One label or sign drawn in millimetres, the same on screen and on paper. `@item` is
 * `{ top, corner, code, sub, value, qr, lines, foot }`, `@width` and `@height` the paper.
 */
export default class WarehouseLabelComponent extends PkComponent {
    get width() {
        return this.args.width;
    }

    get height() {
        return this.args.height;
    }

    get box() {
        return `0 0 ${this.width} ${this.height}`;
    }

    get pad() {
        return Math.max(2, Math.min(this.width, this.height) * 0.06);
    }

    get small() {
        return Math.max(2.2, Math.min(5, this.height * 0.075)) * (this.width > 200 ? 2.2 : 1);
    }

    /** The code as large as the paper lets it be. */
    get big() {
        const { code } = this.args.item;
        const room = this.width - 2 * this.pad - (this.qr ? this.qr.side + this.pad : 0);
        return Math.min(room / (Math.max(4, code.length) * WIDE), this.height * (this.bars ? 0.34 : 0.4));
    }

    /** The line above the code, cut so it never runs into the corner's words. */
    get lead() {
        const { top, corner } = this.args.item;
        const room = Math.floor((this.width - 2 * this.pad) / (this.small * 0.56)) - (corner ? corner.length * 1.15 + 2 : 0);
        return top && top.length > room ? `${top.slice(0, Math.max(1, Math.floor(room) - 1)).trimEnd()}…` : top;
    }

    get middle() {
        const { lines } = this.args.item;
        return lines ? this.pad + this.small * 2 + this.big * 0.8 : this.bars ? this.height * 0.52 : this.height * 0.62;
    }

    get top() {
        return this.pad + this.small;
    }

    get right() {
        return this.width - this.pad;
    }

    get bottom() {
        return this.height - this.pad;
    }

    get underneath() {
        return this.middle + this.small * 1.9;
    }

    get lines() {
        return (this.args.item.lines ?? []).map((text, index) => ({ text, y: this.middle + this.small * (2.2 + index * 1.7) }));
    }

    get bars() {
        const drawn = this.args.item.value ? barcodeBars(this.args.item.value) : null;
        if (!drawn) {
            return null;
        }
        const room = this.width - 2 * this.pad;
        const step = Math.min(room / drawn.width, 0.5);
        const tall = this.height * 0.24;
        return { y: this.height - this.pad - tall, tall, parts: drawn.bars.map((bar) => ({ x: this.pad + bar.x * step, width: bar.w * step })) };
    }

    /** `@item.qr` is the rows of the code, each a string of 0 and 1. */
    get qr() {
        const { qr } = this.args.item;
        if (!qr) {
            return null;
        }
        const side = this.height * 0.3;
        const step = side / qr.length;
        const x = this.right - side;
        const y = this.top + this.small * 0.6;
        return { side, step: step * 1.02, dots: qr.flatMap((row, down) => [...row].flatMap((bit, along) => (bit === '1' ? [{ x: x + along * step, y: y + down * step }] : []))) };
    }
}
