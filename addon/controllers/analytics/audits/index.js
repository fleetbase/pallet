import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../../utils/pk-list';

/** The audit trail window; `open` is an event to show on its own, opened out. */
export default class AuditsIndexController extends PkListController {
    queryParams = ['view', 'q', 'where', 'sort', 'page', 'limit', 'open'];
    @tracked open = '';
}
