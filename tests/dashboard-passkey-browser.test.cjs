'use strict';

const assert = require('node:assert/strict');
const { createHmac } = require('node:crypto');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { chromium } = require(process.env.BCM_PLAYWRIGHT_MODULE || 'playwright');

const origin = 'https://localhost:8443';
const repo = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(repo, 'index.html'), 'utf8');
const css = fs.readFileSync(path.join(repo, 'assets/css/dashboard-passkeys.css'), 'utf8');
const script = fs.readFileSync(path.join(repo, 'assets/js/dashboard-passkeys.js'), 'utf8');
const recoveryScript = fs.readFileSync(path.join(repo, 'assets/js/dashboard-admin-recovery.js'), 'utf8');
const password = 'bcm-fixture-pass';
const secret = 'bcm-fixture-secret-only-for-loopback-tests';
const identity = { id: 1, username: 'operator', name: 'Operator Uji', permissions: ['job_admin'], role: 'ADMIN' };
const encode = value => Buffer.from(JSON.stringify(value)).toString('base64url');
const payload = `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode({ ...identity, aud: 'bcm-dashboard' })}`;
const token = `${payload}.${createHmac('sha256', secret).update(payload).digest('base64url')}`;

/** Caption: markup dan gaya autentikasi asli dirender tanpa data produksi atau dependensi eksternal. */
const login = source.slice(source.indexOf('<div id="loginOverlay"'), source.indexOf('<script>\n// ===== CONFIG ====='));
const profile = source.match(/<section class="bcm-passkey-settings"[\s\S]*?<\/section>/)[0];
const palette = source.match(/:root\s*\{[\s\S]*?\n\}/)[0];
const light = source.match(/html\.light\s*\{[\s\S]*?\n\}/)[0];
const togglePass = source.slice(source.indexOf('function togglePass()'), source.indexOf('function headers()'));
const markup = `<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>
  ${palette}${light} * { box-sizing:border-box } body { font: 1rem system-ui; color:var(--text);background:var(--bg2); }
  .btn { display:inline-flex;align-items:center;padding:0 .8rem;border-radius:8px;font:inherit; }
  ${css}</style>${login}${profile}<script>${script}</script><script>${recoveryScript}</script><script>
  ${togglePass}
  function doLogin(event) { event.preventDefault(); window.fallbackSubmitted = true; }
  window.BcmDashboardPasskeys.mountLogin(data => { window.loginResult = data; });
  window.BcmAdminRecovery.mount();
  document.getElementById('loginOverlay').style.display = 'flex';
  window.mountTestProfile = () => {
    document.getElementById('loginOverlay').style.display = 'none';
    window.BcmDashboardPasskeys.mountProfile(document.getElementById('bcmPasskeySettings'), ${JSON.stringify(token)});
  };</script></html>`;

async function forward(request) {
  const headers = await request.allHeaders();
  return new Promise((resolve, reject) => {
    const url = new URL(request.url());
    const proxy = http.request({
      hostname: '127.0.0.1', port: 8080, path: url.pathname + url.search, method: request.method(),
      headers: { ...headers, host: 'localhost:8443' },
    }, response => {
      const chunks = [];
      response.on('data', chunk => chunks.push(chunk));
      response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body: Buffer.concat(chunks) }));
      response.on('error', reject);
    });
    proxy.on('error', reject);
    proxy.end(request.postDataBuffer());
  });
}

/** Caption: autentikator virtual membuat credential kriptografis dan menangani prompt tanpa sensor fisik. */
async function main() {
  const browser = await chromium.launch({ executablePath: process.env.BCM_CHROMIUM_BINARY, args: ['--no-sandbox'] });
  try {
    const context = await browser.newContext({ viewport: { width: 320, height: 440 }, reducedMotion: 'reduce' });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const errors = [];
    const recoveryRequests = [];
    let passkeysEnabled = true;
    page.on('pageerror', error => errors.push(error));
    await context.route('**/*', async route => {
      const request = route.request();
      if (request.url() === origin + '/') return route.fulfill({ contentType: 'text/html', body: markup });
      if (request.url() === origin + '/forgot-password.php') {
        const body = request.postDataJSON();
        recoveryRequests.push(body);
        if (recoveryRequests.length === 1) return route.fulfill({ status: 503, json: { error: 'Pengiriman kode pemulihan belum tersedia.' } });
        return route.fulfill({ json: body.action === 'request' ? { requestId: 'fixture-request' } : { ok: true } });
      }
      if (!request.url().startsWith(origin + '/japi/passkeys.php?')) return route.abort();
      if (!passkeysEnabled && request.url().endsWith('action=status')) return route.fulfill({ json: { enabled: false } });
      return route.fulfill(await forward(request));
    });
    const devtools = await context.newCDPSession(page);
    await devtools.send('WebAuthn.enable');
    await devtools.send('WebAuthn.addVirtualAuthenticator', { options: {
      protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true,
    } });

    const goToLogin = async () => {
      await page.goto(origin + '/');
      await page.locator('#bcmPasskeyLoginButton').waitFor();
      await page.locator('#loginForm').waitFor({ state: 'hidden' });
    };
    /** Caption: tombol sandi dan ikon harus tetap satu baris sebelum dan setelah form terbuka. */
    const checkActions = async (passwordButton) => {
      const sizes = await page.locator('#bcmLoginActions').evaluate((actions, id) => {
        const password = actions.querySelector(`#${id}`).getBoundingClientRect();
        const icon = actions.querySelector('#bcmPasskeyLoginButton').getBoundingClientRect();
        return { horizontal: password.right < icon.left && password.top === icon.top,
          passwordWidth: password.width, iconWidth: icon.width, iconHeight: icon.height };
      }, passwordButton);
      assert(sizes.horizontal && sizes.passwordWidth > sizes.iconWidth && sizes.iconWidth >= 44 && sizes.iconHeight >= 44);
    };
    await goToLogin();
    await checkActions('bcmPasswordToggle');
    await page.keyboard.press('Tab');
    assert.equal(await page.locator(':focus').getAttribute('id'), 'bcmPasswordToggle');
    await page.keyboard.press('Tab');
    assert.equal(await page.locator(':focus').getAttribute('id'), 'bcmPasskeyLoginButton');
    assert.equal(await page.locator(':focus').evaluate(element => getComputedStyle(element).outlineStyle), 'solid');
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Enter');
    assert.equal(await page.locator(':focus').getAttribute('id'), 'loginUser');
    await checkActions('loginBtn');
    await page.locator('#loginUser').fill(identity.username);
    await page.locator('#loginPass').fill(password);
    await page.locator('#togglePassBtn').click();
    assert.equal(await page.locator('#loginPass').getAttribute('type'), 'text');
    await page.locator('#togglePassBtn').click();
    assert.equal(await page.locator('#loginPass').getAttribute('type'), 'password');
    /** Caption: teks pemulihan tanpa kotak tetap dapat ditekan lewat keyboard dan sentuhan. */
    const forgot = page.getByRole('button', { name: 'Lupa password admin?' });
    await forgot.focus();
    assert(await forgot.evaluate(button => {
      const style = getComputedStyle(button);
      return style.textDecorationLine.includes('underline') && style.borderTopWidth === '0px'
        && style.backgroundColor === 'rgba(0, 0, 0, 0)' && button.getBoundingClientRect().height >= 44;
    }));
    await forgot.press('Enter');
    await page.getByRole('button', { name: 'Kirim kode email' }).click();
    await page.getByText('Pengiriman kode pemulihan belum tersedia.').waitFor();
    await page.getByRole('button', { name: 'Kirim kode email' }).click();
    await page.getByText('Kode dikirim.', { exact: false }).waitFor();
    await page.getByLabel('Kode email (8 digit)').fill('12345678');
    await page.locator('#bcmRecoveryPassword').fill('password-uji-baru');
    await page.locator('#bcmRecoveryConfirm').fill('password-uji-baru');
    const eye = page.getByRole('button', { name: 'Tampilkan password baru', exact: true });
    await eye.focus();
    await page.keyboard.press('Enter');
    assert.equal(await page.locator('#bcmRecoveryPassword').getAttribute('type'), 'text');
    await page.getByRole('button', { name: 'Tampilkan konfirmasi password baru', exact: true }).click();
    assert.equal(await page.locator('#bcmRecoveryConfirm').getAttribute('type'), 'text');
    await page.getByRole('button', { name: 'Simpan password baru' }).click();
    await page.getByText('Password tersimpan.', { exact: false }).waitFor();
    assert.equal(await page.locator('#bcmRecoveryPassword').getAttribute('type'), 'password');
    assert.equal(await page.locator('#bcmRecoveryConfirm').getAttribute('type'), 'password');
    assert.deepEqual(recoveryRequests.map(({ action }) => action), ['request', 'request', 'reset']);
    await page.getByRole('button', { name: 'Lupa password admin?' }).click();
    await page.locator('#loginBtn').click();
    assert.equal(await page.evaluate(() => window.fallbackSubmitted), true);
    await page.evaluate(() => { window.fallbackSubmitted = false; });
    await page.locator('#loginPass').press('Enter');
    assert.equal(await page.evaluate(() => window.fallbackSubmitted), true);

    for (const theme of ['dark', 'light']) {
      await page.evaluate(value => { document.documentElement.classList.toggle('light', value === 'light'); }, theme);
      for (const width of [320, 768, 1440]) {
        await page.setViewportSize({ width, height: 440 });
        assert(await page.locator('.bcm-login-card').evaluate((card, viewport) => {
          const rect = card.getBoundingClientRect();
          return rect.left >= 0 && rect.right <= viewport && card.scrollWidth <= card.clientWidth;
        }, width));
        await checkActions('loginBtn');
      }
    }
    await page.evaluate(() => window.mountTestProfile());
    await page.getByText('Belum ada passkey terdaftar.').waitFor();
    await page.getByLabel('Nama passkey').fill('HP uji');
    await page.getByLabel('Password akun').fill('password-keliru');
    await page.getByRole('button', { name: 'Tambah passkey' }).click();
    await page.getByText('Password akun tidak cocok.').waitFor();
    await page.getByLabel('Password akun').fill(password);
    await page.getByRole('button', { name: 'Tambah passkey' }).click();
    await page.getByText('Passkey siap dipakai saat masuk berikutnya.').waitFor();

    await goToLogin();
    await page.getByRole('button', { name: 'Masuk dengan sidik jari' }).click();
    await page.waitForFunction(() => window.loginResult?.user?.username === 'operator');
    assert.equal((await page.evaluate(() => window.loginResult)).user.internet_access, true);

    await page.evaluate(() => window.mountTestProfile());
    await page.getByText('Terakhir dipakai', { exact: false }).waitFor();
    await page.getByLabel('Password akun').fill(password);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Cabut passkey HP uji' }).click();
    await page.getByText('Passkey dicabut.').waitFor();
    await page.getByText('Belum ada passkey terdaftar.').waitFor();
    await goToLogin();
    await page.getByRole('button', { name: 'Masuk dengan sidik jari' }).click();
    await page.locator('#bcmPasskeyLoginStatus').filter({ hasText: 'Passkey tidak bisa dipakai.' }).waitFor();
    assert.equal(await page.evaluate(() => window.loginResult), undefined);

    /** Caption: pengguna tanpa passkey mendapat jalur pendaftaran setelah browser menutup pemilih. */
    await goToLogin();
    await page.evaluate(() => Object.defineProperty(navigator.credentials, 'get', {
      configurable: true,
      value: () => Promise.reject(new DOMException('Tidak ada kunci sandi tersedia', 'NotAllowedError')),
    }));
    await page.getByRole('button', { name: 'Masuk dengan sidik jari' }).click();
    await page.locator('#bcmPasskeyLoginStatus').filter({ hasText: 'Pengaturan → Profil Saya → Passkey' }).waitFor();
    await page.locator('#bcmPasswordToggle').click();
    assert.equal(await page.locator(':focus').getAttribute('id'), 'loginUser');

    passkeysEnabled = false;
    const checkStatus = page.waitForResponse(`${origin}/japi/passkeys.php?action=status`);
    await page.goto(origin + '/');
    await checkStatus;
    assert.equal(await page.locator('#bcmPasskeyLoginButton').isVisible(), false);
    assert.equal(await page.locator('#bcmPasswordToggle').isVisible(), false);
    assert.equal(await page.locator('#loginBtn').isVisible(), true);
    assert.equal(await page.locator('#loginForm').isVisible(), true);
    assert.deepEqual(errors, []);
    console.log('dashboard-passkey-browser: daftar, masuk, fallback, cabut, fokus, tema, dan reflow lulus');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
