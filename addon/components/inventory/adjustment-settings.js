import PkComponent, { tracked } from '../../utils/pk-component';

const blank = () => ({ code: '', direction: 'either', evidence: 'none', approval: 'limit' });

/** Who has to approve an adjustment and when, and what each reason asks for. Kept with Pallet's settings. */
export default class InventoryAdjustmentSettingsComponent extends PkComponent {
    @tracked draft = null;
    @tracked rules = [];
    @tracked saved = null;
    @tracked canEdit = false;

    constructor() {
        super(...arguments);
        this.load();
    }

    load = async () => {
        const body = await this.read('body', () => this.api.get('settings'));
        if (body && !this.isDestroying) {
            this.canEdit = body.can_edit;
            this.fill(body.settings);
        }
    };

    fill(settings) {
        const { adjustments: rules, notifications, general } = settings;
        this.currency = general?.currency;
        this.draft = {
            units: rules.approval_above ?? '',
            value: rules.approval_above_value === null || Number(rules.approval_above_value) === 0 ? '' : this.f.toMajor(rules.approval_above_value),
            hold: rules.hold_while_waiting !== false,
            tell: notifications?.adjustment_pending !== false,
        };
        // a reason without rules of its own follows the limits
        this.rules = rules.reason_codes.map((code, index) => ({ ...blank(), ...(rules.reason_rules.find((rule) => rule.code === code) ?? {}), code, key: index }));
        this.saved = this.shape;
    }

    get shape() {
        return JSON.stringify([this.draft, this.rules.map(({ code, direction, evidence, approval }) => [code, direction, evidence, approval])]);
    }

    get isChanged() {
        return this.saved !== null && this.shape !== this.saved;
    }

    get symbol() {
        return this.f.symbol(this.currency);
    }

    get choices() {
        return {
            direction: [
                { id: 'either', label: this.intl.t('pallet.ui.adjustments.either-way') },
                { id: 'decrease', label: this.intl.t('pallet.ui.adjustments.takes-away') },
                { id: 'increase', label: this.intl.t('pallet.ui.adjustments.adds') },
                { id: 'set', label: this.intl.t('pallet.ui.adjustments.sets-the-count') },
            ],
            evidence: [
                { id: 'none', label: this.intl.t('pallet.ui.adjustments.nothing') },
                { id: 'note', label: this.intl.t('pallet.ui.adjustments.a-note') },
                { id: 'photo', label: this.intl.t('pallet.ui.adjustments.a-photo') },
                { id: 'reference', label: this.intl.t('pallet.ui.adjustments.a-reference') },
            ],
            approval: [
                { id: 'limit', label: this.intl.t('pallet.ui.adjustments.over-the-limits') },
                { id: 'always', label: this.intl.t('pallet.ui.adjustments.always') },
                { id: 'never', label: this.intl.t('pallet.ui.adjustments.never') },
            ],
        };
    }

    flip = (key) => this.put('draft', key, !this.draft[key]);

    change = (rule, key, event) => {
        const { value } = event.target;
        this.rules = this.rules.map((one) => (one.key === rule.key ? { ...one, [key]: value } : one));
        this.error = null;
    };

    add = () => {
        this.rules = [...this.rules, { ...blank(), key: Math.max(-1, ...this.rules.map((rule) => rule.key)) + 1 }];
    };

    remove = (rule) => {
        this.rules = this.rules.filter((one) => one.key !== rule.key);
    };

    discard = () => this.fill(this.body.settings);

    save = async (event) => {
        event?.preventDefault();
        const rules = this.rules.filter((rule) => rule.code.trim()).map(({ code, direction, evidence, approval }) => ({ code: code.trim(), direction, evidence, approval }));
        const body = await this.act('save', () =>
            this.api.put('settings', {
                settings: {
                    adjustments: {
                        approval_above: this.draft.units === '' ? 0 : Number(this.draft.units),
                        approval_above_value: this.f.toMinor(this.draft.value) ?? 0,
                        hold_while_waiting: this.draft.hold,
                        reason_rules: rules,
                        reason_codes: rules.map((rule) => rule.code),
                    },
                    notifications: { adjustment_pending: this.draft.tell },
                },
            })
        );
        if (body) {
            this.body = body;
            this.fill(body.settings);
            this.api.changed('settings');
            this.flow.toast({ text: this.intl.t('pallet.ui.adjustments.adjustment-rules-saved') });
        }
    };

    back = () => this.openRoute('inventory.adjustments');
}
