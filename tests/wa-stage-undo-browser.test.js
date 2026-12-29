'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const puppeteer = require(process.env.WA_UNDO_PUPPETEER || 'puppeteer');
const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8')
  .replace(/<script\b[^>]*\bsrc="https?:\/\/[^"]+"[^>]*>\s*<\/script>/gi, '')
  .replace(/<link\b[^>]*\bhref="https?:\/\/[^"]+"[^>]*>/gi, '');

// Caption: UI berjalan dari source dashboard asli, seluruh API dan kiriman memakai data uji lokal.
const server = http.createServer((req, res) => {
  if (req.url === '/') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return res.end(dashboard);
  }
  const name = req.url.match(/^\/assets\/(?:css|js)\/[a-z0-9.-]+/i)?.[0];
  if (name && fs.existsSync(path.join(root, name))) {
    res.writeHead(200, { 'Content-Type': name.endsWith('.css') ? 'text/css' : 'text/javascript' });
    return fs.createReadStream(path.join(root, name)).pipe(res);
  }
  res.writeHead(200, { 'Content-Type': 'application/json' }).end('{}');
});

(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setBypassServiceWorker(true);
    await page.setRequestInterception(true);
    page.on('request', request => request.url().startsWith(origin + '/') ? request.continue() : request.abort());
    await page.goto(origin, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => typeof openDetail === 'function' && typeof toggleJobStatusHistory === 'function');
    await page.evaluate(() => {
      currentUser = { id: 1, name: 'Admin Uji', role: 'ADMIN', permissions: ['job_admin'] };
      document.getElementById('loginOverlay').style.display = 'none';
      document.getElementById('loadingOverlay').style.display = 'none';
      window.undoFixture = {
        id: 13, status: 'DP_MASUK', customer_name: 'Pelanggan simulasi', sales_name: 'Admin Uji',
        order_number: 'JO-SIMULASI-13', total_price: 350000, deadline: '2026-12-12', qty_total: 1,
        history: [{ to_status: 'DP_MASUK', note: 'Undo WA: simulasi' }],
        wa_stage_history: [
          { order_number: 'JO-SIMULASI-13', part: 'draft_grup', state: 'revoked' },
          { order_number: 'JO-SIMULASI-13', part: 'draft_direct', state: 'retract', last_error: 'Sesi pengirim WA sedang offline' },
          { order_number: 'JO-SIMULASI-13', part: 'preview_pelanggan', state: 'sent', ack: 1 },
          { order_number: 'JO-SIMULASI-13', part: 'qc_pelanggan', state: 'sent', ack: 2 },
        ],
      };
      fetchJobDetail = async () => window.undoFixture;
      apiFetch = async url => url.includes('wa-pending')
        ? { pending: [], pendingCount: 0, jobStageActivity: window.undoFixture.wa_stage_history, waHealth: { sessions: [] } }
        : {};
    });
    await page.evaluate(() => openDetail(13));
    const selector = '.job-status-history-toggle';
    await page.waitForSelector(selector);
    await page.focus(selector);
    await page.keyboard.press('Enter');
    assert.equal(await page.$eval(selector, button => button.getAttribute('aria-expanded')), 'true');
    assert.equal(await page.$eval(selector, button => button.querySelector('span').textContent), '▲');
    assert.match(await page.$eval('#tlBody_13', panel => panel.textContent), /Diterima server WA/);
    assert.match(await page.$eval('#tlBody_13', panel => panel.textContent), /Sampai ke perangkat/);
    assert.match(await page.$eval('#tlBody_13', panel => panel.textContent), /Draft ke grup desain\s*·\s*Ditarik untuk semua orang \(dihapus\)/);
    assert.match(await page.$eval('#tlBody_13', panel => panel.textContent), /Undo WA: simulasi/);
    assert.match(await page.evaluate(() => waStageUndoPrompt('PROSES_DESAIN')), /akan ditarik/);
    assert.equal(await page.evaluate(() => waStageUndoPrompt('FINISHING')), '');
    await page.keyboard.press('Space');
    assert.equal(await page.$eval('#tlBody_13', panel => panel.hidden), true);
    assert.equal(await page.$eval(selector, button => button.querySelector('span').textContent), '▼');
    await page.evaluate(() => closeModal());

    await page.evaluate(() => showPendingModal());
    await page.waitForSelector('#waPendingModal .wa-stage-activity');
    const viewports = [[360,760], [760,360], [820,1000], [1440,900], [1920,1080], [1280,420]];
    for (const light of [false, true]) {
      await page.evaluate(light => document.documentElement.classList.toggle('light',light), light);
      for (const [width,height] of viewports) {
        await page.setViewport({ width,height });
        const result = await page.$eval('#waPendingModal', modal => {
          const section = modal.querySelector('.wa-stage-activity');
          const close = modal.querySelector('.modal-close').getBoundingClientRect();
          return {
            fits: section.scrollWidth <= section.clientWidth + 1,
            closeReachable: close.top >= 0 && close.bottom <= innerHeight && close.left >= 0 && close.right <= innerWidth,
            status: section.textContent,
          };
        });
        assert.ok(result.fits && result.closeReachable, `Panel perlu reflow pada ${width}×${height}, terang=${light}`);
        assert.match(result.status, /Ditarik untuk semua orang \(dihapus\)/);
      }
    }
    await page.setViewport({ width: 360, height: 760 });
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
    assert.ok(await page.$eval('#waPendingModal .wa-stage-activity', el => el.scrollWidth <= el.clientWidth + 1));
    await page.focus('#waPendingModal .modal-close');
    await page.keyboard.press('Escape');
    await page.waitForSelector('#waPendingModal', { hidden: true });
    assert.deepEqual(errors, []);
    console.log('wa-stage-undo-browser: riwayat, keyboard, enam viewport, dua tema, dan 200% teks lulus');
  } finally {
    await browser.close();
    server.closeAllConnections();
    server.close();
  }
})().catch(error => {
  console.error(error);
  server.close();
  process.exitCode = 1;
});
