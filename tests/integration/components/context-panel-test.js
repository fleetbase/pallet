import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setComponentTemplate } from '@ember/component';
import templateOnly from '@ember/component/template-only';

module('Integration | Component | context-panel', function (hooks) {
    setupRenderingTest(hooks);

    test('it renders nothing until a record is focused', async function (assert) {
        await render(hbs`<ContextPanel />`);

        assert.dom('.next-content-overlay').doesNotExist();
    });

    test('it renders the registered panel for the focused record and clears it', async function (assert) {
        this.owner.register('component:a-panel', setComponentTemplate(hbs`<div class="next-content-overlay">{{@context.public_id}}</div>`, templateOnly()));
        const contextPanel = this.owner.lookup('service:context-panel');
        contextPanel.registry = { salesOrder: { viewing: { component: 'a-panel', componentArguments: [] } } };
        const order = this.owner.lookup('service:store').createRecord('sales-order', { public_id: 'sales_order_1', customer_reference_code: 'SO-1001' });

        await render(hbs`<ContextPanel />`);
        contextPanel.focus(order);
        await settled();

        assert.dom('.next-content-overlay').exists();

        contextPanel.clear();
        await settled();

        assert.dom('.next-content-overlay').doesNotExist();
    });
});
