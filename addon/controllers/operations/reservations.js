import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../utils/pk-list';

/** The reservations window; `open` is the one whose sheet is on top. */
export default class OperationsReservationsController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'open'];
    @tracked open = '';
}
