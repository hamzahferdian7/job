const assert = require('node:assert/strict');
const { actionState } = require('../assets/js/review-voucher-ui.js');

/** Caption: matriks ini menjaga tombol hanya muncul pada kombinasi garapan dan voucher yang sah. */
const active = { id: 11, status: 'ACTIVE', voucher_code: 'BCM50-ACTIVE' };
const used = { id: 12, status: 'USED', voucher_code: 'BCM50-USED' };
const issued = { id: 13, status: 'ACTIVE', voucher_code: 'BCM50-ISSUED' };

assert.deepEqual(actionState({ status: 'DP_MASUK' }, {}, false), { type: 'hidden' });
assert.deepEqual(actionState({ status: 'DELETE' }, { available_vouchers: [active] }, true), { type: 'hidden' });
assert.deepEqual(actionState({ status: 'PROSES_DESAIN' }, {}, true), { type: 'hidden' });
assert.equal(actionState({ status: 'PROSES_DESAIN' }, { available_vouchers: [active] }, true).type, 'use');
assert.equal(actionState({ status: 'PROSES_DESAIN' }, { available_vouchers: [active] }, true).voucher.id, 11);
assert.equal(actionState({ status: 'PROSES_DESAIN' }, { used_voucher_on_job: used, available_vouchers: [active] }, true).type, 'used');
assert.equal(actionState({ status: 'SELESAI' }, { used_voucher_on_job: used }, true).type, 'earn');
assert.equal(actionState({ status: 'SELESAI' }, { source_voucher: issued, used_voucher_on_job: used }, true).type, 'earned');

console.log('review-voucher-ui: matriks tombol Dapat, Gunakan, dan Terpakai lulus');
