/**
 * Generator PDF foto referensi berskala produksi.
 *
 * Caption arsitektur:
 * - Semua foto disusun pada satu lembar dengan jarak aman agar importer tidak menumpuk halaman.
 * - Ukuran aplikasi tetap sentimeter dan baru dikonversi ke titik PDF pada tahap akhir.
 * - Foto Polygon diratakan melalui mesh affine; konteks luar dipertahankan sebanyak ruang lembar.
 * - PDF menyimpan tiap JPEG sebagai objek terpisah pada satu halaman agar tetap ringan dan presisi.
 */
(function attachReferencePdf(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.ReferencePdf = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createReferencePdf() {
  'use strict';

  const POINTS_PER_MM = 72 / 25.4;
  const MAX_PAGE_MM = 5080;
  const SHEET_GAP_MM = 20;
  const PROJECTIVE_GRID_DIVISIONS = 12;
  const MAX_RASTER_PIXELS = 12000000;
  const MAX_RASTER_EDGE = 8192;
  const POLYGON_REFERENCE_TRANSFORMS = new Set([
    'photo-polygon-v4-full-frame',
    'photo-polygon-v5-clean-full-frame',
  ]);
  const JPEG_START_OF_FRAME = new Set([0xc0,0xc1,0xc2,0xc3,0xc5,0xc6,0xc7,0xc9,0xca,0xcb,0xcd,0xce,0xcf]);

  function numberValue(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? value : 0;
    const parsed = Number.parseFloat(String(value ?? '').trim().replace(',', '.'));
    return Number.isFinite(parsed) ? parsed : 0;
  }

  function finitePoint(point) {
    if (!Array.isArray(point) || point.length < 2) return false;
    return point.slice(0, 2).every(value => {
      if (typeof value === 'number') return Number.isFinite(value);
      const normalized = String(value ?? '').trim().replace(',', '.');
      return normalized !== '' && Number.isFinite(Number(normalized));
    });
  }

  function safeFilename(value) {
    const clean = String(value || 'nota')
      .normalize('NFKD')
      .replace(/[^A-Za-z0-9_-]+/g, '-')
      .replace(/^-+|-+$/g, '');
    return clean || 'nota';
  }

  function formatNumber(value) {
    const rounded = Math.abs(value) < 0.0000005 ? 0 : value;
    return Number(rounded.toFixed(6)).toString();
  }

  function assertPageSize(widthMm, heightMm) {
    if (!(widthMm > 0.1) || !(heightMm > 0.1)) throw new Error('Ukuran fisik foto referensi belum valid.');
    if (widthMm > MAX_PAGE_MM || heightMm > MAX_PAGE_MM) {
      throw new Error(`Bentang foto melebihi batas halaman PDF ${MAX_PAGE_MM} mm.`);
    }
  }

  /** Caption: halaman kotak memakai ukuran koreksi perspektif, bukan resolusi piksel JPEG. */
  function rectanglePagePlan(item, itemIndex) {
    const widthCm = numberValue(item?.perspective_reference_width_cm ?? item?.panjang);
    const heightCm = numberValue(item?.perspective_reference_height_cm ?? item?.lebar);
    const widthMm = widthCm * 10;
    const heightMm = heightCm * 10;
    assertPageSize(widthMm, heightMm);
    return {
      kind: 'rectangle',
      itemIndex,
      imageUrl: String(item.perspective_reference_url || '').trim(),
      widthMm,
      heightMm,
      widthCm,
      heightCm,
      triangles: [],
      sourceNodes: [],
      destinationNodesCm: [],
    };
  }

  /** Caption: titik yang berimpit disatukan agar Delaunay tidak menghasilkan segitiga nol. */
  function nodeCollector() {
    const sourceNodes = [];
    const destinationNodes = [];
    const upsert = (source, destination, exact = false) => {
      const existing = sourceNodes.findIndex(point => Math.hypot(point[0] - source[0], point[1] - source[1]) <= 1e-8);
      if (existing >= 0) {
        if (exact) destinationNodes[existing] = [...destination];
        return existing;
      }
      sourceNodes.push([...source]);
      destinationNodes.push([...destination]);
      return sourceNodes.length - 1;
    };
    return { sourceNodes, destinationNodes, upsert };
  }

  /** Caption: grid rapat memecah homografi agar perspektif foto dapat diratakan secara akurat. */
  function addProjectiveGrid(collector, mapper, divisions = PROJECTIVE_GRID_DIVISIONS) {
    for (let row = 0; row <= divisions; row += 1) {
      const y = row / divisions;
      for (let column = 0; column <= divisions; column += 1) {
        const x = column / divisions;
        const destination = mapper([x, y]);
        if (!finitePoint(destination)) throw new Error('Perspektif foto tidak dapat diproyeksikan ke ukuran produksi.');
        collector.upsert([x, y], destination);
      }
    }
  }

  /** Caption: foto bentuk bebas baru dapat diekspor setelah seluruh ukuran wajib selesai dikunci. */
  function polygonPagePlan(item, itemIndex, vectorDesign) {
    const metrics = vectorDesign.polygonMetrics(item);
    const progress = vectorDesign.polygonMeasurementProgress(item);
    if (!metrics.valid || (progress.required && !progress.complete)) return null;

    const rawReferencePoints = Array.isArray(item?.polygon_photo_reference_points)
      ? item.polygon_photo_reference_points
      : [];
    const referencePoints = rawReferencePoints.map(point => [numberValue(point?.[0]), numberValue(point?.[1])]);
    if (referencePoints.length !== metrics.rawPointsCm.length || !referencePoints.every(finitePoint)) return null;
    if (referencePoints.some(point => point[0] < 0 || point[0] > 1 || point[1] < 0 || point[1] > 1)) return null;

    const destinationPoints = metrics.rawPointsCm.map(point => [...point]);
    const collector = nodeCollector();
    if (referencePoints.length === 3) {
      const affine = vectorDesign.polygonTriangleAffineMatrix(referencePoints, destinationPoints);
      if (!affine) return null;
      [[0,0],[1,0],[1,1],[0,1]].forEach(point => collector.upsert(point, [
        (affine[0] * point[0]) + (affine[2] * point[1]) + affine[4],
        (affine[1] * point[0]) + (affine[3] * point[1]) + affine[5],
      ]));
    } else {
      const projective = vectorDesign.polygonProjectiveFitMatrix(referencePoints, destinationPoints);
      if (!projective) return null;
      addProjectiveGrid(collector, point => vectorDesign.polygonMapProjectivePoint(projective, point));
    }
    referencePoints.forEach((point, index) => collector.upsert(point, destinationPoints[index], true));

    const xValues = collector.destinationNodes.map(point => point[0]);
    const yValues = collector.destinationNodes.map(point => point[1]);
    const minX = Math.min(...xValues);
    const minY = Math.min(...yValues);
    const maxX = Math.max(...xValues);
    const maxY = Math.max(...yValues);
    const widthCm = maxX - minX;
    const heightCm = maxY - minY;
    const widthMm = widthCm * 10;
    const heightMm = heightCm * 10;
    assertPageSize(widthMm, heightMm);

    const triangles = vectorDesign.polygonDelaunayTriangles(collector.sourceNodes);
    if (!triangles.length) return null;
    const referenceTransform = String(item?.reference_transform || '');
    return {
      kind: 'polygon',
      itemIndex,
      imageUrl: String(item.perspective_reference_url || '').trim(),
      referenceTransform,
      repairLegacyOverlay: referenceTransform === 'photo-polygon-v4-full-frame',
      referencePointsNormalized: referencePoints.map(point => [...point]),
      widthMm,
      heightMm,
      widthCm,
      heightCm,
      sourceNodes: collector.sourceNodes,
      destinationNodesCm: collector.destinationNodes.map(point => [point[0] - minX, point[1] - minY]),
      outlinePointsCm: metrics.rawPointsCm.map(point => [point[0] - minX, point[1] - minY]),
      diagonalGuides: metrics.distanceConstraintsCm.map(constraint => ({
        from: constraint.from,
        to: constraint.to,
      })),
      triangles,
    };
  }

  /** Caption: satu perencana menjadi penjaga tombol UI dan generator supaya keduanya tidak berbeda aturan. */
  function referencePagePlan(item, itemIndex, vectorDesign) {
    const imageUrl = String(item?.perspective_reference_url || '').trim();
    if (!imageUrl || !vectorDesign) return null;
    const type = vectorDesign.itemType(item);
    if (type === 'tangga') return null;
    if (type === 'polygon') {
      if (String(item?.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal') return null;
      if (!POLYGON_REFERENCE_TRANSFORMS.has(String(item?.reference_transform || ''))) return null;
      return polygonPagePlan(item, itemIndex, vectorDesign);
    }
    return rectanglePagePlan(item, itemIndex);
  }

  function pagePlans(items, vectorDesign) {
    if (!vectorDesign) return [];
    return (Array.isArray(items) ? items : []).map((item, index) => {
      try { return referencePagePlan(item, index, vectorDesign); } catch (error) { return null; }
    }).filter(Boolean);
  }

  /** Caption: visibilitas tombol hanya memeriksa kelengkapan agar detail Nota tidak membangun mesh dua kali. */
  function isReferenceExportable(item, vectorDesign) {
    if (!String(item?.perspective_reference_url || '').trim() || !vectorDesign) return false;
    const type = vectorDesign.itemType(item);
    if (type === 'tangga') return false;
    if (type !== 'polygon') {
      const widthMm = numberValue(item?.perspective_reference_width_cm ?? item?.panjang) * 10;
      const heightMm = numberValue(item?.perspective_reference_height_cm ?? item?.lebar) * 10;
      return widthMm > 0.1 && heightMm > 0.1 && widthMm <= MAX_PAGE_MM && heightMm <= MAX_PAGE_MM;
    }
    if (String(item?.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal') return false;
    if (!POLYGON_REFERENCE_TRANSFORMS.has(String(item?.reference_transform || ''))) return false;
    const metrics = vectorDesign.polygonMetrics(item);
    const progress = vectorDesign.polygonMeasurementProgress(item);
    const references = Array.isArray(item?.polygon_photo_reference_points) ? item.polygon_photo_reference_points : [];
    return metrics.valid
      && (!progress.required || progress.complete)
      && references.length === metrics.rawPointsCm.length
      && references.every(point => finitePoint(point)
        && numberValue(point[0]) >= 0 && numberValue(point[0]) <= 1
        && numberValue(point[1]) >= 0 && numberValue(point[1]) <= 1);
  }

  function hasExportableReferences(items, vectorDesign) {
    return (Array.isArray(items) ? items : []).some(item => isReferenceExportable(item, vectorDesign));
  }

  /** Caption: parser membaca ukuran dan kanal JPEG tanpa library PDF eksternal. */
  function parseJpeg(bytes) {
    const data = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes || []);
    if (data.length < 4 || data[0] !== 0xff || data[1] !== 0xd8) throw new Error('File referensi bukan JPEG yang valid.');
    let offset = 2;
    while (offset + 3 < data.length) {
      while (offset < data.length && data[offset] === 0xff) offset += 1;
      const marker = data[offset];
      offset += 1;
      if (marker === 0xd9 || marker === 0xda) break;
      if (marker === 0x01 || (marker >= 0xd0 && marker <= 0xd7)) continue;
      if (offset + 1 >= data.length) break;
      const length = (data[offset] << 8) | data[offset + 1];
      if (length < 2 || offset + length > data.length) break;
      if (JPEG_START_OF_FRAME.has(marker) && length >= 8) {
        const height = (data[offset + 3] << 8) | data[offset + 4];
        const width = (data[offset + 5] << 8) | data[offset + 6];
        const components = data[offset + 7];
        if (!(width > 0) || !(height > 0)) break;
        return {
          bytes: data,
          width,
          height,
          components,
          colorSpace: components === 1 ? '/DeviceGray' : (components === 4 ? '/DeviceCMYK' : '/DeviceRGB'),
        };
      }
      offset += length;
    }
    throw new Error('Ukuran JPEG referensi tidak dapat dibaca.');
  }

  function canvasToJpeg(canvas) {
    return new Promise((resolve, reject) => {
      canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('Foto referensi gagal dikonversi ke JPEG.')), 'image/jpeg', 0.94);
    });
  }

  /** Caption: resolusi hasil mengikuti jumlah piksel foto sumber tanpa membuat kanvas raksasa karena ukuran fisik halaman. */
  function polygonRasterSize(plan, sourceWidth, sourceHeight) {
    const aspect = numberValue(plan?.widthMm) / numberValue(plan?.heightMm);
    if (!(aspect > 0) || !(sourceWidth > 0) || !(sourceHeight > 0)) throw new Error('Ukuran raster foto Polygon belum valid.');
    const pixelCount = Math.min(sourceWidth * sourceHeight, MAX_RASTER_PIXELS);
    let width = Math.max(1, Math.round(Math.sqrt(pixelCount * aspect)));
    let height = Math.max(1, Math.round(width / aspect));
    const edgeScale = Math.min(1, MAX_RASTER_EDGE / Math.max(width, height));
    if (edgeScale < 1) {
      width = Math.max(1, Math.round(width * edgeScale));
      height = Math.max(1, Math.round(height * edgeScale));
    }
    return { width, height };
  }

  function pixelOffset(x, y, width) {
    return ((y * width) + x) * 4;
  }

  function distanceToSegment(x, y, start, end) {
    const dx = end[0] - start[0];
    const dy = end[1] - start[1];
    const lengthSquared = (dx * dx) + (dy * dy);
    if (lengthSquared <= 0.000001) return Math.hypot(x - start[0], y - start[1]);
    const ratio = Math.max(0, Math.min(1, (((x - start[0]) * dx) + ((y - start[1]) * dy)) / lengthSquared));
    return Math.hypot(x - (start[0] + (ratio * dx)), y - (start[1] + (ratio * dy)));
  }

  /** Caption: warna kuning editor dikenali hanya di koridor rusuk agar warna asli foto lain tidak ikut dihapus. */
  function isLegacyGuidePixel(data, offset) {
    const red = data[offset];
    const green = data[offset + 1];
    const blue = data[offset + 2];
    return red >= 85
      && green >= 70
      && blue <= 155
      && red >= blue * 1.3
      && green >= blue * 1.2
      && Math.abs(red - green) <= 95;
  }

  /** Caption: overlay editor versi lama diperbaiki lokal dari piksel tetangga sebelum foto dimasukkan ke PDF. */
  function repairLegacyOverlayPixels(data, width, height, referencePoints) {
    if (!(data instanceof Uint8ClampedArray) || !(width > 0) || !(height > 0)) return 0;
    const points = (Array.isArray(referencePoints) ? referencePoints : [])
      .filter(finitePoint)
      .map(point => [numberValue(point[0]) * (width - 1), numberValue(point[1]) * (height - 1)]);
    if (points.length < 3) return 0;

    const mask = new Uint8Array(width * height);
    const baseSize = Math.min(width, height);
    const lineRadius = Math.max(3, Math.round(baseSize * 0.005));
    const markerRadius = Math.max(10, Math.round(baseSize * 0.016));
    const markerRadiusSquared = markerRadius * markerRadius;

    points.forEach((start, index) => {
      const end = points[(index + 1) % points.length];
      const minX = Math.max(0, Math.floor(Math.min(start[0], end[0]) - lineRadius));
      const maxX = Math.min(width - 1, Math.ceil(Math.max(start[0], end[0]) + lineRadius));
      const minY = Math.max(0, Math.floor(Math.min(start[1], end[1]) - lineRadius));
      const maxY = Math.min(height - 1, Math.ceil(Math.max(start[1], end[1]) + lineRadius));
      for (let y = minY; y <= maxY; y += 1) {
        for (let x = minX; x <= maxX; x += 1) {
          if (distanceToSegment(x, y, start, end) > lineRadius) continue;
          const offset = pixelOffset(x, y, width);
          if (isLegacyGuidePixel(data, offset)) mask[(y * width) + x] = 1;
        }
      }
    });

    const guidePixels = new Uint8Array(mask);
    const guideDilation = Math.max(2, Math.round(baseSize * 0.003));
    for (let y = 0; y < height; y += 1) {
      for (let x = 0; x < width; x += 1) {
        if (!guidePixels[(y * width) + x]) continue;
        for (let dy = -guideDilation; dy <= guideDilation; dy += 1) {
          for (let dx = -guideDilation; dx <= guideDilation; dx += 1) {
            if ((dx * dx) + (dy * dy) > guideDilation * guideDilation) continue;
            const targetX = x + dx;
            const targetY = y + dy;
            if (targetX >= 0 && targetX < width && targetY >= 0 && targetY < height) {
              mask[(targetY * width) + targetX] = 1;
            }
          }
        }
      }
    }

    points.forEach(point => {
      const minX = Math.max(0, Math.floor(point[0] - markerRadius));
      const maxX = Math.min(width - 1, Math.ceil(point[0] + markerRadius));
      const minY = Math.max(0, Math.floor(point[1] - markerRadius));
      const maxY = Math.min(height - 1, Math.ceil(point[1] + markerRadius));
      for (let y = minY; y <= maxY; y += 1) {
        for (let x = minX; x <= maxX; x += 1) {
          if (((x - point[0]) ** 2) + ((y - point[1]) ** 2) <= markerRadiusSquared) {
            mask[(y * width) + x] = 1;
          }
        }
      }
    });

    const original = new Uint8ClampedArray(data);
    const directions = [[1,0],[-1,0],[0,1],[0,-1],[1,1],[1,-1],[-1,1],[-1,-1]];
    const maxSearch = Math.max(18, markerRadius + lineRadius + 8);
    let repaired = 0;
    for (let y = 0; y < height; y += 1) {
      for (let x = 0; x < width; x += 1) {
        if (!mask[(y * width) + x]) continue;
        const samples = [];
        directions.forEach(direction => {
          for (let distance = 1; distance <= maxSearch; distance += 1) {
            const sampleX = x + (direction[0] * distance);
            const sampleY = y + (direction[1] * distance);
            if (sampleX < 0 || sampleX >= width || sampleY < 0 || sampleY >= height) break;
            if (mask[(sampleY * width) + sampleX]) continue;
            const offset = pixelOffset(sampleX, sampleY, width);
            samples.push([original[offset], original[offset + 1], original[offset + 2]]);
            break;
          }
        });
        if (!samples.length) continue;
        const target = pixelOffset(x, y, width);
        for (let channel = 0; channel < 3; channel += 1) {
          data[target + channel] = Math.round(samples.reduce((sum, sample) => sum + sample[channel], 0) / samples.length);
        }
        repaired += 1;
      }
    }
    return repaired;
  }

  /** Caption: decoder bersama memastikan konversi dan perataan perspektif memakai sumber piksel yang sama. */
  async function blobToCanvas(blob, plan = null) {
    if (typeof document === 'undefined') throw new Error('Format foto referensi belum didukung untuk PDF.');
    let bitmap = null;
    let objectUrl = '';
    try {
      if (typeof createImageBitmap === 'function') {
        bitmap = await createImageBitmap(blob);
      } else {
        objectUrl = URL.createObjectURL(blob);
        bitmap = await new Promise((resolve, reject) => {
          const image = new Image();
          image.onload = () => resolve(image);
          image.onerror = () => reject(new Error('Foto referensi tidak dapat dibuka.'));
          image.src = objectUrl;
        });
      }
      const canvas = document.createElement('canvas');
      canvas.width = bitmap.width || bitmap.naturalWidth;
      canvas.height = bitmap.height || bitmap.naturalHeight;
      const context = canvas.getContext('2d', { alpha: false, willReadFrequently: Boolean(plan?.repairLegacyOverlay) });
      context.fillStyle = '#fff';
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      if (plan?.repairLegacyOverlay) {
        const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
        repairLegacyOverlayPixels(pixels.data, canvas.width, canvas.height, plan.referencePointsNormalized);
        context.putImageData(pixels, 0, 0);
      }
      return canvas;
    } finally {
      bitmap?.close?.();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    }
  }

  /** Caption: foto Polygon diratakan sekali menjadi satu raster agar pembaca PDF tidak merender ratusan potongan. */
  function rasterizePolygonCanvas(sourceCanvas, plan, vectorDesign) {
    if (!sourceCanvas?.width || !sourceCanvas?.height || !vectorDesign) throw new Error('Foto Polygon belum siap diratakan.');
    const size = polygonRasterSize(plan, sourceCanvas.width, sourceCanvas.height);
    const output = document.createElement('canvas');
    output.width = size.width;
    output.height = size.height;
    const context = output.getContext('2d', { alpha: false });
    context.fillStyle = '#fff';
    context.fillRect(0, 0, output.width, output.height);
    context.imageSmoothingEnabled = true;
    context.imageSmoothingQuality = 'high';
    let drawn = 0;
    plan.triangles.forEach(indices => {
      const source = indices.map(index => [
        plan.sourceNodes[index][0] * sourceCanvas.width,
        plan.sourceNodes[index][1] * sourceCanvas.height,
      ]);
      const destination = indices.map(index => [
        (plan.destinationNodesCm[index][0] / plan.widthCm) * output.width,
        (plan.destinationNodesCm[index][1] / plan.heightCm) * output.height,
      ]);
      const matrix = vectorDesign.polygonTriangleAffineMatrix(source, destination);
      if (!matrix) return;
      const clip = expandedTriangle(destination, 0.75);
      context.save();
      context.beginPath();
      context.moveTo(clip[0][0], clip[0][1]);
      context.lineTo(clip[1][0], clip[1][1]);
      context.lineTo(clip[2][0], clip[2][1]);
      context.closePath();
      context.clip();
      context.setTransform(...matrix);
      context.drawImage(sourceCanvas, 0, 0);
      context.restore();
      drawn += 1;
    });
    if (!drawn) throw new Error('Perspektif foto Polygon tidak dapat diratakan.');
    return output;
  }

  /** Caption: format gambar dan overlay lama diproses lokal; foto pelanggan tidak dikirim ke layanan lain. */
  async function convertBlobToJpeg(blob, plan = null) {
    const canvas = await blobToCanvas(blob, plan);
    const jpeg = await canvasToJpeg(canvas);
    return parseJpeg(new Uint8Array(await jpeg.arrayBuffer()));
  }

  async function rasterizePolygonBlob(blob, plan, vectorDesign) {
    const source = await blobToCanvas(blob, plan);
    const flattened = rasterizePolygonCanvas(source, plan, vectorDesign);
    const jpeg = await canvasToJpeg(flattened);
    return {
      ...parseJpeg(new Uint8Array(await jpeg.arrayBuffer())),
      flattenedPerspective: true,
    };
  }

  async function loadReferenceImage(url, fetchImpl, plan = null, vectorDesign = null) {
    const response = await fetchImpl(url, { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) throw new Error(`Foto referensi gagal dimuat (HTTP ${response.status}).`);
    const blob = await response.blob();
    if (plan?.kind === 'polygon') return rasterizePolygonBlob(blob, plan, vectorDesign);
    const bytes = new Uint8Array(await blob.arrayBuffer());
    try {
      return parseJpeg(bytes);
    } catch (error) {
      return convertBlobToJpeg(blob, plan);
    }
  }

  function concatBytes(chunks) {
    const length = chunks.reduce((sum, chunk) => sum + chunk.length, 0);
    const output = new Uint8Array(length);
    let offset = 0;
    chunks.forEach(chunk => {
      output.set(chunk, offset);
      offset += chunk.length;
    });
    return output;
  }

  function asciiBytes(value) {
    return new TextEncoder().encode(String(value));
  }

  function streamObject(dictionary, bytes) {
    return concatBytes([
      asciiBytes(`<< ${dictionary} /Length ${bytes.length} >>\nstream\n`),
      bytes,
      asciiBytes('\nendstream'),
    ]);
  }

  /** Caption: tata letak rak mencoba beberapa lebar dan memilih lembar ringkas tanpa mengubah skala foto. */
  function sheetLayout(plans, options = {}) {
    if (!Array.isArray(plans) || !plans.length) throw new Error('Tidak ada foto referensi untuk ditata.');
    const gapMm = Math.max(0, numberValue(options.gapMm ?? SHEET_GAP_MM));
    const maximumMm = Math.min(MAX_PAGE_MM, numberValue(options.maximumMm) || MAX_PAGE_MM);
    const normalized = plans.map((plan, index) => {
      const widthMm = numberValue(plan?.widthMm);
      const heightMm = numberValue(plan?.heightMm);
      assertPageSize(widthMm, heightMm);
      if (widthMm > maximumMm || heightMm > maximumMm) {
        throw new Error(`Foto ke-${index + 1} melebihi batas lembar PDF ${maximumMm} mm.`);
      }
      return { plan, widthMm, heightMm };
    });
    const minimumWidth = Math.max(...normalized.map(item => item.widthMm));
    const candidateWidths = new Set([minimumWidth, maximumMm]);
    const stepMm = Math.max(10, Math.ceil((maximumMm - minimumWidth) / 240));
    for (let widthMm = minimumWidth; widthMm < maximumMm; widthMm += stepMm) candidateWidths.add(Math.min(widthMm, maximumMm));
    normalized.forEach((item, startIndex) => {
      let rowWidth = 0;
      for (let index = startIndex; index < normalized.length; index += 1) {
        rowWidth += normalized[index].widthMm + (index === startIndex ? 0 : gapMm);
        if (rowWidth <= maximumMm) candidateWidths.add(Math.max(minimumWidth, rowWidth));
      }
    });

    let best = null;
    [...candidateWidths].sort((first, second) => first - second).forEach(limitWidthMm => {
      let xMm = 0;
      let topMm = 0;
      let rowHeightMm = 0;
      let usedWidthMm = 0;
      const placements = [];
      normalized.forEach(item => {
        if (xMm > 0 && xMm + item.widthMm > limitWidthMm + 0.000001) {
          xMm = 0;
          topMm += rowHeightMm + gapMm;
          rowHeightMm = 0;
        }
        placements.push({
          plan: item.plan,
          xMm,
          topMm,
          widthMm: item.widthMm,
          heightMm: item.heightMm,
        });
        usedWidthMm = Math.max(usedWidthMm, xMm + item.widthMm);
        rowHeightMm = Math.max(rowHeightMm, item.heightMm);
        xMm += item.widthMm + gapMm;
      });
      const heightMm = topMm + rowHeightMm;
      if (heightMm > maximumMm + 0.000001) return;
      const area = usedWidthMm * heightMm;
      const longestEdge = Math.max(usedWidthMm, heightMm);
      const candidate = { widthMm: usedWidthMm, heightMm, gapMm, placements, area, longestEdge };
      if (!best || area < best.area - 0.000001 || (Math.abs(area - best.area) <= 0.000001 && longestEdge < best.longestEdge)) {
        best = candidate;
      }
    });
    if (!best) {
      throw new Error(`Semua foto tidak muat pada satu lembar PDF ${maximumMm} × ${maximumMm} mm tanpa mengubah skala 1:1.`);
    }
    return {
      widthMm: best.widthMm,
      heightMm: best.heightMm,
      gapMm: best.gapMm,
      placements: best.placements,
    };
  }

  /** Caption: fallback hanya memangkas konteks luar Polygon; garis Mal dan skala fisiknya tetap utuh. */
  function cropPolygonContext(plan, marginCm) {
    const outline = Array.isArray(plan?.outlinePointsCm) ? plan.outlinePointsCm : [];
    if (plan?.kind !== 'polygon' || outline.length < 3) return plan;
    const xValues = outline.map(point => numberValue(point?.[0]));
    const yValues = outline.map(point => numberValue(point?.[1]));
    const margin = Math.max(0, numberValue(marginCm));
    const leftCm = Math.max(0, Math.min(...xValues) - margin);
    const topCm = Math.max(0, Math.min(...yValues) - margin);
    const rightCm = Math.min(plan.widthCm, Math.max(...xValues) + margin);
    const bottomCm = Math.min(plan.heightCm, Math.max(...yValues) + margin);
    const widthCm = rightCm - leftCm;
    const heightCm = bottomCm - topCm;
    if (!(widthCm > 0.01) || !(heightCm > 0.01)) return plan;
    const cropped = leftCm > 0.000001
      || topCm > 0.000001
      || rightCm < plan.widthCm - 0.000001
      || bottomCm < plan.heightCm - 0.000001;
    if (!cropped) return plan;
    return {
      ...plan,
      widthCm,
      heightCm,
      widthMm: widthCm * 10,
      heightMm: heightCm * 10,
      destinationNodesCm: plan.destinationNodesCm.map(point => [point[0] - leftCm, point[1] - topCm]),
      outlinePointsCm: outline.map(point => [point[0] - leftCm, point[1] - topCm]),
      contextCropped: true,
      contextMarginCm: margin,
    };
  }

  /** Caption: margin konteks terbesar dicari otomatis agar semua Mal tetap masuk satu lembar 1:1. */
  function plansForSingleSheet(plans) {
    try {
      return { plans, sheet:sheetLayout(plans), contextCropped:false };
    } catch (fullFrameError) {
      const minimumPlans = plans.map(plan => cropPolygonContext(plan, 0));
      let best;
      try {
        best = { plans:minimumPlans, sheet:sheetLayout(minimumPlans), contextCropped:true };
      } catch (minimumError) {
        throw fullFrameError;
      }
      let lowerCm = 0;
      let upperCm = MAX_PAGE_MM / 10;
      for (let attempt = 0; attempt < 20; attempt += 1) {
        const marginCm = (lowerCm + upperCm) / 2;
        const candidatePlans = plans.map(plan => cropPolygonContext(plan, marginCm));
        try {
          const sheet = sheetLayout(candidatePlans);
          best = { plans:candidatePlans, sheet, contextCropped:true };
          lowerCm = marginCm;
        } catch (error) {
          upperCm = marginCm;
        }
      }
      return best;
    }
  }

  /** Caption: clip dilebarkan seperempat titik untuk menutup garis rambut antarsegitiga. */
  function expandedTriangle(points, padding = 0.25) {
    const center = points.reduce((sum, point) => [sum[0] + point[0], sum[1] + point[1]], [0, 0])
      .map(value => value / points.length);
    return points.map(point => {
      const dx = point[0] - center[0];
      const dy = point[1] - center[1];
      const length = Math.hypot(dx, dy) || 1;
      return [point[0] + ((dx / length) * padding), point[1] + ((dy / length) * padding)];
    });
  }

  function rectanglePageContent(plan, placement = null, sheetHeightMm = plan.heightMm, imageName = 'Im0') {
    const widthPt = plan.widthMm * POINTS_PER_MM;
    const heightPt = plan.heightMm * POINTS_PER_MM;
    const xPt = numberValue(placement?.xMm) * POINTS_PER_MM;
    const yPt = (sheetHeightMm - numberValue(placement?.topMm) - plan.heightMm) * POINTS_PER_MM;
    return `q\n${formatNumber(widthPt)} 0 0 ${formatNumber(heightPt)} ${formatNumber(xPt)} ${formatNumber(yPt)} cm\n/${imageName} Do\nQ\n`;
  }

  /** Caption: setiap segitiga menambahkan posisi lembar pada koordinat fisik foto Polygon. */
  function polygonPageContent(plan, vectorDesign, placement = null, sheetHeightMm = plan.heightMm, imageName = 'Im0') {
    const xPt = numberValue(placement?.xMm) * POINTS_PER_MM;
    const topPt = numberValue(placement?.topMm) * POINTS_PER_MM;
    const sheetHeightPt = sheetHeightMm * POINTS_PER_MM;
    const clipLeftPt = numberValue(placement?.xMm) * POINTS_PER_MM;
    const clipBottomPt = (sheetHeightMm - numberValue(placement?.topMm) - plan.heightMm) * POINTS_PER_MM;
    const lines = [
      'q',
      `${formatNumber(clipLeftPt)} ${formatNumber(clipBottomPt)} ${formatNumber(plan.widthMm * POINTS_PER_MM)} ${formatNumber(plan.heightMm * POINTS_PER_MM)} re W n`,
    ];
    plan.triangles.forEach(indices => {
      const source = indices.map(index => [plan.sourceNodes[index][0], 1 - plan.sourceNodes[index][1]]);
      const destination = indices.map(index => {
        const point = plan.destinationNodesCm[index];
        return [xPt + (point[0] * 10 * POINTS_PER_MM), sheetHeightPt - topPt - (point[1] * 10 * POINTS_PER_MM)];
      });
      const matrix = vectorDesign.polygonTriangleAffineMatrix(source, destination);
      if (!matrix) return;
      const clip = expandedTriangle(destination);
      lines.push('q');
      lines.push(`${formatNumber(clip[0][0])} ${formatNumber(clip[0][1])} m ${formatNumber(clip[1][0])} ${formatNumber(clip[1][1])} l ${formatNumber(clip[2][0])} ${formatNumber(clip[2][1])} l h W n`);
      lines.push(`${matrix.map(formatNumber).join(' ')} cm`);
      lines.push(`/${imageName} Do`);
      lines.push('Q');
    });
    if (lines.length === 2) throw new Error('Mesh foto referensi tidak dapat dibuat.');
    lines.push('Q');
    return `${lines.join('\n')}\n`;
  }

  /** Caption: outline solid dan diagonal putus-putus ditulis sebagai path PDF asli di atas foto, tanpa kontrol editor. */
  function polygonCalibrationContent(plan, placement = null, sheetHeightMm = plan.heightMm) {
    const points = Array.isArray(plan?.outlinePointsCm) ? plan.outlinePointsCm : [];
    if (points.length < 3) return '';
    const xPt = numberValue(placement?.xMm) * POINTS_PER_MM;
    const topPt = numberValue(placement?.topMm) * POINTS_PER_MM;
    const sheetHeightPt = sheetHeightMm * POINTS_PER_MM;
    const pagePoint = point => [
      xPt + (numberValue(point?.[0]) * 10 * POINTS_PER_MM),
      sheetHeightPt - topPt - (numberValue(point?.[1]) * 10 * POINTS_PER_MM),
    ];
    const outline = points.map(pagePoint);
    const lines = [
      'q',
      '1 0.62 0 RG',
      '1.4 w',
      '1 J',
      '1 j',
      '[] 0 d',
      `${formatNumber(outline[0][0])} ${formatNumber(outline[0][1])} m`,
      ...outline.slice(1).map(point => `${formatNumber(point[0])} ${formatNumber(point[1])} l`),
      'h S',
    ];
    const diagonals = Array.isArray(plan.diagonalGuides) ? plan.diagonalGuides : [];
    if (diagonals.length) {
      lines.push('[8 5] 0 d');
      diagonals.forEach(guide => {
        const first = outline[Number(guide?.from)];
        const second = outline[Number(guide?.to)];
        if (!first || !second) return;
        lines.push(`${formatNumber(first[0])} ${formatNumber(first[1])} m ${formatNumber(second[0])} ${formatNumber(second[1])} l S`);
      });
    }
    lines.push('Q');
    return `${lines.join('\n')}\n`;
  }

  /** Caption: satu halaman memakai posisi unik per foto agar importer halaman tidak menumpuk seluruh gambar. */
  function buildPdf(pages, vectorDesign) {
    if (!Array.isArray(pages) || !pages.length) throw new Error('Tidak ada halaman referensi untuk dibuat.');
    const sheet = sheetLayout(pages.map(page => page.plan));
    const objects = new Map();
    const content = [];
    const imageResources = [];
    pages.forEach((page, index) => {
      const imageName = `Im${index}`;
      const imageId = 5 + index;
      const placement = sheet.placements[index];
      imageResources.push(`/${imageName} ${imageId} 0 R`);
      const imageContent = page.plan.kind === 'polygon' && !page.image.flattenedPerspective
        ? polygonPageContent(page.plan, vectorDesign, placement, sheet.heightMm, imageName)
        : rectanglePageContent(page.plan, placement, sheet.heightMm, imageName);
      content.push(imageContent);
      if (page.plan.kind === 'polygon') content.push(polygonCalibrationContent(page.plan, placement, sheet.heightMm));
      const decode = page.image.components === 4 ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
      objects.set(imageId, streamObject(`/Type /XObject /Subtype /Image /Width ${page.image.width} /Height ${page.image.height} /ColorSpace ${page.image.colorSpace} /BitsPerComponent 8 /Filter /DCTDecode /Interpolate true${decode}`, page.image.bytes));
    });
    objects.set(1, asciiBytes('<< /Type /Catalog /Pages 2 0 R >>'));
    objects.set(2, asciiBytes('<< /Type /Pages /Count 1 /Kids [3 0 R] >>'));
    objects.set(3, asciiBytes(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${formatNumber(sheet.widthMm * POINTS_PER_MM)} ${formatNumber(sheet.heightMm * POINTS_PER_MM)}] /Resources << /XObject << ${imageResources.join(' ')} >> >> /Contents 4 0 R >>`));
    objects.set(4, streamObject('', asciiBytes(content.join(''))));

    const objectCount = 4 + pages.length;
    const chunks = [asciiBytes('%PDF-1.7\n%\xE2\xE3\xCF\xD3\n')];
    const offsets = Array(objectCount + 1).fill(0);
    let byteLength = chunks[0].length;
    for (let id = 1; id <= objectCount; id += 1) {
      const body = objects.get(id);
      offsets[id] = byteLength;
      const chunk = concatBytes([asciiBytes(`${id} 0 obj\n`), body, asciiBytes('\nendobj\n')]);
      chunks.push(chunk);
      byteLength += chunk.length;
    }
    const xrefOffset = byteLength;
    const xrefRows = offsets.slice(1).map(offset => `${String(offset).padStart(10, '0')} 00000 n \n`).join('');
    chunks.push(asciiBytes(`xref\n0 ${objectCount + 1}\n0000000000 65535 f \n${xrefRows}trailer\n<< /Size ${objectCount + 1} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF\n`));
    return concatBytes(chunks);
  }

  /** Caption: pembuatan dan unduhan dipisah agar kontrak skala dapat diuji tanpa DOM. */
  async function create(items, metadata = {}, options = {}) {
    const vectorDesign = options.vectorDesign || (typeof globalThis !== 'undefined' ? globalThis.VectorDesign : null);
    if (!vectorDesign) throw new Error('Modul ukuran belum termuat.');
    const initialPlans = pagePlans(items, vectorDesign);
    if (!initialPlans.length) throw new Error('Belum ada foto referensi dengan ukuran produksi yang lengkap.');
    const arranged = plansForSingleSheet(initialPlans);
    const plans = arranged.plans;
    const fetchImpl = options.fetchImpl || (typeof fetch === 'function' ? fetch.bind(globalThis) : null);
    const imageLoader = options.imageLoader || (fetchImpl ? ((url, plan) => loadReferenceImage(url, fetchImpl, plan, vectorDesign)) : null);
    if (!imageLoader) throw new Error('Pemuat foto referensi tidak tersedia.');

    const pages = [];
    for (const plan of plans) {
      const image = await imageLoader(plan.imageUrl, plan);
      pages.push({ plan, image });
    }
    const sheet = arranged.sheet;
    const bytes = buildPdf(pages, vectorDesign);
    const documentNumber = metadata.documentNumber || 'nota';
    return {
      bytes,
      blob: typeof Blob === 'undefined' ? null : new Blob([bytes], { type: 'application/pdf' }),
      filename: `foto-referensi-1x1-ringan-${safeFilename(documentNumber)}.pdf`,
      pageCount: 1,
      imageCount: pages.length,
      sheet: { widthMm: sheet.widthMm, heightMm: sheet.heightMm },
      contextCropped: arranged.contextCropped,
      pages: plans.map(plan => ({
        itemIndex: plan.itemIndex,
        kind: plan.kind,
        widthMm: plan.widthMm,
        heightMm: plan.heightMm,
      })),
    };
  }

  async function download(items, metadata = {}, options = {}) {
    if (typeof document === 'undefined' || typeof URL === 'undefined') throw new Error('Unduhan PDF hanya tersedia di browser.');
    const result = await create(items, metadata, options);
    const href = URL.createObjectURL(result.blob);
    const anchor = document.createElement('a');
    anchor.href = href;
    anchor.download = result.filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(href), 1500);
    return result;
  }

  return Object.freeze({
    POINTS_PER_MM,
    MAX_PAGE_MM,
    SHEET_GAP_MM,
    PROJECTIVE_GRID_DIVISIONS,
    MAX_RASTER_PIXELS,
    rectanglePagePlan,
    polygonPagePlan,
    referencePagePlan,
    pagePlans,
    isReferenceExportable,
    hasExportableReferences,
    parseJpeg,
    polygonRasterSize,
    rasterizePolygonCanvas,
    repairLegacyOverlayPixels,
    sheetLayout,
    cropPolygonContext,
    plansForSingleSheet,
    polygonCalibrationContent,
    buildPdf,
    create,
    download,
  });
});
