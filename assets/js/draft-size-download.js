/**
 * Download file produksi dari capability link draft desain.
 * Caption: modul bersama memastikan dashboard dan portal desainer memakai
 * resolver login yang sama; order +Mal menghasilkan PDF, selainnya DXF.
 */
(function attachDraftSizeDownload(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.DraftSizeDownload = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createDraftSizeDownload() {
  'use strict';

  const CODE_PATTERN = /^[BCDFGHJKLMNPQRSTVWXYZ0-9]{3}$/;

  /** Caption: segmen URL didekode sekali dan hanya alfabet capability yang diterima. */
  function codeFromPath(pathname) {
    const match = String(pathname || '').match(/^\/d\/([^/]+)\/?$/);
    if (!match) return '';
    try {
      const code = decodeURIComponent(match[1]);
      return CODE_PATTERN.test(code) ? code : '';
    } catch(e) {
      return '';
    }
  }

  /** Caption: parameter portal desainer dinormalisasi dengan aturan yang sama seperti path WA. */
  function codeFromSearch(search) {
    try {
      const code = new URLSearchParams(String(search || '')).get('d') || '';
      return CODE_PATTERN.test(code) ? code : '';
    } catch(e) {
      return '';
    }
  }

  /** Caption: JSON ukuran lama maupun bentuk {items: []} disamakan sebelum memilih generator file. */
  function itemsFromPayload(payload) {
    let parsed = payload;
    if (typeof parsed === 'string') {
      try { parsed = JSON.parse(parsed); } catch(e) { return []; }
    }
    if (Array.isArray(parsed)) return parsed;
    return Array.isArray(parsed?.items) ? parsed.items : [];
  }

  /** Caption: keberadaan URL +Mal mengunci jenis unduhan ke PDF agar tidak diam-diam kembali ke DXF. */
  function hasMalReference(items) {
    return (Array.isArray(items) ? items : []).some(item => String(item?.perspective_reference_url || '').trim() !== '');
  }

  /** Caption: resolver memilih PDF untuk +Mal dan mempertahankan DXF bagi order ukuran biasa. */
  async function download(options = {}) {
    const code = String(options.code || '');
    const token = String(options.token || '');
    const fetchImpl = options.fetchImpl || (typeof fetch === 'function' ? fetch.bind(globalThis) : null);
    const vectorDesign = options.vectorDesign || (typeof globalThis !== 'undefined' ? globalThis.VectorDesign : null);
    const referencePdf = options.referencePdf || (typeof globalThis !== 'undefined' ? globalThis.ReferencePdf : null);
    if (!CODE_PATTERN.test(code)) throw new Error('Kode link ukuran tidak valid.');
    if (!token) throw new Error('Login diperlukan.');
    if (!fetchImpl || !vectorDesign) throw new Error('Modul download ukuran belum siap.');

    const response = await fetchImpl('/draft-size-access.php?c=' + encodeURIComponent(code), {
      headers: { 'Authorization': 'Bearer ' + token },
      cache: 'no-store',
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || !data.job) {
      const error = new Error(data.error || 'Link ukuran tidak dapat dibuka.');
      error.status = response.status;
      throw error;
    }

    const job = data.job;
    const items = itemsFromPayload(job.ukuran_items);
    if (!items.length) throw new Error('Data ukuran job kosong.');
    if (hasMalReference(items)) {
      if (!referencePdf?.download) throw new Error('Modul PDF +Mal belum siap. Muat ulang halaman lalu coba lagi.');
      const document = await referencePdf.download(items, {
        documentNumber: job.order_number || 'ukuran',
        customerName: job.customer_name || '',
      }, { vectorDesign, fetchImpl });
      return { job, downloadType: 'pdf', document };
    }
    if (!vectorDesign.download) throw new Error('Modul DXF belum siap. Muat ulang halaman lalu coba lagi.');
    const layout = vectorDesign.download(
      items,
      'dxf',
      job.order_number || 'ukuran',
      { documentNumber: job.order_number || '', customerName: job.customer_name || '' }
    );
    return { job, downloadType: 'dxf', layout };
  }

  return Object.freeze({ CODE_PATTERN, codeFromPath, codeFromSearch, itemsFromPayload, hasMalReference, download });
});
