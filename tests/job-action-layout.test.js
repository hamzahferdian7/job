const assert = require('assert');
const fs = require('fs');
const path = require('path');

const projectRoot = path.join(__dirname, '..');
const layout = require(path.join(projectRoot, 'assets/js/job-action-layout.js'));
const dashboard = fs.readFileSync(path.join(projectRoot, 'index.html'), 'utf8');

/** Caption: tiruan elemen cukup memeriksa jumlah tombol tanpa bergantung pada browser. */
function button(display = '') {
  return {
    hidden: false,
    style: { display },
    matches: selector => selector === '.btn',
  };
}

function slot(nestedButton = null) {
  return {
    hidden: false,
    style: { display: '' },
    matches: () => false,
    querySelector: selector => selector === '.btn' ? nestedButton : null,
  };
}

function row(classes, children) {
  const properties = {};
  return {
    children,
    dataset: {},
    classList: { contains: name => classes.includes(name) },
    style: { setProperty: (name, value) => { properties[name] = value; } },
    properties,
  };
}

/** Caption: satu atau dua aksi wajib mengisi lebar kelompok tanpa menyisakan kolom kosong. */
const oneSend = row(['job-action-row-send'], [button()]);
assert.deepEqual(layout.syncRow(oneSend), { count: 1, columns: 1 });
assert.equal(oneSend.properties['--job-action-columns'], '1');
assert.equal(oneSend.dataset.actionCount, '1');

const twoSend = row(['job-action-row-send'], [button(), button()]);
assert.deepEqual(layout.syncRow(twoSend), { count: 2, columns: 2 });

const oneStatus = row(['job-action-row-status'], [button()]);
assert.deepEqual(layout.syncRow(oneStatus), { count: 1, columns: 1 });

/** Caption: susunan lengkap tetap memakai batas tiga kolom yang sama seperti desain awal. */
const fullSend = row(['job-action-row-send'], [button(), button(), button()]);
assert.deepEqual(layout.syncRow(fullSend), { count: 3, columns: 3 });

/** Caption: slot voucher kosong diabaikan, lalu dihitung kembali saat tombol asinkron masuk. */
const editRow = row(['job-action-row-edit'], [slot(), button()]);
assert.deepEqual(layout.syncRow(editRow), { count: 1, columns: 1 });
editRow.children[0] = slot(button());
editRow.children.push(button(), button());
assert.deepEqual(layout.syncRow(editRow), { count: 4, columns: 3 });

/** Caption: tombol tersembunyi tidak memesan kolom pada aksi desain. */
const designRow = row(['job-action-row-design'], [button(), button('none')]);
assert.deepEqual(layout.syncRow(designRow), { count: 1, columns: 1 });

/** Caption: kontrak integrasi menjaga sinkronisasi awal, voucher, dan tombol desain asinkron. */
assert.match(dashboard, /assets\/js\/job-action-layout\.js\?v=1\.0\.0/);
assert.match(dashboard, /window\.BcmJobActionLayout\?\.sync\(detailOverlay\)/);
assert.match(dashboard, /window\.BcmJobActionLayout\?\.syncRow\(target\.closest\('\.job-action-row'\)\)/);
assert.match(dashboard, /window\.BcmJobActionLayout\?\.syncRow\(designRow\)/);
assert.match(dashboard, /--job-action-columns/);
assert.match(dashboard, /\.job-action-row\[data-action-count="1"\] \.job-status-left/);
assert.match(dashboard, /class="job-action-slot"/);
assert.match(dashboard, /\.job-action-slot:empty\s*\{\s*display:\s*none/);
assert.match(dashboard, /\.job-action-row \.btn\s*\{\s*min-height:\s*44px/);

console.log('job-action-layout: slot kosong terisi tanpa mengubah susunan lengkap');
