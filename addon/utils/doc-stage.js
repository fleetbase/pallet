import PkComponent from './pk-component';
import { registerDestructor } from '@ember/destroyable';

/**
 * The part of a document that is being worked on. It hands its `actions` and `badges` to the document's head while it
 * is on screen; the head is drawn first, so it is told once this render is through.
 */
export default class DocStage extends PkComponent {
    constructor() {
        super(...arguments);
        const { doc } = this.args;
        Promise.resolve().then(() => {
            if (!this.isDestroying && !doc.isDestroying) {
                doc.stage = this;
            }
        });
        registerDestructor(this, () =>
            Promise.resolve().then(() => {
                if (!doc.isDestroying && doc.stage === this) {
                    doc.stage = null;
                }
            })
        );
    }

    get doc() {
        return this.args.doc;
    }

    get record() {
        return this.doc.record;
    }

    get actions() {
        return [];
    }

    get badges() {
        return [];
    }

    /** Runs a step, and gives the document what it became. */
    async step(name, path, body, toast) {
        const record = await this.act(name, () => this.api.post(path, body));
        if (record) {
            this.doc.take(record);
            if (toast) {
                this.flow.toast({ text: toast });
            }
        }
        return record;
    }
}
