import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** What the stock window shows is in the URL: how rows are grouped, the warehouse, and the past time when one is chosen. */
export default class InventoryIndexController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'by', 'warehouse', 'as_of', 'days', 'zeros', 'empty'];
    @tracked by = '';
    @tracked warehouse = '';
    @tracked as_of = '';
    @tracked days = '';
    @tracked zeros = '';
    @tracked empty = '';
}
