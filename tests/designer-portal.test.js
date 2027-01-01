'use strict';

/** Uji menu desainer dengan sesi fiktif. Semua permintaan dan tujuan navigasi ditahan di memori. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const html = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const portal = html.slice(html.indexOf('function openDesainerPortal('), html.indexOf('function openAsistenPortal('));
const login = html.slice(html.indexOf('async function signInDesigner('), html.indexOf('function completeDashboardLogin('));
assert.ok(!/password|fetch\(/.test(portal));
assert.ok(!/\bpassword\s*:\s*['"`]/.test(login));
assert.equal((html.match(/fetch\('\/designer-login\.php'/g) || []).length, 1);

/** Simulasikan pergantian peran untuk mencegah pemakaian sesi lain dari penyimpanan browser. */
async function check() {
  const calls = [], visits = [];
  const jobSession = crypto.randomUUID();
  const store = new Map([['job_token', jobSession]]);
  const form = Object.fromEntries(['loginUser', 'loginPass', 'loginBtn', 'loginError'].map(id => [id, {style:{}}]));
  const ctx = vm.createContext({
    _requestedSizeDownloadCode: '', _urlParams: new URLSearchParams('login=desainer'),
    TOKEN: store.get('job_token'), role: 'job_admin', getJobRole: () => ctx.role,
    localStorage: { getItem: key => store.get(key), setItem: (k, v) => store.set(k,v), removeItem: key => store.delete(key) },
    document: { getElementById: id => form[id] },
    window: { open: url => visits.push(url), location: { assign: url => visits.push(url), replace: url => visits.push(url) } },
    toast() {}, AbortController, setTimeout, clearTimeout,
    async fetch(url, options) { calls.push([url, JSON.parse(options.body)]); return ctx.reply; }
  });
  vm.runInContext(portal + login, ctx);
  ctx.openDesainerPortal();
  assert.match(visits.pop(), /^\/desainer\/\?t=\d+$/);
  assert.equal(store.get('admin_desainer_mode'), '1');
  assert.equal(store.has('dsn_token'), false);
  ctx.role = 'job_finance';
  ctx.openDesainerPortal();
  assert.equal(visits.length, 0);
  ctx.role = 'job_produksi';
  ctx.openDesainerPortal({ sameTab:true });
  assert.equal(visits.pop(), '/?login=desainer');
  assert.equal(calls.length, 0);
  ctx.TOKEN = crypto.randomUUID();
  ctx.openDesainerPortal();
  assert.equal(visits.length, 0);
  ctx.TOKEN = store.get('job_token');
  form.loginUser.value = 'desainer-uji';
  form.loginPass.value = 'isian-' + Date.now();
  const submit = () => ctx.doLogin({preventDefault() {}});
  const sample = {token:crypto.randomUUID(), id:1, name:'Nama Uji'};
  ctx.reply = {ok:false, status:401};
  await submit();
  assert.equal(form.loginBtn.disabled, false);
  assert.equal(visits.length, 0);
  ctx.reply = {ok:true, json:async () => ({...sample,internet_access:false})};
  await submit();
  assert.equal(store.has('dsn_token'), false);
  assert.match(form.loginError.textContent, /WiFi/);
  ctx.reply = {ok:true, json:async () => sample};
  const entered = form.loginPass.value;
  await submit();
  assert.equal(visits.pop(), '/desainer/');
  assert.equal(store.has('admin_desainer_mode'), false);
  assert.equal(store.get('job_token'), jobSession);
  assert.equal(store.get('dsn_token'), sample.token);
  assert.equal(form.loginPass.value, '');
  assert.equal(calls.length, 3);
  for (const [url, body] of calls) {
    assert.equal(url, '/designer-login.php');
    assert.equal(body.password, entered);
    assert.equal(body.username, form.loginUser.value);
  }
}
check().catch(error => { console.error(error); process.exitCode = 1; });
