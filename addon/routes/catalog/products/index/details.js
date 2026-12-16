import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ProductsIndexDetailsRoute extends Route {
    @service store;

    queryParams = {
        view: { refreshModel: false },
    };

    model({ public_id }) {
        return this.store.findRecord('pallet-product', public_id);
    }

    /**
     * Leaving the sheet, or opening another product in it, ends editing; edits not
     * saved are dropped rather than left on the record in the store.
     */
    resetController(controller) {
        super.resetController(...arguments);

        if (controller.editing && controller.model?.hasDirtyAttributes && !controller.model.isSaving) {
            controller.model.rollbackAttributes();
        }

        controller.editing = false;
    }
}
