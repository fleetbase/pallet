import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/**
 * `Product::SheetSkeleton` — the product sheet's loading state
 * (catalog/products/index/details-loading). A sheet exists on the canvas only;
 * the classic layout keeps its overlay, which loads without one.
 */
export default class ProductSheetSkeletonComponent extends Component {
    @service shell;
}
