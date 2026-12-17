import PkComponent, { tracked } from '../../utils/pk-component';

/** Going over a customer's credit: asks for approval, or gives it when whoever writes the order may. */
export default class SalesOrderCreditComponent extends PkComponent {
    @tracked why = '';

    get credit() {
        return this.args.args.credit;
    }

    money = (amount) => this.f.money(amount, this.credit.currency);

    send = (event) => {
        event.preventDefault();
        this.args.close({ isSure: true, why: this.why.trim() || null });
    };
}
