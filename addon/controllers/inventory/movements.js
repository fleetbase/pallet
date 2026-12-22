import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** The movements window: `row`, `product` and `pair` narrow it to one thing, `open` is the movement on top. */
export default class InventoryMovementsController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'row', 'product', 'pair', 'open'];
    @tracked row = '';
    @tracked product = '';
    @tracked pair = '';
    @tracked open = '';
}
