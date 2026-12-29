'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { createUnlockCoordinator } = require('../assets/js/tv-audio.js');

/** Caption fixture: promise resume sengaja ditahan untuk membuktikan media dimulai pada gesture yang sama. */
async function testParallelUnlock() {
  let resolveContext;
  let resumeCalls = 0;
  let playCalls = 0;
  const context = {
    state: 'suspended',
    resume() {
      resumeCalls++;
      return new Promise(resolve => { resolveContext = () => { context.state = 'running'; resolve(); }; });
    },
  };
  const audio = {
    dataset: {},
    pause() {},
    play() { playCalls++; return Promise.resolve(); },
  };
  const coordinator = createUnlockCoordinator({
    getContext: () => context,
    getAudio: () => audio,
    getSilentUrl: () => 'blob:silent',
    timeoutMs: 500,
  });

  const first = coordinator.unlock();
  const second = coordinator.unlock();
  assert.equal(resumeCalls, 1, 'Resume Web Audio tidak boleh ganda pada satu gesture.');
  assert.equal(playCalls, 1, 'Pemutar media harus dimulai tanpa menunggu resume Web Audio.');
  resolveContext();
  const [resultA, resultB] = await Promise.all([first, second]);
  assert.equal(resultA.ok, true, 'Kedua kanal yang berhasil harus menghasilkan status siap.');
  assert.equal(resultB.ok, true, 'Pemanggilan bersamaan harus berbagi hasil aktivasi.');
  assert.equal(audio.dataset.unlocked, '1', 'Kanal rekaman harus menyimpan status priming.');
}

/** Caption fail-closed: satu kanal gagal harus mempertahankan peringatan audio di layar TV. */
async function testPartialFailureIsNotReady() {
  let observed = null;
  const coordinator = createUnlockCoordinator({
    getContext: () => ({ state: 'running' }),
    getAudio: () => ({ dataset: {}, pause() {}, play: () => Promise.reject(new Error('NotAllowedError')) }),
    getSilentUrl: () => 'blob:silent',
    onState: state => { observed = state; },
    timeoutMs: 500,
  });
  const result = await coordinator.unlock();
  assert.equal(result.ok, false, 'Audio tidak boleh siap bila pemutar rekaman ditolak browser.');
  assert.equal(result.contextReady, true);
  assert.equal(result.mediaReady, false);
  assert.match(observed.mediaError, /NotAllowedError/);
}

/** Caption integrasi: dashboard wajib memulihkan audio saat refresh versi dan menjaga seluruh jalur suara. */
function testDashboardContract() {
  const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
  const agents = fs.readFileSync(path.join(__dirname, '..', 'AGENTS.md'), 'utf8');
  const voiceApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'voice.php'), 'utf8');
  const bellApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'bell.php'), 'utf8');
  const broadcastApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'broadcast.php'), 'utf8');
  assert.match(dashboard, /assets\/js\/tv-audio\.js\?v=/, 'Koordinator audio belum dimuat oleh dashboard.');
  assert.match(dashboard, /function applyDashboardUpdate[\s\S]{0,900}audioRearmAfterUpdate/, 'Refresh pembaruan belum menjaga re-arm audio.');
  assert.match(dashboard, /result\.contextReady[\s\S]{0,500}result\.mediaReady/, 'Status audio belum memeriksa dua kanal.');
  assert.doesNotMatch(dashboard, /function getAudioCtx\(\)[\s\S]{0,700}state === 'suspended'\) _audioCtx\.resume/, 'AudioContext tidak boleh resume di luar koordinator gesture.');
  assert.match(dashboard, /playBroadcastSound\(\)/, 'Nada broadcast hilang dari dashboard.');
  assert.match(dashboard, /playBellSound\(\)/, 'Bel TV hilang dari dashboard.');
  assert.match(dashboard, /playJingle\(callback\)/, 'Jingle voice note hilang dari dashboard.');
  assert.match(dashboard, /playVoiceAudio\(url\)/, 'Pemutar voice note hilang dari dashboard.');
  [voiceApi, bellApi, broadcastApi].forEach((api, index) => {
    assert.match(api, /\$pdo = getDB\(false\)/, `Endpoint audio ${index + 1} masih menjalankan migrasi global pada polling.`);
  });
  assert.match(voiceApi, /if \(\$method === 'GET'\)[\s\S]{0,500}fetchActiveVoiceRows\(\$pdo\)[\s\S]{0,500}ensureVoiceSchema\(\$pdo\)/, 'Migrasi VoiceMessages belum menjadi fallback polling normal.');
  assert.match(agents, /Kontrak audio TV wajib selalu hidup setelah pembaruan/, 'Aturan keras audio TV belum tersimpan di AGENTS.md.');
}

/** Caption fixture: WebView tanpa cookie masih bisa memuat rekaman privat dengan sesi Produksi. */
async function testVoiceWithoutCookie() {
  const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
  const source = dashboard.slice(dashboard.indexOf('function playVoiceAudio(url) {'),
    dashboard.indexOf('function normalizeVoiceAudioUrl(url) {'));
  const calls = [];
  const audio = { dataset: {}, pause() {}, async play() { calls.push(this.src); } };
  const context = {
    TOKEN: 'sesi-simulasi', _audioCtx: { state: 'running' },
    normalizeVoiceAudioUrl: url => url,
    getSharedVoiceAudio: () => audio,
    URL: { createObjectURL: () => 'blob:suara-simulasi', revokeObjectURL() {} },
    fetch: async (url, options) => {
      assert.equal(url, '/voice-messages/simulasi.mp3');
      assert.equal(options.headers.Authorization, 'Bearer sesi-simulasi');
      return { ok: true, blob: async () => ({ type: 'audio/mpeg' }) };
    },
    markAudioReady: ready => calls.push(ready),
    requestAudioUnlock: () => assert.fail('Rekaman simulasi harus dapat diputar.'),
  };
  vm.runInNewContext(source, context);
  assert.equal(context.playVoiceAudio('/voice-messages/simulasi.mp3'), audio);
  assert.equal(await audio._bcmPlayPromise, true);
  assert.deepEqual(calls, ['blob:suara-simulasi', true]);
}

/** Caption runner: semua pagar audio dijalankan sebagai bagian npm test tanpa akses speaker nyata. */
(async () => {
  await testParallelUnlock();
  await testPartialFailureIsNotReady();
  testDashboardContract();
  await testVoiceWithoutCookie();
  console.log('tv-audio-contract: dua kanal, refresh versi, dan aturan agent terlindungi');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
