import PkComponent, { tracked } from './pk-component';
import { registerDestructor } from '@ember/destroyable';

/**
 * A record's document: a sheet with a head (tile, badges, one line of facts, actions), a strip of figures and tabs.
 * A document extends it and says what those are; `<PkDoc @doc={{this}}>` draws the frame and yields the open tab.
 *
 * - `topic`: what `api.changed(…)` call makes it read again, and the list whose order J and K walk
 * - `load()`: reads the record into `record` (and anything else it shows)
 * - `title`, `icon`, `photo`, `badges` [{ text, tone, dot }], `facts` [{ text, mono, copy }]
 * - `actions` [{ label, icon, primary, run, disabled }], `menu` [{ label, icon, run, danger, disabled, note } | { rule: true }]
 * - `figures` [{ label, value, note, tone }], `tabs` [{ id, label, count }]
 */
export default class PkDocBase extends PkComponent {
    icon = 'box';
    topic = '';
    listRoute = '';
    route = '';

    @tracked record = null;
    @tracked tab = 'overview';

    constructor() {
        super(...arguments);
        this.load();
        // A document's own fields are set once this constructor is through, its topic among them.
        Promise.resolve().then(() => !this.isDestroying && this.listen([this.topic, ...(this.alsoOn ?? [])], () => this.load()));
        window.addEventListener('keydown', this.onKey);
        registerDestructor(this, () => window.removeEventListener('keydown', this.onKey));
    }

    get id() {
        return this.args.id;
    }

    /** The record the route has just read, once: the first load can use it instead of asking again. */
    first() {
        const { model } = this.args;
        const isFirst = !this.#hasLoaded;
        this.#hasLoaded = true;
        return isFirst && model?.uuid ? model : null;
    }

    #hasLoaded = false;

    async load() {}

    reload = () => {
        this.loadError = null;
        this.load();
    };

    get title() {
        return this.record?.name ?? '';
    }

    get badges() {
        return [];
    }

    get facts() {
        return [];
    }

    get actions() {
        return [];
    }

    get menu() {
        return [];
    }

    get figures() {
        return [];
    }

    get tabs() {
        return [];
    }

    goTab = (tab) => {
        this.tab = tab;
    };

    close = () => this.openRoute(this.listRoute);

    copy = async (text) => {
        await navigator.clipboard.writeText(text);
        this.flow.toast({ text: this.intl.t('pallet.ui.kit.text-copied', { text }) });
    };

    /** The record before or after this one, in the order the list last showed. */
    step = (by) => {
        const trail = this.api.trail[this.topic] ?? [];
        const at = trail.indexOf(this.id);
        const next = at === -1 ? null : trail[at + by];
        if (next) {
            this.openRoute(this.route, next);
        }
    };

    get canStep() {
        return (this.api.trail[this.topic] ?? []).length > 1;
    }

    onKey = (event) => {
        const { key, target, metaKey, ctrlKey, altKey } = event;
        if (metaKey || ctrlKey || altKey || event.defaultPrevented || this.flow.entries.length || target.closest?.('input,textarea,select,[contenteditable]')) {
            return;
        }
        if (key === 'j' || key === 'k') {
            event.preventDefault();
            this.step(key === 'j' ? 1 : -1);
        }
    };
}
