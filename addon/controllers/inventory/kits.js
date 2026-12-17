import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** The kits window; `open` is the build whose document is on top. */
export default class InventoryKitsController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'open'];
    @tracked open = '';
}
