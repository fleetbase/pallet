import { tracked } from '@glimmer/tracking';
import { PkListController } from '../../../utils/pk-list';

/** The window's place in the URL: `mode` is table, tree or floor; the rest is the part of the tree it shows. */
export default class LocationsIndexController extends PkListController {
    queryParams = ['view', 'q', 'group', 'where', 'sort', 'page', 'limit', 'warehouse', 'zone', 'aisle', 'rack', 'type', 'mode'];

    @tracked warehouse = '';
    @tracked zone = '';
    @tracked aisle = '';
    @tracked rack = '';
    @tracked type = '';
    @tracked mode = '';
}
