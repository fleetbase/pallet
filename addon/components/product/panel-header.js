import Component from '@glimmer/component';

/**
 * The product sheet's header. `@mode` is `view` (default), `edit` or `new`: the
 * same sheet shows, edits and creates a product, so the header names the mode —
 * an Editing badge while editing, "New product" and the record's status for a
 * product not saved yet.
 */
export default class ProductPanelHeaderComponent extends Component {
    get isNew() {
        return this.args.mode === 'new';
    }

    get isEditing() {
        return this.args.mode === 'edit';
    }
}
