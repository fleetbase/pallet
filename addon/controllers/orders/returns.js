import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** The returns window; `open` is the one whose document is on top. */
export default class OrdersReturnsController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'open'];
    @tracked open = '';
}
