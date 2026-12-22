import { barcodeBars, printLabels } from './product-labels';

const A4 = { width: 210, height: 297 };
const SIDE = 14;
const ROW = 7;

const safe = (text) => String(text ?? '').replace(/[&<>"']/g, (sign) => `&#${sign.charCodeAt(0)};`);
const cut = (text, width, size, isMono) => {
    const value = String(text ?? '');
    const most = Math.max(3, Math.floor(width / (size * (isMono ? 0.62 : 0.54))));
    return value.length > most ? `${value.slice(0, most - 1)}…` : value;
};
const word = (x, y, size, text, more = '') => `<text x="${x}" y="${y}" font-size="${size}" ${more}>${safe(text)}</text>`;

/** A barcode as rectangles, `width` wide at most, with its code under it. */
export function bars(code, { x, y, width, height, isRight = false, hasText = true }) {
    const drawn = barcodeBars(code);
    if (!drawn) {
        return '';
    }
    const unit = Math.min(width / drawn.width, 0.5);
    const from = isRight ? x + width - drawn.width * unit : x;
    return `<g fill="#000">${drawn.bars.map((bar) => `<rect x="${(from + bar.x * unit).toFixed(3)}" y="${y}" width="${(bar.w * unit).toFixed(3)}" height="${height}"/>`).join('')}</g>${hasText ? word(from, y + height + 3.4, 2.9, code, 'font-family="ui-monospace,Menlo,monospace"') : ''}`;
}

const sheet = ({ width, height }, parts) =>
    `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" fill="#0f172a" font-family="Inter,Helvetica,Arial,sans-serif"><rect width="${width}" height="${height}" fill="#fff"/>${parts.join('')}</svg>`;

/**
 * A paper with a head and a table, over as many A4 pages as it needs.
 *
 * @param {{ kind, title, code, company, facts: string[], blocks: { label, lines: string[] }[], columns: { label, width, right, mono, box }[], rows: string[][], foot: string[] }} paper
 * @returns {string[]} one SVG for each page
 */
export function paperPages({ kind, title, code, company, facts = [], blocks = [], columns, rows, foot = [] }) {
    const blockHeight = blocks.length ? 8 + Math.max(...blocks.map((block) => block.lines.length)) * 4.8 : 0;
    const top = 48 + blockHeight;
    const room = Math.floor((A4.height - top - 30 - foot.length * 5) / ROW);
    const pages = Math.max(1, Math.ceil(rows.length / room));
    const wide = columns.reduce((sum, column) => sum + column.width, 0);
    const scale = (A4.width - SIDE * 2) / wide;
    let at = SIDE;
    const placed = columns.map((column) => {
        const spot = { ...column, x: at, width: column.width * scale };
        at += spot.width;
        return spot;
    });

    return Array.from({ length: pages }, (_, page) => {
        const parts = [
            word(SIDE, 20, 3.2, [company, kind].filter(Boolean).join(' · '), 'fill="#526077"'),
            word(SIDE, 28, 6.4, title, 'font-weight="700"'),
            word(SIDE, 34.5, 3.3, cut(facts.filter(Boolean).join(' · '), 120, 3.3), 'fill="#526077"'),
            code ? bars(code, { x: 126, y: 14, width: 70, height: 13, isRight: true }) : '',
        ];
        blocks.forEach((block, index) => {
            const x = SIDE + index * ((A4.width - SIDE * 2) / blocks.length);
            parts.push(word(x, 44, 2.9, block.label, 'fill="#526077"'));
            block.lines.forEach((line, row) => parts.push(word(x, 49 + row * 4.8, 3.4, cut(line, (A4.width - SIDE * 2) / blocks.length - 4, 3.4), row ? '' : 'font-weight="600"')));
        });
        parts.push(`<rect x="${SIDE}" y="${top - 5.6}" width="${A4.width - SIDE * 2}" height="${ROW + 0.6}" fill="#f1f5f9"/>`);
        placed.forEach((column) =>
            parts.push(
                word(
                    column.right ? column.x + column.width - 2 : column.x + 2,
                    top - 1,
                    2.9,
                    column.label,
                    `fill="#526077" font-weight="600" text-anchor="${column.right ? 'end' : 'start'}"`
                )
            )
        );
        rows.slice(page * room, (page + 1) * room).forEach((row, index) => {
            const y = top + 7 + index * ROW;
            placed.forEach((column, cell) => {
                if (column.box) {
                    parts.push(`<rect x="${column.x + 3}" y="${y - 3.6}" width="4.2" height="4.2" fill="none" stroke="#0f172a" stroke-width="0.3"/>`);
                    return;
                }
                const mono = column.mono ? 'font-family="ui-monospace,Menlo,monospace"' : '';
                parts.push(
                    word(
                        column.right ? column.x + column.width - 2 : column.x + 2,
                        y,
                        3.2,
                        cut(row[cell], column.width - 3, 3.2, column.mono),
                        `${mono} text-anchor="${column.right ? 'end' : 'start'}"`
                    )
                );
            });
            parts.push(`<line x1="${SIDE}" x2="${A4.width - SIDE}" y1="${y + 2.4}" y2="${y + 2.4}" stroke="#e2e8f0" stroke-width="0.25"/>`);
        });
        if (page === pages - 1) {
            foot.forEach((line, index) => parts.push(word(SIDE, A4.height - 22 + (index - foot.length + 1) * 5, 3.3, cut(line, A4.width - SIDE * 2, 3.3))));
        }
        parts.push(word(A4.width - SIDE, A4.height - 12, 2.8, `${page + 1} / ${pages}`, 'fill="#526077" text-anchor="end"'));
        return sheet(A4, parts);
    });
}

export const printPages = (pages, size = A4) =>
    printLabels(
        size,
        pages.map((svg) => ({ svg, copies: 1 }))
    );

export const printPaper = (paper) => printPages(paperPages(paper));

export const CARTON_LABEL = { width: 150, height: 100 };

/** A carton's label: who it goes to, which carton of how many, and the code the next scanner reads. */
export function cartonLabel({ from, to = [], number, of, code, order, weight, note }) {
    const { width } = CARTON_LABEL;
    return sheet(CARTON_LABEL, [
        word(8, 12, 3.4, from, 'fill="#526077"'),
        word(width - 8, 12, 5.4, of ? `${number} / ${of}` : number, 'font-weight="700" text-anchor="end"'),
        `<line x1="8" x2="${width - 8}" y1="17" y2="17" stroke="#0f172a" stroke-width="0.5"/>`,
        ...to.slice(0, 5).map((line, index) => word(8, 27 + index * 7.4, index ? 4.6 : 6.4, cut(line, width - 16, index ? 4.6 : 6.4), index ? '' : 'font-weight="700"')),
        word(8, 66, 3.8, [order, weight, note].filter(Boolean).join(' · ')),
        bars(code, { x: 8, y: 70, width: width - 16, height: 18 }),
    ]);
}
