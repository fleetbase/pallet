import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { htmlSafe } from '@ember/template';
import { sheetStack } from '@fleetbase/ember-ui/utils/sheet-stack';

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';

/** One sheet or dialog of `pallet-flow`: the scrim, the panel, its keyboard, and the way out. */
export default class PkFrameComponent extends Component {
    @service('pallet-flow') flow;
    @service intl;

    // The sheet stack asks whichever is on top about Escape; these are always above the page's own sheets.
    depth = 0;
    element = null;
    guard = null;
    #previousFocus = null;

    get entry() {
        return this.args.entry;
    }

    /** Another extension's component, rather than one of Pallet's by name. */
    get isForeign() {
        return typeof this.entry.component !== 'string';
    }

    get isDialog() {
        return this.entry.kind === 'dialog';
    }

    get style() {
        const { width } = this.entry.options;
        return htmlSafe(`width: ${typeof width === 'number' ? `${width}px` : width}`);
    }

    get label() {
        return this.entry.options.label ?? this.intl.t('resource.products');
    }

    setGuard = (fn) => {
        this.guard = fn;
    };

    /** The component is done: closes without asking. */
    finish = (result) => {
        this.guard = null;
        this.flow.close(this.entry.id, result);
    };

    /** ×, Escape, Cancel and the scrim: unsaved work is asked about first. */
    leave = async () => {
        const question = this.guard?.();
        // a question of the component's own (`ask`) takes the place of the plain yes or no
        if (question && !(await (question.ask ? question.ask() : this.flow.confirm(question)))) {
            return;
        }

        this.finish();
    };

    escape() {
        this.leave();
        return true;
    }

    setup = (element) => {
        this.element = element;
        this.#previousFocus = document.activeElement;
        sheetStack.register(this);
        (element.querySelector('[data-autofocus]') ?? element).focus({ preventScroll: true });
    };

    teardown = () => {
        sheetStack.unregister(this);
        const previous = this.#previousFocus;
        if (previous?.isConnected && (document.activeElement === document.body || this.element?.contains(document.activeElement))) {
            previous.focus({ preventScroll: true });
        }
        this.element = null;
    };

    trap = (event) => {
        if (event.key !== 'Tab' || !this.args.isTop) {
            return;
        }

        const stops = [...this.element.querySelectorAll(FOCUSABLE)].filter((stop) => stop.getClientRects().length > 0);
        if (stops.length === 0) {
            event.preventDefault();
            return;
        }

        const [first] = stops;
        const last = stops[stops.length - 1];
        if (event.shiftKey && (document.activeElement === first || document.activeElement === this.element)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };
}
