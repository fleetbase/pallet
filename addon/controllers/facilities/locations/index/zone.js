import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

export default class LocationsIndexZoneController extends Controller {
    /** Opens the document with its edit sheet on top; the edit route sets it. */
    @tracked editing = false;
}
