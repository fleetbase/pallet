import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | context-panel', function (hooks) {
    setupRenderingTest(hooks);

    test('it renders nothing until a record is focused', async function (assert) {
        await render(hbs`<ContextPanel />`);

        assert.dom('.next-content-overlay').doesNotExist();
    });

    test('it renders the registered panel for the focused record and clears it', async function (assert) {
        const contextPanel = this.owner.lookup('service:context-panel');
        const supplier = this.owner.lookup('service:store').createRecord('supplier', { public_id: 'supplier_1', name: 'North Trading' });

        await render(hbs`<ContextPanel />`);
        contextPanel.focus(supplier);
        await settled();

        assert.dom('.next-content-overlay').includesText('North Trading');

        contextPanel.clear();
        await settled();

        assert.dom('.next-content-overlay').doesNotExist();
    });
});
