import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

/** The document reads its own supplier. `tab` is the open section, `editing` the supplier to open ready to be changed. */
export default class SuppliersIndexDetailsController extends Controller {
    queryParams = ['tab'];
    @tracked tab = '';
    @tracked editing = null;
}
