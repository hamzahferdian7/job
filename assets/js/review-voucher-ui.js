(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.ReviewVoucherUI = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  /**
   * Caption bisnis: satu fungsi murni menentukan tombol voucher dari status
   * garapan dan data API agar tampilan tidak menebak hanya dari nomor order.
   */
  function actionState(job, context, canManage) {
    const status = String(job && job.status || '').toUpperCase();
    if (!canManage || !job || status === 'DELETE') return { type: 'hidden' };

    const sourceVoucher = context && context.source_voucher || null;
    const usedVoucher = context && context.used_voucher_on_job || null;
    const available = context && Array.isArray(context.available_vouchers)
      ? context.available_vouchers.filter(v => String(v && v.status || '').toUpperCase() === 'ACTIVE')
      : [];

    // Caption: setiap garapan Selesai boleh menjadi sumber voucher baru, termasuk garapan yang memakai voucher sebelumnya.
    if (status === 'SELESAI') {
      return sourceVoucher
        ? { type: 'earned', voucher: sourceVoucher }
        : { type: 'earn' };
    }

    // Caption: garapan yang sudah menerima potongan menampilkan bukti status dan tidak menawarkan voucher aktif lain.
    if (usedVoucher) return { type: 'used', voucher: usedVoucher };
    if (available.length) return { type: 'use', voucher: available[0] };
    return { type: 'hidden' };
  }

  return { actionState };
});
