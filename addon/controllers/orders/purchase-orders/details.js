import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

/** The document reads its own order. `tab` is the open section, `editing` the order to open with its edit sheet on top. */
export default class PurchaseOrdersDetailsController extends Controller {
    queryParams = ['tab'];
    @tracked tab = '';
    @tracked editing = null;
}
