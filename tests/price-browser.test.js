'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const puppeteer = require(process.env.WA_INTAKE_PUPPETEER || 'puppeteer');
const root = path.resolve(__dirname, '..');

/** Uji formulir asli tanpa akses jaringan, akun pelanggan, atau penulisan transaksi. */
async function testForm(browser, role, nota, width, height) {
  const page = await browser.newPage();
  const assistant = role === 'job_asisten_sales';
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.setViewport({width, height, isMobile: width < 800, hasTouch: width < 800});
  await page.setRequestInterception(true);
  page.on('request', request => {
    const url = new URL(request.url());
    const file = path.join(root, url.pathname);
    if (url.host === 'job.test' && /^\/(?:asisten\/index\.html|index\.html|tracking-ui\.js|assets\/(?:css|js)\/[\w.-]+\.(?:js|css))$/.test(url.pathname) && fs.existsSync(file)) {
      const contentType = file.endsWith('.js') ? 'application/javascript' : file.endsWith('.css') ? 'text/css' : 'text/html';
      return request.respond({contentType, body: fs.readFileSync(file)});
    }
    if (request.resourceType() === 'script') return request.respond({contentType:'application/javascript',body:''});
    return request.respond({contentType:'application/json',body:'{"data":[]}'});
  });
  await page.evaluateOnNewDocument(() => {
    localStorage.ast_token = 'uji';
    localStorage.ast_user = JSON.stringify({name:'Uji', permissions:['job_asisten_sales']});
  });
  await page.goto('https://job.test/' + (assistant ? 'asisten/' : '') + 'index.html');
  const result = await page.evaluate(async (role, assistant, nota) => {
    currentUser = {name:'Uji', permissions:[role]};
    // Tarif sintetis dibuat berbeda agar pertukaran kolom dan material terdeteksi.
    apiFetch = async () => ({data:[
      ['Galvanis',1.2,340000,370000,560000,620000],
      ['Galvanis',1.9,450000,500000,675000,740000],
      ['Stainless Steel',1.2,700000,750000,800000,850000],
    ].map(([material,tebal,harga_jasa_reseller,harga_jasa,harga_bahan_reseller,harga_bahan]) =>
      ({material,tebal,harga_jasa_reseller,harga_jasa,harga_bahan_reseller,harga_bahan}))});
    await loadPriceDB();
    if (assistant) {
      chooseAssistSales = async () => 'Sales Uji';
      await openSQForm();
    } else if (canCreate()) {
      if (nota) openAddModal();
      else openQuotationModal();
    }
    const field = key => document.getElementById((nota ? 'f' : 'qt') + key);
    const change = (el, value) => { el.value = value; el.onchange(); };
    const item = (nota ? formItems : qtItems)[0];
    item.panjang = 100;
    item.lebar = 100;
    item.qty = 2;
    const type = (selector, value) => {
      const el = document.querySelector(selector);
      el.value = value;
      el.oninput();
      el.onblur?.();
    };
    const thickness = value => type('input[placeholder="mm"]', value);
    const prices = [];
    const record = () => prices.push([item.harga_m2, item.total]);
    change(field('Material'), 'Galvanis');
    change(field('Bahan'), 'pelanggan');
    thickness('1,2'); record();
    thickness('1,9'); record();
    thickness('1,2');
    change(field('Bahan'), 'perusahaan'); record();
    change(field('MotifLevel'), 'rumit'); record();
    change(field('MotifLevel'), 'standar');
    change(field('Material'), 'Stainless Steel'); record();
    change(field('Material'), 'Lainnya'); record();
    const warning = document.querySelector('[id$="PriceNotice"]').innerText;
    change(field('Material'), 'Galvanis');
    thickness('9'); record();
    thickness('1,2');
    change(field('Bahan'), 'campuran');
    change(document.querySelector(assistant ? '.col-hcm2 select' : 'td.col-opsi select'), 'jasa'); record();
    const selector = assistant ? '.col-hcm2 input' : '.col-m2 input';
    type(selector, assistant ? '47' : '470000');
    change(field('Bahan'), 'perusahaan'); record();
    type(selector, ''); record();
    if (!assistant) {
      _priceDBLoaded = false;
      thickness('1,2'); record();
      await loadPriceDB(); record();
    }
    return { prices, warning, titanium: [...field('Material').options].some(x => x.value === 'Titanium') };
  }, role, assistant, nota);
  await page.close();
  assert.deepEqual(errors, []);
  const expected = [340000,450000,560000,620000,800000,0,0,340000,470000,560000];
  if (!assistant) expected.push(0,560000);
  assert.deepEqual(result.prices, expected.map(value => [value, value * 2]));
  assert.match(result.warning, /baris 1/);
  assert.ok(result.titanium);
  console.log(role, nota ? 'Nota' : 'RAB', width, height, 'lulus');
}

/** Portal asisten membuat RAB, sedangkan admin dan sales juga membuat Nota. */
(async () => {
  const browser = await puppeteer.launch({args:['--no-sandbox']});
  try {
    for (const [width, height] of [[360,740],[740,360],[1366,768]]) {
      for (const role of ['job_asisten_sales','job_admin','job_finance']) {
        await testForm(browser, role, false, width, height);
        if (role !== 'job_asisten_sales') await testForm(browser, role, true, width, height);
      }
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
