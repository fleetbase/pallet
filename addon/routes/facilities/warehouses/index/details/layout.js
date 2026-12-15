import Route from '@ember/routing/route';

export default class FacilitiesWarehousesIndexDetailsLayoutRoute extends Route {
    model() {
        return this.modelFor('facilities.warehouses.index.details');
    }
}
