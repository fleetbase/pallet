import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

/**
 * The warehouse document reads its own record. `tab` is its open section and `find` a location to look for in its
 * structure, so both are in the URL; `editing` opens it with the edit sheet on top (the edit route sets it).
 */
export default class WarehousesIndexDetailsController extends Controller {
    queryParams = ['tab', 'find'];

    @tracked tab = '';
    @tracked find = '';
    @tracked editing = false;
}
