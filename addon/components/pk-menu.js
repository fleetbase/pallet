import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';

/**
 * A button that opens a card: a menu, a filter editor, a picker. The card is drawn in the browser's top layer, so a
 * scrolling table or sheet never cuts it off.
 *
 * ```hbs
 * <PkMenu @class="pk-btn pk-sm" @align="end">
 *     <:button><PkIcon @name="more" /> More</:button>
 *     <:default as |close|><button type="button" class="pk-mi" {{on "click" (fn this.archive close)}}>Archive</button></:default>
 * </PkMenu>
 * ```
 *
 * A press on a `.pk-mi` closes it. `@onOpen` runs as it opens, `@width` sets the card's width in px, `@label` names
 * the button for a screen reader, `@plain` leaves the card without the menu's padding.
 */
export default class PkMenuComponent extends Component {
    @tracked isOpen = false;
    button = null;
    card = null;

    get isSupported() {
        return typeof HTMLElement !== 'undefined' && 'popover' in HTMLElement.prototype;
    }

    setButton = (element) => {
        this.button = element;
    };

    setCard = (element) => {
        this.card = element;
        if (this.isSupported) {
            element.showPopover();
        }
        this.place();
        window.addEventListener('scroll', this.onScroll, true);
        window.addEventListener('resize', this.place);
        document.addEventListener('pointerdown', this.onPointerDown, true);
        (element.querySelector('[data-autofocus]') ?? element.querySelector('input,button,select'))?.focus({ preventScroll: true });
    };

    clearCard = () => {
        window.removeEventListener('scroll', this.onScroll, true);
        window.removeEventListener('resize', this.place);
        document.removeEventListener('pointerdown', this.onPointerDown, true);
        this.card = null;
    };

    /** Under the button, kept inside the window; above it when there is no room below. */
    place = () => {
        const { card, button } = this;
        if (!card || !button) {
            return;
        }

        const anchor = button.getBoundingClientRect();
        if (this.args.width) {
            card.style.width = `${this.args.width}px`;
        } else if (this.args.match) {
            card.style.minWidth = `${anchor.width}px`;
        }

        const { offsetWidth: width, offsetHeight: height } = card;
        const left = this.args.align === 'end' ? anchor.right - width : anchor.left;
        const below = anchor.bottom + 4;
        const top = below + height > window.innerHeight - 8 && anchor.top - 4 - height > 8 ? anchor.top - 4 - height : below;

        card.style.left = `${Math.max(8, Math.min(left, window.innerWidth - width - 8))}px`;
        card.style.top = `${Math.max(8, Math.min(top, window.innerHeight - height - 8))}px`;
    };

    onScroll = (event) => {
        if (!this.card?.contains(event.target)) {
            this.place();
        }
    };

    onPointerDown = (event) => {
        if (!this.card?.contains(event.target) && !this.button?.contains(event.target)) {
            this.close();
        }
    };

    toggle = (event) => {
        event?.stopPropagation();
        if (this.isOpen) {
            this.close();
        } else {
            this.isOpen = true;
            this.args.onOpen?.();
        }
    };

    close = () => {
        if (!this.isOpen) {
            return;
        }

        const hadFocus = this.card?.contains(document.activeElement);
        this.isOpen = false;
        this.args.onClose?.();
        if (hadFocus) {
            this.button?.focus({ preventScroll: true });
        }
    };

    onPress = (event) => {
        event.stopPropagation();
        if (event.target.closest('.pk-mi:not([data-keep])')) {
            this.close();
        }
    };

    onKeydown = (event) => {
        if (!this.isOpen) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            this.close();
            return;
        }

        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }

        const items = [...this.card.querySelectorAll('.pk-mi:not([disabled])')];
        if (items.length) {
            event.preventDefault();
            const at = items.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? at + 1 : at - 1;
            items[(next + items.length) % items.length].focus();
        }
    };
}
