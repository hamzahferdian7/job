(function (root, factory) {
  'use strict';

  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.DesignerImageQuality = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  /**
   * Caption: konfigurasi ini menjaga mode Normal tetap kompatibel dengan hasil
   * lama, sedangkan HD memakai sekitar delapan kali piksel untuk detail lebih tajam.
   */
  const MODES = Object.freeze({
    normal: Object.freeze({
      key: 'normal',
      label: 'Normal',
      maxWidth: 1200,
      sourceQuality: 0.85,
      outputQuality: 0.88,
      detailMultiplier: 1,
    }),
    hd: Object.freeze({
      key: 'hd',
      label: 'HD',
      maxWidth: 3400,
      sourceQuality: 0.98,
      outputQuality: 0.96,
      detailMultiplier: 8,
    }),
  });

  /**
   * Caption: mode yang tidak dikenal selalu kembali ke Normal supaya unggahan
   * tetap hemat dan perilaku lama tidak berubah saat terjadi salah parameter.
   */
  function getMode(modeKey) {
    return MODES[modeKey] || MODES.normal;
  }

  /**
   * Caption: hitung ukuran canvas tanpa pernah memperbesar gambar sumber kecil;
   * ini mencegah label HD memberi kesan detail palsu dari hasil upscale.
   */
  function fitWithinMode(sourceWidth, sourceHeight, modeKey) {
    const width = Math.max(1, Math.round(Number(sourceWidth) || 1));
    const height = Math.max(1, Math.round(Number(sourceHeight) || 1));
    const maxWidth = getMode(modeKey).maxWidth;
    if (width <= maxWidth) return { width, height };

    return {
      width: maxWidth,
      height: Math.max(1, Math.round(height * maxWidth / width)),
    };
  }

  return Object.freeze({ MODES, getMode, fitWithinMode });
});
