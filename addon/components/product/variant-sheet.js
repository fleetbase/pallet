import PkComponent, { tracked } from '../../utils/pk-component';
import { registerDestructor } from '@ember/destroyable';

const EDITABLE = ['sku', 'barcode', 'unit_cost', 'unit_price', 'sale_price', 'weight'];
const MONEY = ['unit_cost', 'unit_price', 'sale_price'];
const MOVES = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] };

/**
 * The variant matrix as a spreadsheet: arrow keys, typing, paste, fill down, undo. Nothing is saved until the review,
 * which reads what it shows from here (`changes`, `problems`, `lifts`) and calls `save`.
 */
export default class ProductVariantSheetComponent extends PkComponent {
    /** What was typed, by `uuid:field`, as text. */
    @tracked edits = {};
    @tracked history = [];
    @tracked at = { row: 0, col: 0 };
    /** The last row of the selection, which starts at `at` and runs down one column. */
    @tracked to = 0;
    @tracked typing = null;
    @tracked checked = [];
    @tracked problems = [];
    @tracked note = null;
    lastCheck = null;
    #timer = null;

    constructor() {
        super(...arguments);
        this.at = { row: 0, col: this.columns.findIndex((column) => column.isEditable) };
        registerDestructor(this, () => {
            clearTimeout(this.#timer);
            this.endDrag();
        });
    }

    get product() {
        return this.args.doc.record;
    }

    get columns() {
        return this.args.columns.map((column) => ({ ...column, isEditable: EDITABLE.includes(column.id) }));
    }

    get flat() {
        return this.args.groups.flatMap((group) => group.rows);
    }

    get span() {
        return this.columns.length + 3;
    }

    /* ── Cells ──────────────────────────────────────────────────────────── */

    /** What a variant has of its own, as the text a cell edits. */
    ownText(variant, field) {
        const value = variant[field];
        if (value === null || value === undefined) {
            return '';
        }
        return MONEY.includes(field) ? this.f.toMajor(value, this.product.currency) : String(value);
    }

    textAt(row, col) {
        const variant = this.flat[row];
        const field = this.columns[col]?.id;
        return this.edits[`${variant?.uuid}:${field}`] ?? (variant ? this.ownText(variant, field) : '');
    }

    get groups() {
        const { at, to, columns, checked, product } = this;
        const bad = new Map(this.problems.map((problem) => [`${problem.uuid}:${problem.field}`, problem.message]));
        let index = -1;
        return this.args.groups.map((group) => ({
            ...group,
            rows: group.rows.map((variant) => {
                index += 1;
                const row = index;
                return {
                    uuid: variant.uuid,
                    name: variant.name,
                    photo_url: variant.photo_url,
                    index: row,
                    isChecked: checked.includes(variant.uuid),
                    cells: columns.map((column, col) => {
                        const { id } = column;
                        if (!column.isEditable) {
                            return { ...variant.cells[id], id, col, isNumber: column.isNumber };
                        }

                        const key = `${variant.uuid}:${id}`;
                        const own = this.ownText(variant, id);
                        const text = this.edits[key] ?? own;
                        const isChanged = this.edits[key] !== undefined && this.edits[key] !== own;
                        const fallback = MONEY.includes(id) ? this.f.toMajor(product[id], product.currency) : id === 'weight' ? this.f.text(product.weight, '') : '';
                        const isActive = at.row === row && at.col === col;
                        return {
                            id,
                            col,
                            isNumber: column.isNumber,
                            isMono: id === 'sku' || id === 'barcode',
                            isEditable: true,
                            isActive,
                            isTyping: isActive && this.typing !== null,
                            isInherited: text === '' && fallback !== '',
                            text: text || fallback || '—',
                            title:
                                bad.get(key) ??
                                (isChanged
                                    ? this.intl.t('pallet.ui.variants.was-value', {
                                          value: own || (fallback ? this.intl.t('pallet.ui.variants.inherited-value', { value: fallback }) : this.intl.t('pallet.ui.variants.empty')),
                                      })
                                    : text),
                            tone: [bad.has(key) ? 'pk-bad' : isChanged ? 'pk-chg' : '', isActive ? 'pk-act' : '', at.col === col && row > at.row && row <= to ? 'pk-fill' : '']
                                .filter(Boolean)
                                .join(' '),
                        };
                    }),
                };
            }),
        }));
    }

    /* ── What has changed ───────────────────────────────────────────────── */

    /** The rows as the server takes them: only what changed; an emptied cell inherits again. */
    get rows() {
        return this.flat
            .map((variant) => {
                const fields = EDITABLE.filter((field) => this.edits[`${variant.uuid}:${field}`] !== undefined && this.edits[`${variant.uuid}:${field}`] !== this.ownText(variant, field));
                return fields.length ? { uuid: variant.uuid, ...Object.fromEntries(fields.map((field) => [field, this.valueOf(field, this.edits[`${variant.uuid}:${field}`])])) } : null;
            })
            .filter(Boolean);
    }

    valueOf(field, text) {
        const trimmed = text.trim();
        if (trimmed === '') {
            return null;
        }
        if (MONEY.includes(field)) {
            return this.f.toMinor(trimmed, this.product.currency) ?? trimmed;
        }
        return field === 'weight' && !Number.isNaN(Number(trimmed)) ? Number(trimmed) : trimmed;
    }

    get changes() {
        const labels = Object.fromEntries(this.columns.map((column) => [column.id, column.label]));
        const bad = new Map(this.problems.map((problem) => [`${problem.uuid}:${problem.field}`, problem]));
        return this.rows.flatMap(({ uuid, ...fields }) => {
            const variant = this.flat.find((row) => row.uuid === uuid);
            return Object.keys(fields).map((field) => {
                const own = this.ownText(variant, field);
                const fallback = MONEY.includes(field) ? this.f.toMajor(this.product[field], this.product.currency) : '';
                return {
                    key: `${uuid}:${field}`,
                    uuid,
                    field,
                    variant: variant.name,
                    label: labels[field],
                    from: own || (fallback ? this.intl.t('pallet.ui.variants.inherited-value', { value: fallback }) : '—'),
                    to: this.edits[`${uuid}:${field}`].trim() || (fallback ? this.intl.t('pallet.ui.variants.inherited-value', { value: fallback }) : '—'),
                    isMono: field === 'sku' || field === 'barcode',
                    problem: bad.get(`${uuid}:${field}`) ?? null,
                };
            });
        });
    }

    /** Prices and costs that every variant now agrees on: the product can hold those instead. */
    get lifts() {
        const { flat } = this;
        const names = { unit_price: this.intl.t('pallet.ui.variants.prices'), unit_cost: this.intl.t('pallet.ui.variants.costs'), sale_price: this.intl.t('pallet.ui.variants.sale-prices') };
        const single = {
            unit_price: this.intl.t('pallet.ui.variants.product-price'),
            unit_cost: this.intl.t('pallet.ui.variants.product-cost'),
            sale_price: this.intl.t('pallet.ui.variants.product-sale-price'),
        };
        const bad = new Set(this.problems.map((problem) => problem.field));
        return MONEY.filter((field) => this.columns.some((column) => column.id === field) && flat.length > 1 && !bad.has(field)).flatMap((field) => {
            const texts = flat.map((variant) => this.valueOf(field, this.edits[`${variant.uuid}:${field}`] ?? this.ownText(variant, field)));
            const [value] = texts;
            const isShared =
                value !== null && texts.every((text) => text === value) && value !== this.product[field] && flat.some((variant) => this.edits[`${variant.uuid}:${field}`] !== undefined);
            return isShared ? [{ field, value, text: this.f.toMajor(value, this.product.currency), names: names[field], single: single[field], count: flat.length }] : [];
        });
    }

    store(edits, note = null) {
        this.history = [...this.history.slice(-49), this.edits];
        this.edits = edits;
        this.note = note;
        this.touched();
    }

    touched() {
        this.args.doc.setUnsaved?.(this.changes.length);
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => !this.isDestroying && this.check(), 350);
    }

    /** Asks the server what would be refused, without saving. */
    async check() {
        const { rows } = this;
        if (!rows.length) {
            this.problems = [];
            return;
        }
        await this.read('lastCheck', async () => {
            const { problems } = await this.api.patch(`products/${this.product.public_id}/variants`, { rows, dry_run: true });
            this.problems = problems.map((problem) => ({ ...problem, uuid: rows[problem.index]?.uuid, variant: this.flat.find((row) => row.uuid === rows[problem.index]?.uuid)?.name }));
        });
    }

    get problemText() {
        const [problem] = this.problems;
        return problem ? this.intl.t('pallet.ui.variants.variant-message', { variant: problem.variant, message: problem.message }) : null;
    }

    undo = () => {
        const before = this.history.at(-1);
        if (before) {
            this.history = this.history.slice(0, -1);
            this.edits = before;
            this.note = null;
            this.touched();
        }
    };

    drop(keys) {
        this.store(Object.fromEntries(Object.entries(this.edits).filter(([key]) => !keys.includes(key))));
    }

    dropBad() {
        this.drop(this.problems.map((problem) => `${problem.uuid}:${problem.field}`));
        this.problems = [];
    }

    fix(problem) {
        this.store({ ...this.edits, [`${problem.uuid}:${problem.field}`]: problem.suggestion });
        return this.check();
    }

    /* ── Moving about ───────────────────────────────────────────────────── */

    setGrid = (element) => {
        this.grid = element;
        element.focus({ preventScroll: true });
    };

    go(row, col, to = null) {
        const isIn = col >= 0 && col < this.columns.length && this.columns[col].isEditable;
        const next = Math.max(0, Math.min(this.flat.length - 1, row));
        this.at = { row: next, col: isIn ? col : this.at.col };
        this.to = to ?? next;
        requestAnimationFrame(() => this.grid?.querySelector('.pk-act')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' }));
    }

    /** The next cell that can be typed in, across the row and then down. */
    along(by) {
        let { row, col } = this.at;
        const { columns, flat } = this;
        do {
            col += by;
            if (col >= columns.length) {
                col = 0;
                row += 1;
            } else if (col < 0) {
                col = columns.length - 1;
                row -= 1;
            }
        } while (row >= 0 && row < flat.length && !columns[col].isEditable);
        if (row >= 0 && row < flat.length) {
            this.go(row, col);
        }
    }

    sideways(by) {
        let col = this.at.col + by;
        while (this.columns[col] && !this.columns[col].isEditable) {
            col += by;
        }
        if (this.columns[col]) {
            this.go(this.at.row, col);
        }
    }

    onKeydown = (event) => {
        if (this.typing !== null || event.target !== this.grid) {
            return;
        }

        const { key, shiftKey } = event;
        const isCommand = event.metaKey || event.ctrlKey;
        const stop = () => {
            event.preventDefault();
            event.stopPropagation();
        };

        if (isCommand) {
            const run = { z: this.undo, d: this.fillDown }[key.toLowerCase()];
            if (run) {
                stop();
                run();
            }
        } else if (MOVES[key]) {
            stop();
            const [down, across] = MOVES[key];
            if (shiftKey && down) {
                this.to = Math.max(this.at.row, Math.min(this.flat.length - 1, this.to + down));
            } else if (across) {
                this.sideways(across);
            } else {
                this.go(this.at.row + down, this.at.col);
            }
        } else if (key === 'Tab') {
            stop();
            this.along(shiftKey ? -1 : 1);
        } else if (key === 'Enter' || key === 'F2') {
            stop();
            this.type(this.textAt(this.at.row, this.at.col));
        } else if (key === 'Delete' || key === 'Backspace') {
            stop();
            this.write(this.range.map((row) => [row, this.at.col, '']));
        } else if (key.length === 1 && !event.altKey) {
            stop();
            this.type(key);
        }
    };

    type(text) {
        if (this.columns[this.at.col]?.isEditable) {
            this.to = this.at.row;
            this.typing = text;
        }
    }

    onTyping = (event) => {
        this.typing = event.target.value;
    };

    startTyping = (element) => {
        element.focus({ preventScroll: true });
        element.setSelectionRange?.(element.value.length, element.value.length);
    };

    onTypingKey = (event) => {
        const { key, shiftKey } = event;
        if (!['Enter', 'Tab', 'Escape'].includes(key)) {
            event.stopPropagation();
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        if (key === 'Escape') {
            this.typing = null;
        } else {
            this.commit();
            if (key === 'Tab') {
                this.along(shiftKey ? -1 : 1);
            } else {
                this.go(this.at.row + (shiftKey ? -1 : 1), this.at.col);
            }
        }
        this.grid.focus({ preventScroll: true });
    };

    commit = () => {
        const { typing } = this;
        if (typing === null) {
            return;
        }
        this.typing = null;
        if (typing !== this.textAt(this.at.row, this.at.col)) {
            this.write([[this.at.row, this.at.col, typing]]);
        }
    };

    get range() {
        const { at, to } = this;
        return Array.from({ length: Math.max(1, to - at.row + 1) }, (_, index) => at.row + index);
    }

    /** Puts text in cells, `[row, column, text]`, as one step that Undo takes back. */
    write(cells, note) {
        const edits = { ...this.edits };
        cells.forEach(([row, col, text]) => {
            const variant = this.flat[row];
            const column = this.columns[col];
            if (variant && column?.isEditable) {
                const value = String(text).trim();
                const key = `${variant.uuid}:${column.id}`;
                if (value === this.ownText(variant, column.id)) {
                    delete edits[key];
                } else {
                    edits[key] = value;
                }
            }
        });
        this.store(edits, note);
    }

    press = (row, cell, event) => {
        if (!cell.isEditable || cell.isTyping || event.button !== 0) {
            return;
        }
        event.preventDefault();
        this.commit();
        this.grid.focus({ preventScroll: true });
        if (event.shiftKey && cell.col === this.at.col && row.index >= this.at.row) {
            this.to = row.index;
            return;
        }
        this.go(row.index, cell.col);
        this.startDrag('select');
    };

    open = (row, cell) => {
        if (cell.isEditable) {
            this.go(row.index, cell.col);
            this.type(this.textAt(row.index, cell.col));
        }
    };

    /* ── Filling and pasting ────────────────────────────────────────────── */

    grabCorner = (event) => {
        event.preventDefault();
        event.stopPropagation();
        this.startDrag('fill');
    };

    startDrag(kind) {
        this.endDrag();
        this.drag = kind;
        window.addEventListener('pointermove', this.onDrag);
        window.addEventListener('pointerup', this.onDrop);
    }

    endDrag() {
        this.drag = null;
        window.removeEventListener('pointermove', this.onDrag);
        window.removeEventListener('pointerup', this.onDrop);
    }

    onDrag = (event) => {
        const row = Number(document.elementFromPoint(event.clientX, event.clientY)?.closest?.('tr[data-row]')?.dataset.row ?? NaN);
        if (!Number.isNaN(row) && this.grid.contains(event.target)) {
            this.to = Math.max(this.at.row, row);
        }
    };

    onDrop = () => {
        const isFill = this.drag === 'fill';
        this.endDrag();
        if (isFill) {
            this.fillDown();
        }
    };

    /** Copies the active cell down the selection, or into the ticked rows when nothing is selected below it. */
    fillDown = () => {
        const { at, range, checked } = this;
        const text = this.textAt(at.row, at.col);
        const label = this.columns[at.col].label;
        const rows = range.length > 1 ? range.slice(1) : this.flat.map((variant, index) => (checked.includes(variant.uuid) && index !== at.row ? index : -1)).filter((index) => index >= 0);
        if (!rows.length) {
            this.note = this.intl.t('pallet.ui.variants.select-the-cells-below-first-shift');
            return;
        }
        this.write(
            rows.map((row) => [row, at.col, text]),
            this.intl.t('pallet.ui.variants.field-filled-into-count-rows-changed', { field: label, count: rows.length })
        );
    };

    onPaste = (event) => {
        if (this.typing !== null) {
            return;
        }
        event.preventDefault();
        const lines = event.clipboardData
            .getData('text/plain')
            .replace(/\r/g, '')
            .replace(/\n$/, '')
            .split('\n')
            .map((line) => line.split('\t'));
        const { row, col } = this.at;
        // One value pasted over a selection goes into all of it.
        if (lines.length === 1 && lines[0].length === 1) {
            this.write(this.range.map((index) => [index, col, lines[0][0]]));
            return;
        }
        this.write(
            lines.flatMap((cells, down) => cells.map((text, across) => [row + down, col + across, text])),
            this.intl.t('pallet.ui.variants.count-rows-pasted', { count: Math.min(lines.length, this.flat.length - row) })
        );
    };

    onCopy = (event) => {
        if (this.typing === null) {
            event.preventDefault();
            event.clipboardData.setData('text/plain', this.range.map((row) => this.textAt(row, this.at.col)).join('\n'));
        }
    };

    tick = (row) => {
        this.checked = this.checked.includes(row.uuid) ? this.checked.filter((uuid) => uuid !== row.uuid) : [...this.checked, row.uuid];
    };

    get areAllChecked() {
        return this.checked.length === this.flat.length;
    }

    tickAll = () => {
        this.checked = this.areAllChecked ? [] : this.flat.map((row) => row.uuid);
    };

    resetTicked = () => this.drop(Object.keys(this.edits).filter((key) => this.checked.includes(key.split(':')[0])));

    /* ── Done ───────────────────────────────────────────────────────────── */

    done = async () => {
        this.commit();
        if (!this.changes.length) {
            this.leave();
            return;
        }
        clearTimeout(this.#timer);
        await this.check();
        this.flow.dialog(
            'product/variant-review',
            { sheet: this },
            { width: 560, label: this.intl.t('pallet.ui.variants.review-changes'), onClose: () => !this.isDestroying && this.grid?.focus({ preventScroll: true }) }
        );
    };

    discard = async () => {
        if (
            !this.changes.length ||
            (await this.flow.confirm({
                title: this.intl.t('pallet.ui.variants.throw-away-count-changes', { count: this.changes.length }),
                accept: this.intl.t('pallet.ui.variants.throw-away'),
                danger: true,
                body: this.intl.t('pallet.ui.variants.nothing-in-this-sheet-is-saved'),
            }))
        ) {
            this.leave();
        }
    };

    leave() {
        this.args.doc.setUnsaved?.(null);
        this.args.onDone();
    }

    /** Saves what can be saved. `lifted` fields go on the product, and its variants inherit them. */
    async save(lifted) {
        const lifts = this.lifts.filter((lift) => lifted.includes(lift.field));
        const id = this.product.public_id;
        let saved = 0;
        if (lifts.length) {
            await this.api.put(`products/${this.product.uuid}`, { product: Object.fromEntries(lifts.map((lift) => [lift.field, lift.value])) });
            saved += lifts.length;
        }

        const clear = Object.fromEntries(lifts.map((lift) => [lift.field, null]));
        const kept = new Map(this.rows.map((row) => [row.uuid, row]));
        const rows = lifts.length ? this.flat.map((variant) => ({ uuid: variant.uuid, ...(kept.get(variant.uuid) ?? {}), ...clear })) : this.rows;
        const result = await this.api.patch(`products/${id}/variants`, { rows, skip_invalid: true });
        saved += lifts.length ? result.changes.filter((change) => !(change.field in clear)).length - result.problems.length : result.saved;

        this.args.doc.setUnsaved?.(null);
        this.api.changed('products');
        this.flow.toast(this.intl.t('pallet.ui.variants.count-changes-saved', { count: saved }));
        this.args.onDone();
    }
}
