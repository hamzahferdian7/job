(function () {
  'use strict';

  const state = {
    options: null,
    queue: [],
    current: null,
    fetchPromise: null,
    pollTimer: null,
    blockedTimer: null,
    previousFocus: null,
    errorShown: false,
  };

  const endpoint = '/japi/design-notifications.php';

  /** Caption keamanan: seluruh teks database diubah menjadi teks biasa sebelum masuk popup. */
  function escapeHtml(value) {
    const node = document.createElement('div');
    node.textContent = String(value ?? '');
    return node.innerHTML;
  }

  function canRun() {
    if (!state.options || state.options.isViewAs?.()) return false;
    const role = state.options.role?.();
    return role === 'job_admin' || role === 'job_finance';
  }

  function token() {
    return String(state.options?.token?.() || '');
  }

  function setLiveState(message, mode) {
    let live = document.getElementById('designNoticeLive');
    if (!live) {
      live = document.createElement('div');
      live.id = 'designNoticeLive';
      live.className = 'design-notice-live';
      live.setAttribute('aria-live', mode === 'error' ? 'assertive' : 'polite');
      document.body.appendChild(live);
    }
    live.dataset.state = mode;
    live.textContent = message;
  }

  /** Caption performa: pemuatan notifikasi memakai single-flight agar SSE dan polling tidak membuat GET ganda. */
  function refresh() {
    if (!canRun() || !token()) return Promise.resolve([]);
    if (state.fetchPromise) return state.fetchPromise;
    setLiveState('Memeriksa desain baru.', 'loading');
    state.fetchPromise = fetch(endpoint, {
      headers: { Authorization: 'Bearer ' + token() },
      cache: 'no-store',
    }).then(async response => {
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Notifikasi desain gagal dimuat.');
      const rows = Array.isArray(data.notifications) ? data.notifications : [];
      const known = new Set(state.queue.map(item => Number(item.notice_id)));
      if (state.current) known.add(Number(state.current.notice_id));
      rows.forEach(item => {
        const noticeId = Number(item.notice_id || 0);
        if (noticeId > 0 && !known.has(noticeId)) {
          state.queue.push(item);
          known.add(noticeId);
        }
      });
      state.queue.sort((left, right) => Number(left.notice_id) - Number(right.notice_id));
      state.errorShown = false;
      setLiveState(rows.length ? `${rows.length} desain baru menunggu dibuka.` : 'Tidak ada desain baru.', 'empty');
      showNext();
      return rows;
    }).catch(error => {
      setLiveState(error.message, 'error');
      if (!state.errorShown && typeof window.toast === 'function') {
        window.toast('Notifikasi desain belum dapat dimuat: ' + error.message, 'error');
        state.errorShown = true;
      }
      return [];
    }).finally(() => {
      state.fetchPromise = null;
    });
    return state.fetchPromise;
  }

  function uiIsBusy() {
    return Boolean(document.querySelector('.modal-overlay,.lightbox'));
  }

  /** Caption antrean UI: popup menunggu operator selesai dengan modal aktif agar pekerjaan yang sedang diisi tidak terganggu. */
  function showNext() {
    if (!canRun() || state.current || !state.queue.length) return;
    if (uiIsBusy()) {
      clearTimeout(state.blockedTimer);
      state.blockedTimer = setTimeout(showNext, 500);
      return;
    }
    state.current = state.queue.shift();
    render(state.current);
  }

  function revisionLabel(item) {
    const revision = Number(item.revision_num || 1);
    return revision <= 1 ? 'Desain awal' : `Revisi ke-${revision - 1}`;
  }

  function statusLabel(status) {
    return status === 'REVIEW_DESAIN' ? 'Ditinjau Pelanggan' : 'Proses Desain';
  }

  function submittedAt(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '-';
    return date.toLocaleString('id-ID', {
      day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
  }

  function render(item) {
    state.previousFocus = document.activeElement;
    const layer = document.createElement('div');
    layer.className = 'design-notice-layer';
    layer.innerHTML = `
      <section class="design-notice-dialog" role="dialog" aria-modal="true" aria-labelledby="designNoticeTitle" aria-describedby="designNoticeSummary">
        <header class="design-notice-header">
          <div>
            <span class="design-notice-new">Desain baru</span>
            <h2 id="designNoticeTitle">${escapeHtml(item.order_number || 'Nota')}</h2>
          </div>
          <span class="design-notice-status">${escapeHtml(statusLabel(item.job_status))}</span>
        </header>
        <div class="design-notice-preview-wrap">
          ${item.preview_url
            ? `<img class="design-notice-preview" src="${escapeHtml(item.preview_url)}" alt="Preview ${escapeHtml(revisionLabel(item))} untuk ${escapeHtml(item.order_number || 'Nota')}">`
            : '<div class="design-notice-preview-empty">Preview gambar belum tersedia</div>'}
        </div>
        <div class="design-notice-content">
          <p id="designNoticeSummary" class="design-notice-summary">${escapeHtml(item.designer_name || 'Desainer')} mengirim ${escapeHtml(revisionLabel(item).toLowerCase())} untuk ${escapeHtml(item.customer_name || '-')}.</p>
          <dl class="design-notice-meta">
            <div><dt>Pengirim</dt><dd>${escapeHtml(item.designer_name || 'Desainer')}</dd></div>
            <div><dt>Masuk</dt><dd>${escapeHtml(submittedAt(item.submitted_at || item.created_at))}</dd></div>
            ${String(item.notes || '').trim() ? `<div class="design-notice-notes"><dt>Catatan</dt><dd>${escapeHtml(item.notes)}</dd></div>` : ''}
          </dl>
          <p class="design-notice-error" role="alert" hidden></p>
        </div>
        <footer class="design-notice-actions">
          <button type="button" class="design-notice-button design-notice-button-secondary" data-action="close">Tutup</button>
          <button type="button" class="design-notice-button design-notice-button-primary" data-action="open">Buka Nota</button>
        </footer>
      </section>`;
    document.body.appendChild(layer);
    document.body.classList.add('design-notice-open');

    const image = layer.querySelector('.design-notice-preview');
    image?.addEventListener('error', () => {
      image.replaceWith(Object.assign(document.createElement('div'), {
        className: 'design-notice-preview-empty',
        textContent: 'Preview gambar gagal dimuat',
      }));
    }, { once: true });
    layer.addEventListener('click', event => {
      const action = event.target.closest('[data-action]')?.dataset.action;
      if (action) acknowledge(action === 'open');
    });
    layer.addEventListener('keydown', trapFocus);
    document.addEventListener('keydown', handleEscape);
    requestAnimationFrame(() => layer.classList.add('is-visible'));
    layer.querySelector('[data-action="open"]')?.focus();
  }

  function handleEscape(event) {
    if (event.key === 'Escape' && state.current) {
      event.preventDefault();
      acknowledge(false);
    }
  }

  function trapFocus(event) {
    if (event.key !== 'Tab') return;
    const controls = Array.from(event.currentTarget.querySelectorAll('button:not(:disabled)'));
    if (!controls.length) return;
    const first = controls[0];
    const last = controls[controls.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }

  /** Caption status baca: tombol baru menutup popup sesudah server menyimpan pengakuan akun ini. */
  async function acknowledge(openJob) {
    const item = state.current;
    const layer = document.querySelector('.design-notice-layer');
    if (!item || !layer) return;
    const buttons = Array.from(layer.querySelectorAll('button'));
    buttons.forEach(button => { button.disabled = true; });
    const errorNode = layer.querySelector('.design-notice-error');
    if (errorNode) errorNode.hidden = true;
    try {
      const response = await fetch(endpoint, {
        method: 'POST',
        headers: {
          Authorization: 'Bearer ' + token(),
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({ notice_id: Number(item.notice_id) }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Status baca gagal disimpan.');
      closeCurrent();
      if (openJob) {
        state.options?.openJob?.(Number(item.job_order_id));
        state.blockedTimer = setTimeout(showNext, 500);
      } else {
        showNext();
      }
    } catch (error) {
      buttons.forEach(button => { button.disabled = false; });
      if (errorNode) {
        errorNode.textContent = error.message + ' Coba lagi.';
        errorNode.hidden = false;
      }
      layer.querySelector('[data-action="open"]')?.focus();
    }
  }

  function closeCurrent() {
    const layer = document.querySelector('.design-notice-layer');
    document.removeEventListener('keydown', handleEscape);
    document.body.classList.remove('design-notice-open');
    if (layer) layer.remove();
    state.current = null;
    if (state.previousFocus instanceof HTMLElement && state.previousFocus.isConnected) state.previousFocus.focus();
    state.previousFocus = null;
  }

  function start(options) {
    stop();
    state.options = options || {};
    if (!canRun()) return;
    refresh();
    state.pollTimer = setInterval(refresh, 60_000);
  }

  function stop() {
    clearInterval(state.pollTimer);
    clearTimeout(state.blockedTimer);
    state.pollTimer = null;
    state.blockedTimer = null;
    state.fetchPromise = null;
    state.queue = [];
    if (state.current) closeCurrent();
    state.options = null;
  }

  window.BcmDesignNotifications = { start, stop, refresh };
})();
