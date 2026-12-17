import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** The lots window. `open` is what is on top of the list, and `show` how: the lot itself, its `trace`, or the `expiry` of a product. */
export default class InventoryBatchesController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'open', 'show'];
    @tracked open = '';
    @tracked show = '';
}
