import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { registerDestructor } from '@ember/destroyable';
import f from './pk-format';

/**
 * What Pallet's documents, lists and flows share: the server (`api`), the sheets they open (`flow`), how a value is
 * written (`f`), and one way to load and to act, with a message for the screen when it is refused.
 */
export default class PkComponent extends Component {
    @service('pallet-api') api;
    @service('pallet-flow') flow;
    @service intl;
    @service hostRouter;
    @service currentUser;
    @service('pallet-extensions') extensions;

    /** Why the last `act` was refused; null while there is nothing to say. */
    @tracked error = null;
    /** The name of the action under way (`save`, `post`…), or null. */
    @tracked busy = null;

    f = f;

    /** Runs `fn` whenever one of the topics changes, until this component goes. */
    listen(topics, fn) {
        [topics].flat().forEach((topic) =>
            registerDestructor(
                this,
                this.api.on(topic, () => !this.isDestroying && fn())
            )
        );
    }

    /**
     * Runs an action once at a time. A refusal lands in `error` and comes back as undefined.
     */
    async act(name, fn) {
        if (this.busy) {
            return undefined;
        }

        this.busy = name;
        this.error = null;

        try {
            const result = await fn();
            return result === undefined ? true : result;
        } catch (error) {
            if (!this.isDestroying) {
                this.error = this.api.message(error);
                this.refusal = error?.payload ?? error;
            }
            return undefined;
        } finally {
            if (!this.isDestroying) {
                this.busy = null;
            }
        }
    }

    /**
     * Reads something into a tracked field, dropping an answer that a newer question has overtaken. While it runs
     * the field keeps what it had.
     */
    async read(field, fn) {
        const token = {};
        this.#reads[field] = token;

        try {
            const value = await fn();
            if (!this.isDestroying && this.#reads[field] === token) {
                this[field] = value;
                // an answer settles that field's own failure, never another's
                if (this.#failed === field) {
                    this.#failed = null;
                    this.loadError = null;
                }
            }
            return value;
        } catch (error) {
            if (!this.isDestroying && this.#reads[field] === token) {
                this.#failed = field;
                this.loadError = this.api.message(error);
            }
            return undefined;
        }
    }

    #reads = {};
    #failed = null;

    /** Set when a `read` failed, so the screen can offer to try again. */
    @tracked loadError = null;

    /** A change handler for one key of a tracked object: `{{on "input" (this.bind "draft" "name")}}`. */
    bind = (field, key, kind) => (event) => {
        const { target } = event;
        const raw = target.type === 'checkbox' ? target.checked : target.value;
        const value = kind === 'number' ? (raw === '' ? null : Number(raw)) : kind === 'int' ? (raw === '' ? null : parseInt(raw, 10)) : raw;
        this.put(field, key, value);
    };

    /** Sets one key of a tracked object from anything that hands over a value. */
    setter = (field, key) => (value) => this.put(field, key, value);

    put(field, key, value) {
        this[field] = { ...this[field], [key]: value };
        this.error = null;
        this.didPut?.(field, key, value);
    }

    /** Sets a tracked field itself: `{{on "change" (this.set "tab")}}` or `{{on "click" (fn (this.set "tab") "stock")}}`. */
    set = (field) => (value) => {
        this[field] = value?.target ? (value.target.type === 'checkbox' ? value.target.checked : value.target.value) : value;
    };

    includes = (list, value) => Boolean(list?.includes?.(value));
    not = (value) => !value;
    is = (one, other) => one === other;
    stop = (event) => event.stopPropagation();
    prevent = (event) => event.preventDefault();
    openRoute = (route, ...models) => this.hostRouter.transitionTo(`console.pallet.${route}`, ...models);
}

export { tracked, service };
