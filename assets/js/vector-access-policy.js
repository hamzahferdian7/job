/**
 * Kebijakan akses unduhan SVG/DXF ukuran.
 *
 * Caption arsitektur:
 * - Role dan status disimpan di satu modul agar dashboard serta portal Desainer selalu sama.
 * - Modul tidak membaca session/browser secara langsung, sehingga mudah diuji dan ditelusuri.
 */
(function attachVectorAccessPolicy(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.VectorAccessPolicy = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createVectorAccessPolicy() {
  'use strict';

  const ALLOWED_IDENTITIES = Object.freeze([
    'ADMIN',
    'DESAINER',
    'DESIGNER',
    'JOB_ADMIN',
    'JOB_PRODUKSI',
    'JOB_DESAINER',
  ]);
  const BLOCKED_STATUSES = Object.freeze([
    'PROSES_CUTTING',
    'FINISHING',
    'QC',
    'SIAP_JEMPUT',
    'DALAM_PENGANTARAN',
    'SELESAI',
  ]);

  const allowedIdentitySet = new Set(ALLOWED_IDENTITIES);
  const blockedStatusSet = new Set(BLOCKED_STATUSES);

  function normalized(value) {
    return String(value ?? '').trim().toUpperCase();
  }

  /** Menyamakan permissions array, JSON, atau daftar koma menjadi array biasa. */
  function permissionList(value) {
    if (Array.isArray(value)) return value.flatMap(permissionList);
    if (typeof value !== 'string') return value === null || value === undefined ? [] : [value];
    const raw = value.trim();
    if (!raw) return [];
    if (raw.startsWith('[')) {
      try {
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) return parsed.flatMap(permissionList);
      } catch(e) {}
    }
    return raw.split(',').map(item => item.trim()).filter(Boolean);
  }

  /** Memastikan akun aktif termasuk Admin, Produksi, atau Desainer. */
  function canRoleDownload(context = {}) {
    if (context.adminMode === true) return true;
    const identities = [
      context.activeRole,
      context.accountRole,
      ...permissionList(context.permissions),
    ];
    return identities.some(identity => allowedIdentitySet.has(normalized(identity)));
  }

  /** Status kosong berarti dokumen belum memiliki nota produksi dan masih boleh diunduh. */
  function isStatusDownloadable(status) {
    return !blockedStatusSet.has(normalized(status));
  }

  return Object.freeze({
    ALLOWED_IDENTITIES,
    BLOCKED_STATUSES,
    permissionList,
    canRoleDownload,
    isStatusDownloadable,
  });
});
