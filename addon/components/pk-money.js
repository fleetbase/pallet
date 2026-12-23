import Component from '@glimmer/component';
import { next } from '@ember/runloop';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';
import { homeCurrency } from '../utils/pk-format';

/**
 * Every amount of money typed in Pallet: ember-ui's `<MoneyInput>` (the field used across Fleetbase) inside
 * Pallet's own input box, so it sits in a form or a table cell like any other `pk-in`.
 *
 * The contract is the one money has everywhere else in Pallet: the STORED amount, in the currency's minor units
 * (4550 is S$45.50; a currency without decimals such as JPY is stored whole, 4550 is ¥4,550).
 *
 *   <PkMoney @value={{this.draft.price}} @currency={{this.order.currency}} @onChange={{this.setter "draft" "price"}} />
 *
 * @value      the stored amount, or null/""/undefined for an empty field (empty is not zero)
 * @onChange   called with the stored amount as a number, or null when the field was emptied
 * @currency   the record's own currency; without one, the organization's (or the one set for Pallet)
 * @class      classes for the box: a state (`pk-bad`, `pk-dirty`, `pk-good`), `pk-num-in`, a width class
 * @compact    in a table cell: no flag, the amount only
 * @signed     the amount may be negative (a price change); otherwise it cannot go below zero
 * Attributes (disabled, placeholder, aria-label, data-autofocus, modifiers) go to the input itself. A block is
 * drawn inside the box, before the amount.
 *
 * `<MoneyInput>` reads its value once, when it is drawn. A value replaced from outside (a reset, a reload, a
 * price filled in from a list) is written into the field here; a change of currency draws the field again,
 * because the amount is converted by the currency the field was made with.
 */
export default class PkMoneyComponent extends Component {
    /** What the field holds as far as the form knows: the last value given or reported. */
    #known = this.args.value;
    /** What the field was drawn with. */
    #drawn = this.args.value;
    #input = null;
    #quiet = false;

    get currency() {
        return this.args.currency || homeCurrency();
    }

    /** One entry per currency, so `{{#each}}` makes a new field when it changes. */
    get fields() {
        return [this.currency];
    }

    get isWhole() {
        return !getCurrency(this.currency)?.decimalSeparator;
    }

    get editor() {
        return this.#input ? window.autoNumericGlobalList?.get?.(this.#input) : null;
    }

    /**
     * What a newly drawn field starts from. It reads nothing tracked, so it is asked again only for another
     * currency: `<MoneyInput>` hands its value to Ember's `<Input>`, which writes a changed value straight into
     * the box (4550 over S$45.50) and writes what is typed back to a path it can set. A fixed start does neither.
     */
    startFor = () => {
        // a number, never text: `<MoneyInput>` strips a sign and a decimal point out of text
        this.#drawn = this.isEmpty(this.#known) ? null : Number(this.#known);
        return this.#drawn;
    };

    isEmpty = (value) => value === null || value === undefined || value === '' || Number.isNaN(Number(value));
    isSame = (one, other) => (this.isEmpty(one) && this.isEmpty(other)) || (!this.isEmpty(one) && !this.isEmpty(other) && Number(one) === Number(other));

    /** The field was drawn: `<MoneyInput>` shows nothing as 0.00, and Pallet tells the two apart. */
    setup = (element) => {
        this.#input = element;
        const settle = () => {
            if (this.isDestroying || !this.editor) {
                return;
            }
            const { value } = this.args;
            this.#known = value;
            this.quietly(() => {
                if (!this.args.signed && !(Number(value) < 0)) {
                    this.editor.update({ minimumValue: '0' });
                }
                // written here whatever it was drawn with, so the box never depends on how the start was read
                this.editor.set(this.isEmpty(value) ? '' : this.shown(value));
            });
        };
        if (this.editor) {
            settle();
        } else {
            next(settle);
        }
    };

    /** @value changed: when it is not what was typed here, show it. */
    sync = () => {
        const { value } = this.args;
        if (this.isSame(value, this.#known)) {
            return;
        }
        this.#known = value;
        this.quietly(() => this.editor?.set(this.isEmpty(value) ? '' : this.shown(value)));
    };

    /** The stored amount as the field writes it: 4550 is 45.50, or 4550 in a currency without decimals. */
    shown = (value) => (this.isWhole ? Number(value) : Number(value) / 100);

    changed = (stored, detail) => {
        if (this.#quiet) {
            return;
        }
        const raw = detail?.newRawValue;
        const value = raw === '' || raw === null || raw === undefined || raw === '-' ? null : Number(stored);
        if (this.isSame(value, this.#known)) {
            return;
        }
        this.#known = value;
        this.args.onChange?.(value);
    };

    quietly(fn) {
        this.#quiet = true;
        try {
            fn();
        } catch {
            // a value the field refuses (below its minimum) stays as it was drawn
        } finally {
            this.#quiet = false;
        }
    }
}
