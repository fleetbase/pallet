import ResourceActionService from '@fleetbase/ember-core/services/resource-action';
import { action } from '@ember/object';

export default class WarehouseActionsService extends ResourceActionService {
    constructor() {
        super(...arguments);

        this.initialize('warehouse', {
            modelNamePath: 'name',
            defaultAttributes: {
                // 'pallet-warehouse' is the type stamped on the linked Place, not a
                // warehouse type — the form's own select never offered it
                type: 'standard',
                status: 'active',
                meta: {},
            },
            fetchOptions: {
                namespace: 'pallet/int/v1',
            },
            permissionPrefix: 'pallet',
            mountPrefix: 'console.pallet',
        });
    }

    transition = {
        view: (warehouse) => this.transitionTo('facilities.warehouses.index.details', warehouse),
        edit: (warehouse) => this.transitionTo('facilities.warehouses.index.edit', warehouse),
        create: () => this.transitionTo('facilities.warehouses.index.new'),
    };

    @action locate(warehouse, options = {}) {
        const { latitude, longitude, location } = warehouse;

        return this.modalsManager.show('modals/point-map', {
            title: `Location of ${warehouse.name}`,
            acceptButtonText: 'Done',
            hideDeclineButton: true,
            resource: warehouse,
            latitude,
            longitude,
            location: location ?? [latitude, longitude],
            ...options,
        });
    }
}
