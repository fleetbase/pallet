import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Service | pallet-dashboard', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const calls = (this.calls = []);
        const pending = (this.pending = []);

        this.owner.register(
            'service:fetch',
            class extends Service {
                get(path, query, options) {
                    calls.push({ path, query, options });
                    return new Promise((resolve, reject) => pending.push({ resolve, reject }));
                }
            }
        );

        this.service = this.owner.lookup('service:pallet-dashboard');
    });

    test('tiles that load together share one metrics/kpis request', async function (assert) {
        const first = this.service.loadKpis();
        const second = this.service.loadKpis();

        assert.strictEqual(first, second);
        assert.deepEqual(this.calls, [{ path: 'metrics/kpis', query: {}, options: { namespace: 'pallet/int/v1' } }]);

        this.pending[0].resolve({ total_skus: { value: 3 } });
        assert.deepEqual(await first, { total_skus: { value: 3 } });
    });

    test('a load after the request settled asks again', async function (assert) {
        const first = this.service.loadKpis();
        this.pending[0].resolve({});
        await first;

        this.service.loadKpis();
        assert.strictEqual(this.calls.length, 2);
    });

    test('a failed request is not kept, so the next load retries', async function (assert) {
        const first = this.service.loadKpis();
        this.pending[0].reject(new Error('boom'));
        await assert.rejects(first, /boom/);

        this.service.loadKpis();
        assert.strictEqual(this.calls.length, 2);
    });
});
