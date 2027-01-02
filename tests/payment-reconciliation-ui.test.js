'use strict';

/** Caption UI: kontrol dashboard dipicu di DOM terisolasi tanpa token atau transaksi produksi. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class FakeClassList {
  constructor() { this.values = new Set(); }
  toggle(name, force) {
    if (force === undefined) force = !this.values.has(name);
    if (force) this.values.add(name); else this.values.delete(name);
    return force;
  }
  contains(name) { return this.values.has(name); }
}

class FakeElement {
  constructor(id, dataset = {}) {
    this.id = id;
    this.dataset = dataset;
    this.classList = new FakeClassList();
    this.listeners = {};
    this.attributes = {};
    this.hidden = false;
    this.disabled = false;
    this.textContent = '';
    this.innerHTML = '';
    this.value = 'ALL';
    this.focused = false;
    this.scrolled = false;
    this.open = false;
    this.selectedValue = null;
  }
  addEventListener(type, handler) { this.listeners[type] = handler; }
  dispatch(type, extra = {}) { return this.listeners[type]?.({ target: this, ...extra }); }
  click() { return this.dispatch('click'); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return this.attributes[name] ?? null; }
  focus() { this.focused = true; }
  scrollIntoView() { this.scrolled = true; }
  showModal() { this.open = true; }
  close() { this.open = false; this.listeners.close?.(); }
  replaceChildren(...children) { this.children = children; this.value = children[0]?.value || ''; }
  querySelector(selector) {
    if (selector === 'input[name="proof_target"]:checked' && this.selectedValue) return { value: this.selectedValue };
    return null;
  }
}

const ids = [
  'pageNotice', 'countUnmatched', 'countAmbiguous', 'countWaitingProof', 'countMatched',
  'matchWindow', 'refreshNotice', 'adminActions', 'adminToggle', 'transactionsState', 'transactionsTableWrap',
  'transactionsBody', 'proofState', 'proofTableWrap', 'proofBody', 'ledgerState',
  'ledgerTableWrap', 'ledgerBody', 'refreshButton', 'reconcileButton', 'themeButton',
  'danaReview', 'danaReminder', 'danaHistory', 'danaDevice', 'danaRrn', 'danaVerify', 'danaLast', 'danaPing', 'danaResult',
  'statusFilter', 'salesFilter', 'proofSection', 'proofHeading', 'listenersState', 'listenerList',
  'transactionsPagination', 'transactionsPaginationSummary', 'transactionsMoreButton',
  'proofPagination', 'proofPaginationSummary', 'proofMoreButton',
  'ledgerPagination', 'ledgerPaginationSummary', 'ledgerMoreButton',
  'tokenDialog', 'listenerToken', 'copyTokenButton', 'closeTokenButton',
  'proofDialog', 'proofDialogContext', 'proofChoiceForm', 'proofChoiceList',
  'overpaymentConfirmation', 'confirmOverpayment', 'overpaymentExplanation', 'proofChoiceError',
  'mitraDepositDialog', 'mitraDepositForm', 'mitraDepositContext', 'mitraDepositSource', 'mitraDepositPartner',
  'mitraDepositConfirmed', 'mitraDepositError', 'cancelMitraDepositButton', 'saveMitraDepositButton',
  'cancelProofChoiceButton', 'confirmProofChoiceButton',
  'deleteProofDialog', 'deleteProofContext', 'cancelDeleteProofButton',
  'softDeleteProofButton', 'permanentDeleteProofButton',
  'imagePreviewDialog', 'imagePreviewHeading', 'imagePreview', 'imageOriginalLink', 'closeImagePreviewButton',
];
const elements = new Map(ids.map(id => [id, new FakeElement(id)]));
const statusButtons = [
  new FakeElement('metricUnmatched', { status: 'UNMATCHED' }),
  new FakeElement('metricAmbiguous', { status: 'AMBIGUOUS' }),
  new FakeElement('metricMatched', { status: 'MATCHED' }),
];
const proofButton = new FakeElement('metricProof', { proofFocus: 'true' });
const documentElement = new FakeElement('html');
const fetchCalls = [];
const intervals = [];
const timeouts = [];
const documentListeners = {};
const eventSources = [];
const createdDownloads = [];
let copiedText = '';
const storage = new Map([
  ['job_token', 'test-jwt'],
  ['job_user', JSON.stringify({ permissions: ['job_admin', 'job_finance'] })],
]);

const dashboardPayload = {
  summary: { unmatched: 2, ambiguous: 1, matched: 4, total: 7 },
  proof_summary: { waiting_bank: 1, ocr_failed: 0, ambiguous: 0, total: 1 },
  match_window_minutes: 30,
  generated_at: '2026-10-18 09:00:00',
  mitra_partners: [{ id: 2, name: 'Mitra Uji' }],
  listeners: [{
    id: 1, device_label: 'HP BRImo WA Utama •••877', sales_name: 'Ferdian', sales_label: 'Sales 1',
    owner_name: 'M. Hamzah Ferdian N',
    operational_identity: {
      owner_name: 'M. Hamzah Ferdian N',
      primary: { session_id: 'main', role: 'WA Utama', phone_hint: '877', activity_note: 'Paling sering aktif' },
      secondary: { session_id: 'sales1', role: 'Sales 1', phone_hint: '12285', activity_note: '' },
    },
    bank_name: 'BRI', bank_account_last4: '1531', bank_holder: 'M Hamzah Ferdian N',
    enabled: true, configured: true, phone_last3: null, last_seen_at: '2026-10-18 08:40:00', last_transaction_at: '2025-09-17 17:10:00',
  }, {
    id: 2, device_label: 'HP BRImo Marnoto', sales_name: 'Marnoto', sales_label: 'Marnoto',
    owner_name: 'Marnoto', bank_name: 'BRI', bank_account_last4: '1504', bank_holder: 'Marnoto',
    enabled: true, configured: true, phone_last3: null, last_seen_at: '2026-10-18 08:35:00',
  }],
  transactions: [{
    id: 11, transaction_at: '2026-10-18 08:40:00', amount: 2000000, status: 'MATCHED',
    matched_job_id: 8, customer_name: 'Asmo Bluto', order_number: 'JO-20261018-001',
    payment_sequence: 1, raw_text: 'Dana masuk Rp2.000.000', listener_sales_name: 'Ferdian',
    bank_name: 'BRI', bank_account_last4: '1531', parse_method: 'REGEX',
  }, {
    id: 14, transaction_at: '2026-10-18 08:42:00', amount: 10123, status: 'UNMATCHED',
    matched_job_id: null, raw_text: 'Dana masuk Rp10.123', listener_sales_name: 'Ferdian',
    bank_name: 'BRI', bank_account_last4: '1531', parse_method: 'REGEX',
    manual_candidates: [{
      proof_id: 22, target_type: 'QUOTE', id: 3, reference: 'SQ-20261018-003',
      customer_name: 'Pak Bos', status: 'PENAWARAN', remaining_amount: 25600,
      proof_sender_phone: '6281234567890', delivery_count: 2,
    }],
  }, {
    id: 6, transaction_at: '2026-10-18 16:42:20', amount: 8900000, status: 'DELETED',
    matched_job_id: null, raw_text: 'Setor Tunai Tanpa Kartu Rp8.900.000', listener_sales_name: 'Ferdian',
    bank_name: 'BRI', bank_account_last4: '1531', parse_method: 'REGEX',
    parse_note: 'Setor tunai pemilik rekening; disimpan di Trash.',
    match_note: 'Dipindahkan otomatis ke Trash; data tetap disimpan untuk audit.',
  }, {
    id: 15, transaction_at: '2026-10-19 14:17:07', amount: 0, display_amount: 9914240, status: 'IGNORED',
    matched_job_id: null,
    raw_text: 'Judul : BRImo| Isi : 19/10/2026 14:17:07 - Transaksi Pembelian QRIS sebesar Rp9.914.240,00 BERHASIL. | Lengkap : 19/10/2026 14:17:07 - Transaksi Pembelian QRIS sebesar Rp9.914.240,00 BERHASIL.',
    listener_sales_name: 'Ferdian', bank_name: 'BRI', bank_account_last4: '1531', parse_method: 'REGEX',
    parse_note: 'Transaksi Pembelian QRIS adalah pengeluaran pemilik rekening.',
  }],
  proofs: [{
    id: 21, message_at: '2026-10-18 08:39:00', sender_phone: '6281234567890',
    provider: 'evolution', ocr_amount: 2000000, status: 'MATCHED', target_id: 8,
    order_number: 'JO-20261018-001', customer_name: 'Asmo Bluto',
    attachment_url: '/designs/bukti-tf/2026/10/test.jpg', target_sales_name: 'Ferdian',
    current_payment_position: { status: 'DP', net_total: 3000000, paid_total: 2000000, remaining_amount: 1000000, overpayment_amount: 0 },
    matched_payment_snapshot: { status: 'DP', net_total: 2500000, paid_total: 2000000, remaining_amount: 500000, overpayment_amount: 0 },
    net_total_change: 500000,
  }, {
    id: 22, message_at: '2026-10-18 08:42:00', sender_phone: '6281234567890',
    provider: 'whatsapp-web-js:main', ocr_amount: 10123, status: 'AMBIGUOUS', target_id: null,
    match_note: 'Nomor memiliki beberapa kandidat job yang sama kuat.',
    attachment_url: '/designs/bukti-tf/2026/10/ambigu.jpg',
    target_sales_name: 'Ferdian',
    delivery_count: 2,
    candidate_snapshot: [{
      target_type: 'QUOTE', id: 3, reference: 'SQ-20261018-003', customer_name: 'Pak Bos',
      status: 'PENAWARAN', remaining_amount: 25600,
    }],
  }],
  ledger: [{
    id: 31, job_id: 8, amount: 2000000, method: 'transfer',
    proof_url: '/designs/bukti-tf/2026/10/test.jpg', created_at: '2026-10-18 08:40:01',
    transaction_id: 11, order_number: 'JO-20261018-001', customer_name: 'Asmo Bluto',
    job_status: 'DP_MASUK', payment_sequence: 1, settlement_status: 'DP', remaining_amount: 500000,
    listener_sales_name: 'Ferdian',
  }, {
    id: 32, job_id: 9, amount: 2500000, method: 'transfer',
    proof_url: '/designs/bukti-tf/2026/10/test-lunas.jpg', created_at: '2026-10-18 08:41:01',
    transaction_id: 12, order_number: 'JO-20261018-002', customer_name: 'Pelanggan Lunas',
    job_status: 'DP_MASUK', payment_sequence: 1, settlement_status: 'LUNAS', remaining_amount: 0,
    listener_sales_name: 'Ferdian',
  }, {
    id: 33, job_id: 10, amount: 2600000, method: 'transfer',
    proof_url: '/designs/bukti-tf/2026/10/test-lebih.jpg', created_at: '2026-10-18 08:42:01',
    transaction_id: 13, order_number: 'JO-20261018-003', customer_name: 'Pelanggan Lebih',
    job_status: 'DP_MASUK', payment_sequence: 1, settlement_status: 'LEBIH_BAYAR', overpayment_amount: 100000,
    listener_sales_name: 'Ferdian',
  }],
};

// Caption fixture panjang: setiap daftar melewati lima baris agar kontrol ringkas dapat diuji.
dashboardPayload.transactions.push(...Array.from({ length: 4 }, (_, index) => ({
  id: 40 + index, transaction_at: `2026-10-17 0${9 - index}:00:00`, amount: 50000 + index,
  status: index % 2 ? 'MATCHED' : 'UNMATCHED', matched_job_id: index % 2 ? 8 : null,
  customer_name: index % 2 ? `Pelanggan lama ${index}` : null, order_number: index % 2 ? `JO-LAMA-${index}` : null,
  raw_text: `Mutasi lama ${index}`, listener_sales_name: index % 2 ? 'Ferdian' : 'Marnoto',
  bank_name: 'BRI', bank_account_last4: index % 2 ? '1531' : '1504', parse_method: 'REGEX',
})));
dashboardPayload.proofs.push(...Array.from({ length: 4 }, (_, index) => ({
  id: 50 + index, message_at: `2026-10-17 0${9 - index}:00:00`, sender_phone: '6281234567890',
  provider: 'evolution', ocr_amount: 50000 + index, status: 'WAITING_BANK', target_id: 8,
  order_number: `JO-BUKTI-${index}`, customer_name: `Bukti lama ${index}`,
  target_sales_name: index % 2 ? 'Ferdian' : 'Marnoto', attachment_url: `/designs/bukti-tf/2026/10/lama-${index}.jpg`,
})));
dashboardPayload.ledger.push(...Array.from({ length: 4 }, (_, index) => ({
  id: 60 + index, job_id: 8, amount: 50000 + index, method: 'transfer',
  proof_url: `/designs/bukti-tf/2026/10/ledger-${index}.jpg`, created_at: `2026-10-17 0${9 - index}:00:00`,
  transaction_id: 40 + index, order_number: `JO-RIWAYAT-${index}`, customer_name: `Riwayat lama ${index}`,
  job_status: 'DP_MASUK', payment_sequence: 1, settlement_status: 'DP', remaining_amount: 500000,
  listener_sales_name: index % 2 ? 'Ferdian' : 'Marnoto',
})));

const context = {
  console,
  Date,
  Intl,
  Promise,
  Option: class { constructor(text, value) { this.text = text; this.value = value; } },
  localStorage: {
    getItem: key => storage.get(key) ?? null,
    setItem: (key, value) => storage.set(key, String(value)),
  },
  document: {
    hidden: false,
    documentElement,
    body: { appendChild() {} },
    addEventListener: (type, handler) => { documentListeners[type] = handler; },
    getElementById: id => elements.get(id) || null,
    querySelectorAll: selector => selector === '[data-status]' ? statusButtons : [],
    querySelector: selector => selector === '[data-proof-focus]' ? proofButton : null,
    createElement: tagName => {
      const element = new FakeElement(`created-${tagName}`);
      element.click = () => createdDownloads.push({ href: element.href, download: element.download });
      element.remove = () => { element.removed = true; };
      return element;
    },
  },
  fetch: async (url, options = {}) => {
    fetchCalls.push({ url, options });
    const isPost = (options.method || 'GET') === 'POST';
    const request = isPost ? JSON.parse(String(options.body || '{}')) : {};
    let postResult = { checked: 3, matched: 1 };
    if (request.action === 'rotate_listener_token') postResult = { token: 'brimo_test_token_12345678901234567890' };
    if (request.action === 'assign_bank_target') postResult = { status: 'MATCHED' };
    if (request.action === 'assign_mitra_deposit') postResult = { status: 'MATCHED', mitra_payment_id: 7, mitra_name: 'Mitra Uji' };
    if (request.action === 'restore_bank_transaction') postResult = { status: 'IGNORED' };
    if (request.action === 'download_listener_macro') {
      return {
        ok: true,
        status: 200,
        headers: { get: name => name === 'Content-Disposition' ? 'attachment; filename="MacroDroid_BRImo_Ferdian_1531.mdr"' : null },
        blob: async () => new Blob(['macro-test']),
        json: async () => ({}),
      };
    }
    return {
      ok: true,
      status: isPost ? 200 : 200,
      headers: { get: () => null },
      blob: async () => new Blob([]),
      json: async () => isPost
        ? { success: true, result: postResult }
        : { success: true, data: dashboardPayload },
    };
  },
  navigator: {
    clipboard: { writeText: async value => { copiedText = String(value); } },
  },
  window: {
    confirm: () => true,
    setInterval: (handler, delay) => { intervals.push({ handler, delay }); return intervals.length; },
    setTimeout: (handler, delay) => { timeouts.push({ handler, delay }); return timeouts.length; },
    URL: {
      createObjectURL: () => 'blob:macro-test',
      revokeObjectURL() {},
    },
    EventSource: class {
      constructor(url) { this.url = url; this.listeners = {}; eventSources.push(this); }
      addEventListener(type, handler) { this.listeners[type] = handler; }
      emit(type) { this.listeners[type]?.({ data: '{}' }); }
    },
  },
};
context.globalThis = context;

const source = fs.readFileSync(path.join(__dirname, '..', 'assets/js/payment-reconciliation.js'), 'utf8');
vm.runInNewContext(source, context, { filename: 'payment-reconciliation.js' });

const settle = async () => {
  for (let index = 0; index < 8; index++) await new Promise(resolve => setImmediate(resolve));
};
const renderedRowCount = element => (element.innerHTML.match(/<tr\b/g) || []).length;

(async () => {
  await settle();
  assert.equal(fetchCalls.length, 1, 'Inisialisasi harus memuat satu snapshot.');
  assert.match(elements.get('transactionsBody').innerHTML, /Asmo Bluto/);
  assert.match(elements.get('listenerList').innerHTML, /HP BRImo WA Utama •••877/);
  assert.match(elements.get('listenerList').innerHTML, /M\. Hamzah Ferdian N/);
  assert.match(elements.get('listenerList').innerHTML, /listener-card owner-ferdian/);
  assert.match(elements.get('listenerList').innerHTML, /listener-card owner-marnoto/);
  assert.equal((elements.get('listenerList').innerHTML.match(/listener-card-chip/g) || []).length, 2, 'Setiap rekening harus memiliki chip kartu berbasis CSS.');
  assert.match(elements.get('listenerList').innerHTML, /Nomor utama[\s\S]+WA Utama · WA •••877/);
  assert.match(elements.get('listenerList').innerHTML, /Nomor kedua[\s\S]+Sales 1 · WA •••12285/);
  assert.doesNotMatch(elements.get('listenerList').innerHTML, /Sales 1 · WA •••877/);
  // Kontak HP tidak boleh menggantikan waktu mutasi, termasuk saat rekening masih kosong.
  assert.match(elements.get('listenerList').innerHTML, /<dt>Transaksi terakhir<\/dt><dd>[^<]*2025/);
  assert.match(elements.get('listenerList').innerHTML, /<dt>Kontak terakhir<\/dt><dd>[^<]*2026[^<]*08[.:]35/);
  assert.doesNotMatch(elements.get('listenerList').innerHTML, /<dd>Belum ada<\/dd>/);
  assert.doesNotMatch(elements.get('listenerList').innerHTML, /webhook/i);
  assert.match(elements.get('listenerList').innerHTML, /Ganti & unduh setelan/);
  assert.match(elements.get('transactionsBody').innerHTML, /Pilih job/);
  assert.match(elements.get('transactionsBody').innerHTML, /Masuk Trash/);
  assert.match(elements.get('transactionsBody').innerHTML, /Pulihkan/);
  assert.match(elements.get('transactionsBody').innerHTML, /owner-ferdian/);
  assert.match(elements.get('transactionsBody').innerHTML, /owner-ferdian state-matched/);
  assert.match(elements.get('transactionsBody').innerHTML, /owner-ferdian state-unmatched/);
  assert.match(elements.get('transactionsBody').innerHTML, /owner-ferdian state-neutral/);
  assert.match(elements.get('transactionsBody').innerHTML, /owner-marnoto state-unmatched/);
  assert.match(elements.get('transactionsBody').innerHTML, /account-owner-name[^>]*>Ferdian</);
  assert.match(elements.get('transactionsBody').innerHTML, /Rp(?:&nbsp;|\s)*9\.914\.240/);
  assert.equal((elements.get('transactionsBody').innerHTML.match(/Transaksi Pembelian QRIS sebesar/g) || []).length, 1, 'Isi dan Lengkap yang identik tidak boleh tampil ganda.');
  assert.match(elements.get('proofBody').innerHTML, /attachment-thumbnail/);
  assert.match(elements.get('proofBody').innerHTML, /owner-ferdian state-matched/);
  assert.match(elements.get('proofBody').innerHTML, /owner-ferdian state-unmatched/);
  assert.match(elements.get('proofBody').innerHTML, /Sisa sekarang Rp\s+1\.000\.000/);
  assert.match(elements.get('proofBody').innerHTML, /Saat dicocokkan: DP, sisa Rp\s+500\.000\./);
  assert.match(elements.get('proofBody').innerHTML, /Total Nota berubah \+Rp\s+500\.000 setelah pembayaran\./);
  assert.doesNotMatch(elements.get('proofBody').innerHTML, />Buka bukti</);
  assert.doesNotMatch(elements.get('proofBody').innerHTML, /Pilih job/);
  assert.match(elements.get('proofBody').innerHTML, /Dikirim 2x/);
  assert.match(elements.get('proofBody').innerHTML, /Hapus…/);
  assert.match(elements.get('ledgerBody').innerHTML, /DP ke-1/);
  assert.match(elements.get('ledgerBody').innerHTML, /Pelunasan/);
  assert.match(elements.get('ledgerBody').innerHTML, /Lebih bayar/);
  assert.match(elements.get('ledgerBody').innerHTML, /Saldo lebih/);
  assert.match(elements.get('ledgerBody').innerHTML, /owner-ferdian state-matched/);
  assert.match(elements.get('ledgerBody').innerHTML, /attachment-thumbnail/);
  assert.doesNotMatch(elements.get('ledgerBody').innerHTML, /Pratinjau lampiran/);
  assert.equal(renderedRowCount(elements.get('transactionsBody')), 5, 'Arus bank harus diawali lima baris terbaru.');
  assert.equal(renderedRowCount(elements.get('proofBody')), 5, 'Antrean race harus diawali lima baris terbaru.');
  assert.equal(renderedRowCount(elements.get('ledgerBody')), 5, 'Riwayat harus diawali lima baris terbaru.');
  assert.equal(elements.get('transactionsPagination').hidden, false);
  assert.equal(elements.get('transactionsMoreButton').textContent, 'Lihat lainnya');
  assert.match(elements.get('salesFilter').innerHTML, /Ferdian/);
  assert.match(elements.get('salesFilter').innerHTML, /Marnoto/);
  assert.equal(elements.get('adminActions').hidden, false, 'Admin harus melihat rekonsiliasi ulang.');

  elements.get('transactionsMoreButton').click();
  assert.equal(renderedRowCount(elements.get('transactionsBody')), 8, 'Lihat lainnya harus membuka sisa arus bank.');
  assert.equal(elements.get('transactionsMoreButton').textContent, 'Tampilkan 5 terbaru');
  elements.get('proofMoreButton').click();
  assert.equal(renderedRowCount(elements.get('proofBody')), 6, 'Lihat lainnya harus membuka sisa antrean race.');
  elements.get('ledgerMoreButton').click();
  assert.equal(renderedRowCount(elements.get('ledgerBody')), 7, 'Lihat lainnya harus membuka sisa riwayat.');

  const salesFilter = elements.get('salesFilter');
  salesFilter.value = 'marnoto';
  salesFilter.dispatch('change');
  assert.match(elements.get('transactionsBody').innerHTML, /owner-marnoto/);
  assert.doesNotMatch(elements.get('transactionsBody').innerHTML, /owner-ferdian/);
  salesFilter.value = 'ALL';
  salesFilter.dispatch('change');

  const menu = new FakeElement('listenerMenu');
  menu.querySelector = () => new FakeElement('summary');
  elements.get('listenerList').dispatch('click', {
    target: { closest: () => ({ closest: () => menu, dataset: { listenerAction: 'download', listenerId: '1', listenerConfigured: 'true', listenerName: 'Ferdian' }, disabled: false }) },
  });
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('download_listener_macro')), 'Unduhan harus meminta file khusus listener ke API.');
  assert.equal(createdDownloads[0]?.download, 'MacroDroid_BRImo_Ferdian_1531.mdr', 'Browser harus memakai nama file dari server.');

  elements.get('listenerList').dispatch('click', {
    target: { closest: () => ({ closest: () => menu, dataset: { listenerAction: 'rotate', listenerId: '1' } }) },
  });
  await settle();
  assert.equal(elements.get('tokenDialog').open, true, 'Ganti token harus membuka dialog token sekali tampil.');
  elements.get('copyTokenButton').click();
  await settle();
  assert.match(copiedText, /^brimo_test_token_/, 'Tombol salin harus menulis token ke clipboard.');
  elements.get('tokenDialog').close();

  elements.get('listenerList').dispatch('click', {
    target: { closest: () => ({ closest: () => menu, dataset: { listenerAction: 'toggle', listenerId: '1', enabled: 'false' } }) },
  });
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('set_listener_enabled')), 'Kontrol status listener harus terhubung ke API.');

  elements.get('transactionsBody').dispatch('click', {
    target: { closest: () => ({ dataset: { bankAction: 'choose', bankId: '14' } }) },
  });
  assert.equal(elements.get('proofDialog').open, true, 'Tombol pilih job pada mutasi BRImo harus membuka dialog kandidat.');
  assert.match(elements.get('proofChoiceList').innerHTML, /SQ-20261018-003/);
  elements.get('cancelProofChoiceButton').click();
  assert.equal(elements.get('proofDialog').open, false, 'Batal harus menutup dialog pilihan job.');
  elements.get('transactionsBody').dispatch('click', {
    target: { closest: () => ({ dataset: { bankAction: 'choose', bankId: '14' } }) },
  });
  elements.get('proofDialog').selectedValue = '22:QUOTE:3';
  elements.get('proofChoiceForm').dispatch('submit', { preventDefault() {} });
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('assign_bank_target')), 'Pilihan mutasi dan job harus dikirim ke API.');

  elements.get('transactionsBody').dispatch('click', {
    target: { closest: () => ({ dataset: { bankAction: 'mitra', bankId: '14' } }) },
  });
  assert.equal(elements.get('mitraDepositDialog').open, true);
  assert.match(elements.get('mitraDepositSource').textContent, /Dana masuk/);
  assert.equal(elements.get('mitraDepositPartner').value, '', 'Mitra tidak boleh dipilih otomatis.');
  elements.get('cancelMitraDepositButton').click();
  assert.equal(elements.get('mitraDepositDialog').open, false);
  elements.get('transactionsBody').dispatch('click', {
    target: { closest: () => ({ dataset: { bankAction: 'mitra', bankId: '14' } }) },
  });
  elements.get('mitraDepositPartner').value = '2';
  elements.get('mitraDepositConfirmed').checked = true;
  await elements.get('mitraDepositForm').dispatch('submit', { preventDefault() {} });
  assert.ok(fetchCalls.some(call => {
    const body = JSON.parse(call.options.body || '{}');
    return body.action === 'assign_mitra_deposit' && body.bank_id === 14
      && body.mitra_user_id === 2 && body.confirmed_source === true;
  }), 'Pencatatan Mitra harus mengikat akun terpilih dan mutasi yang sedang diperiksa.');

  elements.get('transactionsBody').dispatch('click', {
    target: { closest: () => ({ dataset: { bankAction: 'restore', bankId: '6' }, disabled: false }) },
  });
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('restore_bank_transaction')), 'Pemulihan Trash harus memakai aksi API khusus.');

  elements.get('proofBody').dispatch('click', {
    target: { closest: selector => selector === '[data-image-preview]'
      ? { dataset: { imagePreview: '/designs/bukti-tf/2026/10/test.jpg', imageAlt: 'Bukti WhatsApp JO-1' } }
      : null },
  });
  assert.equal(elements.get('imagePreviewDialog').open, true, 'Klik thumbnail harus membuka pratinjau besar.');
  assert.equal(elements.get('imagePreview').src, '/designs/bukti-tf/2026/10/test.jpg');
  elements.get('closeImagePreviewButton').click();
  assert.equal(elements.get('imagePreviewDialog').open, false, 'Tombol Tutup harus menutup pratinjau gambar.');

  elements.get('proofBody').dispatch('click', {
    target: { closest: () => ({ dataset: { proofAction: 'delete', proofId: '22' } }) },
  });
  assert.equal(elements.get('deleteProofDialog').open, true, 'Tombol hapus harus membuka pilihan jenis penghapusan.');
  elements.get('cancelDeleteProofButton').click();
  assert.equal(elements.get('deleteProofDialog').open, false, 'Batal harus menutup pilihan penghapusan.');
  elements.get('proofBody').dispatch('click', {
    target: { closest: () => ({ dataset: { proofAction: 'delete', proofId: '22' } }) },
  });
  elements.get('softDeleteProofButton').click();
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('dismiss_proof')), 'Hapus dari tampilan harus dikirim ke API.');

  elements.get('proofBody').dispatch('click', {
    target: { closest: () => ({ dataset: { proofAction: 'delete', proofId: '22' } }) },
  });
  elements.get('permanentDeleteProofButton').click();
  await settle();
  assert.ok(fetchCalls.some(call => String(call.options.body || '').includes('delete_proof_permanently')), 'Hapus permanen harus memakai aksi API terpisah.');

  elements.get('themeButton').click();
  assert.equal(storage.get('job_theme'), 'light', 'Tema Auto harus berpindah ke Terang.');
  assert.equal(documentElement.classList.contains('light'), true);

  // Ikon harus mengikuti tema aktif dan tetap menjelaskan aksi selanjutnya.
  assert.equal(elements.get('themeButton').dataset.theme, 'light');
  assert.match(elements.get('themeButton').getAttribute('aria-label'), /Tema Terang.*Tema Gelap/);

  const fetchCountBeforeRefresh = fetchCalls.filter(call => !call.options.method).length;
  elements.get('refreshButton').click();
  await settle();
  assert.equal(fetchCalls.filter(call => !call.options.method).length, fetchCountBeforeRefresh + 1, 'Muat ulang harus meminta snapshot baru.');

  assert.equal(elements.get('pageNotice').textContent, '');
  assert.equal(elements.get('refreshNotice').textContent, '');
  const filter = elements.get('statusFilter');
  filter.value = 'AMBIGUOUS';
  filter.dispatch('change');
  await settle();
  assert.match(fetchCalls.at(-1).url, /status=AMBIGUOUS/);

  statusButtons[2].click();
  await settle();
  assert.equal(filter.value, 'MATCHED');
  assert.match(fetchCalls.at(-1).url, /status=MATCHED/);

  proofButton.click();
  assert.equal(elements.get('proofSection').scrolled, true);
  assert.equal(elements.get('proofHeading').focused, true);

  elements.get('adminActions').open = true;
  elements.get('reconcileButton').click();
  assert.equal(elements.get('adminActions').open, false);
  assert.equal(elements.get('adminToggle').focused, true);
  await settle();
  assert.ok(fetchCalls.some(call => call.options.method === 'POST' && JSON.parse(call.options.body).action === 'reconcile'), 'Rekonsiliasi admin harus mengirim POST.');
  assert.match(elements.get('pageNotice').textContent, /pasangan baru ditemukan/);
  assert.equal(intervals[0].delay, 30000, 'Refresh otomatis harus memakai interval 30 detik.');
  // Pemulihan jaringan harus menghapus peringatan tanpa menghapus hasil rekonsiliasi.
  const originalFetch = context.fetch;
  context.fetch = async () => { throw new Error('Koneksi terputus'); };
  intervals[0].handler();
  await settle();
  assert.match(elements.get('refreshNotice').textContent, /Pembaruan otomatis gagal/);
  context.fetch = originalFetch;
  intervals[0].handler();
  await settle();
  assert.equal(elements.get('refreshNotice').textContent, '');
  assert.match(elements.get('pageNotice').textContent, /pasangan baru ditemukan/);
  assert.match(eventSources[0].url, /^\/sse\/stream\?token=/);
  eventSources[0].emit('payment_reconciliation_changed');
  assert.equal(timeouts[0].delay, 250, 'Event realtime harus digabung dalam debounce singkat.');
  timeouts[0].handler();
  await settle();
  assert.ok(fetchCalls.length >= 7, 'Event rekonsiliasi harus memuat snapshot baru.');

  context.document.hidden = true;
  documentListeners.visibilitychange();
  const hiddenFetchCount = fetchCalls.length;
  context.document.hidden = false;
  documentListeners.visibilitychange();
  await settle();
  assert.equal(fetchCalls.length, hiddenFetchCount + 1, 'Tab yang kembali aktif harus langsung memuat data.');

  const html = fs.readFileSync(path.join(__dirname, '..', 'payment-reconciliation/index.html'), 'utf8');
  assert.match(html, /class="icon-control" href="\/" aria-label="Kembali ke Dashboard BCM"/);
  assert.match(html, /<select id="statusFilter" aria-label="Status arus bank">/);
  assert.match(html, /<select id="salesFilter" aria-label="Rekening">/);
  assert.match(html, /<option value="DELETED">Trash<\/option>/);
  assert.match(html, /id="transactionsMoreButton"/);
  assert.match(html, /id="proofMoreButton"/);
  assert.match(html, /id="ledgerMoreButton"/);
  assert.match(html, /id="imagePreviewDialog"/);
  assert.match(html, /<details class="raw-notification">|id="transactionsBody"/);
  assert.match(html, /id="proofDialog"/);
  assert.match(html, /id="proofChoiceForm"/);
  assert.match(html, /id="deleteProofDialog"/);
  console.log('payment-reconciliation-ui: semua kontrol dashboard terpicu tanpa menulis data produksi');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
