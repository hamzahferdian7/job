'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const puppeteer = require(process.env.WA_INTAKE_PUPPETEER || 'puppeteer');
const root = path.join(__dirname, '..');

/** Caption: browser menjalankan dashboard asli pada origin sementara tanpa trafik eksternal atau API produksi. */
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8')
  .replace(/<script\b[^>]*\bsrc="https?:\/\/[^"]+"[^>]*>\s*<\/script>/gi, '')
  .replace(/<link\b[^>]*\bhref="https?:\/\/[^"]+"[^>]*>/gi, '');
const server = http.createServer((request, response) => {
  const url = new URL(request.url, 'http://localhost');
  if (url.pathname === '/') {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return response.end(dashboard);
  }
  const match = url.pathname.match(/^\/assets\/(?:js|css)\/[a-z0-9.-]+$/i);
  if (match) {
    const file = path.join(root, match[0]);
    if (fs.existsSync(file)) {
      response.writeHead(200, { 'Content-Type': file.endsWith('.css') ? 'text/css' : 'text/javascript' });
      return fs.createReadStream(file).pipe(response);
    }
  }
  response.writeHead(200, { 'Content-Type': 'application/json' });
  response.end('{}');
});

async function run() {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const testOrigin = `http://127.0.0.1:${server.address().port}`;
  const browser = await puppeteer.launch({
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
  });
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setBypassServiceWorker(true);
    // Caption: gambar merek dan CDN tidak boleh menahan browser lokal saat jaringan eksternal lambat.
    await page.setRequestInterception(true);
    page.on('request', request => request.url().startsWith(`${testOrigin}/`) ? request.continue() : request.abort());
    await page.setViewport({ width: 1440, height: 1000 });
    await page.goto(testOrigin, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.waitForFunction(() => typeof showWaQuoteIntakes === 'function' && typeof drawDonut === 'function');
    const startupErrors = errors.length;
    await page.evaluate(() => {
      currentUser = { id: 25, name: 'Sales Uji', username: 'sales-uji', permissions: ['job_finance'] };
      getJobRole = () => 'job_finance';
      document.getElementById('loadingOverlay').style.display = 'none';
      document.getElementById('loginOverlay').style.display = 'none';
      window.intakeFixture = {
        id: 67, revision: 2, name: 'Kontak Uji', phone: '', address: '', delivery: 'PICKUP', session_id: 'main', chat_key: '628000000000@lid',
        items: [{ product: 'Grill', length: 50, height: 70, quantity: 2, material: 'Galvanis', thickness: 1.2 }],
        summary: 'Ringkasan uji WhatsApp', estimate: 'estimasi Rp525rb', estimate_stale: true, stock_notes: ['Periksa stok.'],
      };
      window.savedQuote = [];
      window.intakeState = 'data';
      window.priceReads = 0;
      _priceDBLoaded = false;
      apiFetch = async (url, options = {}) => {
        if (url.includes('wa-quote-intakes')) {
          if (url.includes('id=')) return window.intakeFixture;
          if (window.intakeState === 'empty') return { data: [] };
          if (window.intakeState === 'error') throw new Error('Simulasi koneksi gagal');
          return { data: [{ id: 67, revision: 2, name: 'Kontak Uji', product: 'Grill', length: 50, height: 70, quantity: 2 }] };
        }
        if (options.method === 'POST' && url.includes('salesquotations')) {
          window.savedQuote.push(JSON.parse(options.body));
          return { id: 999 };
        }
        if (url === API_PRICES) {
          window.priceReads++;
          return { data: [{ material: 'Galvanis', tebal: 1.2, harga_bahan: 800000, harga_bahan_reseller: 725000,
            harga_jasa: 410000, harga_jasa_reseller: 360000 }] };
        }
        return {};
      };
      loadStats = async () => {};
      loadSQList = async () => {};
      loadCustomerRequests = async () => {};
      openSQDetail = id => { window.openedSq = id; };
      scrollToJobList = () => {};
      _sqSummaryState = { values: {}, pending: [], errors: [] };
      window.legendFixture = { SQ_CUSTOMER_REQUEST: 3, SQ_WA_INTAKE: 1, SQ_PENAWARAN: 6, SQ_JOB_REQUEST: 0, SQ_EXPIRED: 0, DP_MASUK: 0, PROSES_DESAIN: 2, REVIEW_DESAIN: 1, PROSES_CUTTING: 1 };
      drawDonut(window.legendFixture, 14);
    });
    const order = await page.$$eval('#chartLegend [data-status]', els => els.slice(0, 6).map(el => el.dataset.status));
    assert.deepEqual(order, ['SQ_CUSTOMER_REQUEST', 'SQ_WA_INTAKE', 'SQ_PENAWARAN', 'DP_MASUK', 'PROSES_DESAIN', 'REVIEW_DESAIN']);

    // Caption: legenda JO mempertahankan nol serta membedakan hitungan SQ belum tersedia dan gagal.
    const legendStates = await page.evaluate(() => {
      const legend = document.getElementById('chartLegend');
      const readCount = status => legend.querySelector(`[data-status="${status}"] .legend-count`)?.textContent;
      _sqSummaryState.pending = ['SQ_WA_INTAKE'];
      drawDonut({ SQ_PENAWARAN: 0 }, 0);
      const pending = readCount('SQ_WA_INTAKE');
      _sqSummaryState.pending = [];
      _sqSummaryState.errors = ['SQ_WA_INTAKE'];
      drawDonut({ SQ_WA_INTAKE: 0 }, 0);
      const failed = readCount('SQ_WA_INTAKE');
      _sqSummaryState.errors = [];
      drawDonut({ SQ_WA_INTAKE: '0', DP_MASUK: 0, DALAM_PENGANTARAN: 0 }, 0);
      const zeroJob = readCount('DP_MASUK');
      const jobRows = legend.querySelectorAll('.legend-jo-left .legend-item, .legend-jo-right .legend-item').length;
      const deliveryHidden = readCount('DALAM_PENGANTARAN') === undefined;
      drawDonut({ SQ_WA_INTAKE: 0, PROSES_CUTTING: 1, DALAM_PENGANTARAN: 2 }, 3);
      const cutting = readCount('PROSES_CUTTING');
      const deliveryCount = readCount('DALAM_PENGANTARAN');
      getJobRole = () => 'job_admin';
      const originalCncJobs = cncJobs;
      cncJobs = [{ createdAt: new Date().toISOString() }];
      drawDonut({ ANTRI_CUTTING: 0 }, 0);
      const nyasarWithItem = [...legend.querySelectorAll('.legend-item')]
        .find(item => item.textContent.includes('File Nyasar'))?.querySelector('.legend-count')?.textContent;
      cncJobs = originalCncJobs;
      drawDonut({ DP_MASUK: 1 }, 1);
      const nyasarZero = [...legend.querySelectorAll('.legend-item')]
        .find(item => item.textContent.includes('File Nyasar'))?.querySelector('.legend-count')?.textContent;
      getJobRole = () => 'job_finance';
      drawDonut(window.legendFixture, 14);
      return { pending, failed, zeroJob, jobRows, deliveryHidden, cutting, deliveryCount, nyasarWithItem, nyasarZero };
    });
    assert.deepEqual(legendStates, {
      pending: '…', failed: '!', zeroJob: '0', jobRows: 10, deliveryHidden: true,
      cutting: '1', deliveryCount: '2', nyasarWithItem: '1', nyasarZero: '0',
    });

    await page.focus('[data-status="SQ_WA_INTAKE"]');
    await page.keyboard.press('Enter');
    await page.waitForSelector('.wa-intake-row button');
    await page.click('.wa-intake-row button');
    await page.waitForSelector('#waIntakeQuote');
    assert.match(await page.$eval('.wa-intake-review', el => el.textContent), /2 pcs/);
    assert.doesNotMatch(await page.$eval('.wa-intake-review', el => el.textContent), /Stok di chat|Ringkasan uji WhatsApp/);
    const sourceChat = await page.$eval('.wa-intake-chat a', el => ({ href: el.href, title: el.textContent, height: el.getBoundingClientRect().height }));
    assert.equal(sourceChat.href, 'https://whatsapp.barokahcncmadura.my.id/chat/#session=main&chat=628000000000%40lid');
    assert.equal(sourceChat.title, 'Lihat di chat');
    assert.ok(sourceChat.height >= 44);
    await page.click('.wa-intake .job-list-header button');
    await page.waitForSelector('.wa-intake-row button');
    await page.click('.wa-intake-row button');
    await page.waitForSelector('#waIntakeQuote');
    await page.click('#waIntakeQuote');
    await page.waitForSelector('#qtName');
    await page.keyboard.press('Escape');
    assert.equal(await page.$('#qtName'), null);
    await page.click('#waIntakeQuote');
    await page.waitForSelector('#qtName');
    assert.equal(await page.evaluate(() => window.priceReads), 1);
    assert.equal(await page.$('#waIntakeStockReviewed'), null);
    assert.equal(await page.$eval('#qtRows .col-qty input', el => el.value), '2');
    assert.equal(await page.$eval('#qtPhone', el => el.value), '');
    assert.equal(await page.$eval('#qtBahan', el => el.value), 'perusahaan');
    assert.equal(await page.$eval('#qtRows .col-m2 input', el => el.dataset.price), '725000');
    assert.match(await page.$eval('#qtGrandTotal', el => el.textContent), /507\.500/);
    assert.equal(await page.$eval('#waIntakePricingNotice', el => el.hidden), true);
    await page.select('#qtMotifLevel', 'rumit');
    assert.equal(await page.$eval('#qtRows .col-m2 input', el => el.dataset.price), '800000');
    await page.$eval('#qtRows .col-qty input', el => {
      el.value = '3';
      el.dispatchEvent(new Event('input', { bubbles: true }));
    });
    assert.match(await page.$eval('#qtGrandTotal', el => el.textContent), /840\.000/);
    await page.click('#btnSaveSQ');
    await page.waitForFunction(() => window.savedQuote.length === 1 && window.openedSq === 999);
    const body = await page.evaluate(() => window.savedQuote[0]);
    assert.equal(body.wa_intake_id, 67);
    assert.equal(body.wa_intake_revision, 2);
    assert.equal(Object.hasOwn(body, 'wa_intake_stock_reviewed'), false);
    assert.equal(body.qty_total, 3);
    assert.equal(body.total_price, 840000);
    assert.equal(body.bahan_dari, 'perusahaan');

    // Caption: pada bahan pelanggan, tarif jasa dari daftar berlaku untuk grill maupun pagar.
    await page.evaluate(() => {
      const intake = structuredClone(window.intakeFixture);
      intake.bahan_dari = 'pelanggan';
      intake.items[0].product = 'GRIL';
      intake.items.push({ ...intake.items[0], product: 'Pagar' });
      openWaIntakeQuotation(intake);
    });
    assert.equal(await page.$eval('#qtBahan', el => el.value), 'pelanggan');
    assert.match(await page.$eval('#waIntakePricingNotice', el => el.textContent), /Bahan dari pelanggan.*tarif jasa/);
    assert.deepEqual(await page.$$eval('#qtRows .col-m2 input', els => els.map(el => el.dataset.price)), ['360000', '360000']);
    await page.evaluate(() => {
      updateQtItem(0, 'harga_m2', 700000);
      qtItems.reverse();
      renderQtRows();
    });
    assert.deepEqual(await page.$$eval('#qtRows .col-m2 input', els => els.map(el => el.dataset.price)), ['360000', '700000']);
    await page.select('#qtBahan', 'perusahaan');
    assert.deepEqual(await page.$$eval('#qtRows .col-m2 input', els => els.map(el => el.dataset.price)), ['725000', '725000']);
    await page.keyboard.press('Escape');

    await page.evaluate(() => {
      _priceDBLoaded = false;
      const intake = structuredClone(window.intakeFixture);
      openWaIntakeQuotation(intake);
    });
    assert.equal(await page.$eval('#waIntakePricingNotice', el => el.hidden), true);
    assert.equal(await page.$eval('#qtRows .col-m2 input', el => el.value), '');
    await page.click('#btnSaveSQ');
    assert.equal(await page.evaluate(() => window.savedQuote.length), 1);
    await page.keyboard.press('Escape');

    // Caption: emulasi sentuh memicu aturan HP yang tidak aktif saat hanya mengecilkan jendela desktop.
    const inputEmulation = await page.createCDPSession();
    for (const [theme, width, textScale, touch] of [
      ['light', 390, 2, true], ['dark', 360, 1, true], ['dark', 800, 1, true], ['light', 1440, 1, false],
    ]) {
      await page.setViewport({ width, height: 940 });
      await inputEmulation.send('Emulation.setTouchEmulationEnabled', { enabled: touch });
      const layout = await page.evaluate(async (currentTheme, scale) => {
        applyTheme(currentTheme);
        document.documentElement.style.fontSize = `${scale * 100}%`;
        drawDonut(window.legendFixture, 14);
        await showWaQuoteIntakeDetail(67);
        const area = document.querySelector('.wa-intake-review');
        const button = document.querySelector('#waIntakeQuote');
        const items = [...document.querySelectorAll('.legend-sq-group > [data-status]')];
        const rects = items.map(el => el.getBoundingClientRect());
        const [firstJob, secondJob] = [...document.querySelectorAll('.legend-jo-left > .legend-item')]
          .slice(0, 2).map(el => el.getBoundingClientRect());
        const counts = items.map(el => el.querySelector('.legend-count'));
        const color = getComputedStyle(button);
        return {
          width: area.clientWidth, scroll: area.scrollWidth, target: button.getBoundingClientRect().height,
          touch: matchMedia('(pointer:coarse)').matches,
          rowHeight: rects[0].height,
          minRowHeight: getComputedStyle(items[0]).minHeight,
          foreground: color.color, background: color.backgroundColor,
          stacked: rects.every((rect, index) => index === 0 || rect.top >= rects[index - 1].bottom),
          fullRows: rects.every(rect => rect.left === rects[0].left && rect.width === rects[0].width),
          sameSpacing: Math.abs(rects[0].height - firstJob.height) < 1
            && Math.abs((rects[1].top - rects[0].bottom) - (secondJob.top - firstJob.bottom)) < 1,
          alignedCounts: new Set(counts.map(el => el.getBoundingClientRect().right)).size === 1,
          counts: counts.map(el => el.textContent),
          labelsFit: items.every(el => {
            const label = el.querySelector('.legend-label');
            return label.scrollWidth <= label.clientWidth + 1 && label.scrollHeight <= label.clientHeight + 1;
          }),
        };
      }, theme, textScale);
      assert.ok(layout.scroll <= layout.width + 1 && layout.target >= 44, JSON.stringify(layout));
      assert.ok(layout.stacked && layout.fullRows && layout.sameSpacing && layout.alignedCounts && layout.labelsFit, JSON.stringify(layout));
      assert.equal(layout.touch, touch);
      if (touch) assert.equal(layout.minRowHeight, '32px');
      if (touch && textScale === 1) assert.equal(layout.rowHeight, 32);
      assert.deepEqual(layout.counts, ['3', '1', '6']);
      assert.equal(layout.foreground, 'rgb(255, 255, 255)');
      assert.equal(layout.background, 'rgb(20, 84, 154)');
      console.log(theme, width, JSON.stringify(layout));
    }
    await page.evaluate(async () => { window.intakeState = 'empty'; await showWaQuoteIntakes(); });
    assert.match(await page.$eval('.wa-intake', el => el.textContent), /Belum ada calon SQ/);
    await page.evaluate(async () => { window.intakeState = 'error'; await showWaQuoteIntakes(); });
    assert.match(await page.$eval('.wa-intake [role=alert]', el => el.textContent), /Simulasi koneksi gagal/);
    await page.evaluate(() => { window.intakeState = 'data'; });
    await page.click('.wa-intake [role=alert] button');
    await page.waitForSelector('.wa-intake-row');
    await page.click('.wa-intake .job-list-header button');
    assert.equal(await page.$('#jobListPanel .wa-intake'), null);
    // Status yang kembali punya isi muncul lagi dengan tujuan yang sama.
    await page.evaluate(() => drawDonut({ ...window.legendFixture, SQ_JOB_REQUEST: 1, SQ_EXPIRED: 1 }, 16));
    for (const [status, expectedContext] of [
      ['SQ_CUSTOMER_REQUEST', { type: 'customer-requests' }],
      ['SQ_PENAWARAN', { type: 'sq-status', statusId: 'SQ_PENAWARAN' }],
      ['SQ_JOB_REQUEST', { type: 'assistant-job-requests' }],
      ['SQ_EXPIRED', { type: 'sq-status', statusId: 'SQ_EXPIRED' }],
    ]) {
      const row = `[data-status="${status}"]`;
      await page.focus(row);
      await page.keyboard.press('Enter');
      assert.deepEqual(await page.evaluate(() => activeJobListContext), expectedContext);
      await page.click(row);
      assert.equal(await page.evaluate(() => activeJobListContext), null);
    }
    await page.setViewport({ width: 390, height: 844 });
    await inputEmulation.send('Emulation.setTouchEmulationEnabled', { enabled: true });
    await page.tap('[data-status="SQ_WA_INTAKE"]');
    await page.waitForSelector('.wa-intake-row');
    assert.deepEqual(await page.evaluate(() => activeJobListContext), { type: 'wa-quote-intakes' });
    assert.deepEqual(errors.slice(startupErrors), []);
    console.log('WA Intake browser: keyboard, review, stok, editor, reflow, retry, dan tutup lulus.');
  } finally {
    await browser.close();
  }
}

run().catch(error => {
  console.error(error);
  process.exitCode = 1;
}).finally(() => server.close());
