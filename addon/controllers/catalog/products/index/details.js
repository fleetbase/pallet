import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

/** The product document reads its own record. `editing` is the one to open with the edit sheet on top (the edit route sets it). */
export default class ProductsIndexDetailsController extends Controller {
    @tracked editing = null;
}
