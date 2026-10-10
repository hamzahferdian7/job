'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const announcements = require('../assets/js/tv-announcements.js');

/** Caption waktu: alarm harus memakai zona WIB dan ISO weekday yang sama dengan kalender bisnis. */
function testClockAndDueRules() {
  const mondayNoon = announcements.clockParts(new Date('2026-10-05T05:00:30Z'), 'Asia/Jakarta');
  assert.deepEqual(mondayNoon, {
    dateKey: '2026-10-05', weekday: 1, hour: 12, minute: 0, second: 30,
  });
  const base = {
    enabled: true, time: '12:00', weekdays: [1,2,3,4,6,7], skip_holidays: true,
  };
  assert.equal(announcements.scheduleDue(base, mondayNoon, ''), true, 'Senin 12:00 harus jatuh tempo.');
  assert.equal(announcements.scheduleDue(base, { ...mondayNoon, weekday: 5 }, ''), false, 'Jumat bawaan harus libur.');
  assert.equal(announcements.scheduleDue(base, mondayNoon, 'Libur Nasional'), false, 'Kalender Libur harus membatalkan alarm.');
  assert.equal(announcements.scheduleDue({ ...base, skip_holidays:false }, mondayNoon, 'Buka khusus'), true, 'Admin dapat mengizinkan alarm pada hari libur.');
  assert.equal(announcements.scheduleDue({ ...base, enabled:false }, mondayNoon, ''), false, 'Alarm nonaktif tidak boleh berbunyi.');
  assert.equal(announcements.scheduleDue(base, { ...mondayNoon, minute:3, second:0 }, ''), false, 'Alarm lewat masa pemulihan tidak boleh berbunyi terlambat.');
}

/** Caption deduplikasi: tanggal dan revisi menjadi bagian kunci agar refresh aman tetapi edit dapat berlaku. */
function testPlayedIdentity() {
  const first = announcements.playedKey({ id:'istirahat', revision:'abc' }, '2026-10-05');
  const same = announcements.playedKey({ id:'istirahat', revision:'abc' }, '2026-10-05');
  const changed = announcements.playedKey({ id:'istirahat', revision:'def' }, '2026-10-05');
  assert.equal(first, same);
  assert.notEqual(first, changed);
  assert.match(first, /2026-10-05:istirahat:abc$/);
}

/** Caption integrasi: pagar peran, admin UI, lifecycle, SSE, endpoint, dan aturan agent harus tetap terpasang. */
function testDashboardContract() {
  const root = path.join(__dirname, '..');
  const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const endpoint = fs.readFileSync(path.join(root, 'japi', 'announcements.php'), 'utf8');
  const service = fs.readFileSync(path.join(root, 'app', 'Announcement', 'AnnouncementScheduleService.php'), 'utf8');
  const agentRules = fs.readFileSync(path.join(root, 'AGENTS.md'), 'utf8');
  assert.match(dashboard, /assets\/js\/tv-announcements\.js\?v=/, 'Modul alarm belum dimuat dashboard.');
  assert.match(dashboard, /id="tabAnnouncements"[\s\S]{0,180}Pengumuman/, 'Tab Pengumuman admin belum tersedia.');
  assert.match(dashboard, /function isRealProductionAudioAccount\(\)[\s\S]{0,160}job_produksi[\s\S]{0,80}!_isViewAsMode/, 'Alarm belum dikunci ke akun produksi asli.');
  assert.match(dashboard, /loadHolidays\(\)[\s\S]{0,350}BcmTvAnnouncements\?\.start\(\)/, 'Alarm dimulai sebelum kalender libur siap.');
  assert.match(dashboard, /announcement_schedule_changed[\s\S]{0,260}BcmTvAnnouncements\?\.reload/, 'Perubahan jadwal belum diterima lewat SSE.');
  assert.match(dashboard, /BcmTvAnnouncements\?\.isPlaying\(\)[\s\S]{0,220}_pendingVoiceIds/, 'Voice note belum ditahan saat alarm berjalan.');
  assert.match(endpoint, /\$pdo = getDB\(false\)/, 'Polling jadwal tidak boleh menjalankan migrasi global.');
  assert.match(endpoint, /announcementPayload\(\$candidate, \$generator, true\)[\s\S]{0,180}\$service->save/, 'MP3 harus selesai dibuat sebelum jadwal disimpan.');
  assert.match(service, /\[1, 2, 3, 4, 6, 7\]/, 'Contoh hari kerja harus mengecualikan Jumat.');
  assert.match(agentRules, /Pengumuman terjadwal hanya boleh berbunyi pada akun produksi asli/, 'Aturan keras pengumuman belum tersimpan.');
}

testClockAndDueRules();
testPlayedIdentity();
testDashboardContract();
console.log('tv-announcement-contract: hari kerja, libur, deduplikasi, dan akun produksi terlindungi');
