/**
 * Caption modul: koordinator ini membuka Web Audio dan pemutar rekaman dalam
 * gesture yang sama supaya bel, jingle, TTS, dan voice note selalu satu status.
 */
(function attachTvAudio(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmTvAudio = api;
})(typeof window !== 'undefined' ? window : globalThis, function createTvAudioApi() {
  'use strict';

  /** Caption timeout: browser yang menahan promise autoplay tidak boleh membuat tombol suara macet selamanya. */
  function settleWithin(promise, timeoutMs) {
    return new Promise(resolve => {
      let completed = false;
      const finish = result => {
        if (completed) return;
        completed = true;
        clearTimeout(timer);
        resolve(result);
      };
      const timer = setTimeout(() => finish({ ok: false, error: new Error('Waktu aktivasi audio habis') }), timeoutMs);
      Promise.resolve(promise).then(
        value => finish({ ok: true, value }),
        error => finish({ ok: false, error })
      );
    });
  }

  /** Caption error: alasan blokir diringkas agar operator dan log browser mudah membedakan kanal yang gagal. */
  function errorMessage(error) {
    if (!error) return '';
    return String(error.message || error.name || error);
  }

  /**
   * Caption koordinator: kedua operasi dimulai sebelum await pertama karena
   * autoplay browser hanya menjamin izin pada task gesture yang sedang aktif.
   */
  function createUnlockCoordinator(options = {}) {
    const getContext = options.getContext;
    const getAudio = options.getAudio;
    const getSilentUrl = options.getSilentUrl;
    const onState = typeof options.onState === 'function' ? options.onState : () => {};
    const timeoutMs = Math.max(250, Number(options.timeoutMs) || 1600);
    let inFlight = null;

    /** Caption eksekusi: status siap hanya benar bila kanal nada dan kanal media sama-sama berhasil. */
    async function performUnlock() {
      let context = null;
      let audio = null;
      let contextAttempt;
      let mediaAttempt;

      try {
        context = typeof getContext === 'function' ? getContext() : null;
        contextAttempt = !context || context.state === 'running'
          ? Promise.resolve()
          : Promise.resolve(context.resume());
      } catch (error) {
        contextAttempt = Promise.reject(error);
      }

      try {
        audio = typeof getAudio === 'function' ? getAudio() : null;
        if (!audio || typeof audio.play !== 'function') throw new Error('Pemutar media tidak tersedia');
        audio.pause?.();
        audio.src = typeof getSilentUrl === 'function' ? getSilentUrl() : '';
        audio.loop = false;
        audio.muted = false;
        audio.volume = 0.001;
        audio.playsInline = true;
        mediaAttempt = Promise.resolve(audio.play()).then(() => {
          audio.pause?.();
          try { audio.currentTime = 0; } catch (_) {}
          if (audio.dataset) audio.dataset.unlocked = '1';
        });
      } catch (error) {
        mediaAttempt = Promise.reject(error);
      }

      const [contextResult, mediaResult] = await Promise.all([
        settleWithin(contextAttempt, timeoutMs),
        settleWithin(mediaAttempt, timeoutMs),
      ]);
      const contextReady = !context || context.state === 'running';
      const mediaReady = mediaResult.ok && !!audio;
      const result = {
        ok: contextReady && mediaReady,
        contextReady,
        mediaReady,
        contextError: contextReady ? '' : errorMessage(contextResult.error),
        mediaError: mediaReady ? '' : errorMessage(mediaResult.error),
      };
      onState(result);
      return result;
    }

    /** Caption single-flight: pointerdown dan click yang sama tidak boleh saling membatalkan pemutar senyap. */
    function unlock() {
      if (inFlight) return inFlight;
      inFlight = performUnlock().finally(() => { inFlight = null; });
      return inFlight;
    }

    return { unlock };
  }

  return { createUnlockCoordinator, settleWithin };
});
