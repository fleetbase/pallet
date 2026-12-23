import PkComponent, { tracked } from '../../utils/pk-component';
import Purchasing from '../../utils/purchasing';

/** Sends an approved order, or a new revision of one, to its supplier. `@args`: `order`. Nothing goes out before Send. */
export default class PurchaseOrderSendComponent extends PkComponent {
    buying = new Purchasing(this);

    @tracked body = null;
    @tracked draft = null;
    @tracked files = [];
    @tracked isFull = false;

    constructor() {
        super(...arguments);
        this.load();
        this.args.guard?.(() =>
            this.isChanged
                ? {
                      title: this.intl.t('pallet.ui.purchasing.leave-without-sending'),
                      body: this.intl.t('pallet.ui.purchasing.what-you-wrote-in-this-email'),
                      accept: this.intl.t('pallet.ui.purchasing.leave'),
                      cancel: this.intl.t('pallet.ui.purchasing.keep-writing'),
                      icon: 'warning',
                  }
                : null
        );
    }

    get order() {
        return this.args.args.order;
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get(`purchase-orders/${this.order.uuid}/email`));
        if (body && !this.isDestroying) {
            const { email } = body;
            this.draft = {
                to: email.to ? [email.to] : [],
                cc: email.cc,
                reply_to: email.reply_to ?? '',
                subject: email.subject,
                message: email.message,
                ask_confirm: email.ask_confirm,
                is_incoming: email.is_incoming,
            };
            this.files = email.files.filter((file) => file.goes_out).map((file) => file.uuid);
            this.saved = this.shape;
        }
    };

    get shape() {
        return JSON.stringify([this.draft, this.files]);
    }

    get isChanged() {
        return Boolean(this.draft) && this.shape !== this.saved;
    }

    get number() {
        return this.body?.paper.number ?? this.order.number;
    }

    get revision() {
        return this.body?.paper.revision ?? this.order.revision ?? 1;
    }

    get sub() {
        const { paper } = this.body ?? {};
        return paper ? `${paper.supplier.name} · ${this.f.money(paper.total, paper.currency)}` : this.order.supplier?.name;
    }

    get house() {
        return this.body.paper.ship_to.name;
    }

    /** "Daniel Tan · orders@…", for the address of the contact. */
    nameOf = (address) => {
        const { contact } = this.body.email;
        return contact?.name && contact.email === address ? `${contact.name} · ${address}` : address;
    };

    setTo = (list) => this.put('draft', 'to', list);
    setCc = (list) => this.put('draft', 'cc', list);
    flip = (key) => this.put('draft', key, !this.draft[key]);

    size = (bytes) => (!bytes ? '—' : bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`);

    get attached() {
        return this.body.email.files.filter((file) => this.files.includes(file.uuid));
    }

    get others() {
        return this.body.email.files.filter((file) => !this.files.includes(file.uuid));
    }

    attach = (file) => {
        this.files = [...this.files, file.uuid];
    };

    detach = (file) => {
        this.files = this.files.filter((uuid) => uuid !== file.uuid);
    };

    showFull = () => {
        this.isFull = !this.isFull;
    };

    download = () => this.buying.pdf([this.order]);

    /** Prints the page as it is shown, from a frame of its own. */
    print = () => {
        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;width:0;height:0;border:0';
        document.body.append(frame);
        const page = frame.contentDocument;
        document.querySelectorAll('link[rel="stylesheet"],style').forEach((sheet) => page.head.append(sheet.cloneNode(true)));
        const size = page.createElement('style');
        size.textContent = '@page{size:A4;margin:12mm}';
        page.head.append(size);
        page.body.className = 'pk pk-po-print';
        page.body.append(document.querySelector('.pk-po-full .pk-po-paper').cloneNode(true));
        setTimeout(() => {
            frame.contentWindow.print();
            setTimeout(() => frame.remove(), 1000);
        }, 400);
    };

    get isBlocked() {
        return !this.draft || Boolean(this.body.refusal) || !this.draft.to.length || !this.draft.subject.trim();
    }

    markSent = async () => {
        const isSure = await this.flow.confirm({
            title: this.intl.t('pallet.ui.purchasing.mark-number-as-sent', { number: this.number }),
            body: this.intl.t('pallet.ui.purchasing.no-email-goes-out-use-this'),
            accept: this.intl.t('pallet.ui.purchasing.mark-sent'),
            icon: 'check',
        });
        if (isSure) {
            const answer = await this.act('mark', () => this.api.post(`purchase-orders/${this.order.uuid}/mark-sent`, { is_incoming: this.draft.is_incoming }));
            answer && this.finish(answer, this.intl.t('pallet.ui.purchasing.number-marked-as-sent', { number: this.number }));
        }
    };

    send = async (event) => {
        event?.preventDefault();
        const answer = await this.act('send', () => this.api.post(`purchase-orders/${this.order.uuid}/send`, { ...this.draft, files: this.files }));
        if (!answer) {
            this.isFull = false;
            return;
        }
        if (answer.send_error) {
            this.api.changed('purchase-orders');
            this.error = this.intl.t('pallet.ui.purchasing.it-did-not-go-out-why', { why: answer.send_error });
            this.isFull = false;
            return;
        }
        this.finish(answer, this.intl.t('pallet.ui.purchasing.number-sent-to-to', { number: this.number, to: this.draft.to.join(', ') }));
    };

    finish(answer, text) {
        this.api.changed('purchase-orders', 'stock');
        this.flow.toast(text);
        this.args.close(answer);
    }
}
