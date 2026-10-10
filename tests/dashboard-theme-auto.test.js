'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const themeStart = dashboard.indexOf('// ===== THEME =====');
const themeEnd = dashboard.indexOf('\nlet jobs = [];', themeStart);

// Caption kontrak sumber: blok tema harus tetap mandiri agar dapat diuji tanpa memuat seluruh dashboard.
assert.ok(themeStart >= 0 && themeEnd > themeStart, 'Blok tema dashboard tidak ditemukan.');
const themeSource = dashboard.slice(themeStart, themeEnd);

// Caption lingkungan uji: browser mini mencatat kelas, penyimpanan, timer, dan keterangan tombol tema.
const stored = new Map();
const htmlClasses = new Set();
const timers = [];
const listeners = { document: {}, window: {} };
const themeButton = {
  textContent: '',
  title: '',
  dataset: {},
  setAttribute(name, value) { this[name] = value; }
};
let statsReloads = 0;
const context = {
  Date,
  localStorage: {
    getItem(key) { return stored.has(key) ? stored.get(key) : null; },
    setItem(key, value) { stored.set(key, String(value)); }
  },
  document: {
    hidden: false,
    documentElement: {
      classList: {
        contains(name) { return htmlClasses.has(name); },
        toggle(name, force) {
          if (force) htmlClasses.add(name);
          else htmlClasses.delete(name);
          return force;
        }
      }
    },
    getElementById(id) { return id === 'btnTheme' ? themeButton : null; },
    addEventListener(name, handler) { listeners.document[name] = handler; }
  },
  window: {
    setInterval(handler, delay) {
      timers.push({ handler, delay, active: true });
      return timers.length;
    },
    clearInterval(id) {
      if (timers[id - 1]) timers[id - 1].active = false;
    },
    addEventListener(name, handler) { listeners.window[name] = handler; }
  },
  loadStats() { statsReloads += 1; }
};

vm.runInNewContext(themeSource, context);

// Caption batas waktu: pukul 06.00 mulai terang dan pukul 18.00 mulai gelap.
assert.equal(context.shouldUseLightTheme('auto', new Date(2026, 9, 8, 5, 59)), false);
assert.equal(context.shouldUseLightTheme('auto', new Date(2026, 9, 8, 6, 0)), true);
assert.equal(context.shouldUseLightTheme('auto', new Date(2026, 9, 8, 17, 59)), true);
assert.equal(context.shouldUseLightTheme('auto', new Date(2026, 9, 8, 18, 0)), false);
assert.equal(context.shouldUseLightTheme('light', new Date(2026, 9, 8, 23, 0)), true);
assert.equal(context.shouldUseLightTheme('dark', new Date(2026, 9, 8, 12, 0)), false);

// Caption pilihan pengguna: perangkat baru memakai Auto dan tombol berputar Auto → Terang → Gelap.
assert.equal(context.getThemeMode(), 'auto');
assert.equal(themeButton.dataset.themeMode, 'auto');
assert.match(themeButton.textContent, /Auto/);
assert.equal(timers.at(-1).delay, 60_000);
context.toggleTheme();
assert.equal(stored.get('job_theme'), 'light');
assert.equal(htmlClasses.has('light'), true);
context.toggleTheme();
assert.equal(stored.get('job_theme'), 'dark');
assert.equal(htmlClasses.has('light'), false);
context.toggleTheme();
assert.equal(stored.get('job_theme'), 'auto');

// Caption pergantian aktif: perubahan visual memuat ulang statistik satu kali agar warna grafik ikut tema.
context.applyTheme('dark');
statsReloads = 0;
context.applyTheme('auto', { now: new Date(2026, 9, 8, 6, 0), redraw: true });
context.applyTheme('auto', { now: new Date(2026, 9, 8, 18, 0), redraw: true });
assert.equal(statsReloads, 2);
assert.equal(htmlClasses.has('light'), false);
assert.equal(typeof listeners.document.visibilitychange, 'function');
assert.equal(typeof listeners.window.focus, 'function');

console.log('dashboard-theme-auto: tema Auto mengikuti waktu lokal dan pilihan manual tetap tersedia');
