import PkComponent, { tracked } from '../../utils/pk-component';
import { combinationsOf } from '../../utils/variant-names';

const MOST = 3;

/** What a product’s variants vary by: rename, reorder, show differently, take away. Every change says what it does to the variants first. */
export default class ProductVariantOptionsComponent extends PkComponent {
    /** The name being typed over: `{ option, value, text }`, where `value` is null for the option’s own name. */
    @tracked typing = null;
    /** The option being added: `{ name, value }`. */
    @tracked adding = null;
    @tracked dragging = null;

    get options() {
        const { options } = this.args.setup;
        return options.map((option, index) => ({
            ...option,
            index,
            before: index - 1,
            after: index + 1,
            isFirst: !index,
            isLast: index === options.length - 1,
            isTyping: this.typing?.option === option.name && this.typing.value === null,
            note: `${this.intl.t('pallet.ui.variants.count-values', { count: option.values.length })}${this.noteOf(option.display)}`,
            chips: option.values.map((row) => ({ ...row, isTyping: this.typing?.option === option.name && this.typing.value === row.value })),
        }));
    }

    /** How a shop shows an option, when an extension that has one is there: `{ title, choices: [{ id, label, note }] }`. */
    get displays() {
        return this.extensions.collect('product', 'optionDisplays', this.extensions.t)[0];
    }

    noteOf(display) {
        const note = this.displays?.choices.find((choice) => choice.id === (display ?? 'select'))?.note;
        return note ? ` · ${note}` : '';
    }

    get left() {
        return MOST - this.options.length;
    }

    get coverage() {
        const all = combinationsOf(this.args.setup.options).length;
        const made = this.args.variants.length;
        return { all, isWhole: made >= all, made };
    }

    get path() {
        return `products/${this.args.doc.id}/options`;
    }

    /** The options as the server takes them: what each was called before says what is renamed and what is gone. */
    get body() {
        return this.args.setup.options.map((option) => ({ ...option, was: option.name, values: option.values.map((row) => ({ ...row, was: row.value })) }));
    }

    /** Asks first when variants go with the change, and says so when they cannot. */
    async save(options, text) {
        const effect = await this.act('options', () => this.api.put(this.path, { options, dry_run: true }));
        if (!effect) {
            return false;
        }
        if (effect.blocked) {
            this.error = effect.blocked;
            return false;
        }
        if (effect.removes.length) {
            const isSure = await this.flow.confirm({
                title: this.intl.t('pallet.ui.variants.this-deletes-count-variants', { count: effect.removes.length }),
                body: this.intl.t('pallet.ui.variants.names-will-be-deleted-none-holds', { names: effect.removes.map((row) => row.name).join(', ') }),
                accept: this.intl.t('pallet.ui.variants.delete-count-variants', { count: effect.removes.length }),
                danger: true,
            });
            if (!isSure) {
                return false;
            }
        }

        const isSaved = await this.act('options', () => this.api.put(this.path, { options }));
        if (isSaved) {
            this.api.changed('products');
            this.flow.toast(effect.renames ? this.intl.t('pallet.ui.variants.text-count-variants-renamed', { text, count: effect.renames }) : text);
        }
        return Boolean(isSaved);
    }

    type = (option, value) => {
        this.error = null;
        this.typing = { option: option.name, value: value ?? null, text: value ?? option.name };
    };

    stopTyping = () => {
        this.typing = null;
    };

    onTypingKey = (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.rename();
        } else if (event.key === 'Escape') {
            event.stopPropagation();
            event.preventDefault();
            this.stopTyping();
        }
    };

    rename = async () => {
        const { typing } = this;
        if (!typing) {
            return;
        }

        const text = typing.text.trim();
        this.typing = null;
        if (!text || text === (typing.value ?? typing.option)) {
            return;
        }
        const options = this.body.map((option) =>
            option.was !== typing.option
                ? option
                : typing.value === null
                  ? { ...option, name: text }
                  : { ...option, values: option.values.map((row) => (row.was === typing.value ? { ...row, value: text } : row)) }
        );
        await this.save(options, this.intl.t('pallet.ui.variants.renamed-to-text', { text }));
    };

    focus = (element) => {
        element.focus();
        element.select?.();
    };

    removeValue = (option, value) => {
        const options = this.body.map((row) => (row.was === option.name ? { ...row, values: row.values.filter((candidate) => candidate.was !== value) } : row));
        return this.save(options, this.intl.t('pallet.ui.variants.value-removed', { value }));
    };

    removeOption = (option) =>
        this.save(
            this.body.filter((row) => row.was !== option.name),
            this.intl.t('pallet.ui.variants.name-removed', { name: option.name })
        );

    show = (option, display) =>
        this.save(
            this.body.map((row) => (row.was === option.name ? { ...row, display } : row)),
            this.intl.t('pallet.ui.variants.saved')
        );

    move = (from, to) => {
        const options = this.body;
        if (from === to || to < 0 || to >= options.length) {
            return null;
        }
        options.splice(to, 0, ...options.splice(from, 1));
        return this.save(options, this.intl.t('pallet.ui.variants.saved'));
    };

    grab = (option, event) => {
        this.dragging = option.index;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', option.name);
    };

    over = (event) => {
        if (this.dragging !== null) {
            event.preventDefault();
        }
    };

    drop = (option, event) => {
        if (this.dragging !== null) {
            event.preventDefault();
            this.move(this.dragging, option.index);
            this.dragging = null;
        }
    };

    letGo = () => {
        this.dragging = null;
    };

    nudge = (option, event) => {
        const by = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (by) {
            event.preventDefault();
            this.move(option.index, option.index + by);
        }
    };

    addOption = () => {
        this.error = null;
        this.adding = { name: '', value: '' };
    };

    cancelAdd = () => {
        this.adding = null;
    };

    saveOption = async (event) => {
        event.preventDefault();
        const name = this.adding.name.trim();
        const value = this.adding.value.trim();
        if (name && value && (await this.save([...this.body, { name, display: 'select', values: [{ value }] }], this.intl.t('pallet.ui.variants.name-added', { name })))) {
            this.adding = null;
        }
    };
}
