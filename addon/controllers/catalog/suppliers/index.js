import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../../utils/pk-list';

/** The list opens on the suppliers you can order from. */
export default class SuppliersIndexController extends PkListController {
    @tracked view = 'active';
}
