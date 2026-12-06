/**
 * Presentasi status komisi dan identitas asisten pada Portal Asisten Sales.
 *
 * Caption arsitektur: aturan label dan warna dipisah dari halaman agar perubahan
 * status dapat diuji tanpa membuka browser atau menyentuh data keuangan.
 */
(function assistantSalesStatusModule(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.AssistantSalesStatus = api;
})(typeof window !== 'undefined' ? window : globalThis, function createAssistantSalesStatus() {
  'use strict';

  const ASSISTANT_TONE_COUNT = 8;
  const FIXED_ASSISTANT_TONES = {
    joko: 'assistant-tone-joko',
    rifki: 'assistant-tone-rifki',
  };

  /** Caption identitas: Joko merah, Rifki hijau, dan nama lain tetap konsisten. */
  function assistantToneClass(name) {
    const normalized = String(name || '').trim().toLocaleLowerCase('id-ID');
    if (!normalized) return 'assistant-tone-unassigned';
    if (FIXED_ASSISTANT_TONES[normalized]) return FIXED_ASSISTANT_TONES[normalized];

    let hash = 2166136261;
    for (let index = 0; index < normalized.length; index += 1) {
      hash ^= normalized.charCodeAt(index);
      hash = Math.imul(hash, 16777619);
    }
    return 'assistant-tone-' + (Math.abs(hash) % ASSISTANT_TONE_COUNT);
  }

  /** Caption penugasan: sales tujuan tidak boleh ditebak dari nama pembuat SQ. */
  function resolveTargetSalesName(sq = {}, request = null) {
    return String(sq.assist_for_sales || request?.target_sales_name || '').trim();
  }

  /** Caption pembuat: assistant_name dipakai lebih dulu, lalu sales_name untuk data lama. */
  function resolveAssistantName(sq = {}) {
    return String(sq.assistant_name || sq.sales_name || '').trim();
  }

  /** Caption status bisnis: hanya komisi tercatat yang boleh disebut sudah atau belum cair. */
  function commissionState(commission) {
    const status = String(commission?.status || '').toLowerCase();
    if (status === 'paid') {
      return { key: 'paid', label: 'Sudah Cair', description: 'Komisi sudah dicairkan' };
    }
    if (status === 'earned') {
      return { key: 'unpaid', label: 'Belum Cair', description: 'Komisi sudah tercatat dan belum dicairkan' };
    }
    return null;
  }

  /** Caption periode: panel Kerjo selalu membuka bulan kalender terakhir yang sudah selesai. */
  function closedCommissionMonth(now = new Date()) {
    const current = now instanceof Date ? now : new Date(now);
    if (Number.isNaN(current.getTime())) return null;
    const period = new Date(current.getFullYear(), current.getMonth() - 1, 1);
    return {
      key: `${period.getFullYear()}-${String(period.getMonth() + 1).padStart(2, '0')}`,
      label: period.toLocaleDateString('id-ID', { month: 'long', year: 'numeric' }),
    };
  }

  /** Caption rekap: nominal cair dan belum cair dikelompokkan per asisten tanpa mengubah data sumber. */
  function commissionMonthSummary(commissions = [], monthKey = '') {
    const groups = new Map();
    commissions.forEach(commission => {
      const earnedAt = String(commission?.earnedAt || commission?.earned_at || '');
      if (!monthKey || earnedAt.slice(0, 7) !== monthKey) return;
      const userName = String(commission?.userName || commission?.user_name || '').trim() || 'Belum dicatat';
      const status = String(commission?.status || '').toLowerCase();
      if (status !== 'earned' && status !== 'paid') return;
      if (!groups.has(userName)) {
        groups.set(userName, {
          userName,
          pendingAmount: 0,
          pendingCount: 0,
          paidAmount: 0,
          paidCount: 0,
        });
      }
      const row = groups.get(userName);
      const amount = Number(commission?.amount ?? commission?.commission_amount) || 0;
      if (status === 'earned') {
        row.pendingAmount += amount;
        row.pendingCount += 1;
      } else {
        row.paidAmount += amount;
        row.paidCount += 1;
      }
    });
    return [...groups.values()].sort((left, right) => left.userName.localeCompare(right.userName, 'id-ID'));
  }

  return {
    assistantToneClass,
    resolveTargetSalesName,
    resolveAssistantName,
    commissionState,
    closedCommissionMonth,
    commissionMonthSummary,
  };
});
