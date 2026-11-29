/**
 * Caption modul: alarm terjadwal hanya hidup pada akun produksi asli, memakai
 * kalender libur dashboard, dan menyimpan jejak putar harian di perangkat TV.
 */
(function attachTvAnnouncements(root, factory) {
  const api = factory(root || globalThis);
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmTvAnnouncements = api;
})(typeof window !== 'undefined' ? window : globalThis, function createTvAnnouncements(root) {
  'use strict';

  const ENDPOINT = '/japi/announcements.php';
  const PLAYED_PREFIX = 'bcmAnnouncementPlayed:';
  const CHECK_INTERVAL_MS = 5_000;
  const RELOAD_INTERVAL_MS = 5 * 60_000;
  const GRACE_SECONDS = 120;
  const DAY_NAMES = { 1:'Senin', 2:'Selasa', 3:'Rabu', 4:'Kamis', 5:'Jumat', 6:'Sabtu', 7:'Minggu' };
  const state = {
    schedules: [],
    timezone: 'Asia/Jakarta',
    serverOffsetMs: 0,
    checkTimer: null,
    reloadTimer: null,
    playing: false,
    queuedKeys: new Set(),
    playbackChain: Promise.resolve(),
  };

  /** Caption keamanan peran: mode View-As admin tidak pernah dianggap sebagai TV produksi. */
  function canReceiveAudio() {
    if (typeof root.isRealProductionAudioAccount === 'function') return !!root.isRealProductionAudioAccount();
    const role = typeof root.getJobRole === 'function' ? root.getJobRole() : null;
    return role === 'job_produksi' && !root._isViewAsMode && !root.currentUser?._adminViewAs;
  }

  /** Caption waktu: komponen kalender dibaca dalam zona server agar jam perangkat yang meleset tidak mengubah alarm. */
  function clockParts(date, timezone = 'Asia/Jakarta') {
    const formatter = new Intl.DateTimeFormat('en-CA', {
      timeZone: timezone,
      year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', second: '2-digit',
      hourCycle: 'h23', weekday: 'short',
    });
    const parts = Object.fromEntries(formatter.formatToParts(date).map(part => [part.type, part.value]));
    const weekday = ({ Mon:1, Tue:2, Wed:3, Thu:4, Fri:5, Sat:6, Sun:7 })[parts.weekday];
    return {
      dateKey: `${parts.year}-${parts.month}-${parts.day}`,
      weekday,
      hour: Number(parts.hour),
      minute: Number(parts.minute),
      second: Number(parts.second),
    };
  }

  /** Caption keputusan: jadwal hanya jatuh tempo pada hari pilihan, bukan hari libur, dan dalam batas pemulihan. */
  function scheduleDue(schedule, parts, holidayName = '', graceSeconds = GRACE_SECONDS) {
    if (!schedule?.enabled || !Array.isArray(schedule.weekdays) || !schedule.weekdays.includes(parts.weekday)) return false;
    if (schedule.skip_holidays && holidayName) return false;
    const match = String(schedule.time || '').match(/^(\d{2}):(\d{2})$/);
    if (!match) return false;
    const nowSeconds = parts.hour * 3600 + parts.minute * 60 + parts.second;
    const alarmSeconds = Number(match[1]) * 3600 + Number(match[2]) * 60;
    const elapsed = nowSeconds - alarmSeconds;
    return elapsed >= 0 && elapsed <= graceSeconds;
  }

  /** Caption identitas putar: perubahan isi/repeat menghasilkan revisi baru tanpa mengulang revisi yang sama di hari itu. */
  function playedKey(schedule, dateKey) {
    return `${PLAYED_PREFIX}${dateKey}:${schedule.id}:${schedule.revision || '0'}`;
  }

  /** Caption baca jejak: kegagalan storage tidak boleh mematikan scheduler. */
  function wasPlayed(key) {
    try { return root.localStorage?.getItem(key) === '1'; } catch (_) { return false; }
  }

  /** Caption tulis jejak: status disimpan hanya setelah seluruh pengulangan berhasil. */
  function markPlayed(key) {
    try { root.localStorage?.setItem(key, '1'); } catch (_) {}
    cleanupPlayedHistory();
  }

  /** Caption kebersihan: jejak alarm lama dibatasi agar localStorage TV tidak bertambah selamanya. */
  function cleanupPlayedHistory() {
    try {
      const keys = [];
      for (let index = 0; index < root.localStorage.length; index++) {
        const key = root.localStorage.key(index);
        if (key?.startsWith(PLAYED_PREFIX)) keys.push(key);
      }
      keys.sort();
      keys.slice(0, Math.max(0, keys.length - 100)).forEach(key => root.localStorage.removeItem(key));
    } catch (_) {}
  }

  /** Caption jeda: pengulangan suara memakai timer non-blocking agar UI TV tetap responsif. */
  function sleep(milliseconds) {
    return new Promise(resolve => root.setTimeout(resolve, milliseconds));
  }

  /** Caption antrean media: alarm menunggu rekaman yang sedang berjalan agar dua suara tidak saling memotong. */
  function waitForSharedAudioIdle(timeoutMs = 120_000) {
    const audio = typeof root.getSharedVoiceAudio === 'function' ? root.getSharedVoiceAudio() : null;
    if (!audio || audio.paused || audio.ended || !audio.src) return Promise.resolve();
    return new Promise(resolve => {
      let finished = false;
      const done = () => {
        if (finished) return;
        finished = true;
        root.clearTimeout(timer);
        audio.removeEventListener?.('ended', done);
        audio.removeEventListener?.('error', done);
        resolve();
      };
      const timer = root.setTimeout(done, timeoutMs);
      audio.addEventListener?.('ended', done, { once: true });
      audio.addEventListener?.('error', done, { once: true });
    });
  }

  /** Caption jingle: intro dijadikan Promise agar pengulangan suara selalu urut. */
  function playIntro() {
    return new Promise((resolve, reject) => {
      if (typeof root.playJingle !== 'function' || !root.playJingle(resolve)) {
        reject(new Error('Audio TV belum aktif'));
      }
    });
  }

  /** Caption MP3: promise play dan event selesai sama-sama diverifikasi sebelum hitungan pengulangan maju. */
  async function playMp3(url) {
    if (typeof root.playVoiceAudio !== 'function') throw new Error('Pemutar suara TV tidak tersedia');
    const audio = root.playVoiceAudio(url);
    if (!audio) throw new Error('Berkas audio pengumuman tidak tersedia');
    const started = await Promise.resolve(audio._bcmPlayPromise ?? true);
    if (!started) throw new Error('Browser menolak pemutaran pengumuman');
    await new Promise((resolve, reject) => {
      let completed = false;
      const finish = error => {
        if (completed) return;
        completed = true;
        root.clearTimeout(timer);
        audio.removeEventListener?.('ended', onEnded);
        audio.removeEventListener?.('error', onError);
        error ? reject(error) : resolve();
      };
      const onEnded = () => finish();
      const onError = () => finish(new Error('Berkas audio pengumuman gagal diputar'));
      const timer = root.setTimeout(() => finish(new Error('Waktu putar pengumuman habis')), 180_000);
      audio.addEventListener?.('ended', onEnded, { once: true });
      audio.addEventListener?.('error', onError, { once: true });
      if (audio.ended) finish();
    });
  }

  /** Caption fallback: speech synthesis hanya dipakai bila konfigurasi lama belum memiliki MP3 hasil server. */
  function speakText(message) {
    return new Promise((resolve, reject) => {
      if (!root.speechSynthesis || typeof root.SpeechSynthesisUtterance !== 'function') {
        reject(new Error('Audio pengumuman belum dibuat di server'));
        return;
      }
      const utterance = new root.SpeechSynthesisUtterance(String(message || ''));
      utterance.lang = 'id-ID';
      utterance.rate = 0.95;
      utterance.onend = () => resolve();
      utterance.onerror = () => reject(new Error('TTS perangkat gagal berbunyi'));
      root.speechSynthesis.cancel();
      root.speechSynthesis.speak(utterance);
    });
  }

  /** Caption eksekusi alarm: status selesai baru dicatat setelah seluruh pengulangan berhasil. */
  async function playSchedule(schedule, key) {
    if (!canReceiveAudio()) return;
    if (typeof root.isAudioReady !== 'function' || !root.isAudioReady()) {
      root.requestAudioUnlock?.(`Alarm “${schedule.title}” tertahan. Klik untuk aktifkan suara TV.`);
      throw new Error('Audio TV belum aktif');
    }
    state.playing = true;
    try {
      await waitForSharedAudioIdle();
      await playIntro();
      const repeats = Math.max(1, Math.min(3, Number(schedule.repeat_count) || 1));
      for (let index = 0; index < repeats; index++) {
        if (index > 0) await sleep(Math.max(2, Number(schedule.repeat_gap_seconds) || 4) * 1000);
        if (schedule.audio_url) await playMp3(schedule.audio_url);
        else await speakText(schedule.message);
      }
      markPlayed(key);
    } finally {
      state.playing = false;
      state.queuedKeys.delete(key);
      root.playQueuedVoiceAfterUnlock?.();
    }
  }

  /** Caption pemeriksaan: semua alarm jatuh tempo masuk satu rantai agar pengumuman berdekatan tetap berurutan. */
  function checkNow(now = null) {
    if (!canReceiveAudio() || !state.schedules.length) return [];
    const effectiveNow = now instanceof Date ? now : new Date(Date.now() + state.serverOffsetMs);
    const parts = clockParts(effectiveNow, state.timezone);
    const holidayName = typeof root.getHolidayName === 'function' ? root.getHolidayName(parts.dateKey) : '';
    const due = state.schedules.filter(schedule => scheduleDue(schedule, parts, holidayName));
    due.forEach(schedule => {
      const key = playedKey(schedule, parts.dateKey);
      if (wasPlayed(key) || state.queuedKeys.has(key)) return;
      state.queuedKeys.add(key);
      state.playbackChain = state.playbackChain
        .then(() => playSchedule(schedule, key))
        .catch(error => {
          state.queuedKeys.delete(key);
          console.warn('[tv-announcement]', schedule.title, error?.message || error);
        });
    });
    return due;
  }

  /** Caption sinkronisasi: offset server dan URL audio diperbarui tanpa me-reset jejak alarm harian. */
  async function reload() {
    if (typeof root.apiFetch !== 'function') return state.schedules;
    const requestedAt = Date.now();
    const data = await root.apiFetch(ENDPOINT);
    const receivedAt = Date.now();
    state.schedules = Array.isArray(data.schedules) ? data.schedules : [];
    state.timezone = data.timezone || 'Asia/Jakarta';
    if (Number.isFinite(Number(data.server_epoch_ms))) {
      state.serverOffsetMs = Number(data.server_epoch_ms) - Math.round((requestedAt + receivedAt) / 2);
    }
    checkNow();
    return state.schedules;
  }

  /** Caption siklus hidup: hanya akun produksi membuat timer, sedangkan admin memuat data saat membuka tab. */
  async function start() {
    stop();
    if (!canReceiveAudio()) return false;
    await reload().catch(error => console.warn('[tv-announcement] jadwal gagal dimuat:', error?.message || error));
    state.checkTimer = root.setInterval(checkNow, CHECK_INTERVAL_MS);
    state.reloadTimer = root.setInterval(() => reload().catch(() => {}), RELOAD_INTERVAL_MS);
    return true;
  }

  /** Caption penghentian: logout dan blokir jaringan wajib melepas kedua timer alarm. */
  function stop() {
    if (state.checkTimer) root.clearInterval(state.checkTimer);
    if (state.reloadTimer) root.clearInterval(state.reloadTimer);
    state.checkTimer = null;
    state.reloadTimer = null;
  }

  /** Caption keamanan tampilan: teks admin di-escape sebelum dimasukkan ke kartu editor. */
  function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;',
    })[character]);
  }

  /** Caption kartu admin: seluruh pengaturan satu alarm ditempatkan dalam satu section bernomor stabil. */
  function scheduleCard(schedule, index) {
    const days = Object.entries(DAY_NAMES).map(([day, name]) => `
      <label class="announcement-day">
        <input type="checkbox" data-field="weekdays" value="${day}" ${schedule.weekdays?.includes(Number(day)) ? 'checked' : ''}>
        <span>${name.slice(0, 3)}</span>
      </label>`).join('');
    return `<section class="announcement-card" data-announcement-index="${index}">
      <div class="announcement-card-head">
        <label class="announcement-enabled"><input type="checkbox" data-field="enabled" ${schedule.enabled ? 'checked' : ''}> Aktif</label>
        <button type="button" class="btn btn-danger btn-xs" onclick="BcmTvAnnouncements.removeSchedule(${index})">Hapus</button>
      </div>
      <div class="announcement-grid">
        <div class="form-group"><label>Nama alarm</label><input data-field="title" maxlength="100" value="${escapeHtml(schedule.title)}" placeholder="Contoh: Mulai Istirahat"></div>
        <div class="form-group"><label>Jam</label><input data-field="time" type="time" value="${escapeHtml(schedule.time)}" required></div>
        <div class="form-group announcement-message"><label>Kalimat yang dibacakan</label><textarea data-field="message" maxlength="500" rows="3" placeholder="Tulis kalimat pengumuman...">${escapeHtml(schedule.message)}</textarea></div>
        <div class="form-group announcement-days"><label>Hari berbunyi</label><div class="announcement-day-list">${days}</div></div>
        <div class="form-group"><label>Ulangi suara</label><select data-field="repeat_count">
          ${[1,2,3].map(count => `<option value="${count}" ${Number(schedule.repeat_count) === count ? 'selected' : ''}>${count} kali</option>`).join('')}
        </select></div>
        <div class="form-group"><label>Jeda pengulangan</label><div class="announcement-gap"><input data-field="repeat_gap_seconds" type="number" min="2" max="30" value="${Number(schedule.repeat_gap_seconds) || 4}"><span>detik</span></div></div>
      </div>
      <label class="announcement-holiday"><input type="checkbox" data-field="skip_holidays" ${schedule.skip_holidays ? 'checked' : ''}> Jangan berbunyi pada tanggal di kalender Libur</label>
      <input type="hidden" data-field="id" value="${escapeHtml(schedule.id)}">
    </section>`;
  }

  /** Caption halaman admin: tidak ada tombol preview suara supaya akun admin tidak pernah menjadi sumber bunyi. */
  async function renderSettings() {
    const container = root.document?.getElementById('settingsContent');
    if (!container) return;
    root.BcmSettingsSkeleton?.render(container, { variant: 'cards', label: 'Memuat jadwal pengumuman' });
    try {
      await reload();
      renderSettingsFromState();
    } catch (error) {
      container.innerHTML = `<div class="announcement-error">Gagal memuat pengumuman: ${escapeHtml(error?.message || error)}<br><button class="btn btn-ghost btn-sm" onclick="BcmTvAnnouncements.renderSettings()">Coba Lagi</button></div>`;
    }
  }

  /** Caption render lokal: respons tersimpan digambar ulang tanpa request tambahan. */
  function renderSettingsFromState() {
    const container = root.document?.getElementById('settingsContent');
    if (!container || root._settingsActiveTab !== 'announcements') return;
    container.innerHTML = `<div class="announcement-toolbar">
      <div><h3>📣 Pengumuman Bersuara</h3><p>Diatur di sini, tetapi suara hanya keluar dari akun <strong>Produksi/TV</strong>. Jam mengikuti server (${escapeHtml(state.timezone)}).</p></div>
      <div class="announcement-toolbar-actions"><button class="btn btn-ghost btn-sm" onclick="BcmTvAnnouncements.openHolidays()">📅 Kalender Libur</button><button class="btn btn-primary btn-sm" onclick="BcmTvAnnouncements.addSchedule()">＋ Tambah Alarm</button></div>
    </div>
    <div class="announcement-note">Jumat tidak dipilih pada contoh bawaan. Centang hari yang dibutuhkan. Perubahan kalimat akan dibuatkan MP3 baru saat disimpan, sehingga TV tetap dapat berbunyi tanpa bergantung pada internet saat jam alarm.</div>
    <div id="announcementCards">${state.schedules.length ? state.schedules.map(scheduleCard).join('') : '<div class="announcement-empty">Belum ada alarm. Klik “Tambah Alarm”.</div>'}</div>
    <div class="announcement-savebar"><span id="announcementSaveStatus"></span><button id="announcementSaveButton" class="btn btn-success" onclick="BcmTvAnnouncements.saveSettings()">Simpan Pengumuman</button></div>`;
  }

  /** Caption tambah: alarm baru mengikuti hari kerja bawaan tetapi belum bersuara sebelum disimpan. */
  function addSchedule() {
    state.schedules.push({
      id: `pengumuman-${Date.now()}`,
      title: 'Pengumuman Baru', time: '08:00', message: '',
      weekdays: [1,2,3,4,6,7], skip_holidays: true,
      repeat_count: 2, repeat_gap_seconds: 4, enabled: true,
    });
    renderSettingsFromState();
    root.document?.querySelector('.announcement-card:last-of-type')?.scrollIntoView?.({ behavior:'smooth', block:'center' });
  }

  /** Caption hapus UI: konfirmasi mencegah admin menghilangkan alarm karena salah klik. */
  function removeSchedule(index) {
    if (!root.confirm?.('Hapus alarm pengumuman ini?')) return;
    state.schedules.splice(Number(index), 1);
    renderSettingsFromState();
  }

  /** Caption pembacaan form: setiap kartu dikumpulkan eksplisit agar field alarm tidak tertukar saat kartu dihapus. */
  function collectSettings() {
    return [...(root.document?.querySelectorAll('.announcement-card') || [])].map(card => {
      const field = name => card.querySelector(`[data-field="${name}"]`);
      return {
        id: field('id')?.value || '',
        title: field('title')?.value?.trim() || '',
        time: field('time')?.value || '',
        message: field('message')?.value?.trim() || '',
        weekdays: [...card.querySelectorAll('[data-field="weekdays"]:checked')].map(input => Number(input.value)),
        repeat_count: Number(field('repeat_count')?.value || 1),
        repeat_gap_seconds: Number(field('repeat_gap_seconds')?.value || 4),
        skip_holidays: !!field('skip_holidays')?.checked,
        enabled: !!field('enabled')?.checked,
      };
    });
  }

  /** Caption simpan fail-closed: UI baru menyatakan sukses setelah server selesai membuat seluruh MP3 aktif. */
  async function saveSettings() {
    const button = root.document?.getElementById('announcementSaveButton');
    const status = root.document?.getElementById('announcementSaveStatus');
    const schedules = collectSettings();
    if (button) { button.disabled = true; button.textContent = 'Membuat audio...'; }
    if (status) status.textContent = 'Menyiapkan MP3 di server; jangan tutup halaman.';
    try {
      const data = await root.apiFetch(ENDPOINT, { method:'POST', body:JSON.stringify({ schedules }) });
      state.schedules = Array.isArray(data.schedules) ? data.schedules : schedules;
      state.timezone = data.timezone || state.timezone;
      root.toast?.('Jadwal dan audio pengumuman tersimpan.', 'success');
      renderSettingsFromState();
    } catch (error) {
      if (status) status.textContent = `Gagal: ${error?.message || error}`;
      root.toast?.(`Pengumuman gagal disimpan: ${error?.message || error}`, 'error', 7000);
    } finally {
      const latestButton = root.document?.getElementById('announcementSaveButton');
      if (latestButton) { latestButton.disabled = false; latestButton.textContent = 'Simpan Pengumuman'; }
    }
  }

  /** Caption navigasi: kalender libur tetap memakai tab pusat yang sudah ada. */
  function openHolidays() {
    if (typeof root.switchSettingsTab === 'function') root.switchSettingsTab('holidays');
  }

  return {
    start, stop, reload, checkNow, isPlaying: () => state.playing,
    renderSettings, renderSettingsFromState, addSchedule, removeSchedule, saveSettings, openHolidays,
    canReceiveAudio, clockParts, scheduleDue, playedKey,
    _state: state,
  };
});
