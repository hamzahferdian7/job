const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

// Caption kontrak: backend, dua portal, aksesibilitas, dan escape HTML harus tetap selaras.
const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const designer = fs.readFileSync(path.join(root, 'desainer/index.html'), 'utf8');
const api = fs.readFileSync(path.join(root, 'japi/gallery.php'), 'utf8');
const searchClass = fs.readFileSync(path.join(root, 'app/Gallery/GalleryOrderSearch.php'), 'utf8');
const browserSource = fs.readFileSync(path.join(root, 'assets/js/gallery-order-search.js'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets/css/gallery-order-search.css'), 'utf8');

const context = { window: {} };
vm.runInNewContext(browserSource, context);
const gallerySearch = context.window.GalleryOrderSearch;

assert.strictEqual(gallerySearch.normalizeQuery('jo-20260417-003'), 'JO-20260417-003');
assert.strictEqual(gallerySearch.normalizeQuery('JO20260417003'), 'JO-20260417-003');
assert.strictEqual(gallerySearch.normalizeQuery('Rudi'), 'Rudi');

const ownerBox = { hidden: true, className: '', innerHTML: '' };
gallerySearch.renderOwnerLookup(ownerBox, {
  found: true,
  order_number: 'JO-20260417-003',
  customer_name: '<Rudi>',
  job_name: 'Pagar',
});
assert.strictEqual(ownerBox.hidden, false);
assert.match(ownerBox.innerHTML, /JO-20260417-003/);
assert.match(ownerBox.innerHTML, /milik &lt;Rudi&gt;/);
assert(!ownerBox.innerHTML.includes('milik <Rudi>'), 'Nama pelanggan belum di-escape.');

assert.match(searchClass, /final class GalleryOrderSearch/);
assert.match(searchClass, /DateTimeImmutable::createFromFormat/);
assert.match(searchClass, /pemilik hanya diambil dari item yang memang lolos kontrak/);
assert.match(api, /GalleryOrderSearch::normalize\(\$q\)/);
assert.match(api, /GalleryOrderSearch::buildLookup\(\$orderQuery, \$items\)/);
assert.match(api, /'order_lookup'\s*=>\s*\$orderLookup/);

for (const [name, page] of [['Dashboard', dashboard], ['Portal Desainer', designer]]) {
  assert.match(page, /assets\/js\/gallery-order-search\.js/,
    `${name} belum memuat logika pencarian bersama.`);
  assert.match(page, /assets\/css\/gallery-order-search\.css/,
    `${name} belum memuat tampilan pencarian bersama.`);
  assert.match(page, /<label for="gallerySearch">Nomor order atau pelanggan<\/label>/,
    `${name} belum memberi label input yang terlihat.`);
  assert.match(page, /id="galleryOwnerResult"[^>]+role="status"[^>]+aria-live="polite"/,
    `${name} belum menyediakan status pemilik yang diumumkan.`);
  assert.match(page, /renderOwnerLookup\(ownerBox, (?:data|d)\.order_lookup/,
    `${name} belum merender jawaban pemilik dari API.`);
}

assert.match(styles, /min-height:\s*44px/);
assert.match(styles, /:focus-visible/);
assert.match(styles, /@media \(max-width:\s*600px\)/);
assert.match(styles, /prefers-reduced-motion/);
assert.match(designer, /setAttribute\('role', 'dialog'\)/);
assert.match(designer, /event\.key === 'Escape'/);
assert.match(designer, /removeEventListener\('keydown', onKeydown\)/);
assert.match(designer, /function bindGalleryModalKeyboard\(\)/);
assert.match(designer, /!document\.querySelector\('\.gallery-image-lightbox'\)/);

console.log('Gallery order search contract tests passed.');
