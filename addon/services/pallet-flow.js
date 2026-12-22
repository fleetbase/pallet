import Service, { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { tracked } from '@glimmer/tracking';

let counter = 0;

/**
 * The sheets and dialogs Pallet's actions open over a page: adjust stock, change price, receive. `<PkFlows />`
 * (in the application template) draws them, newest on top, each over a scrim.
 *
 * ```js
 * this.flow.sheet('product/adjust', { product }, { width: 640 });
 * this.flow.dialog('product/export', { ids }, { width: 600, onClose: (result) => … });
 * ```
 *
 * The component gets its arguments as `@args`, `@close(result)` and `@guard(fn)`: while `fn` returns a question, ×,
 * Escape and the scrim ask it before they throw the work away.
 */
export default class PalletFlowService extends Service {
    @service intl;

    @tracked entries = [];
    @tracked toasts = [];

    sheet(component, args = {}, options = {}) {
        return this.#open('sheet', component, args, { width: 640, ...options });
    }

    dialog(component, args = {}, options = {}) {
        return this.#open('dialog', component, args, { width: 520, ...options });
    }

    #open(kind, component, args, options) {
        // One area may name a flow another has not shipped yet: say so instead of breaking the page.
        if (typeof component === 'string' && !getOwner(this).factoryFor(`component:${component}`)) {
            this.toast({ text: this.intl.t('pallet.ui.kit.not-available'), tone: 'crit' });
            return null;
        }

        const entry = { id: `pk-flow-${++counter}`, kind, component, args, options, guard: null };
        this.entries = [...this.entries, entry];
        return entry.id;
    }

    /** Closes a sheet. `result` goes to the opener's `onClose`. */
    close(id, result) {
        const entry = this.entries.find((candidate) => candidate.id === id);
        if (!entry) {
            return;
        }

        this.entries = this.entries.filter((candidate) => candidate !== entry);
        entry.options.onClose?.(result);
    }

    closeAll() {
        this.entries = [];
    }

    /**
     * Asks first: `{ title, body, accept, cancel, danger }`. Resolves true on yes.
     */
    confirm(question) {
        return new Promise((resolve) => {
            this.dialog('pk-confirm', question, { width: question.width ?? 440, label: question.title, onClose: (answer) => resolve(answer === true) });
        });
    }

    /** A short note at the foot of the window: `{ text, tone, action: { label, fn }, sticky }`. */
    toast(note) {
        const toast = { id: `pk-toast-${++counter}`, tone: 'ok', ...(typeof note === 'string' ? { text: note } : note) };
        this.toasts = [...this.toasts.slice(-2), toast];
        if (!toast.sticky) {
            setTimeout(() => this.dismiss(toast.id), toast.action ? 9000 : 5000);
        }
        return toast.id;
    }

    dismiss(id) {
        if (!this.isDestroying && !this.isDestroyed) {
            this.toasts = this.toasts.filter((toast) => toast.id !== id);
        }
    }
}
