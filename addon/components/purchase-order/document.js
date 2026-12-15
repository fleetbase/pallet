import PurchaseOrderDetailsComponent from './details';
import { inject as service } from '@ember/service';
import { get } from '@ember/object';

/**
 * `PurchaseOrder::Document` — a purchase order read as a document (E3): who it is from and where it goes, its
 * lifecycle, the next step while goods are outstanding, its lines with how much of each came in, its totals,
 * and beside it the supplier, receiving and dates.
 *
 * Args: `@resource`, `@canReceive`, `@onReceive`, `@onEdit`.
 *
 * Receiving totals are the details component's (summed from the line items, outstanding clamped at zero).
 */
export default class PurchaseOrderDocumentComponent extends PurchaseOrderDetailsComponent {
    @service intl;

    get order() {
        return this.args.resource;
    }

    get isCancelled() {
        return this.order?.status === 'cancelled';
    }

    get statusTone() {
        return { received: 'ok', partial: 'warn', cancelled: 'critical' }[this.order?.status] ?? 'info';
    }

    /** Ordered → Receiving → Received; a cancelled order stops where it was. */
    get lifecycle() {
        const status = this.order?.status;
        const reached = status === 'received' ? 2 : status === 'partial' ? 1 : 0;
        const { linesComplete, lines } = this.receiving;
        const steps = [
            { id: 'ordered', detail: this.order?.order_date_at ?? this.order?.created_at, date: true },
            { id: 'receiving', detail: lines ? this.intl.t('purchase-order.document.lines-in', { done: linesComplete, total: lines }) : null },
            { id: 'received', detail: status === 'received' ? this.order?.updated_at : null, date: status === 'received' },
        ];
        return steps.map((step, index) => ({
            ...step,
            label: this.intl.t(`purchase-order.document.steps.${step.id}`),
            state: this.isCancelled
                ? index <= reached
                    ? 'done'
                    : 'todo'
                : index < reached
                  ? 'done'
                  : index === reached && status !== 'received'
                    ? 'current'
                    : index <= reached
                      ? 'done'
                      : 'todo',
        }));
    }

    get lines() {
        return (this.order?.items ?? []).map((item) => {
            const ordered = Number(item.quantity) || 0;
            const received = Number(item.quantity_received) || 0;
            const percent = ordered ? Math.min(100, Math.round((received / ordered) * 100)) : 0;
            return { item, ordered, received, percent, complete: ordered > 0 && received >= ordered };
        });
    }

    /** "Pacific Steel Supply" → "PS". The supplier is an async relationship, a proxy, so it is read with `get`. */
    get supplierInitials() {
        const words = String((this.order && get(this.order, 'supplier.name')) ?? '')
            .split(/\s+/)
            .filter(Boolean);
        return words
            .slice(0, 2)
            .map((word) => word[0].toUpperCase())
            .join('');
    }

    get currency() {
        return this.order?.currency ?? this.order?.items?.[0]?.currency ?? 'USD';
    }

    get subtotal() {
        return (this.order?.items ?? []).reduce((sum, item) => sum + (Number(item.total_price) || 0), 0);
    }

    /** The stored total when the server gave one, else the lines summed. */
    get total() {
        const stored = Number(this.order?.total_value);
        return Number.isFinite(stored) && stored > 0 ? stored : this.subtotal;
    }
}
