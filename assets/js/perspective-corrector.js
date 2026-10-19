/**
 * Korektor foto mal untuk bidang persegi panjang dan bentuk bebas.
 * Caption: mode persegi meratakan perspektif, sedangkan mode bebas memakai
 * foto sebagai sketsa Polygon sebelum rusuk dan diagonal diukur di editor.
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
  const POLYGON_MIN_POINTS = 3;
  const POLYGON_MAX_POINTS = 24;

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

  function polygonSignedArea(points) {
    return points.reduce((sum, point, index) => {
      const next = points[(index + 1) % points.length];
      return sum + (point.x * next.y) - (next.x * point.y);
    }, 0) / 2;
  }

  function polygonOrientation(first, second, third) {
    return ((second.x - first.x) * (third.y - first.y)) - ((second.y - first.y) * (third.x - first.x));
  }

  function pointOnSegment(first, second, point, tolerance = 1e-7) {
    return Math.abs(polygonOrientation(first, second, point)) <= tolerance
      && point.x >= Math.min(first.x, second.x) - tolerance
      && point.x <= Math.max(first.x, second.x) + tolerance
      && point.y >= Math.min(first.y, second.y) - tolerance
      && point.y <= Math.max(first.y, second.y) + tolerance;
  }

  function polygonSegmentsIntersect(firstA, firstB, secondA, secondB) {
    const abA = polygonOrientation(firstA, firstB, secondA);
    const abB = polygonOrientation(firstA, firstB, secondB);
    const cdA = polygonOrientation(secondA, secondB, firstA);
    const cdB = polygonOrientation(secondA, secondB, firstB);
    if (((abA > 1e-7 && abB < -1e-7) || (abA < -1e-7 && abB > 1e-7))
      && ((cdA > 1e-7 && cdB < -1e-7) || (cdA < -1e-7 && cdB > 1e-7))) return true;
    return pointOnSegment(firstA, firstB, secondA)
      || pointOnSegment(firstA, firstB, secondB)
      || pointOnSegment(secondA, secondB, firstA)
      || pointOnSegment(secondA, secondB, firstB);
  }

  /** Caption: bentuk cekung diterima, tetapi garis silang dan titik berhimpit dihentikan sebelum menjadi Polygon. */
  function validatePolygon(points) {
    if (!Array.isArray(points) || points.length < POLYGON_MIN_POINTS) {
      return { valid: false, error: 'Bentuk bebas membutuhkan minimal tiga titik.' };
    }
    if (points.length > POLYGON_MAX_POINTS) {
      return { valid: false, error: `Bentuk bebas maksimal ${POLYGON_MAX_POINTS} titik.` };
    }
    const polygon = points.map(normalizedPoint);
    if (polygon.some(point => !Number.isFinite(point.x) || !Number.isFinite(point.y))) {
      return { valid: false, error: 'Koordinat titik foto tidak valid.' };
    }
    for (let index = 0; index < polygon.length; index += 1) {
      const next = polygon[(index + 1) % polygon.length];
      if (Math.hypot(next.x - polygon[index].x, next.y - polygon[index].y) <= 1e-5) {
        return { valid: false, error: 'Dua titik berdekatan masih berhimpit.' };
      }
    }
    for (let first = 0; first < polygon.length; first += 1) {
      const firstNext = (first + 1) % polygon.length;
      for (let second = first + 1; second < polygon.length; second += 1) {
        const secondNext = (second + 1) % polygon.length;
        const adjacent = first === second || firstNext === second || secondNext === first;
        if (!adjacent && polygonSegmentsIntersect(polygon[first], polygon[firstNext], polygon[second], polygon[secondNext])) {
          return { valid: false, error: 'Garis bentuk bebas tidak boleh saling menyilang.' };
        }
      }
    }
    const area = Math.abs(polygonSignedArea(polygon));
    if (area < 1e-5) return { valid: false, error: 'Titik bentuk bebas masih segaris.' };
    return { valid: true, points: polygon, area };
  }

  /** Caption: bingkai crop dan titik tekstur dihitung sama untuk file gambar dan editor ukuran Polygon. */
  function polygonReferenceFrame(points, sourceWidth, sourceHeight, options = {}) {
    const checked = validatePolygon(points);
    if (!checked.valid) throw new Error(checked.error);
    const width = Math.max(2, finiteNumber(sourceWidth));
    const height = Math.max(2, finiteNumber(sourceHeight));
    const pixels = checked.points.map(point => ({
      x: point.x * (width - 1),
      y: point.y * (height - 1),
    }));
    const spanX = Math.max(...pixels.map(point => point.x)) - Math.min(...pixels.map(point => point.x));
    const spanY = Math.max(...pixels.map(point => point.y)) - Math.min(...pixels.map(point => point.y));
    const padding = Math.max(16, Math.round(Math.max(spanX, spanY) * 0.06));
    const left = Math.max(0, Math.floor(Math.min(...pixels.map(point => point.x)) - padding));
    const top = Math.max(0, Math.floor(Math.min(...pixels.map(point => point.y)) - padding));
    const right = Math.min(width, Math.ceil(Math.max(...pixels.map(point => point.x)) + padding));
    const bottom = Math.min(height, Math.ceil(Math.max(...pixels.map(point => point.y)) + padding));
    const cropWidth = Math.max(2, right - left);
    const cropHeight = Math.max(2, bottom - top);
    const maxEdge = Math.max(640, finiteNumber(options.maxEdge) || DEFAULT_MAX_OUTPUT_EDGE);
    const scale = Math.min(1, maxEdge / Math.max(cropWidth, cropHeight));
    return {
      pixels,
      left,
      top,
      cropWidth,
      cropHeight,
      scale,
      outputWidth: Math.max(2, Math.round(cropWidth * scale)),
      outputHeight: Math.max(2, Math.round(cropHeight * scale)),
      referencePointsNormalized: pixels.map(point => [
        Number(((point.x - left) / cropWidth).toFixed(8)),
        Number(((point.y - top) / cropHeight).toFixed(8)),
      ]),
    };
  }

  /** Caption: skala 100 cm hanya menjaga proporsi foto; tidak pernah dianggap sebagai ukuran produksi. */
  function polygonGeometryFromPhoto(points, sourceWidth, sourceHeight, options = {}) {
    const checked = validatePolygon(points);
    if (!checked.valid) throw new Error(checked.error);
    const width = Math.max(2, finiteNumber(sourceWidth));
    const height = Math.max(2, finiteNumber(sourceHeight));
    const pixels = checked.points.map(point => ({
      x: point.x * (width - 1),
      y: point.y * (height - 1),
    }));
    const minPixelX = Math.min(...pixels.map(point => point.x));
    const minPixelY = Math.min(...pixels.map(point => point.y));
    const spanX = Math.max(...pixels.map(point => point.x)) - minPixelX;
    const spanY = Math.max(...pixels.map(point => point.y)) - minPixelY;
    const longestSpan = Math.max(spanX, spanY);
    if (!(longestSpan > 1)) throw new Error('Bentang titik bentuk bebas terlalu kecil.');
    const draftEdgeCm = Math.max(10, finiteNumber(options.draftEdgeCm) || 100);
    const scale = draftEdgeCm / longestSpan;
    const scaled = pixels.map(point => [point.x * scale, point.y * scale]);
    const minX = Math.min(...scaled.map(point => point[0]));
    const minY = Math.min(...scaled.map(point => point[1]));
    const polygonPointsCm = scaled.map(point => [
      Number((point[0] - minX).toFixed(4)),
      Number((point[1] - minY).toFixed(4)),
    ]);
    const maxX = Math.max(...polygonPointsCm.map(point => point[0]));
    const maxY = Math.max(...polygonPointsCm.map(point => point[1]));
    const sideLengthsCm = polygonPointsCm.map((point, index) => {
      const next = polygonPointsCm[(index + 1) % polygonPointsCm.length];
      return Number(Math.hypot(next[0] - point[0], next[1] - point[1]).toFixed(4));
    });
    const referenceFrame = polygonReferenceFrame(checked.points, width, height, options);
    return {
      polygonPointsCm,
      sideLengthsCm,
      widthCm: Number(maxX.toFixed(4)),
      heightCm: Number(maxY.toFixed(4)),
      sourcePoints: pixels,
      referencePointsNormalized: referenceFrame.referencePointsNormalized,
      measurementMode: 'photo-diagonal',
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

  /** Caption: foto bentuk bebas dipotong secukupnya dan diberi garis titik agar mudah dicocokkan saat produksi. */
  function polygonReferenceCanvas(sourceCanvas, points, options = {}) {
    if (!sourceCanvas?.width || !sourceCanvas?.height) throw new Error('Foto sumber belum tersedia.');
    const frame = polygonReferenceFrame(points, sourceCanvas.width, sourceCanvas.height, options);
    const { pixels, left, top, cropWidth, cropHeight, scale } = frame;
    const output = document.createElement('canvas');
    output.width = frame.outputWidth;
    output.height = frame.outputHeight;
    const context = output.getContext('2d', { alpha: false });
    context.drawImage(sourceCanvas, left, top, cropWidth, cropHeight, 0, 0, output.width, output.height);
    const mapped = pixels.map(point => ({ x: (point.x - left) * scale, y: (point.y - top) * scale }));
    context.save();
    context.beginPath();
    mapped.forEach((point, index) => index ? context.lineTo(point.x, point.y) : context.moveTo(point.x, point.y));
    context.closePath();
    context.strokeStyle = '#facc15';
    context.lineWidth = Math.max(2, 3 * scale);
    context.setLineDash([10 * scale, 6 * scale]);
    context.stroke();
    context.setLineDash([]);
    mapped.forEach((point, index) => {
      context.beginPath();
      context.arc(point.x, point.y, Math.max(8, 11 * scale), 0, Math.PI * 2);
      context.fillStyle = '#b91c1c';
      context.fill();
      context.strokeStyle = '#fff';
      context.lineWidth = Math.max(2, 2 * scale);
      context.stroke();
      context.fillStyle = '#fff';
      context.font = `700 ${Math.max(11, 12 * scale)}px sans-serif`;
      context.textAlign = 'center';
      context.textBaseline = 'middle';
      context.fillText(String.fromCharCode(65 + index), point.x, point.y);
    });
    context.restore();
    return output;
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
      resultPayload: null,
      points: [{ x: .08, y: .08 }, { x: .92, y: .08 }, { x: .92, y: .92 }, { x: .08, y: .92 }],
      dragIndex: -1,
      activePoint: 0,
      shapeMode: 'rectangle',
      mode: 'calibrate',
      busy: false,
      magnifierTimer: null,
      nudgeTimer: null,
      nudgeDelay: null,
    };
    const previousOverflow = document.body.style.overflow;
    const overlay = document.createElement('div');
    overlay.className = 'perspective-editor-overlay';
    overlay.innerHTML = `<section class="perspective-editor" role="dialog" aria-modal="true" aria-label="Buat mal dari foto">
      <header class="perspective-editor-head"><div><strong>Mal dari Foto</strong><span>Ratakan media persegi atau tandai setiap sudut bentuk bebas.</span></div><button type="button" class="perspective-editor-close" aria-label="Tutup">&times;</button></header>
      <div class="perspective-editor-body">
        <div class="perspective-mode-switch" role="group" aria-label="Jenis bentuk mal"><button type="button" data-shape-mode="rectangle" class="is-active" aria-pressed="true">Persegi Panjang</button><button type="button" data-shape-mode="polygon" aria-pressed="false">Bentuk Bebas</button></div>
        <div class="perspective-reference-fields">
          <label class="perspective-width-field"><span class="perspective-width-label">Panjang media A-B (cm)</span><input class="perspective-width" type="text" inputmode="decimal" placeholder="120"></label>
          <label class="perspective-height-field"><span>Tinggi media A-D (cm)</span><input class="perspective-height" type="text" inputmode="decimal" placeholder="240"></label>
          <div class="perspective-photo-actions"><input class="perspective-camera-input" type="file" accept="image/*" capture="environment"><input class="perspective-gallery-input" type="file" accept="image/*"><button type="button" class="perspective-camera">📷 Kamera</button><button type="button" class="perspective-gallery">▧ Galeri</button></div>
        </div>
        <div class="perspective-help"><b>Urutan sudut:</b> A kiri atas, B kanan atas, C kanan bawah, D kiri bawah. Pembesar 4× muncul saat titik digeser; gunakan panah untuk koreksi halus 1 piksel.</div>
        <div class="perspective-stage"><canvas class="perspective-canvas" width="960" height="540" tabindex="0" aria-label="Foto untuk mengatur titik sudut mal"></canvas><div class="perspective-empty">Isi ukuran acuan, lalu ambil atau pilih foto.</div><div class="perspective-magnifier" hidden><canvas width="180" height="180"></canvas><span>Titik A · 4×</span></div></div>
        <div class="perspective-stage-tools"><div class="perspective-polygon-tools" hidden><button type="button" class="perspective-add-point">+ Titik</button><button type="button" class="perspective-remove-point">Hapus Titik Aktif</button></div><button type="button" class="perspective-reset" disabled>Atur Ulang Titik</button><div class="perspective-nudge" hidden><label>Titik <select class="perspective-point-select" aria-label="Pilih titik yang disetel"></select></label><button type="button" data-dx="-1" data-dy="0" aria-label="Geser titik satu piksel ke kiri">←</button><button type="button" data-dx="0" data-dy="-1" aria-label="Geser titik satu piksel ke atas">↑</button><button type="button" data-dx="0" data-dy="1" aria-label="Geser titik satu piksel ke bawah">↓</button><button type="button" data-dx="1" data-dy="0" aria-label="Geser titik satu piksel ke kanan">→</button><small>1 px</small></div><span class="perspective-status" role="status" aria-live="polite">Belum ada foto.</span></div>
      </div>
      <footer class="perspective-editor-foot"><button type="button" class="perspective-cancel">Batal</button><button type="button" class="perspective-edit" hidden>Atur Sudut Lagi</button><button type="button" class="perspective-primary" disabled>Lihat Hasil Top View</button></footer>
    </section>`;
    const title = overlay.querySelector('.perspective-editor-head strong');
    if (options.title) title.textContent = String(options.title);
    const widthInput = overlay.querySelector('.perspective-width');
    const heightInput = overlay.querySelector('.perspective-height');
    const widthField = overlay.querySelector('.perspective-width-field');
    const heightField = overlay.querySelector('.perspective-height-field');
    const help = overlay.querySelector('.perspective-help');
    const polygonTools = overlay.querySelector('.perspective-polygon-tools');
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
      const sizeReady = state.shapeMode === 'polygon' || (size.widthCm > 0 && size.heightCm > 0);
      primary.disabled = state.busy || !state.sourceCanvas || !sizeReady;
    }

    function previewSize(source) {
      const maxWidth = 1100;
      const maxHeight = 680;
      const scale = Math.min(maxWidth / source.width, maxHeight / source.height, 1);
      return { width: Math.max(2, Math.round(source.width * scale)), height: Math.max(2, Math.round(source.height * scale)) };
    }

    function pointLabel(index = state.activePoint) {
      return String.fromCharCode(65 + Math.max(0, Math.min(POLYGON_MAX_POINTS - 1, Number(index) || 0)));
    }

    function updateActivePoint(index) {
      state.activePoint = Math.max(0, Math.min(state.points.length - 1, Number(index) || 0));
      pointSelect.value = String(state.activePoint);
    }

    function refreshPointSelect() {
      pointSelect.innerHTML = state.points.map((_, index) => `<option value="${index}">${pointLabel(index)}</option>`).join('');
      pointSelect.value = String(state.activePoint);
      overlay.querySelector('.perspective-remove-point').disabled = !state.sourceCanvas || state.points.length <= POLYGON_MIN_POINTS;
      overlay.querySelector('.perspective-add-point').disabled = !state.sourceCanvas || state.points.length >= POLYGON_MAX_POINTS;
    }

    /** Caption: pergantian mode mengubah aturan ukuran tanpa mencampur hasil persegi dan Polygon. */
    function setShapeMode(mode) {
      const nextMode = mode === 'polygon' ? 'polygon' : 'rectangle';
      if (state.shapeMode === nextMode && overlay.dataset.shapeMode) return;
      state.shapeMode = nextMode;
      overlay.dataset.shapeMode = nextMode;
      overlay.querySelectorAll('[data-shape-mode]').forEach(button => {
        const active = button.dataset.shapeMode === nextMode;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-pressed', String(active));
      });
      widthField.hidden = nextMode === 'polygon';
      heightField.hidden = nextMode === 'polygon';
      polygonTools.hidden = nextMode !== 'polygon';
      empty.textContent = nextMode === 'polygon'
        ? 'Ambil atau pilih foto, lalu tempatkan titik pada setiap pojok plat.'
        : 'Isi ukuran acuan, lalu ambil atau pilih foto.';
      help.innerHTML = nextMode === 'polygon'
        ? '<b>Bentuk bebas:</b> foto sedekat mungkin tegak lurus dan urutkan titik mengikuti tepi plat. Foto hanya menjadi sketsa; ukuran produksi diisi lewat rusuk dan diagonal pada langkah berikutnya.'
        : '<b>Urutan sudut:</b> A kiri atas, B kanan atas, C kanan bawah, D kiri bawah. Pembesar 4× muncul saat titik digeser; gunakan panah untuk koreksi halus 1 piksel.';
      resetPoints();
      updatePrimaryState();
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
      state.resultPayload = null;
      updateActivePoint(0);
      refreshPointSelect();
      edit.hidden = true;
      nudge.hidden = !state.sourceCanvas;
      primary.textContent = state.shapeMode === 'polygon' ? 'Lanjut Ukur Rusuk & Diagonal' : 'Lihat Hasil Top View';
      drawCalibration();
      setStatus(state.shapeMode === 'polygon'
        ? 'Seret titik mengikuti setiap pojok plat. Ukuran diisi setelah sketsa selesai.'
        : 'Seret titik A-D tepat ke empat sudut media.', 'info');
    }

    /** Caption: titik baru disisipkan setelah titik aktif agar urutan tepi plat tidak berubah. */
    function addPolygonPoint() {
      if (state.shapeMode !== 'polygon' || state.points.length >= POLYGON_MAX_POINTS || state.busy) return;
      const startIndex = state.activePoint;
      const endIndex = (startIndex + 1) % state.points.length;
      const start = state.points[startIndex];
      const end = state.points[endIndex];
      const insertedIndex = startIndex + 1;
      state.points.splice(insertedIndex, 0, { x: (start.x + end.x) / 2, y: (start.y + end.y) / 2 });
      updateActivePoint(insertedIndex);
      refreshPointSelect();
      drawCalibration();
      setStatus(`Titik ${pointLabel()} ditambahkan. Seret ke pojok plat berikutnya.`, 'info');
    }

    /** Caption: penghapusan hanya berlaku pada titik aktif dan berhenti pada tiga titik minimum. */
    function removePolygonPoint() {
      if (state.shapeMode !== 'polygon' || state.points.length <= POLYGON_MIN_POINTS || state.busy) return;
      const removedLabel = pointLabel();
      state.points.splice(state.activePoint, 1);
      updateActivePoint(Math.min(state.activePoint, state.points.length - 1));
      refreshPointSelect();
      drawCalibration();
      setStatus(`Titik ${removedLabel} dihapus. Periksa kembali urutan garis tepi.`, 'info');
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
      state.resultPayload = null;
      nudge.hidden = false;
      edit.hidden = true;
      primary.textContent = state.shapeMode === 'polygon' ? 'Lanjut Ukur Rusuk & Diagonal' : 'Lihat Hasil Top View';
      drawCalibration();
      setStatus('Perbaiki posisi titik, lalu periksa hasil lagi.', 'info');
      updatePrimaryState();
    }

    function disposeEditor(notifyCancel = false) {
      clearTimeout(state.magnifierTimer);
      clearTimeout(state.nudgeDelay);
      clearInterval(state.nudgeTimer);
      window.removeEventListener('pointerup', stopNudgeRepeat);
      window.removeEventListener('pointercancel', stopNudgeRepeat);
      document.removeEventListener('keydown', handleDialogKeydown);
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
      if (state.shapeMode === 'rectangle' && (!(size.widthCm > 0) || !(size.heightCm > 0))) {
        setStatus('Isi panjang A-B dan tinggi A-D terlebih dahulu.', 'error');
        return;
      }
      if (state.mode === 'result' && state.resultBlob) {
        state.busy = true;
        updatePrimaryState();
        setStatus('Menyimpan gambar referensi…', 'info');
        try {
          const result = await options.onComplete?.({
            ...state.resultPayload,
            blob: state.resultBlob,
            canvas: state.resultCanvas,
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
      const checked = state.shapeMode === 'polygon' ? validatePolygon(state.points) : validateQuad(state.points);
      if (!checked.valid) {
        setStatus(checked.error, 'error');
        return;
      }
      state.busy = true;
      updatePrimaryState();
      reset.disabled = true;
      try {
        if (state.shapeMode === 'polygon') {
          const geometry = polygonGeometryFromPhoto(
            state.points,
            state.sourceCanvas.width,
            state.sourceCanvas.height,
          );
          state.resultCanvas = polygonReferenceCanvas(state.sourceCanvas, state.points);
          state.resultPayload = { ...geometry, shapeMode: 'polygon', points: geometry.sourcePoints };
        } else {
          state.resultCanvas = await rectifyCanvas(state.sourceCanvas, sourcePoints(), size.widthCm, size.heightCm, {
            onProgress: value => setStatus(`Meratakan perspektif… ${Math.round(value * 100)}%`, 'info'),
          });
          state.resultPayload = {
            shapeMode: 'rectangle',
            widthCm: size.widthCm,
            heightCm: size.heightCm,
            points: sourcePoints(),
          };
        }
        state.resultBlob = await canvasToBlob(state.resultCanvas);
        state.mode = 'result';
        drawResult();
        edit.hidden = false;
        primary.textContent = state.shapeMode === 'polygon' ? 'Pakai dan Ukur Rusuk & Diagonal' : 'Pakai sebagai Referensi';
        setStatus(state.shapeMode === 'polygon'
          ? `Sketsa ${state.points.length} titik siap. Berikutnya, isi seluruh rusuk dan diagonal pengunci pada editor Polygon.`
          : `Preview top view ${size.widthCm} × ${size.heightCm} cm siap diperiksa.`, 'success');
      } catch (error) {
        setStatus(error.message || 'Foto gagal diratakan.', 'error');
      } finally {
        state.busy = false;
        reset.disabled = false;
        updatePrimaryState();
      }
    }

    function handleDialogKeydown(event) {
      if (event.key !== 'Escape' || state.busy) return;
      event.preventDefault();
      close();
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
      const checked = state.shapeMode === 'polygon' ? validatePolygon(state.points) : validateQuad(state.points);
      setStatus(checked.valid
        ? (state.shapeMode === 'polygon' ? 'Titik mengikuti sketsa. Lanjutkan atau tambah pojok lain.' : 'Empat sudut siap diperiksa.')
        : checked.error, checked.valid ? 'info' : 'error');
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
    overlay.querySelectorAll('[data-shape-mode]').forEach(button => button.addEventListener('click', () => setShapeMode(button.dataset.shapeMode)));
    overlay.querySelector('.perspective-add-point').addEventListener('click', addPolygonPoint);
    overlay.querySelector('.perspective-remove-point').addEventListener('click', removePolygonPoint);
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
    document.addEventListener('keydown', handleDialogKeydown);
    activeEditor = { overlay, close, state };
    overlay.dataset.shapeMode = 'rectangle';
    refreshPointSelect();
    widthInput.focus();
    return activeEditor;
  }

  return {
    POLYGON_MIN_POINTS,
    POLYGON_MAX_POINTS,
    referenceDimension,
    referenceOutputSize,
    validateQuad,
    validatePolygon,
    polygonGeometryFromPhoto,
    polygonReferenceFrame,
    unitSquareToQuad,
    mapNormalizedPoint,
    nudgeNormalizedPoint,
    magnifierSourceWindow,
    loadImageFile,
    rectifyCanvas,
    polygonReferenceCanvas,
    canvasToBlob,
    openEditor,
  };
});
