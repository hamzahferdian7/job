'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..');
const api = fs.readFileSync(path.join(root, 'japi', 'wa-pending.php'), 'utf8');
const presenter = fs.readFileSync(path.join(root, 'app', 'WhatsApp', 'PendingMessagePresenter.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets', 'css', 'wa-pending.css'), 'utf8');

// Caption: backend mengirim ringkasan aman dan menyegarkan pesan dinamis dengan perakit retry yang sama.
assert.match(api, /PendingMessagePresenter\.php/);
assert.match(api, /readyPickupPrepareWaPayload\(\$pdo, \$payload\)/);
assert.match(api, /waPendingPresentRow\(\$row, \$displayPayload\)/);
assert.match(api, /\$action === 'media'[\s\S]+?waPendingRequireOwned\(\$pdo, \$id, \$isAdmin, \$salesSession\)[\s\S]+?waPendingMediaContent/);
assert.doesNotMatch(api, /'pending'\s*=>\s*\$rows/);
assert.match(presenter, /'destination'\s*=>\s*waPendingDestination/);
assert.match(presenter, /'message'\s*=>\s*waPendingDisplayText/);
assert.match(presenter, /'caption'\s*=>\s*waPendingDisplayText/);
assert.match(presenter, /'media_name'\s*=>\s*\$mediaName/);
assert.doesNotMatch(presenter, /'mediaUrl'\s*=>/);
assert.doesNotMatch(presenter, /'payload'\s*=>/);

// Caption: kartu memperlihatkan isi kiriman dan menyimpan kode endpoint di detail troubleshooting.
for (const label of [
  'Tujuan kiriman',
  'Jenis konten',
  'Sesi pemilik',
  'Pesan yang akan dikirim',
  'Caption yang akan dikirim',
  'Lampiran yang akan dikirim',
  'Alasan tertahan terakhir',
  'Detail troubleshooting',
]) assert.ok(dashboard.includes(label), `Label UI belum tersedia: ${label}`);
assert.match(dashboard, /role="dialog" aria-modal="true"/);
assert.match(dashboard, /waPendingTrapFocus\(event\)/);
assert.match(dashboard, /confirm\(`Hapus \$\{label\} dari antrean\?/);
assert.match(dashboard, /Memuat isi antrean/);
assert.match(dashboard, /Antrean belum dapat dimuat/);
assert.match(dashboard, /Antrean WhatsApp kosong/);
assert.doesNotMatch(dashboard, /btn\.closest\('div\[style\]'\)/);

// Caption: layout reflow di HP, target sentuh cukup besar, dan motion menghormati preferensi pengguna.
assert.match(styles, /min-height:\s*44px/);
assert.match(styles, /@media \(max-width:\s*700px\)/);
assert.match(styles, /grid-template-columns:\s*1fr/);
assert.match(styles, /@media \(prefers-reduced-motion:\s*reduce\)/);

// Caption: renderer dan tiga tindakan utama dijalankan dengan transport tiruan agar tes tidak mengirim WA nyata.
const blockStart = dashboard.indexOf('// ===== WA HEALTH + PENDING MESSAGES =====');
const blockEnd = dashboard.indexOf('function showLightbox(', blockStart);
assert.ok(blockStart >= 0 && blockEnd > blockStart, 'Blok antrean WA tidak ditemukan.');
const calls = [];
const notices = [];
const opened = [];
let closed = 0;
let lookupElement = () => null;
let getResponse = { pending: [], pendingCount: 0, waHealth: { sessions: [] } };
const context = {
  currentUser: { permissions: ['job_admin'] },
  apiFetch: async (url, options = {}) => {
    calls.push({ url, options });
    if (url.includes('retry-all')) return { ok: true, sent: 1, failed: 0 };
    if (url.includes('retry')) return { ok: true };
    if (!options.method) return getResponse;
    return { ok: true };
  },
  toast: (message, type) => notices.push({ message, type }),
  confirm: () => true,
  esc: value => String(value || '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;'),
  document: { getElementById: id => lookupElement(id), querySelector: () => null, activeElement: null },
  requestAnimationFrame: callback => callback(),
  openModal: html => opened.push(html),
  closeModal: () => { closed += 1; },
  Map,
  Date,
  console,
};
vm.runInNewContext(`${dashboard.slice(blockStart, blockEnd)}
globalThis.waPendingTest = {
  card: waPendingCardHtml,
  retry: retryPending,
  retryAll: retryAllPending,
  remove: deletePending,
  refresh: refreshPendingModal,
  show: showPendingModal,
  close: closePendingModal,
  trap: waPendingTrapFocus,
  setData: value => { _waHealthData = value; },
};`, context);

const sample = {
  id: 17,
  context: 'Nota <BCM-17>',
  endpoint: '/send-media',
  attempts: 1,
  last_error: 'Session sales1 not ready',
  created_at: '2026-10-18 09:30:00',
  kind: 'media',
  kind_label: 'Gambar atau media',
  destination: '628123456789',
  caption: 'Caption pelanggan',
  message: '',
  media_name: 'BCM-17.jpg',
  media_preview: true,
  qc_production: true,
  preferred_session: 'sales1',
  strict_session: true,
};
const data = { pending: [sample], waHealth: { sessions: [{ sessionId: 'sales1', label: 'Sales 1', isReady: false }] } };
getResponse = { ...data, pendingCount: 1 };
context.waPendingTest.setData(data);
const card = context.waPendingTest.card(sample, data);
assert.match(card, /Nota &lt;BCM-17&gt;/);
assert.match(card, /Caption pelanggan/);
assert.match(card, /BCM-17\.jpg/);
assert.match(card, /data-wa-preview="17"/);
assert.match(card, /Unduh lampiran/);
assert.match(card, /sistem menitipkan foto/);
assert.match(card, /Sales 1 · dikunci/);
assert.doesNotMatch(card, /<h3>Nota <BCM-17><\/h3>/);

(async () => {
  // Hindari akses DOM setelah mutasi; aksi tetap melewati endpoint yang sama seperti klik pengguna.
  context.refreshPendingModal = async () => {};
  const button = {
    textContent: 'Kirim ulang',
    disabled: false,
    isConnected: true,
    setAttribute() {},
    removeAttribute() {},
  };
  await context.waPendingTest.retry(17, button);
  await context.waPendingTest.retryAll(button);
  await context.waPendingTest.remove(17, button);
  assert.equal(calls[0].url, '/japi/wa-pending.php?action=retry');
  assert.equal(calls[1].url, '/japi/wa-pending.php?action=retry-all');
  assert.equal(calls[2].url, '/japi/wa-pending.php');
  assert.equal(calls[2].options.method, 'DELETE');
  assert.ok(notices.some(item => item.message === 'Kiriman berhasil diproses.'));
  assert.ok(notices.some(item => item.message === 'Kiriman dihapus dari antrean.'));

  context.waPendingTest.show();
  assert.match(opened[0], /Periksa tujuan, pesan, caption, dan lampiran/);

  const modalParts = {
    '[data-wa-pending-body]': { innerHTML: '' },
    '[data-wa-pending-health]': { innerHTML: '' },
    '[data-wa-pending-footer]': { innerHTML: '' },
  };
  const modal = { querySelector: selector => modalParts[selector] };
  const count = { textContent: '', style: {} };
  const launcher = { style: {}, focus() {} };
  lookupElement = id => ({ waPendingModal: modal, btnWaPending: launcher, waPendingCount: count }[id] || null);
  await context.waPendingTest.refresh();
  assert.match(modalParts['[data-wa-pending-body]'].innerHTML, /Caption pelanggan/);
  assert.equal(count.textContent, 1);

  context.waPendingTest.close();
  context.waPendingTest.trap({ key: 'Escape', preventDefault() {}, stopPropagation() {} });
  assert.equal(closed, 2);
  console.log('wa-pending-ui: seluruh kontrol modal teruji tanpa mengirim WhatsApp nyata');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
