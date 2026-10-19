(function (global) {
  'use strict';

  /** Caption input: nomor order tanpa pemisah tetap dikirim dalam format baku JO. */
  function normalizeQuery(value) {
    const raw = String(value || '').trim();
    const compact = raw.toUpperCase().replace(/[^A-Z0-9]/g, '');
    const match = compact.match(/^JO(\d{8})(\d{3})$/);
    return match ? `JO-${match[1]}-${match[2]}` : raw;
  }

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /** Caption hasil: ringkasan menjawab pemilik lebih dulu sebelum operator melihat desain. */
  function renderOwnerLookup(element, lookup) {
    if (!element) return;
    if (!lookup) {
      element.hidden = true;
      element.className = 'gallery-owner-result';
      element.innerHTML = '';
      return;
    }

    element.hidden = false;
    if (!lookup.found) {
      element.className = 'gallery-owner-result is-not-found';
      element.innerHTML = `<span class="gallery-owner-kicker">Hasil nomor order</span>
        <strong>${escapeHtml(lookup.order_number || lookup.query)} tidak ditemukan di Galeri.</strong>
        <span class="gallery-owner-detail">Periksa kembali nomor order atau cari dengan nama pelanggan.</span>`;
      return;
    }

    const details = [lookup.job_name, lookup.customer_address].filter(Boolean).join(' · ');
    element.className = 'gallery-owner-result is-found';
    element.innerHTML = `<span class="gallery-owner-kicker">Pemilik order</span>
      <strong><span class="gallery-owner-order">${escapeHtml(lookup.order_number)}</span> milik ${escapeHtml(lookup.customer_name || '-')}</strong>
      ${details ? `<span class="gallery-owner-detail">${escapeHtml(details)}</span>` : ''}`;
  }

  global.GalleryOrderSearch = Object.freeze({
    normalizeQuery,
    renderOwnerLookup,
  });
})(window);
