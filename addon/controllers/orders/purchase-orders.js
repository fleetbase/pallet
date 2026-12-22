import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** `fresh` holds the orders that were just made from low stock, so the list can point at them. */
export default class PurchaseOrdersController extends PkListController {
    queryParams = ['view', 'q', 'group', 'where', 'sort', 'page', 'limit', 'fresh'];
    @tracked fresh = '';
}
