/**
 * Korektor perspektif foto mal berbasis empat sudut.
 * Caption: modul mandiri ini meratakan foto media kerja menjadi tampak atas
 * tanpa mengurangi ketelitian ukuran referensi yang dicatat pada Nota.
 */
(function perspectiveCorrectorFactory(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.PerspectiveCorrector = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createPerspectiveCorrector() {
  'use strict';

  const DEFAULT_MAX_SOURCE_EDGE = 2600;
  const DEFAULT_MAX_SOURCE_PIXELS = 5000000;
  const DEFAULT_MAX_OUTPUT_EDGE = 1800;
  const DEFAULT_MAX_OUTPUT_PIXELS = 2400000;

  function finiteNumber(value) {
    const parsed = Number(String(value ?? '').replace(',', '.'));
    return Number.isFinite(parsed) ? parsed : 0;
  }

  /** Caption: ukuran transaksi dibatasi satu angka desimal, sedangkan piksel foto tetap independen. */
  function referenceDimension(value) {
    const parsed = finiteNumber(value);
    return parsed > 0 ? Math.round(parsed * 10) / 10 : 0;
  }

  /** Caption: resolusi keluaran mengikuti rasio media asli dan dibatasi agar HP tidak kehabisan memori. */
  function referenceOutputSize(widthCm, heightCm, options = {}) {
    const width = referenceDimension(widthCm);
    const height = referenceDimension(heightCm);
    if (!(width > 0) || !(height > 0)) throw new Error('Ukuran media referensi belum lengkap.');
    const maxEdge = Math.max(320, finiteNumber(options.maxEdge) || DEFAULT_MAX_OUTPUT_EDGE);
    const maxPixels = Math.max(160000, finiteNumber(options.maxPixels) || DEFAULT_MAX_OUTPUT_PIXELS);
    let scale = maxEdge / Math.max(width, height);
    if ((width * scale) * (height * scale) > maxPixels) scale = Math.sqrt(maxPixels / (width * height));
    return {
      width: Math.max(2, Math.round(width * scale)),
      height: Math.max(2, Math.round(height * scale)),
      widthCm: width,
      heightCm: height,
    };
  }

  function normalizedPoint(point) {
    const x = Number(String(point?.x ?? '').replace(',', '.'));
    const y = Number(String(point?.y ?? '').replace(',', '.'));
    return {
      x,
      y,
    };
  }

  /** Caption: urutan A-B-C-D wajib membentuk bidang cembung agar hasil tidak terlipat atau terbalik. */
  function validateQuad(points) {
    if (!Array.isArray(points) || points.length !== 4) return { valid: false, error: 'Empat titik sudut wajib tersedia.' };
    const quad = points.map(normalizedPoint);
    if (quad.some(point => !Number.isFinite(point.x) || !Number.isFinite(point.y))) {
      return { valid: false, error: 'Koordinat sudut foto tidak valid.' };
    }
    const crosses = quad.map((point, index) => {
      const next = quad[(index + 1) % 4];
      const after = quad[(index + 2) % 4];
      return ((next.x - point.x) * (after.y - next.y)) - ((next.y - point.y) * (after.x - next.x));
    });
    const meaningful = crosses.filter(value => Math.abs(value) > 1e-7);
    if (meaningful.length !== 4 || meaningful.some(value => Math.sign(value) !== Math.sign(meaningful[0]))) {
      return { valid: false, error: 'Garis A-B-C-D tidak boleh menyilang atau melipat.' };
    }
    const area = Math.abs(quad.reduce((sum, point, index) => {
      const next = quad[(index + 1) % 4];
      return sum + (point.x * next.y) - (next.x * point.y);
    }, 0) / 2);
    if (area < 1e-5) return { valid: false, error: 'Bidang referensi terlalu kecil.' };
    return { valid: true, points: quad, area };
  }

  /** Caption: matriks memetakan bidang hasil scanner kembali ke piksel foto sumber untuk setiap sampel. */
  function unitSquareToQuad(points) {
    const checked = validateQuad(points);
    if (!checked.valid) throw new Error(checked.error);
    const [p0, p1, p2, p3] = checked.points;
    const dx1 = p1.x - p2.x;
    const dx2 = p3.x - p2.x;
    const dx3 = p0.x - p1.x + p2.x - p3.x;
    const dy1 = p1.y - p2.y;
    const dy2 = p3.y - p2.y;
    const dy3 = p0.y - p1.y + p2.y - p3.y;
    let g = 0;
    let h = 0;
    if (Math.abs(dx3) > 1e-9 || Math.abs(dy3) > 1e-9) {
      const determinant = (dx1 * dy2) - (dx2 * dy1);
      if (Math.abs(determinant) < 1e-9) throw new Error('Sudut media belum membentuk bidang yang valid.');
      g = ((dx3 * dy2) - (dx2 * dy3)) / determinant;
      h = ((dx1 * dy3) - (dx3 * dy1)) / determinant;
    }
    return {
      a: p1.x - p0.x + (g * p1.x),
      b: p3.x - p0.x + (h * p3.x),
      c: p0.x,
      d: p1.y - p0.y + (g * p1.y),
      e: p3.y - p0.y + (h * p3.y),
      f: p0.y,
      g,
      h,
    };
  }

  function mapNormalizedPoint(matrix, u, v) {
    const denominator = (matrix.g * u) + (matrix.h * v) + 1;
    return {
      x: ((matrix.a * u) + (matrix.b * v) + matrix.c) / denominator,
      y: ((matrix.d * u) + (matrix.e * v) + matrix.f) / denominator,
    };
  }

  /** Caption: tombol panah menggeser titik tepat satu piksel sumber tanpa dipengaruhi skala layar HP. */
  function nudgeNormalizedPoint(point, dxPixels, dyPixels, sourceWidth, sourceHeight) {
    const current = normalizedPoint(point);
    const width = Math.max(2, Math.round(finiteNumber(sourceWidth)));
    const height = Math.max(2, Math.round(finiteNumber(sourceHeight)));
    return {
      x: Math.max(0, Math.min(1, current.x + (finiteNumber(dxPixels) / (width - 1)))),
      y: Math.max(0, Math.min(1, current.y + (finiteNumber(dyPixels) / (height - 1)))),
    };
  }

  /** Caption: area magnifier dihitung dari ukuran tampilan agar label 4x benar pada foto kecil maupun besar. */
  function magnifierSourceWindow(sourceWidth, sourceHeight, displayWidth, displayHeight, point, lensCssSize = 136, zoom = 4) {
    const width = Math.max(2, finiteNumber(sourceWidth));
    const height = Math.max(2, finiteNumber(sourceHeight));
    const shownWidth = Math.max(1, finiteNumber(displayWidth));
    const shownHeight = Math.max(1, finiteNumber(displayHeight));
    const lensSize = Math.max(48, finiteNumber(lensCssSize));
    const magnification = Math.max(1, finiteNumber(zoom));
    const current = normalizedPoint(point);
    const cropWidth = (lensSize / magnification) * (width / shownWidth);
    const cropHeight = (lensSize / magnification) * (height / shownHeight);
    const centerX = current.x * (width - 1);
    const centerY = current.y * (height - 1);
    return {
      x: centerX - (cropWidth / 2),
      y: centerY - (cropHeight / 2),
      width: cropWidth,
      height: cropHeight,
      centerX,
      centerY,
      zoom: magnification,
    };
  }

  function waitForPaint() {
    return new Promise(resolve => {
      if (typeof requestAnimationFrame === 'function') requestAnimationFrame(resolve);
      else setTimeout(resolve, 0);
    });
  }

  function imageFromFile(file) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file);
      const image = new Image();
      image.onload = () => resolve({ image, release: () => URL.revokeObjectURL(url) });
      image.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error('Foto tidak dapat dibaca.'));
      };
      image.src = url;
    });
  }

  /** Caption: foto kamera dikecilkan hanya untuk beban memori; orientasi EXIF tetap dihormati browser. */
  async function loadImageFile(file, options = {}) {
    if (!file || !String(file.type || '').startsWith('image/')) throw new Error('Pilih file foto yang valid.');
    let source;
    let release = () => {};
    if (typeof createImageBitmap === 'function') {
      try {
        source = await createImageBitmap(file, { imageOrientation: 'from-image' });
        release = () => source.close?.();
      } catch (_) {
        const fallback = await imageFromFile(file);
        source = fallback.image;
        release = fallback.release;
      }
    } else {
      const fallback = await imageFromFile(file);
      source = fallback.image;
      release = fallback.release;
    }
    try {
      const naturalWidth = source.naturalWidth || source.width;
      const naturalHeight = source.naturalHeight || source.height;
      const maxEdge = finiteNumber(options.maxEdge) || DEFAULT_MAX_SOURCE_EDGE;
      const maxPixels = finiteNumber(options.maxPixels) || DEFAULT_MAX_SOURCE_PIXELS;
      let scale = Math.min(1, maxEdge / Math.max(naturalWidth, naturalHeight));
      if ((naturalWidth * scale) * (naturalHeight * scale) > maxPixels) {
        scale = Math.min(scale, Math.sqrt(maxPixels / (naturalWidth * naturalHeight)));
      }
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(2, Math.round(naturalWidth * scale));
      canvas.height = Math.max(2, Math.round(naturalHeight * scale));
      const context = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
      context.imageSmoothingEnabled = true;
      context.imageSmoothingQuality = 'high';
      context.drawImage(source, 0, 0, canvas.width, canvas.height);
      return canvas;
    } finally {
      release();
    }
  }

  /** Caption: setiap piksel hasil ditarik dari foto melalui proyeksi empat sudut dan interpolasi halus. */
  async function rectifyCanvas(sourceCanvas, points, widthCm, heightCm, options = {}) {
    if (!sourceCanvas?.width || !sourceCanvas?.height) throw new Error('Foto sumber belum tersedia.');
    const checked = validateQuad(points);
    if (!checked.valid) throw new Error(checked.error);
    const outputSize = referenceOutputSize(widthCm, heightCm, options);
    const matrix = unitSquareToQuad(checked.points);
    const { a, b, c, d, e, f, g, h } = matrix;
    const sourceContext = sourceCanvas.getContext('2d', { willReadFrequently: true });
    const source = sourceContext.getImageData(0, 0, sourceCanvas.width, sourceCanvas.height);
    const outputCanvas = document.createElement('canvas');
    outputCanvas.width = outputSize.width;
    outputCanvas.height = outputSize.height;
    const outputContext = outputCanvas.getContext('2d', { alpha: false });
    const output = outputContext.createImageData(outputSize.width, outputSize.height);
    const sourceData = source.data;
    const targetData = output.data;
    const sourceWidth = source.width;
    const sourceHeight = source.height;
    const progress = typeof options.onProgress === 'function' ? options.onProgress : null;
    const chunkRows = Math.max(8, Math.round(finiteNumber(options.chunkRows) || 36));

    for (let y = 0; y < outputSize.height; y += 1) {
      const v = outputSize.height > 1 ? y / (outputSize.height - 1) : 0;
      for (let x = 0; x < outputSize.width; x += 1) {
        const u = outputSize.width > 1 ? x / (outputSize.width - 1) : 0;
        const denominator = (g * u) + (h * v) + 1;
        const sx = Math.max(0, Math.min(sourceWidth - 1, ((a * u) + (b * v) + c) / denominator));
        const sy = Math.max(0, Math.min(sourceHeight - 1, ((d * u) + (e * v) + f) / denominator));
        const x0 = Math.floor(sx);
        const y0 = Math.floor(sy);
        const x1 = Math.min(sourceWidth - 1, x0 + 1);
        const y1 = Math.min(sourceHeight - 1, y0 + 1);
        const wx = sx - x0;
        const wy = sy - y0;
        const topLeft = ((y0 * sourceWidth) + x0) * 4;
        const topRight = ((y0 * sourceWidth) + x1) * 4;
        const bottomLeft = ((y1 * sourceWidth) + x0) * 4;
        const bottomRight = ((y1 * sourceWidth) + x1) * 4;
        const targetIndex = ((y * outputSize.width) + x) * 4;
        for (let channel = 0; channel < 3; channel += 1) {
          const top = sourceData[topLeft + channel] + ((sourceData[topRight + channel] - sourceData[topLeft + channel]) * wx);
          const bottom = sourceData[bottomLeft + channel] + ((sourceData[bottomRight + channel] - sourceData[bottomLeft + channel]) * wx);
          targetData[targetIndex + channel] = Math.round(top + ((bottom - top) * wy));
        }
        targetData[targetIndex + 3] = 255;
      }
      if (y % chunkRows === 0) {
        progress?.(y / outputSize.height);
        await waitForPaint();
      }
    }
    outputContext.putImageData(output, 0, 0);
    progress?.(1);
    return outputCanvas;
  }

  function canvasToBlob(canvas, type = 'image/jpeg', quality = 0.92) {
    return new Promise((resolve, reject) => {
      canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('Hasil foto tidak dapat dibuat.')), type, quality);
    });
  }

  let activeEditor = null;

  /** Caption: satu editor dipakai ulang oleh Nota desktop, Penawaran, dan Nota mobile agar alurnya konsisten. */
  function openEditor(options = {}) {
    if (typeof document === 'undefined') throw new Error('Editor perspektif hanya tersedia di browser.');
    activeEditor?.close();
    const state = {
      sourceCanvas: null,
      resultCanvas: null,
      resultBlob: null,
      points: [{ x: .08, y: .08 }, { x: .92, y: .08 }, { x: .92, y: .92 }, { x: .08, y: .92 }],
      dragIndex: -1,
      activePoint: 0,
      mode: 'calibrate',
      busy: false,
      magnifierTimer: null,
      nudgeTimer: null,
      nudgeDelay: null,
    };
    const previousOverflow = document.body.style.overflow;
    const overlay = document.createElement('div');
    overlay.className = 'perspective-editor-overlay';
    overlay.innerHTML = `<section class="perspective-editor" role="dialog" aria-modal="true" aria-label="Koreksi perspektif foto mal">
      <header class="perspective-editor-head"><div><strong>Koreksi Perspektif Foto Mal</strong><span>Ubah foto miring menjadi tampak atas seperti hasil scanner.</span></div><button type="button" class="perspective-editor-close" aria-label="Tutup">&times;</button></header>
      <div class="perspective-editor-body">
        <div class="perspective-reference-fields">
          <label>Panjang media A–B (cm)<input class="perspective-width" type="text" inputmode="decimal" placeholder="120"></label>
          <label>Tinggi media A–D (cm)<input class="perspective-height" type="text" inputmode="decimal" placeholder="240"></label>
          <div class="perspective-photo-actions"><input class="perspective-camera-input" type="file" accept="image/*" capture="environment"><input class="perspective-gallery-input" type="file" accept="image/*"><button type="button" class="perspective-camera">📷 Kamera</button><button type="button" class="perspective-gallery">▧ Galeri</button></div>
        </div>
        <div class="perspective-help"><b>Urutan sudut:</b> A kiri atas, B kanan atas, C kanan bawah, D kiri bawah. Magnifier 4× muncul saat titik digeser; gunakan panah untuk koreksi halus 1 piksel.</div>
        <div class="perspective-stage"><canvas class="perspective-canvas" width="960" height="540" tabindex="0" aria-label="Foto untuk mengatur empat sudut media"></canvas><div class="perspective-empty">Masukkan ukuran media, lalu ambil atau pilih foto.</div><div class="perspective-magnifier" hidden><canvas width="180" height="180"></canvas><span>Titik A · 4×</span></div></div>
        <div class="perspective-stage-tools"><button type="button" class="perspective-reset" disabled>Atur Ulang 4 Sudut</button><div class="perspective-nudge" hidden><label>Titik <select class="perspective-point-select" aria-label="Pilih titik yang disetel"><option value="0">A</option><option value="1">B</option><option value="2">C</option><option value="3">D</option></select></label><button type="button" data-dx="-1" data-dy="0" aria-label="Geser titik satu piksel ke kiri">←</button><button type="button" data-dx="0" data-dy="-1" aria-label="Geser titik satu piksel ke atas">↑</button><button type="button" data-dx="0" data-dy="1" aria-label="Geser titik satu piksel ke bawah">↓</button><button type="button" data-dx="1" data-dy="0" aria-label="Geser titik satu piksel ke kanan">→</button><small>1 px</small></div><span class="perspective-status">Belum ada foto.</span></div>
      </div>
      <footer class="perspective-editor-foot"><button type="button" class="perspective-cancel">Batal</button><button type="button" class="perspective-edit" hidden>Atur Sudut Lagi</button><button type="button" class="perspective-primary" disabled>Lihat Hasil Top View</button></footer>
    </section>`;
    const title = overlay.querySelector('.perspective-editor-head strong');
    if (options.title) title.textContent = String(options.title);
    const widthInput = overlay.querySelector('.perspective-width');
    const heightInput = overlay.querySelector('.perspective-height');
    widthInput.value = referenceDimension(options.initialWidthCm) || '';
    heightInput.value = referenceDimension(options.initialHeightCm) || '';
    const canvas = overlay.querySelector('.perspective-canvas');
    const context = canvas.getContext('2d');
    const stage = overlay.querySelector('.perspective-stage');
    const magnifier = overlay.querySelector('.perspective-magnifier');
    const magnifierCanvas = magnifier.querySelector('canvas');
    const magnifierContext = magnifierCanvas.getContext('2d');
    const magnifierLabel = magnifier.querySelector('span');
    const nudge = overlay.querySelector('.perspective-nudge');
    const pointSelect = nudge.querySelector('.perspective-point-select');
    const empty = overlay.querySelector('.perspective-empty');
    const status = overlay.querySelector('.perspective-status');
    const primary = overlay.querySelector('.perspective-primary');
    const reset = overlay.querySelector('.perspective-reset');
    const edit = overlay.querySelector('.perspective-edit');
    const cameraInput = overlay.querySelector('.perspective-camera-input');
    const galleryInput = overlay.querySelector('.perspective-gallery-input');

    function setStatus(message, kind = '') {
      status.textContent = message;
      status.dataset.kind = kind;
    }

    function dimensions() {
      return { widthCm: referenceDimension(widthInput.value), heightCm: referenceDimension(heightInput.value) };
    }

    function updatePrimaryState() {
      const size = dimensions();
      primary.disabled = state.busy || !state.sourceCanvas || !(size.widthCm > 0) || !(size.heightCm > 0);
    }

    function previewSize(source) {
      const maxWidth = 1100;
      const maxHeight = 680;
      const scale = Math.min(maxWidth / source.width, maxHeight / source.height, 1);
      return { width: Math.max(2, Math.round(source.width * scale)), height: Math.max(2, Math.round(source.height * scale)) };
    }

    function pointLabel(index = state.activePoint) {
      return String.fromCharCode(65 + Math.max(0, Math.min(3, Number(index) || 0)));
    }

    function updateActivePoint(index) {
      state.activePoint = Math.max(0, Math.min(3, Number(index) || 0));
      pointSelect.value = String(state.activePoint);
    }

    function hideMagnifier(delay = 0) {
      clearTimeout(state.magnifierTimer);
      if (delay > 0) {
        state.magnifierTimer = setTimeout(() => { magnifier.hidden = true; }, delay);
      } else {
        magnifier.hidden = true;
      }
    }

    /** Caption: loupe mengambil foto bersih di sekitar koordinat aktif dan menaruh silang tepat di bawah jari. */
    function drawMagnifier(index = state.activePoint, clientX = null) {
      if (!state.sourceCanvas || state.mode !== 'calibrate') return hideMagnifier();
      updateActivePoint(index);
      clearTimeout(state.magnifierTimer);
      magnifier.hidden = false;
      const stageRect = stage.getBoundingClientRect();
      const canvasRect = canvas.getBoundingClientRect();
      const placeLeft = Number.isFinite(clientX) ? clientX > (stageRect.left + (stageRect.width / 2)) : state.points[index].x > .5;
      magnifier.classList.toggle('is-left', placeLeft);
      magnifier.classList.toggle('is-right', !placeLeft);
      const lensCssSize = magnifierCanvas.getBoundingClientRect().width || 136;
      const crop = magnifierSourceWindow(
        state.sourceCanvas.width,
        state.sourceCanvas.height,
        canvasRect.width,
        canvasRect.height,
        state.points[index],
        lensCssSize,
        4,
      );
      const targetWidth = magnifierCanvas.width;
      const targetHeight = magnifierCanvas.height;
      magnifierContext.fillStyle = '#05070b';
      magnifierContext.fillRect(0, 0, targetWidth, targetHeight);
      const sourceX = Math.max(0, crop.x);
      const sourceY = Math.max(0, crop.y);
      const sourceRight = Math.min(state.sourceCanvas.width, crop.x + crop.width);
      const sourceBottom = Math.min(state.sourceCanvas.height, crop.y + crop.height);
      const visibleWidth = Math.max(0, sourceRight - sourceX);
      const visibleHeight = Math.max(0, sourceBottom - sourceY);
      if (visibleWidth > 0 && visibleHeight > 0) {
        const targetX = ((sourceX - crop.x) / crop.width) * targetWidth;
        const targetY = ((sourceY - crop.y) / crop.height) * targetHeight;
        const drawnWidth = (visibleWidth / crop.width) * targetWidth;
        const drawnHeight = (visibleHeight / crop.height) * targetHeight;
        magnifierContext.imageSmoothingEnabled = true;
        magnifierContext.imageSmoothingQuality = 'high';
        magnifierContext.drawImage(state.sourceCanvas, sourceX, sourceY, visibleWidth, visibleHeight, targetX, targetY, drawnWidth, drawnHeight);
      }
      const centerX = targetWidth / 2;
      const centerY = targetHeight / 2;
      magnifierContext.save();
      magnifierContext.strokeStyle = 'rgba(0,0,0,.88)';
      magnifierContext.lineWidth = 5;
      magnifierContext.beginPath();
      magnifierContext.moveTo(centerX - 22, centerY);
      magnifierContext.lineTo(centerX + 22, centerY);
      magnifierContext.moveTo(centerX, centerY - 22);
      magnifierContext.lineTo(centerX, centerY + 22);
      magnifierContext.stroke();
      magnifierContext.strokeStyle = '#facc15';
      magnifierContext.lineWidth = 2;
      magnifierContext.stroke();
      magnifierContext.beginPath();
      magnifierContext.arc(centerX, centerY, 7, 0, Math.PI * 2);
      magnifierContext.strokeStyle = '#22d3ee';
      magnifierContext.lineWidth = 3;
      magnifierContext.stroke();
      magnifierContext.restore();
      magnifierLabel.textContent = `Titik ${pointLabel(index)} · 4×`;
    }

    function drawCalibration() {
      if (!state.sourceCanvas) return;
      const size = previewSize(state.sourceCanvas);
      if (canvas.width !== size.width) canvas.width = size.width;
      if (canvas.height !== size.height) canvas.height = size.height;
      context.drawImage(state.sourceCanvas, 0, 0, size.width, size.height);
      const points = state.points.map(point => ({ x: point.x * (size.width - 1), y: point.y * (size.height - 1) }));
      const screenScale = size.width / (canvas.getBoundingClientRect().width || size.width);
      const handleRadius = Math.max(10, 13 * screenScale);
      context.save();
      context.beginPath();
      points.forEach((point, index) => index ? context.lineTo(point.x, point.y) : context.moveTo(point.x, point.y));
      context.closePath();
      context.fillStyle = 'rgba(6,182,212,.12)';
      context.fill();
      context.strokeStyle = '#facc15';
      context.lineWidth = Math.max(2, 2 * screenScale);
      context.setLineDash([9 * screenScale, 6 * screenScale]);
      context.stroke();
      context.setLineDash([]);
      points.forEach((point, index) => {
        context.beginPath();
        context.arc(point.x, point.y, handleRadius, 0, Math.PI * 2);
        const active = state.dragIndex === index || state.activePoint === index;
        context.fillStyle = active ? '#facc15' : '#ef4444';
        context.fill();
        context.strokeStyle = '#fff';
        context.lineWidth = Math.max(2, 2 * screenScale);
        context.stroke();
        context.fillStyle = active ? '#111827' : '#fff';
        context.font = `700 ${Math.max(12, 12 * screenScale)}px sans-serif`;
        context.textAlign = 'center';
        context.textBaseline = 'middle';
        context.fillText(String.fromCharCode(65 + index), point.x, point.y);
      });
      context.restore();
    }

    function drawResult() {
      if (!state.resultCanvas) return;
      hideMagnifier();
      nudge.hidden = true;
      const size = previewSize(state.resultCanvas);
      canvas.width = size.width;
      canvas.height = size.height;
      context.drawImage(state.resultCanvas, 0, 0, size.width, size.height);
    }

    function resetPoints() {
      state.points = [{ x: .08, y: .08 }, { x: .92, y: .08 }, { x: .92, y: .92 }, { x: .08, y: .92 }];
      state.mode = 'calibrate';
      state.resultCanvas = null;
      state.resultBlob = null;
      updateActivePoint(0);
      edit.hidden = true;
      nudge.hidden = !state.sourceCanvas;
      primary.textContent = 'Lihat Hasil Top View';
      drawCalibration();
      setStatus('Seret titik A–D tepat ke empat sudut media.', 'info');
    }

    async function loadFile(file) {
      if (!file) return;
      state.busy = true;
      updatePrimaryState();
      setStatus('Membaca foto…', 'info');
      try {
        state.sourceCanvas = await loadImageFile(file);
        empty.hidden = true;
        reset.disabled = false;
        resetPoints();
      } catch (error) {
        setStatus(error.message || 'Foto gagal dibaca.', 'error');
      } finally {
        state.busy = false;
        updatePrimaryState();
        cameraInput.value = '';
        galleryInput.value = '';
      }
    }

    function returnToCalibration() {
      if (!state.sourceCanvas) return;
      state.mode = 'calibrate';
      state.resultCanvas = null;
      state.resultBlob = null;
      nudge.hidden = false;
      edit.hidden = true;
      primary.textContent = 'Lihat Hasil Top View';
      drawCalibration();
      setStatus('Perbaiki posisi titik, lalu lihat hasil lagi.', 'info');
      updatePrimaryState();
    }

    function disposeEditor(notifyCancel = false) {
      clearTimeout(state.magnifierTimer);
      clearTimeout(state.nudgeDelay);
      clearInterval(state.nudgeTimer);
      window.removeEventListener('pointerup', stopNudgeRepeat);
      window.removeEventListener('pointercancel', stopNudgeRepeat);
      overlay.remove();
      document.body.style.overflow = previousOverflow;
      if (activeEditor?.overlay === overlay) activeEditor = null;
      if (notifyCancel) options.onCancel?.();
    }

    function close() {
      if (!overlay.isConnected) return;
      disposeEditor(true);
    }

    function sourcePoints() {
      return state.points.map(point => ({
        x: point.x * (state.sourceCanvas.width - 1),
        y: point.y * (state.sourceCanvas.height - 1),
      }));
    }

    async function handlePrimary() {
      if (state.busy) return;
      const size = dimensions();
      if (!(size.widthCm > 0) || !(size.heightCm > 0)) {
        setStatus('Isi panjang A–B dan tinggi A–D terlebih dahulu.', 'error');
        return;
      }
      if (state.mode === 'result' && state.resultBlob) {
        state.busy = true;
        updatePrimaryState();
        setStatus('Menyimpan gambar referensi…', 'info');
        try {
          const result = await options.onComplete?.({
            blob: state.resultBlob,
            canvas: state.resultCanvas,
            widthCm: size.widthCm,
            heightCm: size.heightCm,
            points: sourcePoints(),
          });
          if (result !== false) {
            disposeEditor(false);
          }
        } catch (error) {
          setStatus(error.message || 'Gagal menyimpan hasil koreksi.', 'error');
        } finally {
          state.busy = false;
          updatePrimaryState();
        }
        return;
      }
      const checked = validateQuad(state.points);
      if (!checked.valid) {
        setStatus(checked.error, 'error');
        return;
      }
      state.busy = true;
      updatePrimaryState();
      reset.disabled = true;
      try {
        state.resultCanvas = await rectifyCanvas(state.sourceCanvas, sourcePoints(), size.widthCm, size.heightCm, {
          onProgress: value => setStatus(`Meratakan perspektif… ${Math.round(value * 100)}%`, 'info'),
        });
        state.resultBlob = await canvasToBlob(state.resultCanvas);
        state.mode = 'result';
        drawResult();
        edit.hidden = false;
        primary.textContent = 'Pakai sebagai Referensi';
        setStatus(`Preview top view ${size.widthCm} × ${size.heightCm} cm siap diperiksa.`, 'success');
      } catch (error) {
        setStatus(error.message || 'Foto gagal diratakan.', 'error');
      } finally {
        state.busy = false;
        reset.disabled = false;
        updatePrimaryState();
      }
    }

    function canvasPoint(event) {
      const rect = canvas.getBoundingClientRect();
      return {
        x: ((event.clientX - rect.left) / rect.width) * canvas.width,
        y: ((event.clientY - rect.top) / rect.height) * canvas.height,
        scale: canvas.width / rect.width,
      };
    }

    /** Caption: satu ketukan panah mengoreksi satu piksel; tahan tombol untuk mengulang secara terkendali. */
    function nudgeActivePoint(dx, dy) {
      if (!state.sourceCanvas || state.mode !== 'calibrate' || state.busy) return;
      state.points[state.activePoint] = nudgeNormalizedPoint(
        state.points[state.activePoint],
        dx,
        dy,
        state.sourceCanvas.width,
        state.sourceCanvas.height,
      );
      drawCalibration();
      drawMagnifier(state.activePoint);
      hideMagnifier(850);
      setStatus(`Titik ${pointLabel()} digeser ${dx || dy} piksel.`, 'info');
    }

    function stopNudgeRepeat() {
      clearTimeout(state.nudgeDelay);
      clearInterval(state.nudgeTimer);
      state.nudgeDelay = null;
      state.nudgeTimer = null;
    }

    canvas.addEventListener('pointerdown', event => {
      if (!state.sourceCanvas || state.mode !== 'calibrate' || state.busy) return;
      const pointer = canvasPoint(event);
      let nearest = -1;
      let distance = Infinity;
      state.points.forEach((point, index) => {
        const dx = (point.x * (canvas.width - 1)) - pointer.x;
        const dy = (point.y * (canvas.height - 1)) - pointer.y;
        const current = Math.hypot(dx, dy);
        if (current < distance) { distance = current; nearest = index; }
      });
      if (nearest < 0 || distance > (46 * pointer.scale)) return;
      state.dragIndex = nearest;
      updateActivePoint(nearest);
      canvas.setPointerCapture?.(event.pointerId);
      event.preventDefault();
      drawCalibration();
      drawMagnifier(nearest, event.clientX);
    });
    canvas.addEventListener('pointermove', event => {
      if (state.dragIndex < 0 || state.busy) return;
      const pointer = canvasPoint(event);
      state.points[state.dragIndex] = {
        x: Math.max(0, Math.min(1, pointer.x / (canvas.width - 1))),
        y: Math.max(0, Math.min(1, pointer.y / (canvas.height - 1))),
      };
      drawCalibration();
      drawMagnifier(state.dragIndex, event.clientX);
      event.preventDefault();
    });
    const endDrag = event => {
      if (state.dragIndex < 0) return;
      state.dragIndex = -1;
      canvas.releasePointerCapture?.(event.pointerId);
      drawCalibration();
      hideMagnifier(650);
    };
    canvas.addEventListener('pointerup', endDrag);
    canvas.addEventListener('pointercancel', endDrag);
    canvas.addEventListener('keydown', event => {
      const directions = { ArrowLeft: [-1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowRight: [1, 0] };
      const direction = directions[event.key];
      if (!direction) return;
      event.preventDefault();
      nudgeActivePoint(direction[0], direction[1]);
    });
    pointSelect.addEventListener('change', () => {
      updateActivePoint(pointSelect.value);
      drawCalibration();
      drawMagnifier(state.activePoint);
      hideMagnifier(1000);
      setStatus(`Titik ${pointLabel()} aktif · gunakan panah untuk koreksi 1 piksel.`, 'info');
    });

    nudge.querySelectorAll('button[data-dx]').forEach(button => {
      const dx = Number(button.dataset.dx) || 0;
      const dy = Number(button.dataset.dy) || 0;
      button.addEventListener('pointerdown', event => {
        event.preventDefault();
        stopNudgeRepeat();
        nudgeActivePoint(dx, dy);
        state.nudgeDelay = setTimeout(() => {
          state.nudgeTimer = setInterval(() => nudgeActivePoint(dx, dy), 90);
        }, 360);
      });
      button.addEventListener('keydown', event => {
        if ((event.key === 'Enter' || event.key === ' ') && !event.repeat) nudgeActivePoint(dx, dy);
      });
    });
    window.addEventListener('pointerup', stopNudgeRepeat);
    window.addEventListener('pointercancel', stopNudgeRepeat);

    overlay.querySelector('.perspective-camera').addEventListener('click', () => cameraInput.click());
    overlay.querySelector('.perspective-gallery').addEventListener('click', () => galleryInput.click());
    cameraInput.addEventListener('change', () => loadFile(cameraInput.files?.[0]));
    galleryInput.addEventListener('change', () => loadFile(galleryInput.files?.[0]));
    reset.addEventListener('click', resetPoints);
    edit.addEventListener('click', returnToCalibration);
    primary.addEventListener('click', handlePrimary);
    overlay.querySelector('.perspective-cancel').addEventListener('click', close);
    overlay.querySelector('.perspective-editor-close').addEventListener('click', close);
    [widthInput, heightInput].forEach(input => input.addEventListener('input', () => {
      input.value = input.value.replace(',', '.').replace(/[^0-9.]/g, '');
      if (state.mode === 'result') returnToCalibration();
      updatePrimaryState();
    }));

    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';
    activeEditor = { overlay, close, state };
    widthInput.focus();
    return activeEditor;
  }

  return {
    referenceDimension,
    referenceOutputSize,
    validateQuad,
    unitSquareToQuad,
    mapNormalizedPoint,
    nudgeNormalizedPoint,
    magnifierSourceWindow,
    loadImageFile,
    rectifyCanvas,
    canvasToBlob,
    openEditor,
  };
});
