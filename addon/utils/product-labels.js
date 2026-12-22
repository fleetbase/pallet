/** Product label sizes in millimetres, by the id kept on a product, a category and in the settings. `this` carries `intl`. */
export function labelTemplates() {
    return [
        { id: '100x50', name: this.intl.t('pallet.ui.productflows.shelf-label-100-50'), width: 100, height: 50 },
        { id: '50x25', name: this.intl.t('pallet.ui.productflows.item-label-50-25'), width: 50, height: 25 },
        { id: '70x40', name: this.intl.t('pallet.ui.productflows.carton-label-70-40'), width: 70, height: 40 },
        { id: '100x150', name: this.intl.t('pallet.ui.productflows.pallet-label-100-150'), width: 100, height: 150 },
    ];
}

/** Bars as widths in modules, starting with a bar: the patterns of Code 128 set B and C, then the stop. */
const CODE128 =
    '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112'.split(
        ' '
    );

/** The digit an EAN-8, UPC-A, EAN-13 or ITF-14 code must end in, or null for anything else. */
export function checkDigit(code) {
    const digits = String(code ?? '').trim();
    if (!/^(\d{8}|\d{12,14})$/.test(digits)) {
        return null;
    }

    const sum = [...digits.slice(0, -1)].reverse().reduce((total, digit, index) => total + Number(digit) * (index % 2 ? 1 : 3), 0);
    return String((10 - (sum % 10)) % 10);
}

/** What a barcode is called: EAN-13, UPC-A, EAN-8, ITF-14, else Code 128. */
export function symbology(code) {
    const digits = String(code ?? '').trim();
    return checkDigit(digits) === digits.slice(-1) ? ({ 8: 'EAN-8', 12: 'UPC-A', 13: 'EAN-13', 14: 'ITF-14' }[digits.length] ?? 'Code 128') : 'Code 128';
}

function code128(text) {
    const isNumeric = /^(\d\d){2,}$/.test(text);
    const codes = isNumeric ? text.match(/\d\d/g).map(Number) : [...text].map((character) => character.charCodeAt(0) - 32);
    const start = isNumeric ? 105 : 104;
    const sum = codes.reduce((total, code, index) => total + code * (index + 1), start) % 103;
    return [start, ...codes, sum, 106]
        .map((code) => CODE128[code])
        .join('')
        .split('')
        .map(Number);
}

const LEFT = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];
const flip = (bits) => [...bits].map((bit) => (bit === '1' ? '0' : '1')).join('');

function ean13(code) {
    const [first, ...digits] = code;
    const left = digits.slice(0, 6).map((digit, index) => (PARITY[first][index] === 'L' ? LEFT[digit] : [...flip(LEFT[digit])].reverse().join('')));
    const right = digits.slice(6).map((digit) => flip(LEFT[digit]));
    return (`101${left.join('')}01010${right.join('')}101`.match(/1+|0+/g) ?? []).map((run) => run.length);
}

/**
 * The bars of a code as rectangles in modules: `{ width, bars: [{ x, w }], kind }`, or null when it cannot be drawn
 * (Code 128 holds letters, digits and signs of plain ASCII).
 */
export function barcodeBars(value) {
    const code = String(value ?? '').trim();
    if (!code || /[^ -~]/.test(code)) {
        return null;
    }

    const kind = symbology(code);
    const isRetail = kind === 'EAN-13' || kind === 'UPC-A';
    let x = 0;
    const bars = [];
    (isRetail ? ean13(code.padStart(13, '0')) : code128(code)).forEach((w, index) => {
        if (index % 2 === 0) {
            bars.push({ x, w });
        }
        x += w;
    });
    return { width: x, bars, kind: isRetail ? kind : 'Code 128' };
}

const escape = (text) => String(text ?? '').replace(/[&<>"']/g, (sign) => `&#${sign.charCodeAt(0)};`);

/**
 * One label drawn to size, as SVG text with every value escaped. `label`: `{ name, sku, barcode, lot, expires, price,
 * location }`, each left out when it is not to be printed.
 */
export function labelSvg({ width, height }, label) {
    const isTall = height > width;
    const unit = isTall ? width / 60 : Math.min(height / 50, width / 80);
    const pad = 4 * unit;
    const room = width - pad * 2;
    const fit = (text, size, share = 0.56) => {
        const most = Math.max(4, Math.floor(room / (size * share)));
        return text.length > most ? `${text.slice(0, most - 1)}…` : text;
    };
    const parts = [];
    let y = pad;
    const write = (text, size, style, share) => {
        y += size;
        parts.push(`<text x="${pad}" y="${y}" font-size="${size}" ${style}>${escape(fit(text, size, share))}</text>`);
        y += size * 0.35;
    };
    if (label.name) {
        write(label.name, 4.8 * unit, 'font-weight="700"');
    }
    [
        [label.sku, label.lot && `Lot ${label.lot}`],
        [label.expires && `Exp ${label.expires}`, label.location, label.price],
    ].forEach((row) => {
        const text = row.filter(Boolean).join(' · ');
        if (text) {
            write(text, 3.6 * unit, 'font-family="ui-monospace,Menlo,Consolas,monospace"', 0.62);
        }
    });

    const code = label.barcode ? barcodeBars(label.barcode) : null;
    if (code) {
        const foot = 3.4 * unit;
        const top = y + 2 * unit;
        const bottom = height - pad - foot - unit;
        const module = Math.min(room / code.width, 0.6 * unit);
        const tall = Math.max(4 * unit, Math.min(bottom - top, isTall ? 45 * unit : 18 * unit));
        const from = bottom - tall;
        parts.push(
            `<g fill="#000">${code.bars.map((bar) => `<rect x="${(pad + bar.x * module).toFixed(3)}" y="${from.toFixed(3)}" width="${(bar.w * module).toFixed(3)}" height="${tall.toFixed(3)}"/>`).join('')}</g>`
        );
        const base = `y="${height - pad}" font-size="${foot}" font-family="ui-monospace,Menlo,Consolas,monospace"`;
        parts.push(`<text x="${pad}" ${base}>${escape(label.barcode)}</text><text x="${width - pad}" ${base} text-anchor="end">${code.kind}</text>`);
    }
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" fill="#000" font-family="Inter,Helvetica,Arial,sans-serif">${parts.join('')}</svg>`;
}

/**
 * Prints labels from the browser, one to a page of the label's own size. `labels`: `[{ svg, copies }]`. Resolves once
 * the print dialog has closed; the browser does not say whether the paper came out.
 */
export function printLabels({ width, height }, labels) {
    const pages = labels.flatMap(({ svg, copies }) => Array.from({ length: copies }, () => `<div>${svg}</div>`)).join('');
    const frame = Object.assign(document.createElement('iframe'), { title: 'Labels' });
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
    document.body.append(frame);
    const page = frame.contentDocument;
    page.open();
    page.write(
        `<!doctype html><title>Labels</title><style>@page{size:${width}mm ${height}mm;margin:0}body{margin:0;background:#fff}div{width:${width}mm;height:${height}mm;overflow:hidden;break-after:page}div:last-child{break-after:auto}svg{display:block;width:100%;height:100%}</style>${pages}`
    );
    page.close();
    return new Promise((resolve) => {
        const done = () => setTimeout(() => resolve(frame.remove()), 200);
        frame.contentWindow.addEventListener('afterprint', done, { once: true });
        requestAnimationFrame(() => {
            frame.contentWindow.focus();
            frame.contentWindow.print();
        });
    });
}
