import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

module('Integration | Component | widget/stock-movement', function (hooks) {
    setupRenderingTest(hooks);

    test('it follows the dashboard period, and reports on 14 days without one', async function (assert) {
        const days = [];
        this.owner.register(
            'service:fetch',
            class extends Service {
                async get(url, params) {
                    days.push(params.days);
                    return {};
                }
            }
        );

        await render(hbs`<Widget::StockMovement @metricPeriod={{this.period}} />`);
        assert.dom('.pallet-widget-subtitle').hasText('Movement quantity by transaction type over 14 days');

        this.set('period', '7d');
        await settled();
        assert.dom('.pallet-widget-subtitle').hasText('Movement quantity by transaction type over 7 days');

        this.set('period', 'today');
        await settled();
        assert.dom('.pallet-widget-subtitle').hasText('Movement quantity by transaction type in the last 24 hours');
        assert.deepEqual(days, [14, 7, 1]);
    });
});
