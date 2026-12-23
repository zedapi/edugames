import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { it } from 'node:test';
import vm from 'node:vm';

const view = readFileSync(resolve('resources/views/pages/billing/history.blade.php'), 'utf8');

it('names the payment in the refund window after it is opened', () => {
    const source = view.slice(
        view.indexOf('window.paymentRefundRequest ='),
        view.indexOf("document.addEventListener('click'"),
    );
    const window = { location: { hash: '' } };
    vm.runInNewContext(source, { window });

    const page = window.paymentHistoryPage({ texts: { payment: ':reference payment' } });
    page.openRefund('public-id', 'PAY-1');

    const expression = view.match(/x-text="(refundPaymentLabel[^"]*)"/)[1];

    assert.equal(vm.runInNewContext(`with (page) { ${expression} }`, { page }), 'PAY-1 payment');
});
