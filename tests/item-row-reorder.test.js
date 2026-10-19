const assert = require('assert');
const fs = require('fs');
const path = require('path');

const projectRoot = path.join(__dirname, '..');
const reorder = require(path.join(projectRoot, 'assets/js/item-row-reorder.js'));
const dashboard = fs.readFileSync(path.join(projectRoot, 'index.html'), 'utf8');
const styles = fs.readFileSync(path.join(projectRoot, 'assets/css/item-row-reorder.css'), 'utf8');

/** Caption: pemindahan nomor 15 ke nomor 2 harus membawa seluruh data baris tanpa menyalin sebagian. */
const rows = Array.from({ length: 15 }, (_, index) => ({
  id: index + 1,
  panjang: index === 14 ? 120 : (index + 1) * 10,
  lebar: 60,
  harga_m2: 320000,
  catatan: `baris-${index + 1}`,
  geometry: { points: [index, index + 1] },
}));
const originalLast = rows[14];
const result = reorder.moveItem(rows, 14, 1);
assert.equal(result.moved, true);
assert.equal(rows[1], originalLast, 'objek baris wajib tetap sama agar metadata bentuk tidak putus');
assert.equal(rows[1].id, 15);
assert.equal(rows[1].panjang, 120);
assert.equal(rows[1].lebar, 60);
assert.equal(rows[2].id, 2);
assert.deepEqual(rows[1].geometry.points, [14, 15]);

/** Caption: perpindahan turun dan input tidak valid tidak boleh menghilangkan atau menggandakan baris. */
reorder.moveItem(rows, 1, 14);
assert.equal(rows[14].id, 15);
const snapshot = JSON.stringify(rows);
assert.equal(reorder.moveItem(rows, -1, 3).moved, false);
assert.equal(reorder.moveItem(rows, 2, 99).moved, false);
assert.equal(reorder.moveItem(rows, 3, 3).moved, false);
assert.equal(JSON.stringify(rows), snapshot);

/** Caption: menjatuhkan pegangan di tengah nomor 2 harus memilih nomor 2, bukan baris sesudahnya. */
const mockRows = [0, 1, 2].map(index => ({
  dataset: { itemIndex: String(index) },
  getBoundingClientRect: () => ({ top: index * 20, bottom: (index + 1) * 20, height: 20 }),
}));
const mockBody = { querySelectorAll: () => mockRows };
assert.equal(reorder.targetIndexAtY(mockBody, 30, 0), 1);
assert.equal(reorder.targetIndexAtY(mockBody, -5, 1), 0);
assert.equal(reorder.targetIndexAtY(mockBody, 80, 1), 2);

/** Caption: controller keyboard diuji sebagai interaksi nyata agar fokus tidak bergantung pada drag mouse. */
const listeners = new Map();
const controllerItems = [{ id: 1 }, { id: 2 }, { id: 3 }];
const emptyClassList = { add() {}, remove() {}, contains() { return false; } };
const controllerRows = controllerItems.map((_, index) => ({
  dataset: { itemIndex: String(index) },
  classList: emptyClassList,
  getBoundingClientRect: () => ({ top: index * 20, bottom: (index + 1) * 20, height: 20 }),
}));
const controllerHandles = controllerRows.map((row, index) => ({
  dataset: { itemIndex: String(index) },
  closest: selector => selector.includes('data-row-reorder-handle') ? controllerHandles[index] : row,
  focus() {},
  setPointerCapture() {},
  hasPointerCapture() { return false; },
}));
const controllerBody = {
  parentElement: { scrollTop: 0, getBoundingClientRect: () => ({ top: 0, bottom: 60, height: 60 }) },
  classList: emptyClassList,
  addEventListener: (name, handler) => listeners.set(name, handler),
  querySelectorAll: selector => selector.startsWith('tr[') ? controllerRows : [],
  querySelector: selector => {
    const match = selector.match(/data-item-index="(\d+)"/);
    if (!match) return null;
    return selector.startsWith('tr[')
      ? controllerRows[Number(match[1])]
      : controllerHandles[Number(match[1])];
  },
};
global.document = { body: { classList: emptyClassList } };
global.requestAnimationFrame = () => 1;
global.cancelAnimationFrame = () => {};
let renderCount = 0;
let moveAnnouncement = null;
reorder.init({
  tbody: controllerBody,
  getItems: () => controllerItems,
  render: () => { renderCount += 1; },
  onMove: result => { moveAnnouncement = result; },
  requestDestination: ({ fromIndex, count, move }) => {
    assert.equal(fromIndex, 0);
    assert.equal(count, 3);
    move(2);
  },
});
let prevented = false;
listeners.get('keydown')({
  target: controllerHandles[1],
  key: 'ArrowUp',
  preventDefault: () => { prevented = true; },
});
assert.equal(prevented, true);
assert.deepEqual(controllerItems.map(item => item.id), [2, 1, 3]);
assert.equal(renderCount, 1);
assert.equal(moveAnnouncement.inputMethod, 'keyboard');

/** Caption: ketuk nomor harus membuka jalur tujuan langsung yang juga memindahkan objek utuh. */
let clickPrevented = false;
listeners.get('click')({
  target: controllerHandles[0],
  preventDefault: () => { clickPrevented = true; },
});
assert.equal(clickPrevented, true);
assert.deepEqual(controllerItems.map(item => item.id), [1, 3, 2]);
assert.equal(moveAnnouncement.inputMethod, 'direct');

/** Caption: drag sentuh dari nomor pertama ke nomor ketiga diuji tanpa bergantung pada mouse. */
listeners.get('pointerdown')({
  target: controllerHandles[0],
  pointerType: 'touch',
  pointerId: 7,
  isPrimary: true,
  clientY: 10,
  preventDefault() {},
});
listeners.get('pointermove')({ pointerId: 7, clientY: 50, preventDefault() {} });
listeners.get('pointerup')({ pointerId: 7, pointerType: 'touch' });
assert.deepEqual(controllerItems.map(item => item.id), [3, 2, 1]);
assert.equal(moveAnnouncement.inputMethod, 'touch');
assert.equal(renderCount, 3);

delete global.document;
delete global.requestAnimationFrame;
delete global.cancelAnimationFrame;

/** Caption: kontrak UI menjaga drag sentuh, mouse, dan alternatif keyboard tetap terpasang pada Nota serta SQ. */
assert.match(dashboard, /assets\/js\/item-row-reorder\.js/);
assert.match(dashboard, /assets\/css\/item-row-reorder\.css\?v=1\.0\.3/);
assert.match(dashboard, /itemRowOrderButton\('nota',\s*i\)/);
assert.match(dashboard, /itemRowOrderButton\('sq',\s*i\)/);
assert.match(dashboard, /initItemRowReorder\(tbody,\s*'nota'\)/);
assert.match(dashboard, /initItemRowReorder\(tbody,\s*'sq'\)/);
assert.match(dashboard, /if \(!mob && tableW > containerW/);
assert.equal((dashboard.match(/items-table-wrap item-order-table-wrap/g) || []).length, 2);
assert.equal((dashboard.match(/items-table item-order-table/g) || []).length, 2);
assert.equal((dashboard.match(/tabindex="0" role="region" aria-label="Tabel ukuran dan harga/g) || []).length, 2);
assert.doesNotMatch(dashboard, /itemRowReorderHelp|qtRowReorderHelp|Klik nomor untuk mengetik tujuan|Geser tabel ke samping/);
assert.doesNotMatch(dashboard, /item-row-reorder-grip|&#8597;/);
assert.match(dashboard, /class="item-row-reorder-number"/);
assert.equal((dashboard.match(/class="col-total">Total/g) || []).length, 2);
assert.equal((dashboard.match(/class="col-total row-total"/g) || []).length, 2);
assert.match(styles, /touch-action:\s*none/);
assert.match(styles, /min-height:\s*44px/);
assert.match(styles, /\.item-row-reorder-number\s*\{[^}]*width:\s*28px[^}]*height:\s*28px/s);
assert.match(styles, /\.item-row-reorder-number\s*\{\s*width:\s*30px;\s*height:\s*30px;/);
assert.match(styles, /border:\s*1px solid color-mix\(in srgb, var\(--text2\) 75%, var\(--bg2\)\)/);
assert.doesNotMatch(styles, /item-row-reorder-help|item-row-reorder-mobile-hint/);
/** Caption: tabel HP wajib mengikuti isi tanpa membiarkan kolom Total menyerap ruang kosong. */
assert.match(styles, /\.items-table-wrap\.item-order-table-wrap\s*\{[^}]*overflow-x:\s*auto/s);
assert.match(styles, /\.items-table-wrap\.item-order-table-wrap\s*>\s*\.items-table\.item-order-table\s*\{[^}]*width:\s*max-content[^}]*min-width:\s*0[^}]*transform:\s*none/s);
assert.doesNotMatch(styles, /width:\s*720px|min-width:\s*720px/);
assert.match(styles, /\.items-table\.item-order-table \.col-total\s*\{\s*width:\s*1%/);
assert.match(styles, /\.item-order-table thead \.col-order\s*\{[^}]*position:\s*sticky/s);
assert.match(styles, /\.item-order-table-wrap:focus-visible/);

const moduleSource = fs.readFileSync(path.join(projectRoot, 'assets/js/item-row-reorder.js'), 'utf8');
assert.match(moduleSource, /pointerdown/);
assert.match(moduleSource, /pointermove/);
assert.match(moduleSource, /requestDestination/);
assert.match(moduleSource, /ArrowUp/);
assert.match(moduleSource, /ArrowDown/);
assert.match(moduleSource, /Home/);
assert.match(moduleSource, /End/);

console.log('item-row-reorder tests: OK');
