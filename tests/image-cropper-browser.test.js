'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const { spawn } = require('node:child_process');
const puppeteer = require(process.env.IMAGE_CROPPER_PUPPETEER || 'puppeteer');

const root = path.join(__dirname, '..');
const port = Number(process.env.IMAGE_CROPPER_PORT || 18746);
const baseUrl = `http://127.0.0.1:${port}`;

/** Caption server uji: fixture lokal dipakai agar tes tidak membaca foto atau data pelanggan. */
async function waitForServer(server) {
  for (let attempt = 0; attempt < 40; attempt += 1) {
    if (server.exitCode !== null) throw new Error(`Server fixture berhenti dengan kode ${server.exitCode}`);
    try {
      const response = await fetch(`${baseUrl}/tests/fixtures/image-cropper-harness.html`);
      if (response.ok) return;
    } catch (_) {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  throw new Error('Server fixture crop tidak siap.');
}

/** Caption viewport: seluruh kontrol wajib tetap berada di dialog tanpa membuat halaman meluber mendatar. */
async function assertViewport(page, viewport, zoom = 1) {
  await page.setViewport(viewport);
  await page.goto(`${baseUrl}/tests/fixtures/image-cropper-harness.html`, { waitUntil: 'networkidle0' });
  await page.waitForSelector('.image-cropper-stage[aria-busy="false"]');
  if (zoom !== 1) {
    await page.evaluate(scale => { document.documentElement.style.fontSize = `${scale * 100}%`; }, zoom);
  }
  const layout = await page.evaluate(() => {
    const dialog = document.querySelector('.image-cropper-dialog');
    const card = document.querySelector('.image-cropper-card');
    const foot = document.querySelector('.image-cropper-foot');
    const rect = dialog.getBoundingClientRect();
    return {
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
      dialogInsideWidth: rect.left >= -1 && rect.right <= innerWidth + 1,
      cardScrollable: card.scrollHeight >= card.clientHeight,
      footerVisible: foot.getBoundingClientRect().bottom <= innerHeight + 1,
    };
  });
  assert.equal(layout.horizontalOverflow, false, `${viewport.width}x${viewport.height} meluber mendatar`);
  assert.equal(layout.dialogInsideWidth, true, `${viewport.width}x${viewport.height} dialog keluar layar`);
  assert.equal(layout.cardScrollable, true);
  assert.equal(layout.footerVisible, true, `${viewport.width}x${viewport.height} footer tidak terjangkau`);
}

/** Caption gesture: dua titik sentuh divergensi harus memperbesar objek teks aktif. */
async function pinchActiveText(page) {
  await page.$eval('.image-cropper-canvas', element => element.scrollIntoView({ block: 'center' }));
  const canvas = await page.$('.image-cropper-canvas');
  const box = await canvas.boundingBox();
  const centerX = box.x + (box.width / 2);
  const centerY = box.y + (box.height / 2) - 6;
  const client = await page.createCDPSession();
  await client.send('Input.dispatchTouchEvent', {
    type: 'touchStart',
    touchPoints: [
      { x: centerX - 18, y: centerY, radiusX: 6, radiusY: 6, force: 1, id: 1 },
      { x: centerX + 18, y: centerY, radiusX: 6, radiusY: 6, force: 1, id: 2 },
    ],
  });
  await client.send('Input.dispatchTouchEvent', {
    type: 'touchMove',
    touchPoints: [
      { x: centerX - 48, y: centerY, radiusX: 6, radiusY: 6, force: 1, id: 1 },
      { x: centerX + 48, y: centerY, radiusX: 6, radiusY: 6, force: 1, id: 2 },
    ],
  });
  await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
}

(async () => {
  const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', root], {
    cwd: root,
    stdio: ['ignore', 'ignore', 'pipe'],
  });
  let browser;
  try {
    await waitForServer(server);
    browser = await puppeteer.launch({
      headless: true,
      args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    const page = await browser.newPage();
    const errors = [];
    page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
    page.on('pageerror', error => errors.push(error.message));

    const viewports = [
      { width: 390, height: 844, isMobile: true, hasTouch: true },
      { width: 844, height: 390, isMobile: true, hasTouch: true },
      { width: 768, height: 1024, isMobile: true, hasTouch: true },
      { width: 1366, height: 768 },
      { width: 1920, height: 1080 },
      { width: 1024, height: 500 },
    ];
    for (const viewport of viewports) await assertViewport(page, viewport);
    await assertViewport(page, { width: 390, height: 844, isMobile: true, hasTouch: true }, 2);

    await page.reload({ waitUntil: 'networkidle0' });
    await page.waitForSelector('.image-cropper-stage[aria-busy="false"]');
    await page.evaluate(() => {
      document.documentElement.classList.add('bcm-kursor-ready');
      const pointer = document.createElement('div');
      pointer.className = 'bcm-kursor';
      document.body.append(pointer);
    });
    assert.equal(await page.$eval('.bcm-kursor', element => getComputedStyle(element).display), 'none');
    assert.equal(await page.$eval('.image-cropper-canvas', element => getComputedStyle(element).cursor), 'move');
    assert.equal(await page.$eval('.image-cropper-text-input', element => getComputedStyle(element).cursor), 'text');
    assert.equal(await page.$eval('.image-cropper-text-add', element => getComputedStyle(element).cursor), 'pointer');

    await page.$eval('.image-cropper-canvas', element => element.scrollIntoView({ block: 'center' }));
    const cropCanvas = await page.$('.image-cropper-canvas');
    const cropBox = await cropCanvas.boundingBox();
    const statusBeforeCrop = await page.$eval('.image-cropper-status', element => element.textContent);
    await page.mouse.move(cropBox.x + 14, cropBox.y + 10);
    await page.mouse.down();
    await page.mouse.move(cropBox.x + 34, cropBox.y + 30, { steps: 4 });
    await page.mouse.up();
    const statusAfterCrop = await page.$eval('.image-cropper-status', element => element.textContent);
    assert.notEqual(statusAfterCrop, statusBeforeCrop, 'Handle crop tidak mengubah area simpan');

    await page.type('.image-cropper-text-input', 'UJI CUBIT');
    await page.click('.image-cropper-text-add');
    const beforeSlider = Number(await page.$eval('.image-cropper-text-size', element => element.value));
    await page.focus('.image-cropper-text-size');
    await page.keyboard.press('ArrowRight');
    const afterSlider = Number(await page.$eval('.image-cropper-text-size', element => element.value));
    assert(afterSlider > beforeSlider, 'Slider belum mengubah ukuran teks');
    await page.click('.image-cropper-text-add');
    const beforePinch = Number(await page.$eval('.image-cropper-text-size', element => element.value));
    await pinchActiveText(page);
    const afterPinch = Number(await page.$eval('.image-cropper-text-size', element => element.value));
    assert(afterPinch > beforePinch, 'Gesture cubit belum memperbesar teks');

    await page.focus('.image-cropper-canvas');
    await page.keyboard.down('Shift');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.up('Shift');
    const afterKeyboard = Number(await page.$eval('.image-cropper-text-size', element => element.value));
    assert(afterKeyboard > afterPinch, 'Fallback keyboard belum mengubah ukuran teks');
    if (process.env.IMAGE_CROPPER_SCREENSHOT) {
      await page.screenshot({ path: process.env.IMAGE_CROPPER_SCREENSHOT, fullPage: true });
    }

    await page.click('.image-cropper-text-delete');
    assert.equal(await page.$eval('.image-cropper-text-settings', element => element.hidden), true);
    await page.type('.image-cropper-text-input', 'TERSIM PAN');
    await page.click('.image-cropper-text-add');
    await page.click('.image-cropper-reset');
    await page.click('.image-cropper-save');
    await page.waitForSelector('#result img');
    assert.equal(await page.evaluate(() => document.documentElement.classList.contains('image-cropper-open')), false);

    await page.reload({ waitUntil: 'networkidle0' });
    await page.waitForSelector('.image-cropper-stage[aria-busy="false"]');
    await page.click('.image-cropper-close');
    await page.waitForFunction(() => !document.querySelector('.image-cropper-dialog'));
    assert.match(await page.$eval('#result', element => element.textContent), /dibatalkan/i);

    await page.reload({ waitUntil: 'networkidle0' });
    await page.waitForSelector('.image-cropper-stage[aria-busy="false"]');
    await page.click('.image-cropper-cancel');
    await page.waitForFunction(() => !document.querySelector('.image-cropper-dialog'));
    assert.match(await page.$eval('#result', element => element.textContent), /dibatalkan/i);

    await page.reload({ waitUntil: 'networkidle0' });
    await page.waitForSelector('.image-cropper-stage[aria-busy="false"]');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('.image-cropper-dialog'));
    assert.deepEqual(errors, []);

    console.log('image-cropper browser: semua kontrol, pinch, keyboard, cursor, zoom, dan 6 viewport lulus');
  } finally {
    if (browser) await browser.close();
    server.kill('SIGTERM');
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
