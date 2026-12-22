import Controller from '@ember/controller';

/** Pages of other extensions (see the `virtual` route); `view` tells apart two that share a path. */
export default class VirtualController extends Controller {
    queryParams = ['view'];
}
