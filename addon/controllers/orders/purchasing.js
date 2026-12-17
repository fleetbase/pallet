import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';

export default class OrdersPurchasingController extends Controller {
    queryParams = ['page'];
    @tracked page = 'approvals';
}
