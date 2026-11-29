/**
 * Caption modul: satu renderer skeleton dipakai seluruh Pengaturan supaya state
 * loading konsisten, mudah diuji, dan tetap menjelaskan proses ke pembaca layar.
 */
(function attachSettingsSkeleton(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmSettingsSkeleton = api;
})(typeof window !== 'undefined' ? window : globalThis, function createSettingsSkeleton() {
  'use strict';

  const VARIANTS = new Set(['cards', 'compact', 'dashboard', 'form', 'table']);

  function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[character]);
  }

  function shape(className = '') {
    return `<span class="settings-skeleton__shape ${className}" aria-hidden="true"></span>`;
  }

  function copyBlock() {
    return `<div class="settings-skeleton__copy">${shape('settings-skeleton__heading')}${shape('settings-skeleton__line is-wide')}${shape('settings-skeleton__line is-medium')}</div>`;
  }

  function toolbar() {
    return `<div class="settings-skeleton__toolbar">${copyBlock()}${shape('settings-skeleton__button')}</div>`;
  }

  function fieldGrid(count = 4) {
    return `<div class="settings-skeleton__field-grid">${Array.from({ length: count }, () => shape('settings-skeleton__field')).join('')}</div>`;
  }

  function card(count = 4) {
    return `<div class="settings-skeleton__card">${shape('settings-skeleton__line is-short')}${fieldGrid(count)}${shape('settings-skeleton__line is-medium')}</div>`;
  }

  function table() {
    const row = (header = false) => `<div class="settings-skeleton__table-row${header ? ' is-header' : ''}">${Array.from({ length: 4 }, () => shape('settings-skeleton__cell')).join('')}</div>`;
    return `<div class="settings-skeleton__table">${row(true)}${Array.from({ length: 5 }, () => row()).join('')}</div>`;
  }

  function layout(variant) {
    if (variant === 'table') return `${toolbar()}${table()}`;
    if (variant === 'dashboard') {
      const stat = () => `<div class="settings-skeleton__stat">${shape('settings-skeleton__heading')}${shape('settings-skeleton__line is-medium')}</div>`;
      return `${toolbar()}<div class="settings-skeleton__stats">${stat()}${stat()}${stat()}</div><div class="settings-skeleton__cards">${card(4)}${card(4)}</div>`;
    }
    if (variant === 'form') return `${toolbar()}<div class="settings-skeleton__cards">${card(6)}${card(4)}</div>`;
    if (variant === 'compact') return `<div class="settings-skeleton__stack">${shape('settings-skeleton__line is-medium')}${shape('settings-skeleton__line is-wide')}${shape('settings-skeleton__line is-wide')}${shape('settings-skeleton__line is-medium')}</div>`;
    return `${toolbar()}<div class="settings-skeleton__stack">${card(4)}${card(4)}${card(2)}</div>`;
  }

  /** Caption aksesibilitas: label tetap diumumkan, sedangkan balok visual diabaikan pembaca layar. */
  function markup(options = {}) {
    const requested = String(options.variant || 'cards');
    const variant = VARIANTS.has(requested) ? requested : 'cards';
    const label = escapeHtml(options.label || 'Memuat pengaturan');
    return `<div class="settings-skeleton settings-skeleton--${variant}" role="status" aria-live="polite" aria-busy="true"><span class="settings-skeleton__assistive">${label}</span><div class="settings-skeleton__canvas" aria-hidden="true">${layout(variant)}</div></div>`;
  }

  /** Caption integrasi: penggantian innerHTML membuang skeleton otomatis saat data atau error selesai dirender. */
  function render(container, options = {}) {
    if (!container || typeof container !== 'object' || !('innerHTML' in container)) return false;
    container.innerHTML = markup(options);
    return true;
  }

  return { markup, render };
});
