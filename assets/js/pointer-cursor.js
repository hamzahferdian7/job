/**
 * Caption pointer: menghadirkan kursor aksen lokal tanpa mengubah event klik,
 * fokus keyboard, bidang input, kanvas desain, atau kontrol peta.
 */
(() => {
  'use strict';

  const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const forcedColors = window.matchMedia('(forced-colors: active)');
  const interactiveSelector = [
    'a[href]',
    'button:not(:disabled)',
    'summary',
    'label[for]',
    '[role="button"]',
    '[onclick]',
    '[tabindex]:not([tabindex="-1"])',
    'input[type="button"]',
    'input[type="submit"]',
    'input[type="reset"]',
  ].join(',');
  const nativeSelector = [
    'input:not([type="button"]):not([type="submit"]):not([type="reset"])',
    'textarea',
    'select',
    '[contenteditable]:not([contenteditable="false"])',
    'canvas',
    'iframe',
    'video',
    'audio',
    '.leaflet-container',
    '[data-native-cursor]',
    ':disabled',
  ].join(',');

  let layer = null;
  let ringTrack = null;
  let dotTrack = null;
  let frameId = 0;
  let pointerX = 0;
  let pointerY = 0;
  let ringX = 0;
  let ringY = 0;
  let hasPosition = false;

  /** Caption status: fitur hidup hanya jika perangkat dan preferensi visual mendukungnya. */
  function isEnabled() {
    return finePointer.matches
      && !reducedMotion.matches
      && !forcedColors.matches
      && document.documentElement.dataset.pointerCursor !== 'off';
  }

  /** Caption animasi: ring mengejar titik lalu berhenti menjadwalkan frame saat sudah stabil. */
  function drawRing() {
    frameId = 0;
    if (!ringTrack) return;

    ringX += (pointerX - ringX) * 0.24;
    ringY += (pointerY - ringY) * 0.24;
    ringTrack.style.transform = `translate3d(${ringX}px, ${ringY}px, 0)`;

    if (Math.abs(pointerX - ringX) > 0.1 || Math.abs(pointerY - ringY) > 0.1) {
      frameId = window.requestAnimationFrame(drawRing);
    }
  }

  /** Caption target: kontrol presisi memakai kursor bawaan dan tombol mendapat respons ring. */
  function updateTarget(target) {
    const element = target instanceof Element ? target : null;
    const usesNativeCursor = Boolean(element && element.closest(nativeSelector));
    const isInteractive = !usesNativeCursor && Boolean(element && element.closest(interactiveSelector));
    layer?.classList.toggle('is-native', usesNativeCursor);
    layer?.classList.toggle('is-interactive', isInteractive);
  }

  function handlePointerOver(event) {
    updateTarget(event.target);
  }

  /** Caption gerak: titik mengikuti mouse langsung, sedangkan ring memakai easing ringan. */
  function handlePointerMove(event) {
    if (event.pointerType && event.pointerType !== 'mouse') return;

    pointerX = event.clientX;
    pointerY = event.clientY;
    dotTrack.style.transform = `translate3d(${pointerX}px, ${pointerY}px, 0)`;

    if (!hasPosition) {
      ringX = pointerX;
      ringY = pointerY;
      ringTrack.style.transform = `translate3d(${ringX}px, ${ringY}px, 0)`;
      hasPosition = true;
    }

    updateTarget(event.target);
    layer.classList.add('is-visible');
    if (!frameId) frameId = window.requestAnimationFrame(drawRing);
  }

  /** Caption tekan: perubahan ukuran hanya menjadi umpan balik visual, bukan handler aksi. */
  function handlePointerDown(event) {
    if ((!event.pointerType || event.pointerType === 'mouse') && !layer.classList.contains('is-native')) {
      layer.classList.add('is-pressed');
    }
  }

  function handlePointerUp() {
    layer?.classList.remove('is-pressed');
  }

  function hideCursor() {
    layer?.classList.remove('is-visible', 'is-pressed');
  }

  /** Caption pemasangan: elemen aria-hidden dan pointer-events none menjaga aksesibilitas serta klik asli. */
  function mount() {
    if (layer || !document.body || !isEnabled()) return;

    layer = document.createElement('div');
    layer.className = 'bcm-kursor';
    layer.setAttribute('aria-hidden', 'true');
    layer.innerHTML = [
      '<span class="bcm-kursor__track bcm-kursor__track--ring"><span class="bcm-kursor__ring"></span></span>',
      '<span class="bcm-kursor__track bcm-kursor__track--dot"><span class="bcm-kursor__dot"></span></span>',
    ].join('');
    ringTrack = layer.querySelector('.bcm-kursor__track--ring');
    dotTrack = layer.querySelector('.bcm-kursor__track--dot');
    document.body.appendChild(layer);
    document.documentElement.classList.add('bcm-kursor-ready');

    document.addEventListener('pointermove', handlePointerMove, { passive: true });
    document.addEventListener('pointerover', handlePointerOver, { passive: true });
    document.addEventListener('pointerdown', handlePointerDown, { passive: true });
    document.addEventListener('pointerup', handlePointerUp, { passive: true });
    document.addEventListener('pointercancel', handlePointerUp, { passive: true });
    document.documentElement.addEventListener('mouseleave', hideCursor, { passive: true });
    window.addEventListener('blur', hideCursor);
  }

  /** Caption pelepasan: preferensi yang berubah mengembalikan native cursor tanpa perlu reload. */
  function unmount() {
    if (!layer) return;

    document.removeEventListener('pointermove', handlePointerMove);
    document.removeEventListener('pointerover', handlePointerOver);
    document.removeEventListener('pointerdown', handlePointerDown);
    document.removeEventListener('pointerup', handlePointerUp);
    document.removeEventListener('pointercancel', handlePointerUp);
    document.documentElement.removeEventListener('mouseleave', hideCursor);
    window.removeEventListener('blur', hideCursor);
    if (frameId) window.cancelAnimationFrame(frameId);
    layer.remove();
    document.documentElement.classList.remove('bcm-kursor-ready');
    layer = null;
    ringTrack = null;
    dotTrack = null;
    frameId = 0;
    hasPosition = false;
  }

  /** Caption sinkronisasi: perubahan jenis pointer, motion, atau kontras langsung diterapkan. */
  function sync() {
    if (isEnabled()) mount();
    else unmount();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', sync, { once: true });
  } else {
    sync();
  }

  for (const preference of [finePointer, reducedMotion, forcedColors]) {
    if (typeof preference.addEventListener === 'function') preference.addEventListener('change', sync);
    else if (typeof preference.addListener === 'function') preference.addListener(sync);
  }
})();
