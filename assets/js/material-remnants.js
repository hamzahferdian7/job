'use strict';

/**
 * Galeri Sisa Bahan untuk admin dan tim produksi.
 * Caption UI: gambar mengisi mayoritas kartu; metadata penting tetap terbaca kecil di bawahnya.
 */
(function materialRemnantFeature() {
  const API = '/japi/material-remnants.php';
  const SHEET_WIDTH_CM = 120;
  const SHEET_HEIGHT_CM = 240;
  const STATUS_LABELS = {
    AVAILABLE: 'Tersedia',
    PARTIAL: 'Terpakai sebagian',
    USED: 'Terpakai penuh',
    WASTE: 'Waste',
  };
  const CUTTING_LABELS = {
    NOT_CUT: 'Belum cutting',
    CUTTING: 'Sedang cutting',
    CUT: 'Sudah cutting',
  };
  const MACHINE_LABELS = {
    OFFLINE: 'XC TIDAK TERHUBUNG',
    IDLE: 'XC IDLE',
    CUTTING: 'XC PROSES CUTTING',
    PAUSED: 'XC PAUSE',
    ALARM: 'XC ALARM',
  };
  const state = {
    items: [],
    itemsLoaded: false,
    editing: null,
    activeTab: 'gallery',
    lastFocused: null,
    filters: { search: '', status: '', cutting: '' },
    refreshTimer: null,
    imageUrls: new Map(),
    localPreviewUrl: null,
    selectedPreviewFile: null,
    jobMatches: [],
    selectedJobId: 0,
    linkedJob: null,
    linkedMaterialIndex: null,
    jobSearchLoading: false,
    jobSearchRequest: 0,
    machineTimer: null,
    machineLoading: false,
    machine: { status: 'OFFLINE', online: false },
    machinePreviewUrl: null,
    machinePreviewStamp: '',
  };

  /** Caption keamanan: token selalu dibaca saat request agar logout tidak meninggalkan kredensial lama. */
  function token() { return localStorage.getItem('job_token') || ''; }
  function authHeaders(extra = {}) { return { Authorization: `Bearer ${token()}`, ...extra }; }

  /** Caption output: seluruh metadata server di-escape sebelum masuk HTML kartu atau editor. */
  function esc(value) {
    return String(value ?? '').replace(/[&<>'"]/g, char => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;',
    })[char]);
  }

  /** Caption format: angka nol tetap tampil dan desimal yang tidak perlu dibuang. */
  function numberText(value, fallback = '-') {
    if (value === null || value === undefined || value === '') return fallback;
    const number = Number(value);
    return Number.isFinite(number) ? number.toLocaleString('id-ID', { maximumFractionDigits: 2 }) : fallback;
  }

  /** Caption durasi: detik XC ditampilkan sama seperti jam Processing di layar mesin. */
  function durationText(value) {
    const seconds = Math.max(0, Math.floor(Number(value) || 0));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainder = seconds % 60;
    return [hours, minutes, remainder].map(part => String(part).padStart(2, '0')).join(':');
  }

  /** Caption tombol XC: CONTINUE disajikan sebagai RESUME agar istilah di Dashboard mudah dikenali operator. */
  function controlLabel(value) {
    const action = String(value || '').trim().toUpperCase();
    return action === 'CONTINUE' ? 'RESUME' : action;
  }

  /** Caption waktu aktivitas: timestamp agent diringkas ke jam lokal tanpa kehilangan urutan tombol. */
  function controlTime(value) {
    const parsed = new Date(String(value || ''));
    return Number.isNaN(parsed.getTime())
      ? ''
      : parsed.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }

  /** Caption API: pesan server dipertahankan supaya operator tahu field atau konfigurasi yang salah. */
  async function request(url, options = {}) {
    const response = await fetch(url, { ...options, headers: authHeaders(options.headers || {}) });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || `HTTP ${response.status}`);
    return data;
  }

  /** Caption badge mesin: warna status, No. JO, dan waktu heartbeat disajikan tanpa membuka galeri. */
  function renderMachineStatus(machine = {}) {
    const badge = document.getElementById('xcMachineBadge');
    const allowed = Object.keys(MACHINE_LABELS);
    const status = allowed.includes(String(machine.status || '').toUpperCase())
      ? String(machine.status).toUpperCase()
      : 'OFFLINE';
    const jobOrder = String(machine.job_order_number || '').trim();
    const shortJobOrder = jobOrder.length > 24 ? `${jobOrder.slice(0, 23)}…` : jobOrder;
    const label = MACHINE_LABELS[status];
    const partTotal = Math.max(0, Number(machine.visual_part_total) || 0);
    const partCompleted = Math.min(partTotal, Math.max(0, Number(machine.visual_part_completed) || 0));
    const partActive = Math.min(Math.max(0, partTotal - partCompleted), Math.max(0, Number(machine.visual_part_active) || 0));
    const partPending = Math.min(Math.max(0, partTotal - partCompleted - partActive), Math.max(0, Number(machine.visual_part_pending) || 0));
    const objectTotal = Math.max(0, Number(machine.selected_object_count) || Number(machine.pierce_total) || 0);
    const objectCompleted = Math.min(objectTotal, Math.max(0, Number(machine.completed_object_count) || 0));
    const machinePercent = Math.max(0, Math.min(100, Number(machine.processing_percent) || 0));
    const shapeEstimated = machine.shape_count_estimated === undefined
      ? Boolean(partTotal)
      : !['0', 'false', 'tidak'].includes(String(machine.shape_count_estimated).toLowerCase());
    const estimateMark = shapeEstimated && partTotal ? '~' : '';
    const lastControl = controlLabel(machine.last_control_action);
    const controlHistory = Array.isArray(machine.control_history) ? machine.control_history.slice(-12) : [];
    state.machine = { ...machine, status };
    window.xc3000sMachineState = { ...state.machine };
    document.dispatchEvent(new CustomEvent('xc3000s-machine-state', { detail: window.xc3000sMachineState }));
    if (badge) {
      badge.dataset.state = status;
      const labelNode = badge.querySelector('[data-xc-machine-label]');
      if (labelNode) labelNode.textContent = label;
      const jobNode = badge.querySelector('[data-xc-job-label]');
      if (jobNode) jobNode.textContent = partTotal
        ? `${estimateMark}${partCompleted}/${partTotal} BENTUK`
        : shortJobOrder ? `JO ${shortJobOrder}` : 'JO BELUM TERBACA';
    }
    const details = [`${label}${jobOrder ? ` · JO ${jobOrder}` : ''}`];
    if (machine.customer_name) details.push(String(machine.customer_name));
    if (machine.last_seen_at) details.push(`Heartbeat ${machine.last_seen_at}`);
    if (partTotal) details.push(`${shapeEstimated ? 'perkiraan ' : ''}${partCompleted}/${partTotal} bentuk selesai`);
    else if (objectTotal) details.push(`${objectCompleted}/${objectTotal} objek terproses`);
    if (badge) {
      badge.title = details.join(' · ');
      badge.setAttribute('aria-label', details.join('. '));
    }

    const panel = document.getElementById('remnantMachineLive');
    if (!panel) return;
    panel.dataset.state = status;
    const panelStatus = panel.querySelector('[data-remnant-machine-status]');
    const panelJob = panel.querySelector('[data-remnant-machine-job]');
    const panelSource = panel.querySelector('[data-remnant-machine-source]');
    const panelAgent = panel.querySelector('[data-remnant-machine-agent]');
    const counterValue = panel.querySelector('[data-remnant-cut-counter]');
    const counterDetail = panel.querySelector('[data-remnant-cut-detail]');
    const counterFill = panel.querySelector('[data-remnant-cut-fill]');
    const controlHistoryNode = panel.querySelector('[data-remnant-control-history]');
    if (panelStatus) panelStatus.textContent = label;
    if (panelJob) panelJob.textContent = jobOrder ? `No. JO ${jobOrder}` : 'No. JO belum terbaca';
    if (panelSource) panelSource.textContent = machine.source_file || 'File kerja belum terbaca';
    if (panelAgent) panelAgent.textContent = machine.agent_version
      ? `Agent ${machine.agent_version} aktif · ${machine.xc_connected ? 'XC terhubung' : 'XC belum terhubung'} · ${machine.last_seen_at || 'heartbeat aktif'}`
      : 'Menunggu agent komputer mesin';
    let counterPercent = machinePercent;
    if (!counterPercent && partTotal) counterPercent = Math.round(partCompleted / partTotal * 100);
    if (counterValue) {
      counterValue.textContent = partTotal
        ? `${shapeEstimated ? 'Perkiraan ' : ''}${partCompleted} / ${partTotal} bentuk selesai`
        : objectTotal
          ? `${objectCompleted} / ${objectTotal} objek terproses`
          : 'Menunggu data bentuk XC';
    }
    if (counterDetail) {
      const detailParts = [];
      if (partActive) detailParts.push(`${partActive} sedang dipotong`);
      if (partPending) detailParts.push(`${partPending} belum dipotong`);
      detailParts.push(`${numberText(machinePercent, '0')}% Processing`);
      if (Number(machine.processing_elapsed_seconds) > 0) detailParts.push(`waktu ${durationText(machine.processing_elapsed_seconds)}`);
      if (lastControl) detailParts.push(`tombol ${lastControl}`);
      if (Number(machine.selected_object_count) > 0) detailParts.push(`${Number(machine.selected_object_count)} objek vektor`);
      if (Number(machine.pierce_total) > 0) detailParts.push(`${Number(machine.pierce_total)} titik piercing`);
      else if (partTotal) detailParts.push(`${numberText(counterPercent, '0')}% progres bentuk`);
      counterDetail.textContent = detailParts.join(' · ') || 'Buka file nesting atau mulai cutting agar counter terbaca';
    }
    if (counterFill) counterFill.style.width = `${counterPercent}%`;
    if (controlHistoryNode) {
      controlHistoryNode.innerHTML = controlHistory.length
        ? controlHistory.map(item => {
            const action = controlLabel(item?.action);
            return `<span data-action="${esc(action)}"><strong>${esc(action)}</strong>${controlTime(item?.at) ? ` ${esc(controlTime(item.at))}` : ''}</span>`;
          }).join('')
        : '<small>Belum ada aktivitas START, PAUSE, RESUME, atau STOP yang terbaca</small>';
    }
    loadMachinePreview(machine);
  }

  /** Caption preview mesin: blob bertoken diganti hanya ketika timestamp frame berubah. */
  async function loadMachinePreview(machine = {}) {
    if (!document.getElementById('materialRemnantOverlay')?.classList.contains('is-open')) return;
    const image = document.querySelector('[data-remnant-machine-preview]');
    const empty = document.querySelector('[data-remnant-machine-preview-empty]');
    if (!image || !empty) return;
    const stamp = String(machine.preview_updated_at || '');
    if (!machine.has_preview || !stamp) {
      image.hidden = true;
      empty.hidden = false;
      return;
    }
    if (state.machinePreviewUrl && state.machinePreviewStamp === stamp) {
      image.src = state.machinePreviewUrl;
      image.hidden = false;
      empty.hidden = true;
      return;
    }
    try {
      const params = new URLSearchParams({ action: 'machine-preview' });
      if (machine.machine_name) params.set('machine_name', machine.machine_name);
      params.set('v', stamp);
      const response = await fetch(`${API}?${params}`, { headers: authHeaders() });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const url = URL.createObjectURL(await response.blob());
      if (state.machinePreviewUrl) URL.revokeObjectURL(state.machinePreviewUrl);
      state.machinePreviewUrl = url;
      state.machinePreviewStamp = stamp;
      image.src = url;
      image.hidden = false;
      empty.hidden = true;
    } catch (_) {
      image.hidden = true;
      empty.hidden = false;
      empty.textContent = 'Tangkapan mesin belum dapat dimuat';
    }
  }

  /** Caption polling presence: kegagalan API dibuat abu-abu tanpa mengganggu pekerjaan Dashboard lainnya. */
  async function loadMachineStatus(force = false) {
    // Caption performa: tab tersembunyi dan request yang belum selesai tidak boleh
    // menumpuk worker PHP; SSE tetap memasok perubahan state secara realtime.
    if (!token() || state.machineLoading || (document.hidden && !force)) return;
    state.machineLoading = true;
    try {
      const data = await request(`${API}?action=machine-status`);
      renderMachineStatus(data.machine || {});
    } catch (_) {
      renderMachineStatus({ status: 'OFFLINE' });
    } finally {
      state.machineLoading = false;
    }
  }

  function startMachineStatus(enabled = true) {
    clearInterval(state.machineTimer);
    state.machineTimer = null;
    const badge = document.getElementById('xcMachineBadge');
    if (!enabled) {
      if (badge) badge.style.display = 'none';
      return;
    }
    if (badge) badge.style.display = '';
    loadMachineStatus(true);
    // Caption performa: interval ini hanya jaring pengaman; heartbeat utama masuk lewat SSE.
    state.machineTimer = setInterval(loadMachineStatus, 30000);
  }

  /** Caption modal: struktur dibuat sekali agar event listener dan object URL tidak menumpuk. */
  function ensureModal() {
    let overlay = document.getElementById('materialRemnantOverlay');
    if (overlay) return overlay;
    overlay = document.createElement('div');
    overlay.id = 'materialRemnantOverlay';
    overlay.className = 'remnant-overlay';
    overlay.innerHTML = `
      <section class="remnant-shell" role="dialog" aria-modal="true" aria-labelledby="remnantTitle" aria-describedby="remnantDescription">
        <header class="remnant-head">
          <div><h2 id="remnantTitle">Sisa Bahan</h2><p id="remnantDescription">Plat standar 120 × 240 cm · stok bahan dan monitor mesin dicatat terpisah</p></div>
          <div class="remnant-head-actions">
            <button type="button" class="btn btn-primary btn-sm" data-remnant-action="new" data-remnant-new>+ Catat Manual</button>
            <button type="button" class="remnant-close" data-remnant-action="close" aria-label="Tutup">✕</button>
          </div>
        </header>
        <nav class="remnant-tabs" role="tablist" aria-label="Bagian Sisa Bahan">
          <button type="button" id="remnantGalleryTab" role="tab" aria-controls="remnantContent" aria-selected="true" tabindex="0" data-remnant-action="tab" data-remnant-tab="gallery">Galeri Sisa Bahan</button>
          <button type="button" id="remnantMachineTab" role="tab" aria-controls="remnantContent" aria-selected="false" tabindex="-1" data-remnant-action="tab" data-remnant-tab="machine">Monitor XC3000S</button>
        </nav>
        <div id="remnantContent" role="tabpanel" aria-labelledby="remnantGalleryTab"></div>
      </section>`;
    document.body.appendChild(overlay);
    overlay.addEventListener('click', handleClick);
    overlay.addEventListener('input', handleInput);
    overlay.addEventListener('change', handleChange);
    overlay.addEventListener('submit', handleSubmit);
    overlay.addEventListener('click', event => {
      if (event.target === overlay) close();
    });
    return overlay;
  }

  /** Caption navigasi: aksi catat hanya muncul pada galeri dan tab aktif selalu diumumkan ke pembaca layar. */
  function syncModalChrome() {
    const overlay = document.getElementById('materialRemnantOverlay');
    const isEditor = Boolean(state.editing);
    const tabList = overlay?.querySelector('.remnant-tabs');
    const newButton = overlay?.querySelector('[data-remnant-new]');
    const content = document.getElementById('remnantContent');
    if (tabList) tabList.hidden = isEditor;
    if (newButton) newButton.hidden = isEditor || state.activeTab !== 'gallery';
    overlay?.querySelectorAll('[role="tab"]').forEach(tab => {
      const selected = !isEditor && tab.dataset.remnantTab === state.activeTab;
      tab.setAttribute('aria-selected', selected ? 'true' : 'false');
      tab.tabIndex = selected ? 0 : -1;
    });
    if (!content) return;
    if (isEditor) {
      content.removeAttribute('role');
      content.removeAttribute('aria-labelledby');
    } else {
      content.setAttribute('role', 'tabpanel');
      content.setAttribute('aria-labelledby', state.activeTab === 'machine' ? 'remnantMachineTab' : 'remnantGalleryTab');
    }
  }

  /** Caption lifecycle: refresh hanya berjalan saat galeri terbuka agar dashboard produksi tetap ringan. */
  async function open() {
    const overlay = ensureModal();
    state.lastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    state.activeTab = 'gallery';
    state.editing = null;
    overlay.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    renderGallery();
    requestAnimationFrame(() => document.getElementById('remnantSearch')?.focus());
    await loadItems();
    clearInterval(state.refreshTimer);
    state.refreshTimer = setInterval(() => {
      if (state.activeTab === 'gallery' && !state.editing) loadItems(true);
    }, 15000);
  }

  /** Caption lifecycle: object URL gambar privat dibersihkan ketika modal ditutup. */
  function close() {
    const overlay = document.getElementById('materialRemnantOverlay');
    if (overlay) overlay.classList.remove('is-open');
    document.body.style.overflow = '';
    clearInterval(state.refreshTimer);
    state.refreshTimer = null;
    if (state.machinePreviewUrl) URL.revokeObjectURL(state.machinePreviewUrl);
    state.machinePreviewUrl = null;
    state.machinePreviewStamp = '';
    revokeLocalPreview();
    revokeImageUrls();
    state.lastFocused?.focus?.();
    state.lastFocused = null;
  }

  /** Caption memori: blob lama tidak dipertahankan setelah daftar dirender ulang. */
  function revokeImageUrls() {
    state.imageUrls.forEach(url => URL.revokeObjectURL(url));
    state.imageUrls.clear();
  }

  /** Caption memori upload: preview foto lokal dibuang saat diganti atau dialog ditutup. */
  function revokeLocalPreview() {
    if (state.localPreviewUrl) URL.revokeObjectURL(state.localPreviewUrl);
    state.localPreviewUrl = null;
  }

  /** Caption daftar: filter server menjaga hasil tetap cepat walau histori sisa bahan bertambah. */
  async function loadItems(silent = false) {
    const content = document.getElementById('remnantContent');
    if (!content || state.editing) return;
    if (!silent) content.classList.add('remnant-loading');
    try {
      const search = document.getElementById('remnantSearch')?.value.trim() ?? state.filters.search;
      const status = document.getElementById('remnantStatusFilter')?.value ?? state.filters.status;
      const cutting = document.getElementById('remnantCuttingFilter')?.value ?? state.filters.cutting;
      state.filters = { search, status, cutting };
      const params = new URLSearchParams({ limit: '300' });
      if (search) params.set('q', search);
      if (status) params.set('status', status);
      if (cutting) params.set('cutting_state', cutting);
      const data = await request(`${API}?${params}`);
      state.items = Array.isArray(data.data) ? data.data : [];
      state.itemsLoaded = true;
      renderCards();
    } catch (error) {
      if (!silent) {
        const grid = document.getElementById('remnantGrid');
        if (grid) grid.innerHTML = `<div class="remnant-empty" data-state="error"><strong>Galeri belum dapat dimuat</strong><span>${esc(error.message)}</span><button type="button" class="btn btn-ghost btn-sm" data-remnant-action="retry">Coba Muat Lagi</button></div>`;
        if (typeof window.toast === 'function') window.toast(error.message, 'error');
      }
    } finally {
      content.classList.remove('remnant-loading');
    }
  }

  /** Caption tampilan: filter dan ringkasan tetap kecil agar ruang utama menjadi galeri gambar. */
  function renderGallery() {
    state.editing = null;
    state.activeTab = 'gallery';
    const content = document.getElementById('remnantContent');
    if (!content) return;
    content.innerHTML = `
      <div class="remnant-tools">
        <input id="remnantSearch" type="search" value="${esc(state.filters.search)}" placeholder="Cari pelanggan, No. JO, bahan, material..." aria-label="Cari sisa bahan">
        <select id="remnantStatusFilter" aria-label="Filter status bahan">
          <option value="">Semua status bahan</option>
          ${Object.entries(STATUS_LABELS).map(([value, label]) => `<option value="${value}" ${state.filters.status === value ? 'selected' : ''}>${label}</option>`).join('')}
        </select>
        <select id="remnantCuttingFilter" aria-label="Filter status cutting">
          <option value="">Semua status cutting</option>
          ${Object.entries(CUTTING_LABELS).map(([value, label]) => `<option value="${value}" ${state.filters.cutting === value ? 'selected' : ''}>${label}</option>`).join('')}
        </select>
      </div>
      <div class="remnant-summary" id="remnantSummary"></div>
      <div class="remnant-body"><div class="remnant-grid" id="remnantGrid"><div class="remnant-empty">Memuat galeri sisa bahan...</div></div></div>`;
    syncModalChrome();
    if (state.itemsLoaded) renderCards();
  }

  /** Caption monitor: layar lama dipertahankan utuh pada tab kedua tanpa menduplikasi daftar stok. */
  function renderMachineMonitor() {
    state.editing = null;
    state.activeTab = 'machine';
    const content = document.getElementById('remnantContent');
    if (!content) return;
    content.innerHTML = `
      <section class="remnant-live" id="remnantMachineLive" data-state="OFFLINE" aria-label="Monitor web XC3000S">
        <div class="remnant-live-media">
          <div class="remnant-live-empty" data-remnant-machine-preview-empty>Menunggu tangkapan dari komputer mesin</div>
          <img data-remnant-machine-preview alt="Tampilan terbaru XC3000S" hidden>
          <span class="remnant-live-caption">Tampilan terbaru · hanya baca</span>
        </div>
        <div class="remnant-live-info">
          <span class="remnant-live-state"><i></i><strong data-remnant-machine-status>XC TIDAK TERHUBUNG</strong></span>
          <div class="remnant-cut-counter">
            <span>PROGRES HASIL CUTTING</span>
            <strong data-remnant-cut-counter>Menunggu data bentuk XC</strong>
            <div class="remnant-cut-track"><i data-remnant-cut-fill></i></div>
            <small data-remnant-cut-detail>Buka file nesting atau mulai cutting agar counter terbaca</small>
          </div>
          <div class="remnant-control-history" aria-label="Aktivitas tombol XC3000S">
            <b>AKTIVITAS TOMBOL</b>
            <div data-remnant-control-history><small>Belum ada aktivitas tombol yang terbaca</small></div>
          </div>
          <div data-remnant-machine-job>No. JO belum terbaca</div>
          <small data-remnant-machine-source>File kerja belum terbaca</small>
          <small data-remnant-machine-agent>Menunggu agent komputer mesin</small>
          <p>Persen Processing dan tombol pada log menjadi acuan utama. Warna nesting hanya membantu menghitung bentuk. Kontrol mesin tidak dapat ditekan dari web.</p>
        </div>
      </section>`;
    syncModalChrome();
    renderMachineStatus(state.machine);
  }

  /** Caption perpindahan tab: galeri memakai data stok, sedangkan monitor meminta status saat benar-benar dibuka. */
  function switchTab(tab, focusTab = false) {
    if (state.editing || !['gallery', 'machine'].includes(tab)) return;
    if (tab === 'machine') {
      renderMachineMonitor();
      loadMachineStatus(true);
    } else {
      renderGallery();
      loadItems(true);
    }
    if (focusTab) document.querySelector(`[data-remnant-tab="${tab}"]`)?.focus();
  }

  /** Caption plat: jika screenshot belum ada, kotak 120×240 tetap menunjukkan bounding area yang bisa dipakai. */
  function plateSvg(item) {
    const sheetW = Math.max(1, Number(item.sheet_width_cm) || 120);
    const sheetH = Math.max(1, Number(item.sheet_height_cm) || 240);
    const usableW = Math.max(0, Math.min(sheetW, Number(item.usable_width_cm) || 0));
    const usableH = Math.max(0, Math.min(sheetH, Number(item.usable_height_cm) || 0));
    const width = 76 * (usableW / sheetW);
    const height = 156 * (usableH / sheetH);
    const y = 168 - height;
    const fill = item.stock_status === 'WASTE' ? '#ef4444' : item.stock_status === 'USED' ? '#64748b' : '#22c55e';
    return `<svg viewBox="0 0 100 190" aria-label="Ilustrasi sisa plat">
      <rect x="12" y="10" width="76" height="158" fill="#ececec" stroke="#2563eb" stroke-width=".325"/>
      <rect x="12" y="${y.toFixed(2)}" width="${width.toFixed(2)}" height="${height.toFixed(2)}" fill="${fill}" fill-opacity=".22" stroke="${fill}" stroke-width=".325"/>
      <text x="50" y="181" text-anchor="middle" font-size="7" fill="#475569">${esc(numberText(usableW))} × ${esc(numberText(usableH))} cm</text>
    </svg>`;
  }

  /** Caption aksi stok: kartu tersedia dapat ditandai terpakai tanpa membuka ulang form ukuran. */
  function usageAction(item) {
    if (item.stock_status === 'AVAILABLE') return { status: 'PARTIAL', label: 'Tandai terpakai' };
    if (item.stock_status === 'PARTIAL') return { status: 'USED', label: 'Tandai habis' };
    return null;
  }

  /** Caption kartu: nama pelanggan, JO, pemilik bahan, dan material tetap terlihat tanpa menutupi gambar. */
  function renderCards() {
    revokeImageUrls();
    const grid = document.getElementById('remnantGrid');
    const summary = document.getElementById('remnantSummary');
    if (!grid || !summary) return;
    const counts = state.items.reduce((result, item) => {
      result[item.stock_status] = (result[item.stock_status] || 0) + 1;
      return result;
    }, {});
    summary.innerHTML = Object.entries(STATUS_LABELS)
      .map(([status, label]) => `<span>${esc(label)}: <strong>${counts[status] || 0}</strong></span>`).join('');
    if (!state.items.length) {
      grid.innerHTML = '<div class="remnant-empty" data-state="empty"><strong>Belum ada sisa bahan yang cocok</strong><span>Ubah pencarian atau filter. Gunakan “+ Catat Manual” untuk mencatat stok lama.</span></div>';
      return;
    }
    grid.innerHTML = state.items.map(item => {
      const action = usageAction(item);
      return `<article class="remnant-card">
        <button type="button" class="remnant-card-open" data-remnant-action="edit" data-id="${Number(item.id)}" aria-label="Buka sisa bahan ${esc(item.job_order_number || item.id)}">
          <div class="remnant-card-media">
            <div class="remnant-plate-fallback">${plateSvg(item)}</div>
            ${item.has_preview ? `<img data-remnant-image="${Number(item.id)}" alt="Preview sisa bahan ${esc(item.job_order_number || '')}" hidden>` : ''}
            <div class="remnant-badges">
              <span class="remnant-badge" data-status="${esc(item.stock_status)}">${esc(STATUS_LABELS[item.stock_status] || item.stock_status)}</span>
              ${item.needs_review ? `<span class="remnant-badge" data-status="${item.source_type === 'MANUAL' ? 'UNKNOWN' : 'REVIEW'}">${item.source_type === 'MANUAL' ? 'Identitas belum diketahui' : 'Perlu dilengkapi'}</span>` : ''}
            </div>
          </div>
          <div class="remnant-card-info">
            <div class="remnant-card-title">${esc(item.customer_name || 'Pelanggan belum diketahui')} · ${esc(item.job_order_number || 'Tanpa No. JO')}</div>
            <div class="remnant-card-sub">${esc(item.material_type || 'Material belum diketahui')}${item.thickness_mm ? ` · ${esc(numberText(item.thickness_mm))} mm` : ''}</div>
            <div class="remnant-card-sub">Bahan: ${esc(item.material_owner || 'belum diketahui')}</div>
            <div class="remnant-card-size"><span>${esc(numberText(item.usable_width_cm))} × ${esc(numberText(item.usable_height_cm))} cm</span><span>${esc(numberText(item.remaining_area_pct, '0'))}%</span></div>
            <div class="remnant-card-sub">${item.nesting_ready ? 'Kontur siap nesting' : 'Preview/manual, kontur belum tersedia'}</div>
          </div>
        </button>
        ${action ? `<div class="remnant-card-actions"><button type="button" class="btn btn-ghost" data-remnant-action="use-stock" data-id="${Number(item.id)}" data-stock-status="${action.status}">${action.label}</button></div>` : ''}
      </article>`;
    }).join('');
    grid.querySelectorAll('[data-remnant-image]').forEach(loadPrivateImage);
  }

  /** Caption pemakaian: tombol kartu menyimpan perubahan stok saja, tanpa mengosongkan ukuran atau bukti foto. */
  async function updateStockStatus(button) {
    const id = Number(button.dataset.id || 0);
    const stockStatus = button.dataset.stockStatus || '';
    if (!id || !stockStatus) return;
    const idleLabel = button.textContent;
    button.disabled = true;
    button.textContent = 'Menyimpan...';
    try {
      await request(`${API}?action=stock-status`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, stock_status: stockStatus }),
      });
      if (typeof window.toast === 'function') window.toast(stockStatus === 'USED' ? 'Sisa bahan ditandai habis' : 'Sisa bahan ditandai terpakai', 'success');
      await loadItems(true);
    } catch (error) {
      if (typeof window.toast === 'function') window.toast(error.message, 'error');
      else alert(error.message);
    } finally {
      button.disabled = false;
      button.textContent = idleLabel;
    }
  }

  /** Caption privasi: gambar diambil sebagai blob memakai JWT sehingga lokasi storage tidak dibuka publik. */
  async function loadPrivateImage(image) {
    const id = Number(image.dataset.remnantImage || 0);
    if (!id) return;
    try {
      const response = await fetch(`${API}?action=image&id=${id}`, { headers: authHeaders() });
      if (!response.ok) return;
      const url = URL.createObjectURL(await response.blob());
      state.imageUrls.set(id, url);
      image.src = url;
      image.hidden = false;
    } catch (_) { /* Fallback ilustrasi tetap tampil bila gambar gagal. */ }
  }

  /** Caption editor: Catat Manual memprioritaskan pencocokan JO, tetapi identitas stok lama tetap boleh kosong. */
  function renderEditor(item = null) {
    revokeLocalPreview();
    state.editing = item || { sheet_width_cm: SHEET_WIDTH_CM, sheet_height_cm: SHEET_HEIGHT_CM, usable_width_cm: SHEET_WIDTH_CM, usable_height_cm: SHEET_HEIGHT_CM, stock_status: 'AVAILABLE', cutting_state: 'CUT' };
    state.selectedPreviewFile = null;
    state.jobMatches = [];
    state.selectedJobId = 0;
    state.linkedJob = item?.job_order_number ? {
      id: item.id,
      order_number: item.job_order_number,
      customer_name: item.customer_name,
      customer_address: '',
      material_owner: item.material_owner,
      material_type: item.material_type,
      material_options: item.material_type || item.thickness_mm ? [{
        material_type: item.material_type || '',
        thickness_mm: item.thickness_mm ?? null,
        label: `${item.material_type || 'Material'}${item.thickness_mm ? `, ${numberText(item.thickness_mm)} mm` : ''}`,
      }] : [],
    } : null;
    state.linkedMaterialIndex = state.linkedJob?.material_options.length ? 0 : null;
    const data = state.editing;
    const content = document.getElementById('remnantContent');
    if (!content) return;
    syncModalChrome();
    const submitLabel = data.id ? 'Simpan Perubahan' : 'Simpan Catatan Manual';
    content.innerHTML = `
      <div class="remnant-editor">
        <div class="remnant-editor-preview" id="remnantEditorPreview">
          <div class="remnant-plate-fallback">${plateSvg(data)}</div>
          <div class="remnant-preview-area" aria-live="polite"><strong id="remnantAreaPreview">${esc(numberText(data.remaining_area_pct ?? 100, '100'))}%</strong><span>perkiraan area tersisa</span></div>
          ${data.has_preview ? `<img data-remnant-editor-image="${Number(data.id)}" alt="Preview sisa bahan">` : ''}
        </div>
        <form class="remnant-form" id="remnantForm">
          <input type="hidden" name="id" value="${Number(data.id || 0)}">
          <section class="remnant-job-match" aria-labelledby="remnantJobMatchTitle">
            <div><strong id="remnantJobMatchTitle">Hubungkan ke JO</strong><span>Cari dengan No. JO, nama pelanggan, atau alamat.</span></div>
            <div class="remnant-job-search-row"><input id="remnantJobSearch" type="search" maxlength="120" autocomplete="off" aria-label="Cari No. JO, nama pelanggan, atau alamat" placeholder="Contoh: JO-123, Budi, atau Pamekasan"><button type="button" class="btn btn-ghost" data-remnant-action="find-job">Cari</button></div>
            <small>Pencarian mencocokkan pola kata pada nomor JO, nama, dan alamat.</small>
            <div class="remnant-job-results" id="remnantJobResults" aria-live="polite"></div>
            <div class="remnant-job-material" id="remnantJobMaterial"></div>
          </section>
          <!-- Caption ukuran: tiga angka inti disatukan agar operator memeriksa ukuran sisa dan ketebalan sekaligus. -->
          <div class="remnant-measurements">
            <div class="remnant-field"><label>Sisa efektif: lebar (cm)</label><input name="usable_width_cm" type="number" step="0.1" min="0" max="120" value="${esc(data.usable_width_cm ?? SHEET_WIDTH_CM)}"></div>
            <div class="remnant-field"><label>Sisa efektif: panjang (cm)</label><input name="usable_height_cm" type="number" step="0.1" min="0" max="240" value="${esc(data.usable_height_cm ?? SHEET_HEIGHT_CM)}"></div>
            <div class="remnant-field"><label>Ketebalan satu lembar plat (mm)</label><input name="thickness_mm" type="text" inputmode="decimal" pattern="[0-9]+([.,][0-9]+)?" maxlength="8" value="${esc(data.thickness_mm ?? '')}" placeholder="Contoh: 1,2" title="Gunakan angka dengan koma atau titik" required></div>
          </div>
          <div class="remnant-field">
            <label>Ganti/tambah gambar</label>
            <!-- Caption pemilih Android: MIME campuran meniru Cashflow agar chooser sistem menawarkan kamera; handler tetap membatasi satu foto. -->
            <button type="button" class="remnant-photo-add" data-remnant-action="choose-preview">Pilih gambar</button>
            <input id="remnantPreviewFile" class="remnant-photo-input" type="file" accept="image/*,application/pdf" tabindex="-1">
            <div class="remnant-upload-thumb" id="remnantUploadThumb" hidden><img id="remnantUploadThumbImage" alt="Thumbnail gambar sisa bahan"><span id="remnantUploadThumbName"></span></div>
          </div>
          <div class="remnant-field is-wide"><label>Catatan operator</label><textarea name="note" maxlength="4000" placeholder="Lokasi rak, bentuk sisa, alasan waste, atau rencana penggunaan berikutnya">${esc(data.note || '')}</textarea></div>
          ${data.source_file || data.last_event_type ? `<div class="remnant-source-note"><strong>Sumber mesin:</strong> ${esc(data.machine_name || 'XC3000S')} · event ${esc(data.last_event_type || '-')}<br>${esc(data.source_file || '')}</div>` : ''}
          <div class="remnant-form-footer"><button type="button" class="btn btn-ghost" data-remnant-action="back">Batal</button><button type="submit" class="btn btn-primary">${submitLabel}</button></div>
        </form>
      </div>`;
    const image = content.querySelector('[data-remnant-editor-image]');
    if (image && state.imageUrls.has(Number(data.id))) {
      image.src = state.imageUrls.get(Number(data.id));
      showUploadThumbnail(image.src, 'Gambar tersimpan');
    } else if (image) {
      loadEditorImage(image);
    }
    renderJobResults();
    if (state.linkedJob) renderJobMaterialOptions(state.linkedJob);
    syncAreaAndPreview();
  }

  /** Caption kandidat: daftar menampilkan konteks nama dan alamat sebelum operator mengisi identitas stok. */
  function renderJobResults(message = '', isError = false) {
    const results = document.getElementById('remnantJobResults');
    if (!results) return;
    if (message) {
      results.innerHTML = `<p class="remnant-job-feedback" data-state="${isError ? 'error' : 'info'}">${esc(message)}</p>`;
      return;
    }
    if (state.jobSearchLoading) {
      results.innerHTML = '<p class="remnant-job-feedback">Mencari JO yang cocok...</p>';
      return;
    }
    if (!state.jobMatches.length) {
      results.innerHTML = '';
      return;
    }
    results.innerHTML = state.jobMatches.map(job => {
      const selected = Number(job.id) === state.selectedJobId;
      const material = Array.isArray(job.material_options) ? job.material_options.map(option => option.label).filter(Boolean).join(' · ') : '';
      return `<button type="button" class="remnant-job-result" data-remnant-action="choose-job" data-id="${Number(job.id)}" aria-pressed="${selected ? 'true' : 'false'}"><strong>${esc(job.order_number || 'Tanpa No. JO')} · ${esc(job.customer_name || 'Pelanggan belum diketahui')}</strong><span>${esc(job.customer_address || 'Alamat belum tercatat')}</span><small>${esc(material || job.material_type || 'Material belum tercatat')}</small></button>`;
    }).join('');
  }

  /** Caption pencarian: respons lama diabaikan agar kandidat selalu mengikuti kata terakhir yang diketik operator. */
  async function loadJobMatches() {
    const input = document.getElementById('remnantJobSearch');
    const query = input?.value.trim() || '';
    if (query.length < 2) {
      state.jobMatches = [];
      state.selectedJobId = 0;
      state.jobSearchLoading = false;
      renderJobResults(query ? 'Masukkan minimal dua karakter untuk mencari JO.' : '');
      return;
    }
    const requestId = ++state.jobSearchRequest;
    let feedback = '';
    let feedbackIsError = false;
    state.jobSearchLoading = true;
    renderJobResults();
    try {
      const data = await request(`${API}?${new URLSearchParams({ action: 'job-suggestions', q: query })}`);
      if (requestId !== state.jobSearchRequest) return;
      state.jobMatches = Array.isArray(data.data) ? data.data : [];
      state.selectedJobId = 0;
      feedback = state.jobMatches.length ? '' : 'Tidak ada JO yang cocok. Anda tetap dapat mencatat manual.';
    } catch (error) {
      if (requestId !== state.jobSearchRequest) return;
      state.jobMatches = [];
      feedback = error.message || 'Pencarian JO tidak dapat dimuat.';
      feedbackIsError = true;
    } finally {
      if (requestId === state.jobSearchRequest) {
        state.jobSearchLoading = false;
        renderJobResults(feedback, feedbackIsError);
      }
    }
  }

  /** Caption pilihan JO: data Nota tersimpan sebagai ringkasan kecil agar pencatatan sisa tidak mengulang empat input identitas. */
  function applyJobMatch(job) {
    const form = document.getElementById('remnantForm');
    if (!form || !job) return;
    state.selectedJobId = Number(job.id) || 0;
    state.linkedJob = job;
    const options = Array.isArray(job.material_options) ? job.material_options : [];
    state.linkedMaterialIndex = options.length === 1 ? 0 : null;
    form.elements.thickness_mm.value = options.length === 1 ? (options[0].thickness_mm ?? '') : '';
    renderJobResults();
    renderJobMaterialOptions(job);
  }

  /** Caption tebal: job dengan beberapa bahan menampilkan pilihan eksplisit di dalam ringkasan agar tebal tidak salah mengikuti item pertama. */
  function renderJobMaterialOptions(job) {
    const holder = document.getElementById('remnantJobMaterial');
    if (!holder) return;
    const options = Array.isArray(job.material_options) ? job.material_options : [];
    const selected = Number.isInteger(state.linkedMaterialIndex) ? options[state.linkedMaterialIndex] : null;
    const material = options.length > 1
      ? `<label for="remnantJobMaterialSelect">Material dan ketebalan</label><select id="remnantJobMaterialSelect"><option value="">Pilih material dan ketebalan</option>${options.map((option, index) => `<option value="${index}" ${index === state.linkedMaterialIndex ? 'selected' : ''}>${esc(option.label || 'Bahan tanpa keterangan')}</option>`).join('')}</select><small>Pilih yang sesuai plat fisik.</small>`
      : `<span>Material dan ketebalan</span><strong>${esc(selected?.label || job.material_type || 'Belum tercatat')}</strong>`;
    holder.innerHTML = `<div class="remnant-linked-job" aria-live="polite">
      <strong>Terhubung ke JO</strong>
      <dl>
        <div><dt>No. JO</dt><dd>${esc(job.order_number || '-')}</dd></div>
        <div><dt>Pelanggan</dt><dd>${esc(job.customer_name || '-')}</dd></div>
        <div><dt>Bahan dari</dt><dd>${esc(job.material_owner || '-')}</dd></div>
        <div><dt>Alamat</dt><dd>${esc(job.customer_address || '-')}</dd></div>
      </dl>
      <div class="remnant-linked-material">${material}</div>
    </div>`;
  }

  /** Caption sinkron bahan: pilihan tebal JO mengisi satu kolom ketebalan plat dan tetap bisa dikoreksi setelah cek fisik. */
  function applyJobMaterialOption(job, index) {
    const form = document.getElementById('remnantForm');
    const option = Array.isArray(job?.material_options) ? job.material_options[index] : null;
    if (!form || !option) return;
    form.elements.thickness_mm.value = option.thickness_mm ?? '';
    state.linkedMaterialIndex = index;
    renderJobMaterialOptions(job);
  }

  /** Caption simpan JO: ringkasan terhubung dikirim sebagai metadata tanpa mengembalikan empat input identitas ke form. */
  function appendLinkedJobData(formData) {
    const job = state.linkedJob;
    if (!job) return;
    formData.set('customer_name', job.customer_name || '');
    formData.set('job_order_number', job.order_number || '');
    formData.set('material_owner', job.material_owner || '');
    const option = Array.isArray(job.material_options) && Number.isInteger(state.linkedMaterialIndex)
      ? job.material_options[state.linkedMaterialIndex]
      : null;
    formData.set('material_type', option?.material_type || job.material_type || '');
  }

  /** Caption validasi JO: job dengan beberapa bahan wajib dipilih dulu agar server tidak mengambil ketebalan baris pertama. */
  function jobMaterialChoiceRequired() {
    return Array.isArray(state.linkedJob?.material_options)
      && state.linkedJob.material_options.length > 1
      && !Number.isInteger(state.linkedMaterialIndex);
  }

  /** Caption thumbnail: satu sumber blob dipakai di plat dan di field upload agar foto yang akan disimpan mudah diverifikasi. */
  function showUploadThumbnail(url, label) {
    const holder = document.getElementById('remnantUploadThumb');
    const image = document.getElementById('remnantUploadThumbImage');
    const name = document.getElementById('remnantUploadThumbName');
    if (!holder || !image || !name || !url) return;
    image.src = url;
    name.textContent = label;
    holder.hidden = false;
  }

  /** Caption preview edit: gambar privat yang sama dipakai tanpa membuka path fisik server. */
  async function loadEditorImage(image) {
    const id = Number(image.dataset.remnantEditorImage || 0);
    try {
      const response = await fetch(`${API}?action=image&id=${id}`, { headers: authHeaders() });
      if (!response.ok) return;
      const oldUrl = state.imageUrls.get(id);
      if (oldUrl) URL.revokeObjectURL(oldUrl);
      const url = URL.createObjectURL(await response.blob());
      state.imageUrls.set(id, url);
      image.src = url;
      showUploadThumbnail(url, 'Gambar tersimpan');
    } catch (_) { image.remove(); }
  }

  /** Caption ukuran: luas selalu dihitung dari sisa efektif pada plat standar 120×240 agar form tidak memerlukan input persentase. */
  function syncAreaAndPreview() {
    const form = document.getElementById('remnantForm');
    if (!form) return;
    const usableW = Math.max(0, Math.min(SHEET_WIDTH_CM, Number(form.elements.usable_width_cm.value) || 0));
    const usableH = Math.max(0, Math.min(SHEET_HEIGHT_CM, Number(form.elements.usable_height_cm.value) || 0));
    const area = (usableW * usableH / (SHEET_WIDTH_CM * SHEET_HEIGHT_CM)) * 100;
    const areaLabel = document.getElementById('remnantAreaPreview');
    if (areaLabel) areaLabel.textContent = `${numberText(area, '0')}%`;
    const fallback = document.querySelector('#remnantEditorPreview .remnant-plate-fallback');
    if (fallback) fallback.innerHTML = plateSvg({ ...state.editing, sheet_width_cm: SHEET_WIDTH_CM, sheet_height_cm: SHEET_HEIGHT_CM, usable_width_cm: usableW, usable_height_cm: usableH, stock_status: state.editing.stock_status || 'AVAILABLE' });
  }

  /** Caption validasi chooser: MIME campuran membuka pilihan Android, tetapi stok hanya menyimpan satu foto. */
  function previewSelectedFile(input) {
    const selectedFiles = Array.from(input.files || []);
    if (selectedFiles.length > 1) {
      if (typeof window.toast === 'function') window.toast('Pilih satu gambar saja untuk setiap sisa bahan', 'error');
      input.value = '';
      return;
    }
    const file = input.files?.[0];
    if (!file) return;
    const supportedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
    const hasSupportedExtension = /\.(?:jpe?g|png|webp)$/i.test(file.name || '');
    if (!supportedMimeTypes.includes(file.type) && !hasSupportedExtension) {
      if (typeof window.toast === 'function') window.toast('Sisa Bahan hanya menerima foto JPG, PNG, atau WebP', 'error');
      input.value = '';
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      if (typeof window.toast === 'function') window.toast('Gambar maksimal 10 MB', 'error');
      input.value = '';
      return;
    }
    state.selectedPreviewFile = file;
    const preview = document.getElementById('remnantEditorPreview');
    if (!preview) return;
    revokeLocalPreview();
    preview.querySelector('img')?.remove();
    const image = document.createElement('img');
    state.localPreviewUrl = URL.createObjectURL(file);
    image.src = state.localPreviewUrl;
    image.alt = 'Preview gambar baru';
    preview.appendChild(image);
    showUploadThumbnail(state.localPreviewUrl, file.name);
  }

  /** Caption pemilih sistem: klik langsung menjaga chooser Android terbuka dalam gesture operator. */
  function openPreviewPicker() {
    document.getElementById('remnantPreviewFile')?.click();
  }

  /** Caption interaksi: satu delegasi menangani tab, kartu, tambah, kembali, coba ulang, dan tutup. */
  function handleClick(event) {
    const target = event.target.closest('[data-remnant-action]');
    if (!target) return;
    const action = target.dataset.remnantAction;
    if (action === 'close') close();
    if (action === 'new') renderEditor();
    if (action === 'back') { renderGallery(); loadItems(); }
    if (action === 'retry') loadItems();
    if (action === 'tab') switchTab(target.dataset.remnantTab, false);
    if (action === 'find-job') loadJobMatches();
    if (action === 'choose-preview') openPreviewPicker();
    if (action === 'use-stock') updateStockStatus(target);
    if (action === 'choose-job') {
      const job = state.jobMatches.find(entry => Number(entry.id) === Number(target.dataset.id));
      if (job) applyJobMatch(job);
    }
    if (action === 'edit') {
      const item = state.items.find(entry => Number(entry.id) === Number(target.dataset.id));
      if (item) renderEditor(item);
    }
  }

  /** Caption filter: pencarian galeri dan JO ditunda singkat agar API tidak dipanggil pada setiap karakter. */
  let searchTimer = null;
  let jobSearchTimer = null;

  /** Caption ketebalan: keyboard dan tempelan dibatasi menjadi angka dengan satu pemisah desimal agar server menerima nilai yang sama. */
  function sanitizeThicknessInput(input) {
    let separatorUsed = false;
    input.value = Array.from(input.value).filter(character => {
      if (/\d/.test(character)) return true;
      if ((character === ',' || character === '.') && !separatorUsed) {
        separatorUsed = true;
        return true;
      }
      return false;
    }).join('');
  }

  function handleInput(event) {
    if (event.target.id === 'remnantSearch') {
      state.filters.search = event.target.value;
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() => loadItems(), 280);
    }
    if (event.target.id === 'remnantJobSearch') {
      clearTimeout(jobSearchTimer);
      jobSearchTimer = setTimeout(() => loadJobMatches(), 280);
    }
    if (['usable_width_cm', 'usable_height_cm'].includes(event.target.name)) syncAreaAndPreview();
    if (event.target.name === 'thickness_mm') sanitizeThicknessInput(event.target);
  }

  /** Caption perubahan: dropdown filter memuat ulang, sedangkan file hanya memperbarui preview lokal. */
  function handleChange(event) {
    if (event.target.id === 'remnantStatusFilter') state.filters.status = event.target.value;
    if (event.target.id === 'remnantCuttingFilter') state.filters.cutting = event.target.value;
    if (['remnantStatusFilter', 'remnantCuttingFilter'].includes(event.target.id)) loadItems();
    if (event.target.matches?.('.remnant-photo-input')) previewSelectedFile(event.target);
    if (event.target.id === 'remnantJobMaterialSelect') {
      const job = state.jobMatches.find(entry => Number(entry.id) === state.selectedJobId);
      const index = Number(event.target.value);
      if (job && Number.isInteger(index) && event.target.value !== '') applyJobMaterialOption(job, index);
    }
  }

  /** Caption simpan: FormData mempertahankan bitmap asli dan server tetap memvalidasi seluruh metadata. */
  async function handleSubmit(event) {
    // Caption DOM: field bernama id menimpa properti form.id, jadi identitas form diperiksa lewat selector.
    if (!event.target.matches?.('#remnantForm')) return;
    event.preventDefault();
    const form = event.target;
    if (jobMaterialChoiceRequired()) {
      if (typeof window.toast === 'function') window.toast('Pilih material dan ketebalan dari JO terlebih dahulu', 'error');
      document.getElementById('remnantJobMaterialSelect')?.focus();
      return;
    }
    const submit = form.querySelector('[type="submit"]');
    const idleLabel = submit.textContent;
    const isNewManual = Number(form.elements.id.value || 0) === 0;
    submit.disabled = true;
    submit.textContent = 'Menyimpan...';
    try {
      const payload = new FormData(form);
      if (state.selectedPreviewFile) payload.set('preview', state.selectedPreviewFile);
      appendLinkedJobData(payload);
      const response = await fetch(API, { method: 'POST', headers: authHeaders(), body: payload });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || `HTTP ${response.status}`);
      if (typeof window.toast === 'function') window.toast(isNewManual ? 'Catatan manual tersimpan' : 'Perubahan sisa bahan tersimpan', 'success');
      renderGallery();
      await loadItems();
    } catch (error) {
      if (typeof window.toast === 'function') window.toast(error.message, 'error');
      else alert(error.message);
    } finally {
      submit.disabled = false;
      submit.textContent = idleLabel;
    }
  }

  /** Caption keyboard: Escape menutup dialog dan Tab tetap berada di dalam modal. */
  document.addEventListener('keydown', event => {
    const overlay = document.getElementById('materialRemnantOverlay');
    if (!overlay?.classList.contains('is-open')) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      return;
    }
    if (event.target.matches('[role="tab"]') && ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
      event.preventDefault();
      const tabs = Array.from(overlay.querySelectorAll('[role="tab"]'));
      const current = tabs.indexOf(event.target);
      const next = event.key === 'Home'
        ? 0
        : event.key === 'End'
          ? tabs.length - 1
          : (current + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
      switchTab(tabs[next].dataset.remnantTab, true);
      return;
    }
    if (event.key !== 'Tab') return;
    const focusable = Array.from(overlay.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
      .filter(node => node.tabIndex >= 0 && !node.hidden && node.getClientRects().length > 0);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });

  window.openMaterialRemnants = open;
  window.closeMaterialRemnants = close;
  window.refreshMaterialRemnants = () => loadItems(true);
  window.startMaterialRemnantMachineStatus = startMachineStatus;
  window.refreshMaterialRemnantMachineStatus = () => loadMachineStatus(true);
  // Caption realtime: state dari SSE langsung dirender tanpa round-trip PHP kedua.
  window.applyMaterialRemnantMachineState = machine => renderMachineStatus(machine || {});
  window.getXc3000sMachineState = () => ({ ...state.machine });

  // Caption lifecycle: tab yang kembali aktif segera menyamakan badge dari server.
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && state.machineTimer) loadMachineStatus(true);
  });

  // Caption urutan startup: script dimuat sesudah init Dashboard, sehingga status tombol menjadi sumber izin awal.
  if (document.getElementById('btnMaterialRemnants')?.style.display !== 'none') startMachineStatus(true);
})();
