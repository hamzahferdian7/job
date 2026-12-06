'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const puppeteer = require(process.env.BRIMO_TEST_PUPPETEER || 'puppeteer');

const jobRoot = path.join(__dirname, '..');
const bank = {
  id: 21, source: 'brimo', listener_id: 2, transaction_type: 'CR', amount: 4351000,
  status: 'UNMATCHED', transaction_at: '2026-01-15 17:22:18', listener_sales_name: 'Sales Uji',
  raw_text: 'Dana Rp4.351.000 masuk. Mutasi contoh untuk pemeriksaan sumber dana.',
};
const posts = [];
let accepted = false;
const data = {
  transactions: [bank, {
    ...bank, id: 22, status: 'AMBIGUOUS',
    manual_candidates: [{ id: 901, proof_id: 70, target_type: 'JOB', reference: 'JO-UJI-1', remaining_amount: 600000 }],
  }],
  mitra_partners: [{ id: 2, name: 'Mitra Uji' }],
  proofs: [],
  ledger: [],
};

/** Caption: browser membuka halaman produksi dengan API fixture, tanpa transaksi atau otorisasi produksi. */
const server = http.createServer(async (req, res) => {
  const pathname = new URL(req.url, 'http://localhost').pathname;
  if (pathname === '/japi/payment-reconciliation.php') {
    let payload = { success: true, data };
    if (req.method === 'POST') {
      let body = '';
      for await (const chunk of req) body += chunk;
      posts.push(JSON.parse(body));
      if (accepted) {
        const result = { status: 'MATCHED', mitra_name: 'Mitra Uji', mitra_payment_id: 8 };
        data.transactions[0] = { ...bank, ...result };
        payload = { success: true, result };
      }
      else {
        res.statusCode = 409;
        payload = { error: 'Mutasi sudah dicatat.' };
      }
    }
    res.setHeader('Content-Type', 'application/json');
    return res.end(JSON.stringify(payload));
  }
  const file = pathname === '/' ? '/payment-reconciliation/index.html' : pathname;
  if (pathname === '/' || /^\/assets\/(?:js|css)\/[a-z0-9.-]+$/i.test(file)) {
    if (fs.existsSync(jobRoot + file)) {
      res.setHeader('Content-Type', file.endsWith('.css') ? 'text/css' : file.endsWith('.js') ? 'text/javascript' : 'text/html');
      return fs.createReadStream(jobRoot + file).pipe(res);
    }
  }
  res.statusCode = 204;
  res.end();
});

async function run() {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  try {
    const page = await browser.newPage();
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.evaluateOnNewDocument(() => {
      localStorage.setItem('job_token', 'fixture');
      localStorage.setItem('job_user', JSON.stringify({ permissions: ['job_admin'] }));
      window.EventSource = undefined;
    });
    await page.goto('http://127.0.0.1:' + server.address().port + '/', { waitUntil: 'domcontentloaded' });
    const openDeposit = '[data-bank-action=mitra]';
    await page.waitForSelector(openDeposit, { visible: true });

    // Caption: sempit, pendek, dan ukuran teks besar harus tetap memungkinkan aksi akhir digulir.
    for (const [width, height, zoom = 1, textSize = 100] of [[320, 640], [390, 844], [844, 390], [768, 1024],
      [1280, 800], [1920, 1080], [1024, 310], [390, 300], [768, 800, 2], [390, 500, 1, 200]]) {
      await page.setViewport({ width, height });
      await page.evaluate((z, font) => {
        document.body.style.zoom = z;
        document.documentElement.style.fontSize = font + '%';
      }, zoom, textSize);
      await page.click(openDeposit);
      const geometry = await page.$eval('#mitraDepositDialog', dialog => {
        const rect = dialog.getBoundingClientRect();
        return { x: rect.x, y: rect.y, right: rect.right, bottom: rect.bottom, scroll: dialog.scrollWidth, client: dialog.clientWidth };
      });
      assert.ok(geometry.x >= 0 && geometry.right <= width + 1 && geometry.y >= 0 && geometry.bottom <= height + 1
        && geometry.scroll <= geometry.client + 1,
      `Dialog terpotong pada ${width} × ${height}, zoom ${zoom}, teks ${textSize}%. ${JSON.stringify(geometry)}`);
      await page.focus('#saveMitraDepositButton');
      assert.ok(await page.$eval('#saveMitraDepositButton', el => el.getBoundingClientRect().bottom <= innerHeight + 1));
      await page.keyboard.press('Escape');
      await page.waitForFunction(() => !document.querySelector('#mitraDepositDialog').open);
    }

    await page.evaluate(() => {
      document.body.style.zoom = 1;
      document.documentElement.style.fontSize = '100%';
    });
    await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
    // Caption: Chromium dapat memuat ulang halaman ketika emulasi perangkat berubah ke mode HP.
    await page.waitForSelector(openDeposit, { visible: true });
    await page.click(openDeposit);
    assert.equal(await page.$eval('#mitraDepositPartner', el => el.value), '');
    await page.click('#cancelMitraDepositButton');
    await page.waitForFunction(() => !document.querySelector('#mitraDepositDialog').open);
    await page.click(openDeposit);
    await page.click('#saveMitraDepositButton');
    assert.equal(posts.length, 0);
    await page.select('#mitraDepositPartner', '2');
    await page.click('#mitraDepositConfirmed');
    await page.click('#saveMitraDepositButton');
    await page.waitForFunction(() => document.querySelector('#mitraDepositError').textContent.includes('sudah dicatat'));
    accepted = true;
    await page.click('#saveMitraDepositButton');
    await page.waitForFunction(() => document.querySelector('#pageNotice').textContent.includes('pembayaran #8'));
    await page.waitForFunction(() => !document.querySelector('[data-bank-action=mitra]'));
    assert.match(await page.$eval('#pageNotice', el => el.textContent), /pembayaran #8/);
    assert.deepEqual(posts.at(-1), { action: 'assign_mitra_deposit', bank_id: 21, mitra_user_id: 2, confirmed_source: true });
    await page.click('[data-bank-action=choose]');
    assert.equal(await page.$eval('#confirmOverpayment', el => el.required && !el.checked), true);
    await page.click('#confirmProofChoiceButton');
    assert.equal(posts.length, 2);
    await page.click('#cancelProofChoiceButton');
    await page.click('#themeButton');
    await page.click('#themeButton');
    assert.deepEqual(pageErrors, []);
    console.log('Chromium BRImo: dialog, persetujuan, sukses/galat, keyboard, tema, dan 10 skenario ukuran/zoom lulus.');
  } finally {
    await browser.close();
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => server.close());
