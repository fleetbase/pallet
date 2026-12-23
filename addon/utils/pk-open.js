import { getOwner } from '@ember/application';

/**
 * The flows one area opens for another: adjust a stock row, put it away, move or transfer it, plan its count, order
 * more of it, hold it. Each takes the `flow` service and what the flow is about, so its name, width and label live here.
 */
const label = (flow, key) => getOwner(flow).lookup('service:intl').t(`pallet.ui.producttabs.${key}`);

/** @param {{ product, row }} args the product, and the stock row when one is meant */
export const adjust = (flow, args, options) => flow.sheet('product/adjust', args, { width: 640, label: label(flow, 'adjust-stock'), ...options });

export const putAway = (flow, args, options) => flow.sheet('inventory/putaway', args, { width: 760, label: label(flow, 'put-away'), ...options });

export const move = (flow, args, options) => flow.sheet('inventory/move', args, { width: 640, label: label(flow, 'move-stock'), ...options });

/** @param {{ product, quantity, from, to }} args `from` and `to` are warehouses `{ uuid, name }` */
export const transfer = (flow, args, options) => flow.sheet('stock-transfer/create', args, { width: 900, label: label(flow, 'transfer-stock'), ...options });

/** @param {{ product, warehouse, row }} args */
export const planCount = (flow, args, options) => flow.sheet('cycle-count/plan', args, { width: 900, label: label(flow, 'plan-a-count'), ...options });

/** @param {{ product, quantity, supplier }} args */
export const createPurchaseOrder = (flow, args, options) => flow.sheet('purchase-order/create', args, { width: 1100, label: label(flow, 'new-purchase-order'), ...options });

/** @param {{ product, quantity, warehouse }} args */
export const hold = (flow, args, options) => flow.sheet('inventory/hold', args, { width: 640, label: label(flow, 'reserve-stock'), ...options });

/** @param {{ id }} args a hold to look at, or to let go if it is still on */
export const releaseHold = (flow, args, options) => flow.sheet('inventory/hold-release', args, { width: 640, ...options });

/** @param {{ id }} args a hold to put on a pick list */
export const allocateHold = (flow, args, options) => flow.sheet('inventory/hold-allocate', args, { width: 720, ...options });

const DOCUMENTS = {
    'purchase-order': 'orders.purchase-orders.details',
    'sales-order': 'orders.sales-orders.details',
    transfer: 'operations.transfers.details',
    count: 'operations.cycle-counts.details',
    wave: 'operations.waves.details',
    'pick-list': 'operations.pick-lists.details',
    product: 'catalog.products.index.details',
};

/** Whether `openDocument` knows where a link leads. */
/** Documents that open over their list, which keeps the open one in its address. */
const OVER = {
    adjustment: 'inventory.adjustments',
    'kit-build': 'inventory.kits',
    reservation: 'operations.reservations',
    lot: 'inventory.batches',
    return: 'orders.returns',
};

export const canOpen = (link) => Boolean(DOCUMENTS[link?.kind] ?? OVER[link?.kind]);

/** Opens the order, transfer or count a ledger row came from. `link` is `{ kind, id }`. */
export const openDocument = (component, link) =>
    OVER[link?.kind] ? component.openRoute(OVER[link.kind], { queryParams: { open: link.id } }) : DOCUMENTS[link?.kind] && component.openRoute(DOCUMENTS[link.kind], link.id);

/** @param {string} id a lot's public id; shows where it came from and where it went */
export const traceLot = (component, id) => component.openRoute('inventory.batches', { queryParams: { open: id, show: 'trace' } });

/** @param {string} id a product's public id; shows its lots by expiry and the order they are picked in */
export const openExpiry = (component, id) => component.openRoute('inventory.batches', { queryParams: { open: id, show: 'expiry' } });

/** @param {{ row }} args a stock row whose units go into quality control */
export const quarantine = (flow, args, options) => flow.sheet('batch/quarantine', args, { width: 560, ...options });

/* ── Picking, packing, shipping and returns ─────────────────────────────── */

export const createWave = (flow, args = {}, options) => flow.sheet('wave/create', args, { width: 1000, ...options });

/** @param {{ wave }} args */
export const releaseWave = (flow, args, options) => flow.dialog('wave/release', args, { width: 680, ...options });

/** @param {{ order }} args the uuid of an order to start with, or none to choose */
export const createPickList = (flow, args = {}, options) => flow.sheet('pick-list/create', args, { width: 820, ...options });

/** @param {{ lists, wave }} args */
export const assignPicks = (flow, args, options) => flow.dialog('pick-list/assign', args, { width: 560, ...options });

/** @param {{ list }} args a list whose picker passes the rest on */
export const handOverPicks = (flow, args, options) => flow.dialog('pick-list/assign', args, { width: 560, ...options });

/** @param {{ list, stop, found }} args */
export const shortPick = (flow, args, options) => flow.dialog('pick-list/short', args, { width: 600, ...options });

/** Pack stations, boxes, weights and what a pick short does. */
export const fulfilSettings = (flow, args = {}, options) => flow.sheet('pick-list/settings', args, { width: 640, ...options });

/** @param {{ order }} args `{ id, number }` */
export const shipOrder = (flow, args, options) => flow.sheet('sales-order/ship', args, { width: 1000, ...options });

/** @param {{ shipment }} args one that is held, with what it needs */
export const settleShipment = (flow, args, options) => flow.dialog('sales-order/settle', args, { width: 720, ...options });

/** @param {{ order }} args `{ id, number }`, or none to look one up */
export const createReturn = (flow, args = {}, options) => flow.sheet('sales-order/return', args, { width: 1000, ...options });

/* ── Warehouses ─────────────────────────────────────────────────────────── */

/** @param {{ id, focus }} args a warehouse to edit, or none to add one; `focus` is the part to start at */
export const editWarehouse = (flow, args = {}, options) => flow.sheet('warehouse/edit', args, { width: args.id ? 720 : 1000, ...options });

/** @param {{ warehouse }} args the one to make the default, or none to choose */
export const makeDefaultWarehouse = (flow, args = {}, options) => flow.dialog('warehouse/make-default', args, { width: 560, ...options });

/* ── Zones and locations ────────────────────────────────────────────────── */

/** @param {{ warehouse, zone }} args */
export const editZone = (flow, args, options) => flow.sheet('warehouse-zone/edit', args, { width: 720, ...options });

/** @param {{ warehouse, zone }} args */
export const generateLocations = (flow, args, options) => flow.sheet('bin-location/generate', args, { width: 1000, ...options });

/** @param {{ location, warehouse }} args */
export const editLocation = (flow, args, options) => flow.sheet('bin-location/edit', args, { width: 720, ...options });

/** @param {{ warehouse, locations }} args `locations` empty means every one */
export const printLocationLabels = (flow, args, options) => flow.sheet('bin-location/labels', args, { width: 720, ...options });

/** @param {{ location, locations, warehouse }} args */
export const blockLocation = (flow, args, options) => flow.sheet('bin-location/block', args, { width: 760, ...options });

/** @param {{ location, warehouse }} args */
export const moveContents = (flow, args, options) => flow.sheet('bin-location/move', args, { width: 900, ...options });

/** @param {{ location, warehouse }} args */
export const mergeLocation = (flow, args, options) => flow.sheet('bin-location/merge', args, { width: 900, ...options });

/** @param {{ locations, warehouse }} args */
export const editCapacity = (flow, args, options) => flow.sheet('bin-location/capacity', args, { width: 820, ...options });

/** @param {{ locations }} args */
export const unblockLocation = (flow, args, options) => flow.dialog('bin-location/unblock', args, { width: 520, ...options });

/** @param {{ locations, warehouse }} args what still uses them is shown first, each with a way out */
export const retireLocation = (flow, args, options) => flow.dialog('bin-location/retire', args, { width: 700, ...options });

/** @param {{ location }} args why it is blocked or retired, and the way back */
export const openLocationCard = (flow, args, options) => flow.dialog('bin-location/card', args, { width: 520, ...options });

/* ── Label printers and recall notices ──────────────────────────────────── */

/** The organization's label printers: add, change, remove, send a test label. */
export const managePrinters = (flow, args = {}, options) => flow.sheet('warehouse/printers', args, { width: 980, ...options });

/** @param {{ id }} args a lot whose customers are written to about its recall */
export const notifyRecall = (flow, args, options) => flow.sheet('batch/notify', args, { width: 900, ...options });

/** @param {{ location }} args with its `barcode`, if it has one */
export const setLocationBarcode = (flow, args, options) => flow.dialog('bin-location/barcode', args, { width: 460, ...options });
