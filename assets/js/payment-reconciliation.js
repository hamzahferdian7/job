(() => {
  'use strict';

  const API = '/japi/payment-reconciliation.php';
  const PAGE_SIZE = 5;
  const token = localStorage.getItem('job_token') || '';
  // Caption sesi: cache lama yang rusak diperlakukan sebagai sesi kosong, bukan mematikan seluruh UI.
  let currentUser = null;
  try { currentUser = JSON.parse(localStorage.getItem('job_user') || 'null'); } catch (error) { currentUser = null; }
  const permissions = Array.isArray(currentUser?.permissions) ? currentUser.permissions : [];
  const state = {
    status: 'ALL',
    sales: 'ALL',
    loadingStatus: null,
    reloadQueued: false,
    loadPromise: null,
    realtimeTimer: null,
    listenerMarkup: null,
    eventSource: null,
    seenTransactions: new Set(),
    seenProofs: new Set(),
    transactionsById: new Map(),
    proofsById: new Map(),
    activeBankId: null,
    activeMitraBankId: null,
    activeDeleteProofId: null,
    snapshot: { transactions: [], proofs: [], ledger: [], mitraPartners: [] },
    visibleCounts: { transactions: PAGE_SIZE, proof: PAGE_SIZE, ledger: PAGE_SIZE },
  };
  const statusLabels = {
    MATCHED: 'Sudah cocok',
    UNMATCHED: 'Belum cocok',
    AMBIGUOUS: 'Perlu diperiksa',
    IGNORED: 'Diabaikan',
    DELETED: 'Trash',
    WAITING_BANK: 'Menunggu mutasi',
    OCR_FAILED: 'OCR gagal',
    ERROR: 'Gagal diproses',
    DP: 'DP',
    LUNAS: 'Lunas',
    LEBIH_BAYAR: 'Lebih bayar',
  };
  const parseMethodLabels = {
    PAYLOAD: 'Payload terstruktur',
    REGEX: 'Parser lokal',
    AI: 'Fallback AI',
    FAILED: 'Belum terbaca',
  };

  /** Caption output: semua teks webhook di-escape sebelum ditempatkan ke DOM. */
  function escapeHtml(value) {
    return String(value ?? '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function formatCurrency(value) {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(value) || 0);
  }

  function formatDate(value) {
    if (!value) return 'Belum tersedia';
    const date = new Date(String(value).replace(' ', 'T') + '+07:00');
    if (Number.isNaN(date.getTime())) return String(value);
    return date.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' });
  }

  /** Caption teks BRImo: field Isi dan Lengkap yang identik ditampilkan sekali agar audit tetap ringkas. */
  function compactRawNotification(value) {
    const raw = String(value || '').trim();
    if (!raw) return 'Teks tidak tersedia';
    const fields = new Map();
    for (const match of raw.matchAll(/(?:^|\|)\s*(Judul|Isi|Lengkap)\s*:\s*([^|]*)/giu)) {
      fields.set(match[1].toLocaleLowerCase('id-ID'), match[2].trim());
    }
    if (!fields.size) return raw;

    const title = fields.get('judul') || '';
    const content = fields.get('isi') || '';
    const complete = fields.get('lengkap') || '';
    const normalize = text => text.replace(/\s+/gu, ' ').trim().toLocaleLowerCase('id-ID');
    const lines = [];
    if (title) lines.push(`Judul: ${title}`);
    if (content) lines.push(`Isi: ${content}`);
    if (complete && normalize(complete) !== normalize(content)) lines.push(`Lengkap: ${complete}`);
    return lines.length ? lines.join('\n') : raw;
  }

  function statusChip(status) {
    const normalized = String(status || 'UNMATCHED').toUpperCase();
    const className = normalized.toLowerCase().replaceAll('_', '-');
    return `<span class="status-chip status-${className}">${escapeHtml(statusLabels[normalized] || normalized)}</span>`;
  }

  function salesKey(value) {
    return String(value || '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase();
  }

  function rowSalesName(section, row) {
    if (section === 'proof') return row.target_sales_name || '';
    return row.listener_sales_name || '';
  }

  function ownerClass(value) {
    const owner = salesKey(value);
    if (owner.includes('ferdian')) return 'owner-ferdian';
    if (owner.includes('marnoto')) return 'owner-marnoto';
    return '';
  }

  /** Caption rekening: pemilik dibedakan lewat garis tipis tanpa mengambil alih warna status baris. */
  function ownerRowClass(section, row) {
    return ownerClass(rowSalesName(section, row));
  }

  /** Caption status: warna isi hanya membedakan hasil rekonsiliasi, bukan pemilik rekening. */
  function reconciliationRowClass(status) {
    const normalized = String(status || '').toUpperCase();
    if (normalized === 'MATCHED') return 'state-matched';
    if (normalized === 'IGNORED' || normalized === 'DELETED') return 'state-neutral';
    return 'state-unmatched';
  }

  function safeMediaUrl(value) {
    const url = String(value || '').trim();
    if (/^\/(?!\/)/.test(url) || /^https:\/\/[^\s]+$/i.test(url)) return url;
    return '';
  }

  function imageThumbnail(url, alt) {
    const safeUrl = safeMediaUrl(url);
    if (!safeUrl) return '';
    const label = String(alt || 'Bukti pembayaran');
    return `<button class="attachment-thumbnail" type="button" data-image-preview="${escapeHtml(safeUrl)}" data-image-alt="${escapeHtml(label)}" aria-label="Perbesar ${escapeHtml(label)}">
      <img src="${escapeHtml(safeUrl)}" alt="${escapeHtml(label)}" loading="lazy" decoding="async">
    </button>`;
  }

  function paymentPositionText(position, current = false) {
    const status = String(position?.status || '').toUpperCase();
    if (status === 'LUNAS') return current ? 'Posisi sekarang: Lunas' : 'Lunas';
    if (status === 'LEBIH_BAYAR') {
      const amount = formatCurrency(position?.overpayment_amount || 0);
      return current ? `Lebih bayar sekarang ${amount}` : `Lebih bayar ${amount}`;
    }
    const amount = formatCurrency(position?.remaining_amount || 0);
    return current ? `Sisa sekarang ${amount}` : `DP, sisa ${amount}`;
  }

  /** Caption posisi pembayaran: angka aktif tampil utama, sedangkan hasil awal tetap menjadi catatan audit. */
  function proofPaymentSummary(row) {
    const current = row.current_payment_position;
    if (String(row.status || '').toUpperCase() !== 'MATCHED' || !current) {
      const note = row.match_note || row.last_error || '';
      return note ? `<div class="cell-note">${escapeHtml(note)}</div>` : '';
    }

    const snapshot = row.matched_payment_snapshot;
    const currentLine = `<div class="payment-current-position">${escapeHtml(paymentPositionText(current, true))}</div>`;
    const auditLine = snapshot
      ? `<div class="cell-note">Saat dicocokkan: ${escapeHtml(paymentPositionText(snapshot))}.</div>`
      : (row.match_note ? `<div class="cell-note">${escapeHtml(row.match_note)}</div>` : '');
    const difference = Number(row.net_total_change || 0);
    const changeLine = Math.abs(difference) >= 0.5
      ? `<div class="payment-change-note">Total Nota berubah ${difference > 0 ? '+' : '-'}${escapeHtml(formatCurrency(Math.abs(difference)))} setelah pembayaran.</div>`
      : '';
    return currentLine + auditLine + changeLine;
  }

  function setNotice(message, isError = false) {
    const notice = document.getElementById('pageNotice');
    notice.textContent = message;
    notice.classList.toggle('is-error', isError);
  }

  function setSectionState(name, message, mode = 'loading') {
    const stateElement = document.getElementById(`${name}State`);
    const table = document.getElementById(`${name}TableWrap`) || document.getElementById(`${name.replace(/s$/, '')}List`);
    stateElement.textContent = message;
    stateElement.classList.toggle('is-error', mode === 'error');
    stateElement.hidden = mode === 'ready';
    table.hidden = mode !== 'ready';
    const pagination = document.getElementById(`${name}Pagination`);
    if (pagination && mode !== 'ready') pagination.hidden = true;
  }

  function filteredRows(section) {
    const sourceKey = section === 'proof' ? 'proofs' : section;
    const rows = state.snapshot[sourceKey] || [];
    if (state.sales === 'ALL') return rows;
    return rows.filter(row => salesKey(rowSalesName(section, row)) === state.sales);
  }

  function updateSectionPagination(section, total) {
    const wrapper = document.getElementById(`${section}Pagination`);
    const summary = document.getElementById(`${section}PaginationSummary`);
    const button = document.getElementById(`${section}MoreButton`);
    const visible = Math.min(state.visibleCounts[section], total);
    wrapper.hidden = total <= PAGE_SIZE;
    summary.textContent = `Menampilkan ${visible.toLocaleString('id-ID')} dari ${total.toLocaleString('id-ID')}`;
    const canShowMore = visible < total;
    button.textContent = canShowMore ? 'Lihat lainnya' : 'Tampilkan 5 terbaru';
    button.setAttribute('aria-expanded', canShowMore ? 'false' : 'true');
  }

  function renderCurrentTables() {
    renderTransactions(filteredRows('transactions'));
    renderProofs(filteredRows('proof'));
    renderLedger(filteredRows('ledger'));
  }

  function resetVisibleCounts() {
    state.visibleCounts = { transactions: PAGE_SIZE, proof: PAGE_SIZE, ledger: PAGE_SIZE };
  }

  function changeSectionPage(section) {
    const total = filteredRows(section).length;
    state.visibleCounts[section] = state.visibleCounts[section] < total ? total : PAGE_SIZE;
    renderCurrentTables();
  }

  /** Caption filter rekening: pilihan berasal dari listener dan data nyata agar tidak terkunci pada dua nama. */
  function renderSalesFilter(data) {
    const names = new Map();
    const remember = value => {
      const label = String(value || '').trim();
      const key = salesKey(label);
      if (key && !names.has(key)) names.set(key, label);
    };
    (data.listeners || []).forEach(row => remember(row.sales_name));
    (data.transactions || []).forEach(row => remember(row.listener_sales_name));
    (data.proofs || []).forEach(row => remember(row.target_sales_name));
    (data.ledger || []).forEach(row => remember(row.listener_sales_name));
    const select = document.getElementById('salesFilter');
    select.innerHTML = `<option value="ALL">Semua rekening</option>${[...names]
      .sort((left, right) => left[1].localeCompare(right[1], 'id-ID'))
      .map(([key, label]) => `<option value="${escapeHtml(key)}">${escapeHtml(label)}</option>`)
      .join('')}`;
    if (state.sales !== 'ALL' && !names.has(state.sales)) state.sales = 'ALL';
    select.value = state.sales;
  }

  async function apiFetch(path = '', options = {}) {
    const response = await fetch(API + path, {
      cache: 'no-store',
      ...options,
      headers: {
        Authorization: `Bearer ${token}`,
        'Content-Type': 'application/json',
        ...(options.headers || {}),
      },
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.error || `Server menjawab HTTP ${response.status}`);
    return body;
  }

  function renderSummary(data) {
    document.getElementById('countUnmatched').textContent = Number(data.summary?.unmatched || 0).toLocaleString('id-ID');
    document.getElementById('countAmbiguous').textContent = Number(data.summary?.ambiguous || 0).toLocaleString('id-ID');
    document.getElementById('countWaitingProof').textContent = Number(data.proof_summary?.waiting_bank || 0).toLocaleString('id-ID');
    document.getElementById('countMatched').textContent = Number(data.summary?.matched || 0).toLocaleString('id-ID');
    document.getElementById('matchWindow').textContent = Number(data.match_window_minutes || 30).toLocaleString('id-ID');
    document.querySelectorAll('[data-status]').forEach(button => {
      button.classList.toggle('is-active', button.dataset.status === state.status);
    });
  }

  /** Caption identitas: nomor utama dan Sales 1 dirender terpisah agar jabatan pemilik tidak tertukar. */
  function listenerIdentityFacts(row) {
    const identity = row.operational_identity;
    if (identity?.primary) {
      const primary = identity.primary;
      const secondary = identity.secondary;
      const primaryNote = primary.activity_note ? ` · ${escapeHtml(primary.activity_note)}` : '';
      const secondNumber = secondary
        ? `<div><dt>Nomor kedua</dt><dd>${escapeHtml(secondary.role)} · WA •••${escapeHtml(secondary.phone_hint)}</dd></div>`
        : '';
      return `<div><dt>Nomor utama</dt><dd>${escapeHtml(primary.role)} · WA •••${escapeHtml(primary.phone_hint)}${primaryNote}</dd></div>
        ${secondNumber}
        <div><dt>Pemetaan rekening</dt><dd>${escapeHtml(row.sales_label || row.sales_name)}</dd></div>`;
    }
    const phoneHint = row.phone_last3 ? ` · WA •••${escapeHtml(row.phone_last3)}` : '';
    return `<div><dt>Identitas WA</dt><dd>${escapeHtml(row.sales_label || row.sales_name)}${phoneHint}</dd></div>`;
  }

  function renderListeners(rows) {
    if (!rows.length) {
      setSectionState('listeners', 'Belum ada biodata rekening pada master WA Sales.', 'empty');
      return;
    }
    const isAdmin = permissions.includes('job_admin');
    const list = document.getElementById('listenerList');
    const markup = rows.map(row => {
      const bankAccount = row.bank_account_last4 ? `•••• ${escapeHtml(row.bank_account_last4)}` : 'Nomor rekening belum diisi';
      const stateLabel = row.enabled
        ? (row.last_seen_at ? 'Aktif' : 'Menunggu uji')
        : (row.configured ? 'Nonaktif' : 'Belum dipasang');
      const stateClass = row.enabled
        ? (row.last_seen_at ? 'is-enabled' : 'is-pending')
        : (row.configured ? 'is-disabled' : 'is-unconfigured');
      // Kontak HP tetap terlihat sebelum ada mutasi, dengan label sesuai sumber waktunya.
      const activityAt = row.last_transaction_at || row.last_seen_at;
      const activityLabel = row.last_transaction_at ? 'Transaksi terakhir' : 'Kontak terakhir';
      const hamzah = row.sales_identity_key === 'hamzahferdian';
      const rotateLabel = row.configured ? 'Ganti token' : 'Buat token';
      const listenerOwnerClass = ownerClass(row.sales_name);
      // Setiap menu membawa identitas rekeningnya sendiri, termasuk saat nama pemilik sama.
      const menuLabel = escapeHtml(`Setelan BRImo ${row.owner_name || row.sales_name} ${row.bank_account_last4 || ''}`.trim());
      const controls = isAdmin ? `<details class="listener-menu" name="listener-settings">
        <summary class="icon-control" aria-label="${menuLabel}" title="${menuLabel}">
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>
          </svg>
        </summary>
        <div class="listener-actions">
          ${hamzah ? `<p class="listener-install-note">Unduh ulang tanpa mengganti kunci. Cadangkan makro lain sebelum impor.</p>
          <button class="button button-download" type="button" data-listener-action="bundle">Unduh BRImo + DANA</button>
          <button class="button button-secondary" type="button" data-listener-action="renew-bundle">Terbitkan ulang paket</button>` : `
          <p class="listener-install-note">${row.configured ? 'Mengganti setelan atau token akan menonaktifkan token lama.' : 'Impor setelan di HP BRImo pemilik rekening ini.'}</p>
          <button class="button button-download" type="button" data-listener-action="download" data-listener-id="${Number(row.id)}" data-listener-configured="${row.configured ? 'true' : 'false'}" data-listener-name="${escapeHtml(row.sales_name)}">${row.configured ? 'Ganti & unduh setelan' : 'Unduh setelan MacroDroid'}</button>
          <button class="button button-secondary" type="button" data-listener-action="rotate" data-listener-id="${Number(row.id)}">${rotateLabel} manual</button>`}
          ${row.configured ? `<button class="button ${row.enabled ? 'button-danger-solid' : 'button-secondary'}" type="button" data-listener-action="toggle" data-listener-id="${Number(row.id)}" data-enabled="${row.enabled ? 'false' : 'true'}">${row.enabled ? 'Nonaktifkan' : 'Aktifkan'}</button>` : ''}
        </div>
      </details>` : '';
      return `<article class="listener-card ${listenerOwnerClass}">
        <div class="listener-card-heading">
          <div class="listener-card-identity">
            <span class="listener-card-chip" aria-hidden="true"></span>
            <div><p class="listener-device">${escapeHtml(row.device_label)}</p><h3>${escapeHtml(row.owner_name || row.sales_name)}</h3></div>
          </div>
          <span class="listener-state ${stateClass}">${stateLabel}</span>
          ${controls}
        </div>
        <dl class="listener-facts">
          <div><dt>Rekening</dt><dd>${escapeHtml(row.bank_name || 'Bank belum diisi')} ${bankAccount}</dd></div>
          <div><dt>Atas nama</dt><dd>${escapeHtml(row.bank_holder || 'Belum diisi')}</dd></div>
          ${listenerIdentityFacts(row)}
          ${activityAt ? `<div><dt>${activityLabel}</dt><dd>${escapeHtml(formatDate(activityAt))}</dd></div>` : ''}
        </dl>
      </article>`;
    }).join('');
    // Polling tanpa perubahan rekening tidak boleh menutup menu atau memindahkan fokus.
    if (state.listenerMarkup !== markup) {
      list.innerHTML = markup;
      state.listenerMarkup = markup;
    }
    setSectionState('listeners', '', 'ready');
  }

  function renderTransactions(rows) {
    state.transactionsById.clear();
    if (!rows.length) {
      setSectionState('transactions', 'Tidak ada mutasi pada filter ini. Ubah filter status atau tunggu webhook berikutnya.', 'empty');
      return;
    }
    const canAssign = permissions.includes('job_admin');
    const body = document.getElementById('transactionsBody');
    body.innerHTML = rows.slice(0, state.visibleCounts.transactions).map(row => {
      const id = Number(row.id);
      state.transactionsById.set(id, row);
      const fresh = state.seenTransactions.size > 0 && !state.seenTransactions.has(id);
      state.seenTransactions.add(id);
      const rowClass = [
        fresh ? 'is-fresh' : '',
        ownerRowClass('transactions', row),
        reconciliationRowClass(row.status),
      ].filter(Boolean).join(' ');
      const displayAmount = Number(row.display_amount ?? row.amount) || 0;
      // Caption: mutasi tanpa sumber Mitra yang jelas tetap bisa diperiksa dari baris yang sama.
      const reviewHint = canAssign && state.snapshot.mitraPartners.length
        ? 'Jika ini deposit Mitra, periksa sumber dana sebelum mencatatnya.'
        : 'Menunggu bukti WhatsApp dengan rekening sales dan nominal yang sama.';
      const mapping = row.matched_job_id
        ? `<div class="mapping"><strong>${escapeHtml(row.customer_name || 'Nama pelanggan tidak tersedia')}</strong><span>${escapeHtml(row.order_number || `Job #${row.matched_job_id}`)}${row.payment_sequence ? `, pembayaran ke-${Number(row.payment_sequence)}` : ''}</span></div>`
        : row.mitra_payment_id
          ? `<div class="mapping"><strong>${escapeHtml(row.mitra_name)}</strong><span>Deposit Mitra #${Number(row.mitra_payment_id)}</span>${row.match_note ? `<span>${escapeHtml(row.match_note)}</span>` : ''}</div>`
        : row.status === 'DELETED'
          ? `<div class="mapping"><strong>Masuk Trash</strong><span>${escapeHtml(row.match_note || row.parse_note || 'Dikeluarkan dari daftar rekonsiliasi tanpa dihapus permanen.')}</span></div>`
        : row.status === 'IGNORED'
          ? `<div class="mapping"><strong>Tidak masuk pencocokan</strong><span>${escapeHtml(row.parse_note || 'Notifikasi bukan dana masuk yang pasti.')}</span></div>`
          : `<div class="mapping"><strong>Belum ada pasangan</strong><span>${escapeHtml(row.match_note || reviewHint)}</span></div>`;
      const candidates = Array.isArray(row.manual_candidates) ? row.manual_candidates : [];
      const actions = canAssign && row.status === 'DELETED'
        ? `<button class="button button-secondary button-compact" type="button" data-bank-action="restore" data-bank-id="${id}">Pulihkan</button>`
        : (canAssign && candidates.length > 0
          ? `<button class="button button-primary button-compact" type="button" data-bank-action="choose" data-bank-id="${id}">Pilih job</button>`
          : (canAssign && state.snapshot.mitraPartners.length && row.source === 'brimo'
            && row.transaction_type === 'CR' && row.listener_id && displayAmount > 0
            && ['UNMATCHED', 'AMBIGUOUS'].includes(row.status)
              ? `<button class="button button-secondary button-compact bank-deposit-button" type="button" data-bank-action="mitra" data-bank-id="${id}">Catat deposit</button>`
              : '<span class="cell-note">Tidak ada aksi</span>'));
      return `<tr class="${rowClass}">
        <td data-label="Waktu bank" class="timestamp">${escapeHtml(formatDate(row.transaction_at))}</td>
        <td data-label="Nominal" class="money">${displayAmount > 0 ? escapeHtml(formatCurrency(displayAmount)) : 'Tidak dipakai'}</td>
        <td data-label="Rekening dan pembacaan"><div class="mapping"><strong class="account-owner-name">${escapeHtml(row.listener_sales_name || 'Listener lama')}</strong><span>${escapeHtml(row.bank_name || 'Bank')} ${row.bank_account_last4 ? `•••• ${escapeHtml(row.bank_account_last4)}` : ''} · ${escapeHtml(parseMethodLabels[row.parse_method] || row.parse_method || 'Tidak diketahui')}</span></div></td>
        <td data-label="Status">${statusChip(row.status)}</td>
        <td data-label="Nota atau Mitra">${mapping}</td>
        <td data-label="Notifikasi mentah"><details class="raw-notification"><summary>Lihat teks asli</summary><p>${escapeHtml(compactRawNotification(row.raw_text))}</p></details></td>
        <td data-label="Aksi">${actions}</td>
      </tr>`;
    }).join('');
    setSectionState('transactions', '', 'ready');
    updateSectionPagination('transactions', rows.length);
  }

  function maskPhone(phone) {
    const value = String(phone || '');
    return value.length > 4 ? `••••${value.slice(-4)}` : 'Tidak tersedia';
  }

  function renderProofs(rows) {
    state.proofsById.clear();
    if (!rows.length) {
      setSectionState('proof', 'Belum ada bukti WhatsApp yang lolos filter job aktif.', 'empty');
      return;
    }
    const canManageProofs = permissions.includes('job_admin');
    const body = document.getElementById('proofBody');
    body.innerHTML = rows.slice(0, state.visibleCounts.proof).map(row => {
      const id = Number(row.id);
      state.proofsById.set(id, row);
      const fresh = state.seenProofs.size > 0 && !state.seenProofs.has(id);
      state.seenProofs.add(id);
      const rowClass = [
        fresh ? 'is-fresh' : '',
        ownerRowClass('proof', row),
        reconciliationRowClass(row.status),
      ].filter(Boolean).join(' ');
      const reference = row.order_number || row.quote_number || (row.target_id ? `${row.target_type} #${row.target_id}` : 'Belum ditentukan');
      const customer = row.customer_name || row.quote_customer_name || row.match_note || row.last_error || 'Kandidat belum tersedia';
      const ownerNote = row.target_sales_name ? `<div class="cell-note">Rekening <span class="account-owner-name">${escapeHtml(row.target_sales_name)}</span></div>` : '';
      const attachment = imageThumbnail(row.attachment_url, `Bukti WhatsApp ${reference}`)
        || '<span class="cell-note">Pesan tanpa gambar</span>';
      const matchTimeLabel = row.match_time_source === 'OCR'
        ? 'Waktu transaksi dari bukti'
        : 'Waktu pesan WhatsApp';
      const canDismiss = canManageProofs && row.status !== 'MATCHED';
      const deliveryCount = Math.max(1, Number(row.delivery_count) || 1);
      const deliveryNote = deliveryCount > 1 ? `<div class="delivery-count">Dikirim ${deliveryCount}x</div>` : '';
      const actions = canDismiss
        ? `<div class="proof-actions">
            <button class="button button-danger button-compact" type="button" data-proof-action="delete" data-proof-id="${id}">Hapus…</button>
          </div>`
        : '<span class="cell-note">Tidak ada aksi</span>';
      return `<tr class="${rowClass}">
        <td data-label="Waktu acuan" class="timestamp">${escapeHtml(formatDate(row.match_at || row.message_at))}<div class="cell-note">${matchTimeLabel}</div></td>
        <td data-label="Pengirim">${escapeHtml(maskPhone(row.sender_phone))}<div class="cell-note">${escapeHtml(row.provider)}</div>${ownerNote}${deliveryNote}</td>
        <td data-label="Nominal OCR" class="money">${row.ocr_amount ? escapeHtml(formatCurrency(row.ocr_amount)) : 'Belum terbaca'}</td>
        <td data-label="Kandidat"><div class="mapping"><strong>${escapeHtml(reference)}</strong><span>${escapeHtml(customer)}</span></div></td>
        <td data-label="Status">${statusChip(row.status)}${proofPaymentSummary(row)}</td>
        <td data-label="Lampiran">${attachment}</td>
        <td data-label="Aksi">${actions}</td>
      </tr>`;
    }).join('');
    setSectionState('proof', '', 'ready');
    updateSectionPagination('proof', rows.length);
  }

  /** Caption dialog kandidat: pemilihan dimulai dari mutasi BRImo yang sah dan tetap membawa bukti sumbernya. */
  function openBankChooser(bankId) {
    const bank = state.transactionsById.get(bankId);
    if (!bank) {
      setNotice('Mutasi tidak lagi tersedia pada snapshot ini.', true);
      return;
    }
    const candidates = Array.isArray(bank.manual_candidates) ? bank.manual_candidates : [];
    if (!candidates.length) {
      setNotice('Mutasi ini tidak memiliki kandidat job yang dapat dipilih.', true);
      return;
    }
    state.activeBankId = bankId;
    // RRN diambil dari aplikasi merchant, bukan dari nominal pada pemberitahuan.
    const dana = bank.source === 'dana';
    document.getElementById('danaVerify').hidden = !dana;
    const rrn = document.getElementById('danaRrn');
    rrn.required = dana;
    rrn.value = '';
    rrn.disabled = !dana;
    document.getElementById('proofDialogContext').textContent = `${formatCurrency(bank.amount)} masuk ke ${bank.source === 'dana' ? 'DANA Bisnis' : 'rekening'} ${bank.listener_sales_name || 'sales'}`;
    document.getElementById('proofChoiceList').innerHTML = candidates.map((candidate, index) => {
      const type = String(candidate.target_type || '').toUpperCase();
      const targetId = Number(candidate.id || 0);
      const proofId = Number(candidate.proof_id || 0);
      const status = statusLabels[String(candidate.status || '').toUpperCase()]
        || String(candidate.status || 'Job aktif').replaceAll('_', ' ');
      return `<label class="proof-choice">
        <input type="radio" name="proof_target" value="${escapeHtml(`${proofId}:${type}:${targetId}`)}" data-remaining="${Number(candidate.remaining_amount) || 0}" ${index === 0 ? 'checked' : ''}>
        <span><strong>${escapeHtml(candidate.reference || `${type} #${targetId}`)}</strong>
        <small>${escapeHtml(candidate.customer_name || 'Nama pelanggan tidak tersedia')} · ${escapeHtml(status)} · sisa ${escapeHtml(formatCurrency(candidate.remaining_amount))} · bukti dari ${escapeHtml(maskPhone(candidate.proof_sender_phone))}</small></span>
      </label>`;
    }).join('');
    document.getElementById('proofChoiceError').textContent = '';
    updateOverpaymentConfirmation();
    document.getElementById('confirmProofChoiceButton').disabled = false;
    document.getElementById('proofDialog').showModal();
  }

  /** Caption konfirmasi: setiap perubahan kandidat membatalkan persetujuan mencatat kelebihan pada pilihan sebelumnya. */
  function updateOverpaymentConfirmation() {
    const bank = state.transactionsById.get(state.activeBankId);
    const selected = document.querySelector('#proofChoiceList input:checked');
    const extra = bank && selected ? Number(bank.amount) - Number(selected.dataset.remaining) : 0;
    const checkbox = document.getElementById('confirmOverpayment');
    checkbox.checked = false;
    checkbox.required = extra > 0;
    document.getElementById('overpaymentConfirmation').hidden = extra <= 0;
    document.getElementById('overpaymentExplanation').textContent = extra > 0
      ? `Saya sudah memastikan seluruh transfer untuk nota ini. Catat ${formatCurrency(extra)} sebagai lebih bayar.`
      : '';
  }

  /** Caption pilihan admin: server memvalidasi ulang kandidat dan mutasi sebelum menyentuh ledger. */
  async function submitBankChoice(event) {
    event.preventDefault();
    const dialog = document.getElementById('proofDialog');
    const selected = dialog.querySelector('input[name="proof_target"]:checked');
    if (!selected || !state.activeBankId) {
      setNotice('Pilih satu job sebelum melanjutkan.', true);
      return;
    }
    const [proofIdText, targetType, targetIdText] = selected.value.split(':');
    const button = document.getElementById('confirmProofChoiceButton');
    const errorText = document.getElementById('proofChoiceError');
    button.disabled = true;
    errorText.textContent = '';
    try {
      const response = await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({
          action: 'assign_bank_target',
          dana_rrn: document.getElementById('danaRrn').value || '',
          bank_id: state.activeBankId,
          proof_id: Number(proofIdText),
          target_type: targetType,
          target_id: Number(targetIdText),
          confirm_overpayment: document.getElementById('confirmOverpayment').checked,
        }),
      });
      dialog.close();
      state.activeBankId = null;
      const matched = response.result?.status === 'MATCHED';
      setNotice(matched
        ? 'Pembayaran berhasil dicocokkan dan masuk ledger.'
        : 'Pilihan belum dapat disahkan. Muat ulang data lalu periksa kembali.');
      await loadData({ quiet: true });
    } catch (error) {
      errorText.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  /** Caption pilihan Mitra: tampilkan notifikasi asli agar admin dapat memeriksa pihak yang mentransfer. */
  function openMitraDepositDialog(bankId) {
    const bank = state.transactionsById.get(bankId);
    if (!bank || !state.snapshot.mitraPartners.length) {
      setNotice('Mutasi atau daftar Mitra berubah. Muat ulang data lalu periksa kembali.', true);
      return;
    }
    state.activeMitraBankId = bankId;
    document.getElementById('mitraDepositContext').textContent =
      `${formatCurrency(bank.amount)} masuk ${formatDate(bank.transaction_at)} ke rekening ${bank.listener_sales_name || 'BRI'}.`;
    document.getElementById('mitraDepositSource').textContent = compactRawNotification(bank.raw_text);
    document.getElementById('mitraDepositPartner').replaceChildren(
      new Option('Pilih Mitra', ''),
      ...state.snapshot.mitraPartners.map(partner => new Option(partner.name, partner.id))
    );
    document.getElementById('mitraDepositConfirmed').checked = false;
    document.getElementById('mitraDepositError').textContent = '';
    document.getElementById('mitraDepositDialog').showModal();
  }

  /** Caption simpan: server memakai nominal asli bank dan mengembalikan ID pembayaran Mitra. */
  async function submitMitraDeposit(event) {
    event.preventDefault();
    const bankId = state.activeMitraBankId;
    if (!bankId) return;
    const dialog = document.getElementById('mitraDepositDialog');
    const button = document.getElementById('saveMitraDepositButton');
    const errorText = document.getElementById('mitraDepositError');
    button.disabled = true;
    button.textContent = 'Mencatat deposit…';
    errorText.textContent = '';
    try {
      const response = await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({
          action: 'assign_mitra_deposit',
          bank_id: bankId,
          mitra_user_id: Number(document.getElementById('mitraDepositPartner').value),
          confirmed_source: document.getElementById('mitraDepositConfirmed').checked,
        }),
      });
      dialog.close();
      setNotice(`Deposit ${response.result.mitra_name} tercatat sebagai pembayaran #${response.result.mitra_payment_id}.`);
      await loadData({ quiet: true });
    } catch (error) {
      errorText.textContent = error.message;
    } finally {
      button.disabled = false;
      button.textContent = 'Catat deposit';
    }
  }

  /** Caption pemulihan mutasi: baris kembali sebagai arsip diabaikan dan tetap tidak dapat membentuk pembayaran. */
  async function restoreBankTransaction(bankId, button) {
    button.disabled = true;
    setNotice('Memulihkan mutasi dari Trash.');
    try {
      await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({ action: 'restore_bank_transaction', bank_id: bankId }),
      });
      setNotice('Mutasi dipulihkan sebagai arsip diabaikan dan tetap tidak masuk pencocokan pelanggan.');
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    } finally {
      button.disabled = false;
    }
  }

  /** Caption pilihan hapus: operator harus membedakan penyembunyian audit dari pemusnahan database. */
  function openDeleteProofDialog(proofId) {
    const proof = state.proofsById.get(proofId);
    if (!proof) {
      setNotice('Bukti tidak lagi tersedia pada snapshot ini.', true);
      return;
    }
    state.activeDeleteProofId = proofId;
    document.getElementById('deleteProofContext').textContent = `${formatCurrency(proof.ocr_amount)} dari ${maskPhone(proof.sender_phone)}`;
    document.getElementById('deleteProofDialog').showModal();
  }

  async function deleteProof(mode) {
    const proofId = state.activeDeleteProofId;
    if (!proofId) return;
    const permanent = mode === 'permanent';
    if (permanent && !window.confirm('Hapus permanen dari database dan penyimpanan? Tindakan ini tidak dapat dibatalkan dari Dashboard.')) return;
    const softButton = document.getElementById('softDeleteProofButton');
    const permanentButton = document.getElementById('permanentDeleteProofButton');
    softButton.disabled = true;
    permanentButton.disabled = true;
    setNotice(permanent ? 'Menghapus bukti secara permanen.' : 'Menyembunyikan bukti dari tampilan.');
    try {
      await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({
          action: permanent ? 'delete_proof_permanently' : 'dismiss_proof',
          proof_id: proofId,
        }),
      });
      document.getElementById('deleteProofDialog').close();
      setNotice(permanent
        ? 'Bukti telah dihapus permanen dari database dan penyimpanan.'
        : 'Bukti disembunyikan dari UI dengan label Deleted. Data tetap tersimpan.');
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    } finally {
      softButton.disabled = false;
      permanentButton.disabled = false;
    }
  }

  function renderLedger(rows) {
    if (!rows.length) {
      setSectionState('ledger', 'Belum ada pembayaran yang terbentuk dari pasangan mutasi dan WhatsApp.', 'empty');
      return;
    }
    const body = document.getElementById('ledgerBody');
    body.innerHTML = rows.slice(0, state.visibleCounts.ledger).map(row => {
      const sequence = Math.max(1, Number(row.payment_sequence) || 1);
      const settlementStatus = String(row.settlement_status || 'DP').toUpperCase();
      const paymentLabel = settlementStatus === 'LUNAS'
        ? 'Pelunasan'
        : (settlementStatus === 'LEBIH_BAYAR'
          ? 'Lebih bayar'
          : (sequence === 1 ? 'DP ke-1' : `DP/pembayaran ke-${sequence}`));
      const positionNote = settlementStatus === 'LEBIH_BAYAR'
        ? `Saldo lebih ${formatCurrency(row.overpayment_amount)}`
        : (settlementStatus === 'LUNAS'
          ? 'Tagihan telah lunas'
          : `Sisa tagihan ${formatCurrency(row.remaining_amount)}`);
      const ownerNote = row.listener_sales_name ? ` · rekening <span class="account-owner-name">${escapeHtml(row.listener_sales_name)}</span>` : '';
      const proof = imageThumbnail(row.proof_url, `Bukti transfer ${row.order_number || ''}`)
        || '<span class="cell-note">Lampiran tidak tersedia</span>';
      return `<tr class="${[ownerRowClass('ledger', row), 'state-matched'].filter(Boolean).join(' ')}">
        <td data-label="Tercatat" class="timestamp">${escapeHtml(formatDate(row.created_at))}</td>
        <td data-label="Nota"><div class="ledger-job"><strong>${escapeHtml(row.customer_name)}</strong><span>${escapeHtml(row.order_number)} · ${escapeHtml(row.job_status)}${ownerNote}</span></div></td>
        <td data-label="Pembayaran"><strong>${escapeHtml(paymentLabel)}</strong><div class="cell-note">Pembayaran ke-${sequence} · Mutasi #${Number(row.transaction_id)}</div></td>
        <td data-label="Nominal" class="money">${escapeHtml(formatCurrency(row.amount))}</td>
        <td data-label="Posisi tagihan">${statusChip(settlementStatus)}<div class="cell-note">${escapeHtml(positionNote)}</div></td>
        <td data-label="Bukti transfer">${proof}</td>
      </tr>`;
    }).join('');
    setSectionState('ledger', '', 'ready');
    updateSectionPagination('ledger', rows.length);
  }

  /** Caption pratinjau: dialog memperbesar bukti tanpa memindahkan operator dari halaman rekonsiliasi. */
  function openImagePreview(button) {
    const source = safeMediaUrl(button.dataset.imagePreview);
    if (!source) {
      setNotice('Alamat gambar bukti tidak valid.', true);
      return;
    }
    const alt = button.dataset.imageAlt || 'Bukti pembayaran';
    const image = document.getElementById('imagePreview');
    image.src = source;
    image.alt = alt;
    document.getElementById('imageOriginalLink').href = source;
    document.getElementById('imagePreviewHeading').textContent = alt;
    document.getElementById('imagePreviewDialog').showModal();
  }

  /** Caption single-flight: refresh otomatis dan klik manual tidak membuat request dashboard ganda. */
  function loadData({ quiet = false } = {}) {
    if (state.loadPromise) {
      if (state.loadingStatus !== state.status) state.reloadQueued = true;
      return state.loadPromise;
    }
    // Pisahkan gangguan koneksi dari hasil tindakan admin yang masih perlu dibaca.
    const refreshNotice = document.getElementById('refreshNotice');
    const requestedStatus = state.status;
    state.loadingStatus = requestedStatus;
    if (!quiet) {
      setNotice('Memuat data…');
      setSectionState('transactions', 'Memuat mutasi…');
      setSectionState('proof', 'Memuat bukti WhatsApp…');
      setSectionState('ledger', 'Memuat ledger pembayaran…');
    }
    const refreshButton = document.getElementById('refreshButton');
    refreshButton.disabled = true;
    state.loadPromise = apiFetch(`?status=${encodeURIComponent(requestedStatus)}&limit=200`)
      .then(response => {
        if (requestedStatus !== state.status) return;
        // Respons rusak tidak boleh mengosongkan daftar terakhir seolah pemuatan berhasil.
        if (!Array.isArray(response?.data?.transactions)) throw new Error('Data mutasi tidak lengkap.');
        const data = response.data;
        state.snapshot = {
          transactions: Array.isArray(data.transactions) ? data.transactions : [],
          proofs: Array.isArray(data.proofs) ? data.proofs : [],
          ledger: Array.isArray(data.ledger) ? data.ledger : [],
          mitraPartners: Array.isArray(data.mitra_partners) ? data.mitra_partners : [],
        };
        const device = document.getElementById('danaDevice');
        device.hidden = !data.dana_device;
        if (data.dana_device) {
          const {ping,recent,notification,review} = data.dana_device;
          const reviewButton = document.getElementById('danaReview');
          reviewButton.dataset.pending = review ? '1' : '0';
          reviewButton.textContent = review ? 'Sudah login dan cek riwayat' : 'Tandai DANA logout';
          document.getElementById('danaReminder').textContent = review ? 'DANA ditandai logout. Periksa transaksi yang terlewat sebelum menutup peringatan.' : '';
          const signal = document.getElementById('danaPing');
          signal.textContent = !ping ? 'Belum ada sinyal MacroDroid.' :
            (recent ? 'MacroDroid terhubung' : 'Sinyal HP terputus lebih dari 15 menit') + ' · Terakhir ' + formatDate(ping);
          signal.setAttribute('role', recent ? 'status' : 'alert');
          document.getElementById('danaLast').textContent = 'Notifikasi pembayaran terakhir · ' + (notification ? formatDate(notification) : 'Belum ada');
        }
        renderSummary(data);
        renderListeners(Array.isArray(data.listeners) ? data.listeners : []);
        renderSalesFilter(data);
        renderCurrentTables();
        // Caption: refresh latar mempertahankan konfirmasi tindakan, termasuk nomor deposit yang baru dicatat.
        refreshNotice.textContent = '';
        if (!quiet) setNotice('');
      })
      .catch(error => {
        if (requestedStatus !== state.status) return;
        refreshNotice.textContent = quiet
          ? 'Pembaruan otomatis gagal. Data mungkin belum terkini. Coba muat ulang.'
          : `Gagal memuat data. ${error.message}`;
        if (!quiet) {
          setNotice('');
          setSectionState('transactions', `Mutasi gagal dimuat: ${error.message}`, 'error');
          setSectionState('listeners', `Perangkat BRImo gagal dimuat: ${error.message}`, 'error');
          setSectionState('proof', `Bukti WhatsApp gagal dimuat: ${error.message}`, 'error');
          setSectionState('ledger', `Ledger gagal dimuat: ${error.message}`, 'error');
        }
      })
      .finally(() => {
        const shouldReload = state.reloadQueued || requestedStatus !== state.status;
        state.reloadQueued = false;
        state.loadingStatus = null;
        state.loadPromise = null;
        refreshButton.disabled = false;
        if (shouldReload) loadData();
      });
    return state.loadPromise;
  }

  async function reconcilePending() {
    const button = document.getElementById('reconcileButton');
    button.disabled = true;
    setNotice('Menjalankan ulang pencocokan untuk antrean yang masih menunggu.');
    try {
      const response = await apiFetch('', { method: 'POST', body: JSON.stringify({ action: 'reconcile', limit: 100 }) });
      const checked = Number(response.result?.checked || 0);
      const matched = Number(response.result?.matched || 0);
      const designChecked = Number(response.result?.design_dispatch_checked || 0);
      const designAccepted = Number(response.result?.design_dispatch_accepted || 0);
      // Caption troubleshooting: percobaan ulang draft ditampilkan terpisah agar tidak disangka pembayaran baru.
      const designResult = designChecked > 0
        ? ` ${designChecked.toLocaleString('id-ID')} kiriman desain dicoba ulang, ${designAccepted.toLocaleString('id-ID')} diterima atau masuk buffer.`
        : '';
      setNotice(`${checked.toLocaleString('id-ID')} baris diperiksa, ${matched.toLocaleString('id-ID')} pasangan baru ditemukan.${designResult}`);
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    } finally {
      button.disabled = false;
    }
  }

  async function rotateListenerToken(listenerId) {
    if (!window.confirm('Token lama pada HP ini akan langsung tidak berlaku. Lanjutkan?')) return;
    setNotice('Membuat token baru untuk perangkat BRImo.');
    try {
      const response = await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({ action: 'rotate_listener_token', listener_id: listenerId }),
      });
      const token = String(response.result?.token || '');
      if (!token) throw new Error('Server tidak mengembalikan token perangkat.');
      document.getElementById('listenerToken').textContent = token;
      document.getElementById('tokenDialog').showModal();
      setNotice('Token baru dibuat. Salin ke MacroDroid sebelum menutup dialog.');
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    }
  }

  /** Caption pemasangan: file biner langsung disimpan tanpa menaruh token mentah di localStorage atau DOM. */
  async function downloadListenerMacro(listenerId, configured, salesName, button) {
    if (configured && !window.confirm('Setelan lama akan langsung tidak berlaku. Unduh penggantinya sekarang?')) return;
    return downloadMacro({ action: 'download_listener_macro', listener_id: listenerId }, salesName, button);
  }

  /** Unduh ulang paket Hamzah mempertahankan kunci kecuali admin memilih terbitkan ulang. */
  async function downloadMacro(payload, salesName, button) {
    const dana = ['download_dana_macro','renew_hamzah_macro'].includes(payload.action);
    button.disabled = true;
    setNotice(`Menyiapkan setelan MacroDroid untuk ${salesName || 'rekening ini'}.`);
    try {
      const response = await fetch(API, {
        method: 'POST',
        cache: 'no-store',
        headers: {
          Authorization: `Bearer ${token}`,
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(payload),
      });
      if (!response.ok) {
        const errorBody = await response.json().catch(() => ({}));
        throw new Error(errorBody.error || `Server menjawab HTTP ${response.status}`);
      }
      if (dana && !response.headers.get('Content-Type')?.includes('application/octet-stream')) {
        throw new Error('Paket BRImo dan DANA tidak tersedia. Muat ulang halaman dan coba lagi.');
      }
      const blob = await response.blob();
      if (!blob.size) throw new Error('Server mengirim file MacroDroid kosong.');
      const disposition = response.headers.get('Content-Disposition') || '';
      const filenameMatch = disposition.match(/filename="?([^";]+)"?/i);
      const filename = filenameMatch?.[1] || (dana ? 'Hamzah-Ferdian-BRImo-DANA.mdr' : `MacroDroid_BRImo_${salesName || payload.listener_id}.mdr`);
      const objectUrl = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = filename;
      link.hidden = true;
      document.body.appendChild(link);
      link.click();
      link.remove();
      if (dana) window.setTimeout(() => window.URL.revokeObjectURL(objectUrl), 30000);
      else window.URL.revokeObjectURL(objectUrl);
      if (dana) {
        setNotice('Cadangkan makro lain, lalu impor satu file BRImo dan DANA di HP Hamzah.');
        return;
      }
      setNotice(`${filename} sudah diunduh. Impor file ini hanya pada HP BRImo ${salesName || 'yang dipilih'}.`);
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    } finally {
      button.disabled = false;
    }
  }

  async function toggleListener(listenerId, enabled) {
    setNotice(enabled ? 'Mengaktifkan perangkat BRImo.' : 'Menonaktifkan perangkat BRImo.');
    try {
      await apiFetch('', {
        method: 'POST',
        body: JSON.stringify({ action: 'set_listener_enabled', listener_id: listenerId, enabled }),
      });
      setNotice(enabled ? 'Perangkat BRImo aktif.' : 'Perangkat BRImo nonaktif. Histori tetap tersimpan.');
      await loadData({ quiet: true });
    } catch (error) {
      setNotice(error.message, true);
    }
  }

  async function copyListenerToken() {
    const tokenElement = document.getElementById('listenerToken');
    const tokenValue = tokenElement.textContent;
    if (!tokenValue) return;
    try {
      await navigator.clipboard.writeText(tokenValue);
      setNotice('Token sudah disalin. Lanjutkan ke MacroDroid pada HP yang sesuai.');
      document.getElementById('copyTokenButton').textContent = 'Sudah disalin';
    } catch (error) {
      tokenElement.focus();
      setNotice('Salin manual token yang sedang ditampilkan.', true);
    }
  }

  const themeModes = ['auto', 'light', 'dark'];
  function applyTheme(mode) {
    const hour = new Date().getHours();
    const light = mode === 'light' || (mode === 'auto' && hour >= 6 && hour < 18);
    document.documentElement.classList.toggle('light', light);
    const labels = { auto: 'Tema Auto', light: 'Tema Terang', dark: 'Tema Gelap' };
    const button = document.getElementById('themeButton');
    button.dataset.theme = mode;
    const next = themeModes[(themeModes.indexOf(mode) + 1) % themeModes.length];
    button.title = `${labels[mode]}. Ubah ke ${labels[next]}.`;
    button.setAttribute('aria-label', button.title);
  }

  function cycleTheme() {
    const current = themeModes.includes(localStorage.getItem('job_theme')) ? localStorage.getItem('job_theme') : 'auto';
    const next = themeModes[(themeModes.indexOf(current) + 1) % themeModes.length];
    localStorage.setItem('job_theme', next);
    applyTheme(next);
  }

  /** Caption realtime: event beruntun digabung agar satu webhook tidak memicu request dashboard ganda. */
  function scheduleRealtimeRefresh() {
    if (state.realtimeTimer || document.hidden) return;
    state.realtimeTimer = window.setTimeout(() => {
      state.realtimeTimer = null;
      loadData({ quiet: true });
    }, 250);
  }

  /** Caption koneksi: SSE memberi pembaruan cepat, sedangkan polling tetap menjadi fallback saat putus. */
  function connectRealtime() {
    if (!window.EventSource || state.eventSource) return;
    const source = new window.EventSource(`/sse/stream?token=${encodeURIComponent(token)}`);
    source.addEventListener('payment_reconciliation_changed', scheduleRealtimeRefresh);
    state.eventSource = source;
  }

  function bindEvents() {
    // Pengingat sesi tetap tampil hingga admin selesai memeriksa riwayat.
    document.getElementById('danaDownload')?.addEventListener('click', event => {
      downloadMacro({ action: 'download_dana_macro' }, 'DANA Hamzah Ferdian', event.currentTarget);
    });
    document.getElementById('danaReview').addEventListener('click', async event => {
      const button = event.currentTarget;
      button.disabled = true;
      try {
        await apiFetch('', {method:'POST',body:JSON.stringify({action:'dana_review',needed:button.dataset.pending !== '1'})});
        await loadData({quiet:true});
      } catch (error) { setNotice(error.message,true); }
      finally { button.disabled = false; }
    });
    // Input dari riwayat tetap menunggu konfirmasi, sama seperti notifikasi.
    document.getElementById('danaHistory').addEventListener('submit', async event => {
      event.preventDefault();
      const form = event.currentTarget;
      const button = form.querySelector('button');
      const result = document.getElementById('danaResult');
      button.disabled = true;
      try {
        const fields = Object.fromEntries(new FormData(form));
        const reply = await apiFetch('', {method:'POST',body:JSON.stringify({action:'dana_history',...fields})});
        result.textContent = reply.result.duplicate ? 'RRN sudah tercatat.' : 'Tersimpan di Perlu diperiksa. Cocokkan dengan bukti WhatsApp.';
        form.reset();
        await loadData({quiet:true});
      } catch (error) { result.textContent = error.message; }
      finally { button.disabled = false; }
    });
    document.getElementById('themeButton').addEventListener('click', cycleTheme);
    document.getElementById('refreshButton').addEventListener('click', () => loadData());
    // Tutup menu saat fokus berpindah, tetapi kembalikan fokus setelah Escape atau pemilihan aksi.
    const admin = document.getElementById('adminActions');
    const closeAdmin = () => {
      admin.open = false;
      document.getElementById('adminToggle').focus();
    };
    admin.addEventListener('keydown', event => {
      if (admin.open && event.key === 'Escape') closeAdmin();
    });
    document.addEventListener('click', event => {
      if (admin.open && !admin.contains(event.target)) admin.open = false;
      document.querySelectorAll('.listener-menu[open]').forEach(menu => {
        if (!menu.contains(event.target)) menu.open = false;
      });
    });
    document.addEventListener('focusin', event => {
      if (admin.open && !admin.contains(event.target)) admin.open = false;
    });
    document.getElementById('reconcileButton').addEventListener('click', () => {
      closeAdmin();
      return reconcilePending();
    });
    // Delegasi tetap berlaku saat server memperbarui daftar perangkat.
    const listeners = document.getElementById('listenerList');
    const closeListenerMenu = menu => {
      menu.open = false;
      menu.querySelector('summary').focus({ preventScroll: true });
    };
    listeners.addEventListener('keydown', event => {
      const menu = event.target.closest('.listener-menu[open]');
      if (menu && event.key === 'Escape') closeListenerMenu(menu);
    });
    listeners.addEventListener('click', event => {
      const button = event.target.closest('[data-listener-action]');
      if (!button) return;
      closeListenerMenu(button.closest('.listener-menu'));
      const listenerId = Number(button.dataset.listenerId || 0);
      if (button.dataset.listenerAction === 'bundle') {
        downloadMacro({action:'download_dana_macro'}, 'Hamzah Ferdian', button);
      }
      if (button.dataset.listenerAction === 'renew-bundle' &&
          window.confirm('Kunci BRImo dan suara Hamzah yang lama akan berhenti berfungsi. Terbitkan paket baru?')) {
        downloadMacro({action:'renew_hamzah_macro'}, 'Hamzah Ferdian', button);
      }
      if (button.dataset.listenerAction === 'download') {
        downloadListenerMacro(
          listenerId,
          button.dataset.listenerConfigured === 'true',
          button.dataset.listenerName || '',
          button
        );
      }
      if (button.dataset.listenerAction === 'rotate') rotateListenerToken(listenerId);
      if (button.dataset.listenerAction === 'toggle') toggleListener(listenerId, button.dataset.enabled === 'true');
    });
    document.getElementById('transactionsBody').addEventListener('click', event => {
      const button = event.target.closest('[data-bank-action]');
      if (!button) return;
      const bankId = Number(button.dataset.bankId || 0);
      if (button.dataset.bankAction === 'choose') openBankChooser(bankId);
      if (button.dataset.bankAction === 'mitra') openMitraDepositDialog(bankId);
      if (button.dataset.bankAction === 'restore') restoreBankTransaction(bankId, button);
    });
    document.getElementById('proofBody').addEventListener('click', event => {
      const preview = event.target.closest('[data-image-preview]');
      if (preview?.dataset.imagePreview) {
        openImagePreview(preview);
        return;
      }
      const button = event.target.closest('[data-proof-action]');
      if (!button) return;
      const proofId = Number(button.dataset.proofId || 0);
      if (button.dataset.proofAction === 'delete') openDeleteProofDialog(proofId);
    });
    document.getElementById('ledgerBody').addEventListener('click', event => {
      const preview = event.target.closest('[data-image-preview]');
      if (preview?.dataset.imagePreview) openImagePreview(preview);
    });
    ['transactions', 'proof', 'ledger'].forEach(section => {
      document.getElementById(`${section}MoreButton`).addEventListener('click', () => changeSectionPage(section));
    });
    document.getElementById('proofChoiceForm').addEventListener('submit', submitBankChoice);
    document.getElementById('proofChoiceList').addEventListener('change', updateOverpaymentConfirmation);
    document.getElementById('mitraDepositForm').addEventListener('submit', submitMitraDeposit);
    const mitraDepositDialog = document.getElementById('mitraDepositDialog');
    mitraDepositDialog.addEventListener('close', () => { state.activeMitraBankId = null; });
    document.getElementById('cancelMitraDepositButton').addEventListener('click', () => mitraDepositDialog.close());
    // Caption status dialog: Escape dan tombol Batal sama-sama membersihkan pilihan aktif.
    document.getElementById('proofDialog').addEventListener('close', () => {
      state.activeBankId = null;
    });
    document.getElementById('cancelProofChoiceButton').addEventListener('click', () => {
      document.getElementById('proofDialog').close();
    });
    document.getElementById('deleteProofDialog').addEventListener('close', () => {
      state.activeDeleteProofId = null;
    });
    document.getElementById('cancelDeleteProofButton').addEventListener('click', () => {
      document.getElementById('deleteProofDialog').close();
    });
    document.getElementById('softDeleteProofButton').addEventListener('click', () => deleteProof('soft'));
    document.getElementById('permanentDeleteProofButton').addEventListener('click', () => deleteProof('permanent'));
    document.getElementById('copyTokenButton').addEventListener('click', copyListenerToken);
    document.getElementById('tokenDialog').addEventListener('close', () => {
      document.getElementById('listenerToken').textContent = '';
      document.getElementById('copyTokenButton').textContent = 'Salin token';
    });
    document.getElementById('closeImagePreviewButton').addEventListener('click', () => {
      document.getElementById('imagePreviewDialog').close();
    });
    document.getElementById('imagePreviewDialog').addEventListener('close', () => {
      document.getElementById('imagePreview').src = '';
      document.getElementById('imageOriginalLink').href = '#';
    });
    document.getElementById('imagePreview').addEventListener('error', () => {
      setNotice('Gambar bukti gagal dimuat. Gunakan tautan gambar asli.', true);
    });
    document.getElementById('salesFilter').addEventListener('change', event => {
      state.sales = event.target.value;
      resetVisibleCounts();
      renderCurrentTables();
    });
    document.getElementById('statusFilter').addEventListener('change', event => {
      state.status = event.target.value;
      resetVisibleCounts();
      loadData();
    });
    document.querySelectorAll('[data-status]').forEach(button => button.addEventListener('click', () => {
      state.status = button.dataset.status || 'ALL';
      document.getElementById('statusFilter').value = state.status;
      resetVisibleCounts();
      loadData();
    }));
    document.querySelector('[data-proof-focus]').addEventListener('click', () => {
      document.getElementById('proofSection').scrollIntoView({ behavior: 'smooth', block: 'start' });
      document.getElementById('proofHeading').setAttribute('tabindex', '-1');
      document.getElementById('proofHeading').focus({ preventScroll: true });
    });
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) loadData({ quiet: true });
    });
  }

  function initialize() {
    bindEvents();
    const theme = themeModes.includes(localStorage.getItem('job_theme')) ? localStorage.getItem('job_theme') : 'auto';
    applyTheme(theme);
    document.getElementById('adminActions').hidden = !token || !permissions.includes('job_admin');
    if (!token || !currentUser) {
      setNotice('Sesi Dashboard tidak ditemukan. Masuk melalui Dashboard BCM lalu buka halaman ini kembali.', true);
      setSectionState('transactions', 'Data tidak dimuat karena sesi login tidak tersedia.', 'error');
      setSectionState('listeners', 'Perangkat tidak dimuat karena sesi login tidak tersedia.', 'error');
      setSectionState('proof', 'Data tidak dimuat karena sesi login tidak tersedia.', 'error');
      setSectionState('ledger', 'Data tidak dimuat karena sesi login tidak tersedia.', 'error');
      return;
    }
    loadData();
    connectRealtime();
    window.setInterval(() => {
      if (!document.hidden) loadData({ quiet: true });
    }, 30_000);
  }

  initialize();
})();
