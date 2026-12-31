'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');
const html = read('index.html');
const release = read('VERSION').trim();
assert.equal(JSON.parse(read('package.json')).version, release);
assert.equal(html.match(/<html[^>]*data-release="([^"]+)"/)[1], release);
assert.ok(read('CHANGELOG.md').includes('## ' + release + '\n'));

// Simulasikan tab lama, jaringan terputus, dan kembali dari latar tanpa memuat Dashboard atau memutar suara.
async function testWatch() {
  let result = { v: 'a', release };
  let requests = 0, banners = 0, intervals = 0;
  const document = Object.assign(new EventTarget(), {
    documentElement: { dataset: { release } }, getElementById: () => null,
  });
  const ctx = vm.createContext({
    document, window: new EventTarget(), AbortController, setTimeout, clearTimeout, console,
    setInterval() { return ++intervals; }, clearInterval() { intervals--; },
    showUpdateBanner() { banners++; },
    async fetch(url, opts) {
      requests++;
      assert.equal(url, '/version.php');
      assert.equal(opts.cache, 'no-store');
      return { ok: !!result, json: async () => result };
    },
  });
  const tick = () => new Promise(resolve => setImmediate(resolve));
  vm.runInContext(html.slice(html.indexOf('let dashboardVersionTimer'), html.indexOf('function showUpdateBanner()')), ctx);
  ctx.startDashboardVersionWatch();
  ctx.startDashboardVersionWatch();
  ctx.window.dispatchEvent(new Event('pageshow'));
  await tick();
  assert.deepEqual([requests, intervals, banners], [1, 1, 0]);
  result = null;
  await ctx.checkDashboardVersion();
  assert.equal(banners, 0);
  document.hidden = true;
  await ctx.checkDashboardVersion();
  assert.equal(requests, 2);
  document.hidden = false;
  result = { v: 'b', release };
  document.dispatchEvent(new Event('visibilitychange'));
  await tick();
  assert.equal(banners, 1);
  ctx.stopDashboardVersionWatch();
  ctx.window.dispatchEvent(new Event('pageshow'));
  assert.deepEqual([requests, intervals], [3, 0]);

  // Halaman lama tetap diberi tahu meski rilis sudah berubah sebelum permintaan pertama.
  vm.runInContext('dashboardVersionFingerprint = null', ctx);
  result = { v: 'b', release: 'baru' };
  ctx.startDashboardVersionWatch();
  await tick();
  assert.equal(banners, 2);
  ctx.stopDashboardVersionWatch();
  console.log('Pemeriksaan rilis awal, perubahan versi, dan pemulihan tab lulus.');
}
testWatch().catch(error => { console.error(error); process.exitCode = 1; });
