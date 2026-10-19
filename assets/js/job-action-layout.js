(function attachJobActionLayout(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmJobActionLayout = api;
})(typeof window !== 'undefined' ? window : globalThis, function createJobActionLayout() {
  'use strict';

  /** Caption: slot kosong tidak ikut dihitung agar tombol berikutnya dapat mengisi ruang yang tersedia. */
  function availableButton(item) {
    if (!item || item.hidden || item.style?.display === 'none') return null;
    const button = item.matches?.('.btn') ? item : item.querySelector?.('.btn');
    if (!button || button.hidden || button.style?.display === 'none') return null;
    return button;
  }

  /** Caption: kelompok aksi utama memakai dua kolom, sedangkan kirim dan edit boleh memakai tiga kolom. */
  function rowColumnLimit(row) {
    return row?.classList?.contains('job-action-row-send')
      || row?.classList?.contains('job-action-row-edit') ? 3 : 2;
  }

  /** Caption: jumlah kolom mengikuti tombol yang tampil tanpa mengubah urutan maupun fungsi aksinya. */
  function syncRow(row) {
    if (!row) return { count: 0, columns: 1 };
    const count = Array.from(row.children || []).filter(availableButton).length;
    const columns = Math.max(1, Math.min(count, rowColumnLimit(row)));
    row.style?.setProperty('--job-action-columns', String(columns));
    if (row.dataset) row.dataset.actionCount = String(count);
    return { count, columns };
  }

  /** Caption: sinkronisasi satu panel dipanggil lagi setelah aksi asinkron ditampilkan. */
  function sync(rootElement) {
    if (!rootElement?.querySelectorAll) return [];
    return Array.from(rootElement.querySelectorAll('.job-action-row'), syncRow);
  }

  return { availableButton, rowColumnLimit, syncRow, sync };
});
