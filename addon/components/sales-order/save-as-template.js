import PkComponent, { tracked } from '../../utils/pk-component';

/** Keeps what an order is made of under a name, to start another one from. Closes with the template. */
export default class SalesOrderTemplateComponent extends PkComponent {
    @tracked name = '';

    save = async (event) => {
        event.preventDefault();
        const template = await this.act('save', () => this.api.post('sales-orders/templates', { name: this.name, data: this.args.args.data }));
        template && this.args.close(template);
    };
}
