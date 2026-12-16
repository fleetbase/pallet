import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import contextComponentCallback from '@fleetbase/ember-core/utils/context-component-callback';
import applyContextComponentArguments from '@fleetbase/ember-core/utils/apply-context-component-arguments';

export default class InventoryFormPanelComponent extends Component {
    /**
     * @service store
     */
    @service store;

    /**
     * @service notifications
     */
    @service notifications;

    /**
     * @service hostRouter
     */
    @service hostRouter;

    /**
     * @service loader
     */
    @service loader;

    /**
     * @service contextPanel
     */
    @service contextPanel;

    /**
     * Overlay context.
     * @type {any}
     */
    @tracked context;

    /**
     * Constructs the component and applies initial state.
     */
    constructor() {
        super(...arguments);
        this.inventory = this.args.inventory;

        /*
         * Opened from the context panel (an inventory panel's Edit), the record arrives
         * as `@context`, not `@inventory`, and applying the context arguments is what
         * sets it. Reading its batch before that threw "Cannot read properties of
         * undefined (reading 'batch')". setDefaultBatchValues gives it a batch.
         */
        applyContextComponentArguments(this);
        this.setDefaultBatchValues();
    }

    /**
     * Sets the overlay context.
     *
     * @action
     * @param {OverlayContextObject} overlayContext
     */
    @action setOverlayContext(overlayContext) {
        this.context = overlayContext;
        contextComponentCallback(this, 'onLoad', ...arguments);
    }

    /**
     * Saves the inventory changes.
     *
     * @action
     * @returns {Promise<any>}
     */
    @task *saveTask() {
        const { inventory } = this;

        this.loader.showLoader('.next-content-overlay-panel-container', { loadingMessage: 'Saving inventory...', preserveTargetPosition: true });
        contextComponentCallback(this, 'onBeforeSave', inventory);

        try {
            const savedInventory = yield inventory.save();
            this.notifications.success(`Inventory saved successfully.`);
            contextComponentCallback(this, 'onAfterSave', savedInventory);
            return savedInventory;
        } catch (error) {
            this.notifications.serverError(error);
        } finally {
            this.loader.removeLoader('.next-content-overlay-panel-container ');
        }
    }

    /**
     * View the details of the inventory record.
     *
     * @action
     */
    @action onViewDetails() {
        const isActionOverrided = contextComponentCallback(this, 'onViewDetails', this.inventory);

        if (!isActionOverrided) {
            this.contextPanel.focus(this.inventory, 'viewing');
        }
    }

    /**
     * Handles cancel button press.
     *
     * @action
     * @returns {any}
     */
    @action onPressCancel() {
        return contextComponentCallback(this, 'onPressCancel', this.inventory);
    }

    @action setDefaultBatchValues() {
        const currentDate = new Date().toISOString().split('T')[0];

        if (!this.inventory.batch) {
            this.inventory.batch = this.store.createRecord('batch');
        }

        // Today's date is a default for a new batch, not a rename of the one being edited.
        // (It reads isNew, not batch_number: reading the value it then writes, in the
        // same render, is an autotracking assertion that blanked the sheet.)
        if (this.inventory.batch.get('isNew')) {
            this.inventory.batch.set('batch_number', currentDate);
        }
    }
}
