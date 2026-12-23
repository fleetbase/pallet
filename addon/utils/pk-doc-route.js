import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * The route of a document: reads the record first, so the window and the breadcrumb carry its name. The document takes
 * it as `@model` and reads the rest itself.
 */
export default class PkDocRoute extends Route {
    @service('pallet-api') api;

    /** `products` */
    path = '';
    /** The key the record comes under: `product`. */
    key = '';

    async model({ public_id }) {
        const body = await this.api.get(`${this.path}/${public_id}`);
        const record = body[this.key] ?? body;
        return { ...record, public_id: record.public_id ?? public_id, name: this.nameOf(record) };
    }

    nameOf(record) {
        return record.name;
    }
}
