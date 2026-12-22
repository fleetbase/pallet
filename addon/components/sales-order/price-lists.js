import PkComponent, { tracked } from '../../utils/pk-component';

let counter = 0;

/** The price lists: each takes a share off the selling price of a product. Closes with the lists as they are now. */
export default class SalesOrderPriceListsComponent extends PkComponent {
    @tracked lists = this.args.args.lists.map((list) => ({ ...list, key: ++counter }));

    add = () => {
        this.lists = [...this.lists, { key: ++counter, name: '', discount: '' }];
    };

    change = (list, key, event) => {
        this.lists = this.lists.map((one) => (one.key === list.key ? { ...one, [key]: event.target.value } : one));
    };

    drop = (list) => {
        this.lists = this.lists.filter((one) => one.key !== list.key);
    };

    save = async (event) => {
        event.preventDefault();
        const lists = this.lists.filter((list) => list.name.trim()).map(({ name, discount }) => ({ name: name.trim(), discount: Math.min(100, Math.max(0, Number(discount) || 0)) }));
        const answer = await this.act('save', () => this.api.put('sales-orders/price-lists', { lists }));
        answer && this.args.close(answer.price_lists);
    };
}
