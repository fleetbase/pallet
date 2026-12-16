import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * The product sheet. Reading and editing happen in this one sheet (P1): the
 * pencil turns its sections into fields over a save bar, instead of closing it
 * for a narrower Edit sheet. The edit route lands here with `editing` on.
 */
export default class ProductsIndexDetailsController extends Controller {
    @service hostRouter;
    @service intl;
    @service notifications;
    @service modalsManager;
    @service events;

    @tracked editing = false;
    @tracked overlay;

    get actionButtons() {
        if (this.editing) {
            return [];
        }

        return [
            {
                icon: 'pencil',
                helpText: this.intl.t('common.edit'),
                fn: this.startEditing,
            },
        ];
    }

    @action startEditing() {
        this.editing = true;
    }

    /** Discard: the record goes back to what was saved and the sheet back to reading it. */
    @action discard() {
        if (this.model?.hasDirtyAttributes) {
            this.model.rollbackAttributes();
        }

        this.editing = false;
    }

    @task *save() {
        const product = this.model;

        try {
            yield product.save();
            this.events.trackResourceUpdated(product);
            this.editing = false;
            this.notifications.success(
                this.intl.t('common.resource-updated-success', {
                    resource: 'Product',
                    resourceName: product.name,
                })
            );
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Closing the sheet (×, Escape) while edits are unsaved asks first; going on
     * discards them, as Cancel on the old Edit sheet did.
     */
    @action close() {
        if (this.editing && this.model?.hasDirtyAttributes) {
            return this.modalsManager.confirm({
                title: this.intl.t('common.continue-without-saving'),
                body: this.intl.t('common.continue-without-saving-prompt', { resource: 'Product' }),
                acceptButtonText: this.intl.t('common.continue'),
                confirm: async () => {
                    this.discard();
                    // The modal tearing down aborts the transition it started; the navigation still lands.
                    try {
                        await this.hostRouter.transitionTo('console.pallet.catalog.products.index');
                    } catch (error) {
                        if (error?.name !== 'TransitionAborted') {
                            throw error;
                        }
                    }
                },
            });
        }

        this.editing = false;
        return this.hostRouter.transitionTo('console.pallet.catalog.products.index');
    }
}
