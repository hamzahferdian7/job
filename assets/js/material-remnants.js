'use strict';

/**
 * Galeri Sisa Bahan untuk admin dan tim produksi.
 * Caption UI: gambar mengisi mayoritas kartu; metadata penting tetap terbaca kecil di bawahnya.
 */
(function materialRemnantFeature() {
  const API = '/japi/material-remnants.php';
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
    editing: null,
    refreshTimer: null,
    imageUrls: new Map(),
    areaManuallyEdited: false,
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
      badge.title = details.join(' — ');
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
      <section class="remnant-shell" role="dialog" aria-modal="true" aria-labelledby="remnantTitle">
        <header class="remnant-head">
          <div><h2 id="remnantTitle">Galeri Sisa Bahan</h2><p>Plat standar 120 × 240 cm · status mesin dan stok dicatat terpisah</p></div>
          <div class="remnant-head-actions">
            <button type="button" class="btn btn-primary btn-sm" data-remnant-action="new">+ Catat Sisa</button>
            <button type="button" class="remnant-close" data-remnant-action="close" aria-label="Tutup">✕</button>
          </div>
        </header>
        <div id="remnantContent"></div>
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

  /** Caption lifecycle: refresh hanya berjalan saat galeri terbuka agar dashboard produksi tetap ringan. */
  async function open() {
    const overlay = ensureModal();
    overlay.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    renderGallery();
    await Promise.all([loadItems(), loadMachineStatus(true)]);
    clearInterval(state.refreshTimer);
    state.refreshTimer = setInterval(() => loadItems(true), 15000);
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
    revokeImageUrls();
  }

  /** Caption memori: blob lama tidak dipertahankan setelah daftar dirender ulang. */
  function revokeImageUrls() {
    state.imageUrls.forEach(url => URL.revokeObjectURL(url));
    state.imageUrls.clear();
  }

  /** Caption daftar: filter server menjaga hasil tetap cepat walau histori sisa bahan bertambah. */
  async function loadItems(silent = false) {
    const content = document.getElementById('remnantContent');
    if (!content || state.editing) return;
    if (!silent) content.classList.add('remnant-loading');
    try {
      const search = document.getElementById('remnantSearch')?.value.trim() || '';
      const status = document.getElementById('remnantStatusFilter')?.value || '';
      const cutting = document.getElementById('remnantCuttingFilter')?.value || '';
      const params = new URLSearchParams({ limit: '300' });
      if (search) params.set('q', search);
      if (status) params.set('status', status);
      if (cutting) params.set('cutting_state', cutting);
      const data = await request(`${API}?${params}`);
      state.items = Array.isArray(data.data) ? data.data : [];
      renderCards();
    } catch (error) {
      if (!silent) {
        const grid = document.getElementById('remnantGrid');
        if (grid) grid.innerHTML = `<div class="remnant-empty">${esc(error.message)}</div>`;
        if (typeof window.toast === 'function') window.toast(error.message, 'error');
      }
    } finally {
      content.classList.remove('remnant-loading');
    }
  }

  /** Caption tampilan: filter dan ringkasan tetap kecil agar ruang utama menjadi galeri gambar. */
  function renderGallery() {
    state.editing = null;
    const content = document.getElementById('remnantContent');
    if (!content) return;
    content.innerHTML = `
      <section class="remnant-live" id="remnantMachineLive" data-state="OFFLINE" aria-label="Monitor web XC3000S">
        <div class="remnant-live-media">
          <div class="remnant-live-empty" data-remnant-machine-preview-empty>Menunggu tangkapan dari komputer mesin</div>
          <img data-remnant-machine-preview alt="Tampilan terbaru XC3000S" hidden>
          <span class="remnant-live-caption">Tampilan terbaru · read-only</span>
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
      </section>
      <div class="remnant-tools">
        <input id="remnantSearch" type="search" placeholder="Cari pelanggan, No. JO, bahan, material..." aria-label="Cari sisa bahan">
        <select id="remnantStatusFilter" aria-label="Filter status bahan">
          <option value="">Semua status bahan</option>
          ${Object.entries(STATUS_LABELS).map(([value, label]) => `<option value="${value}">${label}</option>`).join('')}
        </select>
        <select id="remnantCuttingFilter" aria-label="Filter status cutting">
          <option value="">Semua status cutting</option>
          ${Object.entries(CUTTING_LABELS).map(([value, label]) => `<option value="${value}">${label}</option>`).join('')}
        </select>
      </div>
      <div class="remnant-summary" id="remnantSummary"></div>
      <div class="remnant-body"><div class="remnant-grid" id="remnantGrid"><div class="remnant-empty">Memuat galeri...</div></div></div>`;
    renderMachineStatus(state.machine);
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
      <rect x="12" y="10" width="76" height="158" fill="#ececec" stroke="#2563eb" stroke-width="1.3"/>
      <rect x="12" y="${y.toFixed(2)}" width="${width.toFixed(2)}" height="${height.toFixed(2)}" fill="${fill}" fill-opacity=".22" stroke="${fill}" stroke-width="1.3"/>
      <text x="50" y="181" text-anchor="middle" font-size="7" fill="#475569">${esc(numberText(usableW))} × ${esc(numberText(usableH))} cm</text>
    </svg>`;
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
      grid.innerHTML = '<div class="remnant-empty">Belum ada sisa bahan pada filter ini.</div>';
      return;
    }
    grid.innerHTML = state.items.map(item => `
      <article class="remnant-card" tabindex="0" data-remnant-action="edit" data-id="${Number(item.id)}">
        <div class="remnant-card-media">
          <div class="remnant-plate-fallback">${plateSvg(item)}</div>
          ${item.has_preview ? `<img data-remnant-image="${Number(item.id)}" alt="Preview sisa bahan ${esc(item.job_order_number || '')}" hidden>` : ''}
          <div class="remnant-badges">
            <span class="remnant-badge" data-status="${esc(item.stock_status)}">${esc(STATUS_LABELS[item.stock_status] || item.stock_status)}</span>
            <span class="remnant-badge">${esc(CUTTING_LABELS[item.cutting_state] || item.cutting_state)}</span>
            ${item.needs_review ? '<span class="remnant-badge" style="background:rgba(220,38,38,.92)">Perlu dilengkapi</span>' : ''}
          </div>
        </div>
        <div class="remnant-card-info">
          <div class="remnant-card-title">${esc(item.customer_name || 'Belum ada nama')} · ${esc(item.job_order_number || 'JO belum terbaca')}</div>
          <div class="remnant-card-sub">${esc(item.material_type || 'Material belum diisi')}${item.thickness_mm ? ` · ${esc(numberText(item.thickness_mm))} mm` : ''}</div>
          <div class="remnant-card-sub">Bahan: ${esc(item.material_owner || 'belum diisi')}</div>
          <div class="remnant-card-size"><span>${esc(numberText(item.usable_width_cm))} × ${esc(numberText(item.usable_height_cm))} cm</span><span>${esc(numberText(item.remaining_area_pct, '0'))}%</span></div>
          <div class="remnant-card-sub">${item.nesting_ready ? 'Kontur siap nesting' : 'Preview/manual — kontur belum tersedia'}</div>
        </div>
      </article>`).join('');
    grid.querySelectorAll('[data-remnant-image]').forEach(loadPrivateImage);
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

  /** Caption editor: metadata wajib berada di samping preview agar koreksi fisik dapat dilakukan dalam satu layar. */
  function renderEditor(item = null) {
    state.editing = item || { sheet_width_cm: 120, sheet_height_cm: 240, usable_width_cm: 120, usable_height_cm: 240, remaining_area_pct: 100, stock_status: 'AVAILABLE', cutting_state: 'CUT' };
    state.areaManuallyEdited = false;
    const data = state.editing;
    const content = document.getElementById('remnantContent');
    if (!content) return;
    content.innerHTML = `
      <div class="remnant-editor">
        <div class="remnant-editor-preview" id="remnantEditorPreview">
          <div class="remnant-plate-fallback">${plateSvg(data)}</div>
          ${data.has_preview ? `<img data-remnant-editor-image="${Number(data.id)}" alt="Preview sisa bahan">` : ''}
        </div>
        <form class="remnant-form" id="remnantForm">
          <input type="hidden" name="id" value="${Number(data.id || 0)}">
          <div class="remnant-field"><label>Nama pelanggan *</label><input name="customer_name" value="${esc(data.customer_name || '')}" required maxlength="255"></div>
          <div class="remnant-field"><label>No. JO *</label><input name="job_order_number" value="${esc(data.job_order_number || '')}" required maxlength="100" placeholder="Nomor job order"></div>
          <div class="remnant-field"><label>Bahan dari siapa *</label><input name="material_owner" value="${esc(data.material_owner || '')}" required maxlength="255" list="remnantOwnerSuggestions"><datalist id="remnantOwnerSuggestions"><option value="Barokah CNC Madura"><option value="Pelanggan"><option value="Campuran perusahaan dan pelanggan"></datalist></div>
          <div class="remnant-field"><label>Jenis material *</label><input name="material_type" value="${esc(data.material_type || '')}" required maxlength="160" list="remnantMaterialSuggestions"><datalist id="remnantMaterialSuggestions"><option value="Galvanis"><option value="Stainless Steel"><option value="Plat Baja Hitam"><option value="Aluminium"></datalist></div>
          <div class="remnant-field"><label>Status bahan</label><select name="stock_status">${Object.entries(STATUS_LABELS).map(([value, label]) => `<option value="${value}" ${data.stock_status === value ? 'selected' : ''}>${label}</option>`).join('')}</select></div>
          <div class="remnant-field"><label>Status cutting</label><select name="cutting_state">${Object.entries(CUTTING_LABELS).map(([value, label]) => `<option value="${value}" ${data.cutting_state === value ? 'selected' : ''}>${label}</option>`).join('')}</select></div>
          <div class="remnant-field"><label>Ukuran plat awal — lebar (cm)</label><input name="sheet_width_cm" type="number" step="0.1" min="1" max="1000" value="${esc(data.sheet_width_cm ?? 120)}"></div>
          <div class="remnant-field"><label>Ukuran plat awal — panjang (cm)</label><input name="sheet_height_cm" type="number" step="0.1" min="1" max="2000" value="${esc(data.sheet_height_cm ?? 240)}"></div>
          <div class="remnant-field"><label>Sisa efektif — lebar (cm)</label><input name="usable_width_cm" type="number" step="0.1" min="0" value="${esc(data.usable_width_cm ?? 120)}"></div>
          <div class="remnant-field"><label>Sisa efektif — panjang (cm)</label><input name="usable_height_cm" type="number" step="0.1" min="0" value="${esc(data.usable_height_cm ?? 240)}"></div>
          <div class="remnant-field"><label>Perkiraan area tersisa (%)</label><input name="remaining_area_pct" type="number" step="0.1" min="0" max="100" value="${esc(data.remaining_area_pct ?? 100)}"><small>Bisa dikoreksi untuk bentuk sisa yang tidak persegi.</small></div>
          <div class="remnant-field"><label>Tepian terkecil (cm)</label><input name="waste_edge_cm" type="number" step="0.1" min="0" value="${esc(data.waste_edge_cm ?? '')}" placeholder="Contoh: 5"><small>Nilai 5 cm hanya memberi peringatan; operator tetap menentukan Waste.</small></div>
          <div class="remnant-edge-warning" id="remnantEdgeWarning">Tepian 5 cm atau kurang. Periksa fisik bahan, lalu pilih Waste bila memang tidak layak dipakai.</div>
          <div class="remnant-field"><label>Ketebalan (mm)</label><input name="thickness_mm" type="number" step="0.1" min="0" value="${esc(data.thickness_mm ?? '')}"></div>
          <div class="remnant-field"><label>Ganti/tambah gambar</label><input name="preview" type="file" accept="image/jpeg,image/png,image/webp"></div>
          <div class="remnant-field is-wide"><label>Catatan operator</label><textarea name="note" maxlength="4000" placeholder="Lokasi rak, bentuk sisa, alasan waste, atau rencana penggunaan berikutnya">${esc(data.note || '')}</textarea></div>
          ${data.source_file || data.last_event_type ? `<div class="remnant-source-note"><strong>Sumber mesin:</strong> ${esc(data.machine_name || 'XC3000S')} · event ${esc(data.last_event_type || '-')}<br>${esc(data.source_file || '')}</div>` : ''}
          <div class="remnant-form-footer"><button type="button" class="btn btn-ghost" data-remnant-action="back">Batal</button><button type="submit" class="btn btn-primary">Simpan Sisa Bahan</button></div>
        </form>
      </div>`;
    const image = content.querySelector('[data-remnant-editor-image]');
    if (image && state.imageUrls.has(Number(data.id))) image.src = state.imageUrls.get(Number(data.id));
    else if (image) loadEditorImage(image);
    updateEdgeWarning();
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
    } catch (_) { image.remove(); }
  }

  /** Caption ukuran: area otomatis berasal dari bounding box sampai operator mengoreksinya manual. */
  function syncAreaAndPreview() {
    const form = document.getElementById('remnantForm');
    if (!form) return;
    const sheetW = Math.max(1, Number(form.elements.sheet_width_cm.value) || 120);
    const sheetH = Math.max(1, Number(form.elements.sheet_height_cm.value) || 240);
    const usableW = Math.max(0, Math.min(sheetW, Number(form.elements.usable_width_cm.value) || 0));
    const usableH = Math.max(0, Math.min(sheetH, Number(form.elements.usable_height_cm.value) || 0));
    if (!state.areaManuallyEdited) form.elements.remaining_area_pct.value = ((usableW * usableH / (sheetW * sheetH)) * 100).toFixed(1);
    const fallback = document.querySelector('#remnantEditorPreview .remnant-plate-fallback');
    if (fallback) fallback.innerHTML = plateSvg({ ...state.editing, sheet_width_cm: sheetW, sheet_height_cm: sheetH, usable_width_cm: usableW, usable_height_cm: usableH, stock_status: form.elements.stock_status.value });
  }

  /** Caption waste: aturan 5 cm berupa peringatan, bukan perubahan status otomatis yang bisa salah. */
  function updateEdgeWarning() {
    const edge = Number(document.querySelector('#remnantForm [name="waste_edge_cm"]')?.value || 0);
    document.getElementById('remnantEdgeWarning')?.classList.toggle('is-visible', edge > 0 && edge <= 5);
  }

  /** Caption gambar lokal: operator melihat hasil upload sebelum menekan simpan. */
  function previewSelectedFile(input) {
    const file = input.files?.[0];
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) {
      if (typeof window.toast === 'function') window.toast('Gambar maksimal 10 MB', 'error');
      input.value = '';
      return;
    }
    const preview = document.getElementById('remnantEditorPreview');
    if (!preview) return;
    const old = preview.querySelector('img');
    if (old?.dataset.localUrl) URL.revokeObjectURL(old.dataset.localUrl);
    if (old) old.remove();
    const image = document.createElement('img');
    image.src = URL.createObjectURL(file);
    image.dataset.localUrl = image.src;
    image.alt = 'Preview gambar baru';
    preview.appendChild(image);
  }

  /** Caption interaksi: satu delegasi menangani tombol kartu, tambah, kembali, dan tutup. */
  function handleClick(event) {
    const target = event.target.closest('[data-remnant-action]');
    if (!target) return;
    const action = target.dataset.remnantAction;
    if (action === 'close') close();
    if (action === 'new') renderEditor();
    if (action === 'back') { renderGallery(); loadItems(); }
    if (action === 'edit') {
      const item = state.items.find(entry => Number(entry.id) === Number(target.dataset.id));
      if (item) renderEditor(item);
    }
  }

  /** Caption filter: pencarian ditunda singkat agar tidak meminta API pada setiap karakter. */
  let searchTimer = null;
  function handleInput(event) {
    if (event.target.id === 'remnantSearch') {
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() => loadItems(), 280);
    }
    if (event.target.name === 'remaining_area_pct') state.areaManuallyEdited = true;
    if (['sheet_width_cm', 'sheet_height_cm', 'usable_width_cm', 'usable_height_cm'].includes(event.target.name)) syncAreaAndPreview();
    if (event.target.name === 'waste_edge_cm') updateEdgeWarning();
  }

  /** Caption perubahan: dropdown filter memuat ulang, sedangkan file hanya memperbarui preview lokal. */
  function handleChange(event) {
    if (['remnantStatusFilter', 'remnantCuttingFilter'].includes(event.target.id)) loadItems();
    if (event.target.name === 'preview') previewSelectedFile(event.target);
    if (event.target.name === 'stock_status') syncAreaAndPreview();
  }

  /** Caption simpan: FormData mempertahankan bitmap asli dan server tetap memvalidasi seluruh metadata. */
  async function handleSubmit(event) {
    if (event.target.id !== 'remnantForm') return;
    event.preventDefault();
    const form = event.target;
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    submit.textContent = 'Menyimpan...';
    try {
      const response = await fetch(API, { method: 'POST', headers: authHeaders(), body: new FormData(form) });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || `HTTP ${response.status}`);
      if (typeof window.toast === 'function') window.toast('Sisa bahan tersimpan', 'success');
      renderGallery();
      await loadItems();
    } catch (error) {
      if (typeof window.toast === 'function') window.toast(error.message, 'error');
      else alert(error.message);
    } finally {
      submit.disabled = false;
      submit.textContent = 'Simpan Sisa Bahan';
    }
  }

  /** Caption keyboard: Enter pada kartu membuka edit dan Escape menutup galeri. */
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && document.getElementById('materialRemnantOverlay')?.classList.contains('is-open')) close();
    if (event.key === 'Enter' && event.target.matches('.remnant-card')) event.target.click();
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
