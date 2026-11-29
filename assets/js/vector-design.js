/**
 * Mesin desain vektor ukuran nota/penawaran.
 *
 * Caption arsitektur:
 * - Data aplikasi tetap memakai sentimeter supaya cocok dengan form lama.
 * - File SVG dan DXF memakai millimeter supaya ukuran saat diimpor tetap nyata.
 * - SVG menampilkan setiap pcs, sedangkan DXF menampilkan satu bentuk per ukuran + label qty.
 * - Catatan per baris berada di dalam bentuk pada layer anotasi dengan wrap dan auto-fit.
 */
(function attachVectorDesign(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.VectorDesign = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createVectorDesign() {
  'use strict';

  const DEFAULT_MARGIN_MM = 10;
  const DEFAULT_ROW_WIDTH_MM = 3000;
  // Caption: gap tata letak berbeda dari skala anotasi supaya perubahan spasi tidak membesarkan teks.
  const LAYOUT_GAP_RATIO = 1 / 6;
  const ANNOTATION_HEIGHT_RATIO = 1 / 8;
  const DXF_MAX_COLUMN_HEIGHT_RATIO = 1.5;
  const DXF_QTY_TEXT_STYLE = 'ARIAL_BLACK';
  const DXF_QTY_FONT_FILE = 'ariblk.ttf';
  // Caption: angka dimensi memakai font tebal yang sama dengan qty agar metriknya konsisten.
  const DXF_DIMENSION_TEXT_STYLE = DXF_QTY_TEXT_STYLE;
  const DEFAULT_NOTE_TEXT_HEIGHT_MM = 24;
  const DEFAULT_NOTE_PADDING_MM = 8;
  const DEFAULT_DIMENSION_MAX_TEXT_HEIGHT_MM = 30;
  const DIMENSION_TEXT_GAP_RATIO = 0.22;
  const DIMENSION_LINE_OFFSET_RATIO = 0.55;
  const DIMENSION_TEXT_PADDING_RATIO = 0.6;
  const DXF_NOTE_TEXT_STYLE = 'ARIAL_NOTE';
  const DXF_NOTE_FONT_FILE = 'arial.ttf';
  const MAX_PIECES = 5000;

  /** Mengubah angka Indonesia (koma desimal) menjadi Number yang aman. */
  function numberValue(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? value : 0;
    const normalized = String(value ?? '').trim().replace(',', '.').replace(/[^0-9.+-]/g, '');
    const parsed = Number.parseFloat(normalized);
    return Number.isFinite(parsed) ? parsed : 0;
  }

  /** Menentukan apakah sebuah baris adalah kotak, tangga, atau polygon bebas. */
  function itemType(item) {
    const raw = String(item?.jenis || item?.type || item?.tipe_bentuk || '').toLowerCase();
    if (raw === 'tangga' || raw === 'stair' || raw === 'stairs') return 'tangga';
    if (raw === 'polygon' || raw === 'poligon' || raw === 'freeform') return 'polygon';
    return 'kotak';
  }

  /** Caption: satukan nama field catatan lama/baru dan cegah karakter kontrol merusak DXF. */
  function itemNote(item) {
    return String(item?.catatan ?? item?.notes ?? item?.keterangan ?? '')
      .replace(/\r\n?/g, '\n')
      .replace(/[\0-\x08\x0B\x0C\x0E-\x1F]/g, ' ')
      .split('\n')
      .map(line => line.replace(/\s+/g, ' ').trim())
      .filter(Boolean)
      .join('\n')
      .slice(0, 4000);
  }

  /** Caption: baris default tanpa ukuran, tebal, harga, catatan, atau pilihan khusus aman dipakai ulang oleh Tangga. */
  function isBlankSizeItem(item) {
    if (!item || typeof item !== 'object') return true;
    const nested = item.dimensi_tangga || item.stair_dimensions || {};
    const hasStairMeasurement = ['ab', 'bc', 'cd', 'at', 'dt', 'da', 'dh', 'ch', 'ac', 'bd']
      .some(field => numberValue(item[`stair_${field}`] ?? item[field] ?? nested[field]) > 0);
    const hasPolygonGeometry = ['polygon', 'poligon'].includes(String(item.jenis || item.type || '').toLowerCase())
      && Array.isArray(item.polygon_points ?? item.polygonPoints ?? item.points_polygon)
      && (item.polygon_points ?? item.polygonPoints ?? item.points_polygon).length >= 3;
    const qty = numberValue(item.qty ?? item.jumlah ?? 1);
    const option = String(item.opsi || '').trim().toLowerCase();
    return !hasStairMeasurement
      && !hasPolygonGeometry
      && numberValue(item.panjang ?? item.length) <= 0
      && numberValue(item.lebar ?? item.tinggi ?? item.width ?? item.height) <= 0
      && numberValue(item.tebal ?? item.thickness) <= 0
      && numberValue(item.harga_m2 ?? item.price_m2) <= 0
      && numberValue(item.harga_pcs ?? item.price_each) <= 0
      && numberValue(item.total) <= 0
      && qty <= 1
      && (!option || option === 'bahan')
      && itemNote(item) === '';
  }

  /** Caption: indeks kosong pertama menjaga nomor baris tetap stabil saat jenis ukuran diganti menjadi Tangga. */
  function firstBlankSizeItemIndex(items) {
    return Array.isArray(items) ? items.findIndex(isBlankSizeItem) : -1;
  }

  /** Caption: penggantian terpusat memberi perilaku nomor baris yang sama pada Nota, SQ, dan mobile. */
  function placeSizeItemAtFirstBlank(items, replacement) {
    if (!Array.isArray(items)) return -1;
    const blankIndex = firstBlankSizeItemIndex(items);
    if (blankIndex >= 0) {
      items[blankIndex] = replacement;
      return blankIndex;
    }
    items.push(replacement);
    return items.length - 1;
  }

  // Caption: polygon dimulai dari segitiga dan dapat dikembangkan tanpa batas UI yang membebani browser.
  const POLYGON_MIN_POINTS = 3;
  const POLYGON_MAX_POINTS = 24;
  const POLYGON_TOLERANCE_CM = 0.05;
  const POLYGON_HISTORY_LIMIT = 50;
  const DEFAULT_POLYGON_POINTS_CM = Object.freeze([
    Object.freeze([0, 0]),
    Object.freeze([120, 0]),
    Object.freeze([60, 90]),
  ]);

  /** Caption: format array dan objek sama-sama diterima agar data Polygon mudah dimigrasikan. */
  function polygonRawPoints(item) {
    const source = item?.polygon_points ?? item?.polygonPoints ?? item?.points_polygon ?? [];
    if (!Array.isArray(source)) return [];
    return source.slice(0, POLYGON_MAX_POINTS).map(point => {
      if (Array.isArray(point)) return [numberValue(point[0]), numberValue(point[1])];
      return [numberValue(point?.x), numberValue(point?.y)];
    });
  }

  /** Caption: snapshot JSON menyimpan seluruh geometri dan kunci ukur agar Undo tidak memulihkan bentuk setengah jadi. */
  function polygonHistorySnapshot(item) {
    return JSON.stringify(item && typeof item === 'object' ? item : {});
  }

  /** Caption: riwayat dibatasi agar koreksi panjang tetap aman pada perangkat kasir dan ponsel. */
  function createPolygonHistory(limit = POLYGON_HISTORY_LIMIT) {
    return {
      undo: [],
      redo: [],
      limit: Math.max(1, Math.min(200, Math.floor(numberValue(limit)) || POLYGON_HISTORY_LIMIT)),
    };
  }

  /** Caption: satu aksi dicatat hanya jika payload Polygon benar-benar berubah. */
  function recordPolygonHistory(history, beforeSnapshot, item) {
    if (!history || !Array.isArray(history.undo) || !Array.isArray(history.redo)) return false;
    const before = String(beforeSnapshot || '');
    const current = polygonHistorySnapshot(item);
    if (!before || before === current) return false;
    if (history.undo[history.undo.length - 1] !== before) history.undo.push(before);
    const limit = Math.max(1, Math.floor(numberValue(history.limit)) || POLYGON_HISTORY_LIMIT);
    if (history.undo.length > limit) history.undo.splice(0, history.undo.length - limit);
    history.redo.splice(0);
    return true;
  }

  /** Caption: Undo dan Redo memindahkan snapshot antartumpukan tanpa mengubah data baris sebelum tombol Simpan. */
  function stepPolygonHistory(history, item, direction = 'undo') {
    if (!history || !Array.isArray(history.undo) || !Array.isArray(history.redo)) return { changed: false, item };
    const source = direction === 'redo' ? history.redo : history.undo;
    const destination = direction === 'redo' ? history.undo : history.redo;
    if (!source.length) return { changed: false, item };
    const current = polygonHistorySnapshot(item);
    const target = source.pop();
    destination.push(current);
    const limit = Math.max(1, Math.floor(numberValue(history.limit)) || POLYGON_HISTORY_LIMIT);
    if (destination.length > limit) destination.splice(0, destination.length - limit);
    return { changed: true, item: JSON.parse(target) };
  }

  /** Caption: salinan titik awal mencegah satu item Polygon ikut berubah saat item lain diedit. */
  function defaultPolygonPoints() {
    return DEFAULT_POLYGON_POINTS_CM.map(point => [...point]);
  }

  /** Caption: sisi yang pernah diketik menjadi constraint; nol berarti mengikuti hasil drag bebas. */
  function polygonSideConstraints(item, pointCount = polygonRawPoints(item).length) {
    const source = item?.polygon_side_lengths ?? item?.polygonSideLengths ?? [];
    return Array.from({ length: Math.max(0, pointCount) }, (_, index) => {
      const value = numberValue(Array.isArray(source) ? source[index] : 0);
      return value > POLYGON_TOLERANCE_CM ? value : 0;
    });
  }

  /** Caption: constraint disimpan sejajar indeks sisi agar mudah diperiksa dari payload ukuran_items. */
  function persistPolygonSideConstraints(item, constraints, pointCount = polygonRawPoints(item).length) {
    if (!item || typeof item !== 'object') return [];
    item.polygon_side_lengths = Array.from({ length: Math.max(0, pointCount) }, (_, index) => {
      const value = numberValue(Array.isArray(constraints) ? constraints[index] : 0);
      return value > POLYGON_TOLERANCE_CM ? Number(value.toFixed(4)) : null;
    });
    return polygonSideConstraints(item, pointCount);
  }

  /** Caption: jarak dua titik non-sisi disimpan terpisah agar diagonal dan penguat bentuk ikut terkunci. */
  function polygonDistanceConstraints(item, pointCount = polygonRawPoints(item).length) {
    const source = item?.polygon_distance_constraints ?? item?.polygonDistanceConstraints ?? [];
    if (!Array.isArray(source)) return [];
    const unique = new Map();
    source.forEach(raw => {
      const rawFirst = Array.isArray(raw) ? raw[0] : (raw?.from ?? raw?.a ?? raw?.start);
      const rawSecond = Array.isArray(raw) ? raw[1] : (raw?.to ?? raw?.b ?? raw?.end);
      if (rawFirst === undefined || rawFirst === null || rawFirst === '' || rawSecond === undefined || rawSecond === null || rawSecond === '') return;
      const first = Math.floor(numberValue(rawFirst));
      const second = Math.floor(numberValue(rawSecond));
      const length = numberValue(Array.isArray(raw) ? raw[2] : (raw?.length ?? raw?.distance ?? raw?.value));
      if (first < 0 || second < 0 || first >= pointCount || second >= pointCount || first === second || !(length > POLYGON_TOLERANCE_CM)) return;
      const from = Math.min(first, second);
      const to = Math.max(first, second);
      // Sisi berurutan tetap memakai polygon_side_lengths supaya payload lama tetap kompatibel.
      if (((from + 1) % pointCount) === to || (from === 0 && to === pointCount - 1)) return;
      unique.set(`${from}:${to}`, { from, to, length: Number(length.toFixed(4)) });
    });
    return [...unique.values()];
  }

  /** Caption: normalisasi constraint antartitik menjaga indeks valid setelah titik ditambah atau dihapus. */
  function persistPolygonDistanceConstraints(item, constraints, pointCount = polygonRawPoints(item).length) {
    if (!item || typeof item !== 'object') return [];
    item.polygon_distance_constraints = (Array.isArray(constraints) ? constraints : []).map(raw => ({
      from: Array.isArray(raw) ? raw[0] : (raw?.from ?? raw?.a),
      to: Array.isArray(raw) ? raw[1] : (raw?.to ?? raw?.b),
      length: Array.isArray(raw) ? raw[2] : (raw?.length ?? raw?.distance),
    }));
    item.polygon_distance_constraints = polygonDistanceConstraints(item, pointCount);
    return item.polygon_distance_constraints.map(constraint => ({ ...constraint }));
  }

  /** Caption: kunci sumbu menyimpan pasangan titik dan arah agar siku dapat dibentuk tanpa mengukur diagonal. */
  function polygonAxisConstraints(item, pointCount = polygonRawPoints(item).length) {
    const source = item?.polygon_axis_constraints ?? item?.polygonAxisConstraints ?? [];
    if (!Array.isArray(source)) return [];
    const unique = new Map();
    source.forEach(raw => {
      const rawFirst = Array.isArray(raw) ? raw[0] : (raw?.from ?? raw?.a ?? raw?.start);
      const rawSecond = Array.isArray(raw) ? raw[1] : (raw?.to ?? raw?.b ?? raw?.end);
      if (rawFirst === undefined || rawFirst === null || rawFirst === '' || rawSecond === undefined || rawSecond === null || rawSecond === '') return;
      const first = Math.floor(numberValue(rawFirst));
      const second = Math.floor(numberValue(rawSecond));
      const rawOrientation = String(Array.isArray(raw) ? raw[2] : (raw?.orientation ?? raw?.axis ?? raw?.direction ?? '')).toLowerCase();
      const orientation = ['vertical', 'vertikal', 'v'].includes(rawOrientation)
        ? 'vertical'
        : (['horizontal', 'horisontal', 'h'].includes(rawOrientation) ? 'horizontal' : '');
      if (!orientation || first < 0 || second < 0 || first >= pointCount || second >= pointCount || first === second) return;
      const from = Math.min(first, second);
      const to = Math.max(first, second);
      unique.set(`${from}:${to}`, { from, to, orientation });
    });
    return [...unique.values()];
  }

  /** Caption: normalisasi kunci sumbu menjaga payload ringkas dan mencegah satu garis memiliki dua arah sekaligus. */
  function persistPolygonAxisConstraints(item, constraints, pointCount = polygonRawPoints(item).length) {
    if (!item || typeof item !== 'object') return [];
    item.polygon_axis_constraints = (Array.isArray(constraints) ? constraints : []).map(raw => ({
      from: Array.isArray(raw) ? raw[0] : (raw?.from ?? raw?.a),
      to: Array.isArray(raw) ? raw[1] : (raw?.to ?? raw?.b),
      orientation: Array.isArray(raw) ? raw[2] : (raw?.orientation ?? raw?.axis ?? raw?.direction),
    }));
    item.polygon_axis_constraints = polygonAxisConstraints(item, pointCount);
    return item.polygon_axis_constraints.map(constraint => ({ ...constraint }));
  }

  /** Caption: UI mencari kunci arah pasangan aktif melalui satu fungsi agar sisi dan diagonal diperlakukan sama. */
  function polygonAxisConstraintBetween(item, firstIndex, secondIndex) {
    const pointCount = polygonRawPoints(item).length;
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    return polygonAxisConstraints(item, pointCount).find(constraint => (
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    )) || null;
  }

  /** Caption: seluruh kunci sisi dan diagonal disatukan sebelum solver bergerak agar tidak saling menimpa. */
  function polygonLockedConstraints(item, pointCount = polygonRawPoints(item).length) {
    const constraints = [];
    polygonSideConstraints(item, pointCount).forEach((length, index) => {
      if (length > POLYGON_TOLERANCE_CM) {
        constraints.push({ from: index, to: (index + 1) % pointCount, length, kind: 'side', sideIndex: index });
      }
    });
    polygonDistanceConstraints(item, pointCount).forEach(constraint => {
      constraints.push({ ...constraint, kind: 'distance' });
    });
    return constraints;
  }

  /** Caption: sketsa foto baru boleh menjadi ukuran produksi setelah semua rusuk dan diagonal lapangan terukur. */
  function polygonMeasurementProgress(item) {
    const pointCount = polygonRawPoints(item).length;
    const required = String(item?.polygon_measurement_mode || '').toLowerCase() === 'photo-diagonal';
    const sides = polygonSideConstraints(item, pointCount);
    const lockedSideCount = sides.filter(length => length > POLYGON_TOLERANCE_CM).length;
    const lockedDiagonalCount = polygonDistanceConstraints(item, pointCount).length;
    const requiredDiagonalCount = required ? Math.max(0, pointCount - 3) : 0;
    const calibrated = required && (
      item?.polygon_photo_scale_calibrated === true
      || lockedSideCount > 0
      || lockedDiagonalCount > 0
    );
    return {
      required,
      calibrated,
      complete: !required || (
        pointCount >= POLYGON_MIN_POINTS
        && lockedSideCount === pointCount
        && lockedDiagonalCount >= requiredDiagonalCount
      ),
      pointCount,
      lockedSideCount,
      missingSideCount: Math.max(0, pointCount - lockedSideCount),
      lockedDiagonalCount,
      requiredDiagonalCount,
      missingDiagonalCount: Math.max(0, requiredDiagonalCount - lockedDiagonalCount),
    };
  }

  /** Caption: pencarian satu pasangan dipakai UI untuk menampilkan status terkunci tanpa menebak sumber datanya. */
  function polygonConstraintBetween(item, firstIndex, secondIndex) {
    const pointCount = polygonRawPoints(item).length;
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    return polygonLockedConstraints(item, pointCount).find(constraint => (
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    )) || null;
  }

  /** Caption: solver jarak memindahkan titik sesedikit mungkin dan menghormati titik yang sedang dijadikan patokan. */
  function solvePolygonDistanceConstraints(points, constraints, pinnedIndices = [], iterations = 420) {
    const solved = (Array.isArray(points) ? points : []).map(point => [numberValue(point?.[0]), numberValue(point?.[1])]);
    const pinned = new Set((Array.isArray(pinnedIndices) ? pinnedIndices : [pinnedIndices]).map(value => Math.floor(numberValue(value))));
    const targets = (Array.isArray(constraints) ? constraints : []).filter(constraint => (
      constraint
      && constraint.from >= 0
      && constraint.to >= 0
      && constraint.from < solved.length
      && constraint.to < solved.length
      && constraint.from !== constraint.to
      && numberValue(constraint.length) > POLYGON_TOLERANCE_CM
    ));
    for (let iteration = 0; iteration < Math.max(1, Math.floor(numberValue(iterations))); iteration += 1) {
      let largestError = 0;
      targets.forEach(constraint => {
        const start = solved[constraint.from];
        const end = solved[constraint.to];
        const deltaX = end[0] - start[0];
        const deltaY = end[1] - start[1];
        const distance = Math.hypot(deltaX, deltaY) || 1;
        const target = numberValue(constraint.length);
        const error = distance - target;
        if (pinned.has(constraint.from) && pinned.has(constraint.to)) return;
        largestError = Math.max(largestError, Math.abs(error));
        const correctionX = deltaX * (error / distance);
        const correctionY = deltaY * (error / distance);
        if (pinned.has(constraint.from)) {
          end[0] -= correctionX;
          end[1] -= correctionY;
        } else if (pinned.has(constraint.to)) {
          start[0] += correctionX;
          start[1] += correctionY;
        } else {
          start[0] += correctionX / 2;
          start[1] += correctionY / 2;
          end[0] -= correctionX / 2;
          end[1] -= correctionY / 2;
        }
      });
      if (largestError <= 0.0001) break;
    }
    return solved;
  }

  /** Caption: solver gabungan mengulang proyeksi panjang dan sumbu agar kunci lama tetap lurus saat kunci siku baru dipasang. */
  function solvePolygonGeometryConstraints(points, distanceConstraints, axisConstraints, pinnedIndices = [], iterations = 720) {
    const solved = (Array.isArray(points) ? points : []).map(point => [numberValue(point?.[0]), numberValue(point?.[1])]);
    const pinned = new Set((Array.isArray(pinnedIndices) ? pinnedIndices : [pinnedIndices]).map(value => Math.floor(numberValue(value))));
    const distanceTargets = (Array.isArray(distanceConstraints) ? distanceConstraints : []).filter(constraint => (
      constraint && constraint.from >= 0 && constraint.to >= 0
      && constraint.from < solved.length && constraint.to < solved.length
      && constraint.from !== constraint.to && numberValue(constraint.length) > POLYGON_TOLERANCE_CM
    ));
    const axisTargets = (Array.isArray(axisConstraints) ? axisConstraints : []).filter(constraint => (
      constraint && constraint.from >= 0 && constraint.to >= 0
      && constraint.from < solved.length && constraint.to < solved.length
      && constraint.from !== constraint.to && ['horizontal', 'vertical'].includes(constraint.orientation)
    ));
    for (let iteration = 0; iteration < Math.max(1, Math.floor(numberValue(iterations))); iteration += 1) {
      axisTargets.forEach(constraint => {
        const coordinate = constraint.orientation === 'horizontal' ? 1 : 0;
        const start = solved[constraint.from];
        const end = solved[constraint.to];
        if (pinned.has(constraint.from) && pinned.has(constraint.to)) return;
        if (pinned.has(constraint.from)) end[coordinate] = start[coordinate];
        else if (pinned.has(constraint.to)) start[coordinate] = end[coordinate];
        else {
          const midpoint = (start[coordinate] + end[coordinate]) / 2;
          start[coordinate] = midpoint;
          end[coordinate] = midpoint;
        }
      });
      distanceTargets.forEach(constraint => {
        const start = solved[constraint.from];
        const end = solved[constraint.to];
        const deltaX = end[0] - start[0];
        const deltaY = end[1] - start[1];
        const distance = Math.hypot(deltaX, deltaY) || 1;
        const error = distance - numberValue(constraint.length);
        if (pinned.has(constraint.from) && pinned.has(constraint.to)) return;
        const correctionX = deltaX * (error / distance);
        const correctionY = deltaY * (error / distance);
        if (pinned.has(constraint.from)) {
          end[0] -= correctionX;
          end[1] -= correctionY;
        } else if (pinned.has(constraint.to)) {
          start[0] += correctionX;
          start[1] += correctionY;
        } else {
          start[0] += correctionX / 2;
          start[1] += correctionY / 2;
          end[0] -= correctionX / 2;
          end[1] -= correctionY / 2;
        }
      });
      const largestAxisError = axisTargets.reduce((largest, constraint) => {
        const coordinate = constraint.orientation === 'horizontal' ? 1 : 0;
        return Math.max(largest, Math.abs(solved[constraint.to][coordinate] - solved[constraint.from][coordinate]));
      }, 0);
      const largestDistanceError = distanceTargets.reduce((largest, constraint) => {
        const start = solved[constraint.from];
        const end = solved[constraint.to];
        return Math.max(largest, Math.abs(Math.hypot(end[0] - start[0], end[1] - start[1]) - numberValue(constraint.length)));
      }, 0);
      if (Math.max(largestAxisError, largestDistanceError) <= 0.00001) break;
    }
    return solved;
  }

  /** Caption: pemeriksaan residu memastikan solver tidak pernah mengorbankan ukuran lama demi input baru. */
  function polygonConstraintsSatisfied(points, constraints) {
    return (Array.isArray(constraints) ? constraints : []).every(constraint => {
      const first = points?.[constraint.from];
      const second = points?.[constraint.to];
      if (!first || !second) return false;
      const actual = Math.hypot(second[0] - first[0], second[1] - first[1]);
      return Math.abs(actual - numberValue(constraint.length)) <= Math.max(0.02, numberValue(constraint.length) * 0.0002);
    });
  }

  /** Caption: toleransi arah cukup rapat untuk produksi tetapi tetap aman terhadap pembulatan empat desimal. */
  function polygonAxisConstraintsSatisfied(points, constraints) {
    return (Array.isArray(constraints) ? constraints : []).every(constraint => {
      const first = points?.[constraint.from];
      const second = points?.[constraint.to];
      if (!first || !second) return false;
      const coordinate = constraint.orientation === 'horizontal' ? 1 : 0;
      return Math.abs(second[coordinate] - first[coordinate]) <= 0.001;
    });
  }

  /** Caption: rollback constraint mengembalikan koordinat dan seluruh kunci sebelum percobaan yang gagal. */
  function restorePolygonConstraints(item, points, sideConstraints, distanceConstraints, axisConstraints = polygonAxisConstraints(item, points.length)) {
    persistPolygonPoints(item, points);
    persistPolygonSideConstraints(item, sideConstraints, points.length);
    persistPolygonDistanceConstraints(item, distanceConstraints, points.length);
    persistPolygonAxisConstraints(item, axisConstraints, points.length);
    return polygonMetrics(item);
  }

  /** Caption: relaksasi panjang mempertahankan semua sisi terkunci sambil membiarkan sudut mengikuti hasil drag terakhir. */
  function solvePolygonSideConstraints(points, constraints, pinnedIndex = 0) {
    const pointCount = Array.isArray(points) ? points.length : 0;
    const targets = Array.from({ length: pointCount }, (_, index) => ({
      from: index,
      to: (index + 1) % pointCount,
      length: numberValue(constraints?.[index]),
    }));
    return solvePolygonDistanceConstraints(points, targets, [pinnedIndex]);
  }

  /** Caption: luas bertanda dipakai untuk luas bahan aktual sekaligus membaca orientasi titik. */
  function polygonSignedArea(points) {
    return (Array.isArray(points) ? points : []).reduce((sum, point, index, list) => {
      const next = list[(index + 1) % list.length] || point;
      return sum + ((point[0] * next[1]) - (next[0] * point[1]));
    }, 0) / 2;
  }

  /** Caption: perpotongan non-tetangga ditolak karena jalur potong tidak boleh menyilang dirinya sendiri. */
  function polygonSegmentsIntersect(firstA, firstB, secondA, secondB) {
    const cross = (a, b, c) => ((b[0] - a[0]) * (c[1] - a[1])) - ((b[1] - a[1]) * (c[0] - a[0]));
    const onSegment = (a, b, point) => (
      Math.abs(cross(a, b, point)) <= POLYGON_TOLERANCE_CM
      && point[0] >= Math.min(a[0], b[0]) - POLYGON_TOLERANCE_CM
      && point[0] <= Math.max(a[0], b[0]) + POLYGON_TOLERANCE_CM
      && point[1] >= Math.min(a[1], b[1]) - POLYGON_TOLERANCE_CM
      && point[1] <= Math.max(a[1], b[1]) + POLYGON_TOLERANCE_CM
    );
    const firstCross = cross(firstA, firstB, secondA);
    const secondCross = cross(firstA, firstB, secondB);
    const thirdCross = cross(secondA, secondB, firstA);
    const fourthCross = cross(secondA, secondB, firstB);
    if (((firstCross > POLYGON_TOLERANCE_CM && secondCross < -POLYGON_TOLERANCE_CM)
      || (firstCross < -POLYGON_TOLERANCE_CM && secondCross > POLYGON_TOLERANCE_CM))
      && ((thirdCross > POLYGON_TOLERANCE_CM && fourthCross < -POLYGON_TOLERANCE_CM)
      || (thirdCross < -POLYGON_TOLERANCE_CM && fourthCross > POLYGON_TOLERANCE_CM))) return true;
    return (Math.abs(firstCross) <= POLYGON_TOLERANCE_CM && onSegment(firstA, firstB, secondA))
      || (Math.abs(secondCross) <= POLYGON_TOLERANCE_CM && onSegment(firstA, firstB, secondB))
      || (Math.abs(thirdCross) <= POLYGON_TOLERANCE_CM && onSegment(secondA, secondB, firstA))
      || (Math.abs(fourthCross) <= POLYGON_TOLERANCE_CM && onSegment(secondA, secondB, firstB));
  }

  /** Caption: label titik berlanjut A-Z, AA-AX supaya bentuk dengan banyak sudut tetap mudah dibaca. */
  function polygonPointLabel(index) {
    let value = Math.max(0, Math.floor(numberValue(index))) + 1;
    let label = '';
    while (value > 0) {
      value -= 1;
      label = String.fromCharCode(65 + (value % 26)) + label;
      value = Math.floor(value / 26);
    }
    return label;
  }

  /** Caption: satu resolver menjadi sumber ukuran, luas, keliling, validasi editor, SVG, dan DXF. */
  function polygonMetrics(item) {
    const rawPointsCm = polygonRawPoints(item);
    const sideConstraintsCm = polygonSideConstraints(item, rawPointsCm.length);
    const distanceConstraintsCm = polygonDistanceConstraints(item, rawPointsCm.length);
    const axisConstraints = polygonAxisConstraints(item, rawPointsCm.length);
    const errors = [];
    if (rawPointsCm.length < POLYGON_MIN_POINTS) errors.push(`Polygon minimal ${POLYGON_MIN_POINTS} titik.`);
    if (rawPointsCm.length > POLYGON_MAX_POINTS) errors.push(`Polygon maksimal ${POLYGON_MAX_POINTS} titik.`);

    const sideLengthsCm = rawPointsCm.map((point, index) => {
      const next = rawPointsCm[(index + 1) % rawPointsCm.length] || point;
      return Math.hypot(next[0] - point[0], next[1] - point[1]);
    });
    const shortSide = sideLengthsCm.findIndex(length => length <= POLYGON_TOLERANCE_CM);
    if (shortSide >= 0) errors.push(`Titik ${polygonPointLabel(shortSide)} dan ${polygonPointLabel((shortSide + 1) % rawPointsCm.length)} terlalu berdekatan.`);
    sideConstraintsCm.forEach((target, index) => {
      const tolerance = Math.max(0.15, target * 0.001);
      if (target > 0 && Math.abs(sideLengthsCm[index] - target) > tolerance) {
        errors.push(`Sisi ${polygonPointLabel(index)}${polygonPointLabel((index + 1) % rawPointsCm.length)} belum dapat mencapai ${stairDisplayValue(target)} cm.`);
      }
    });
    distanceConstraintsCm.forEach(constraint => {
      const first = rawPointsCm[constraint.from];
      const second = rawPointsCm[constraint.to];
      const actual = Math.hypot(second[0] - first[0], second[1] - first[1]);
      const tolerance = Math.max(0.15, constraint.length * 0.001);
      if (Math.abs(actual - constraint.length) > tolerance) {
        errors.push(`Jarak ${polygonPointLabel(constraint.from)}${polygonPointLabel(constraint.to)} belum dapat mencapai ${stairDisplayValue(constraint.length)} cm.`);
      }
    });
    axisConstraints.forEach(constraint => {
      const first = rawPointsCm[constraint.from];
      const second = rawPointsCm[constraint.to];
      const coordinate = constraint.orientation === 'horizontal' ? 1 : 0;
      if (first && second && Math.abs(second[coordinate] - first[coordinate]) > 0.001) {
        const label = `${polygonPointLabel(constraint.from)}${polygonPointLabel(constraint.to)}`;
        errors.push(`Garis ${label} belum ${constraint.orientation === 'horizontal' ? 'horizontal' : 'vertikal'}.`);
      }
    });

    for (let first = 0; first < rawPointsCm.length; first += 1) {
      const firstNext = (first + 1) % rawPointsCm.length;
      for (let second = first + 1; second < rawPointsCm.length; second += 1) {
        const secondNext = (second + 1) % rawPointsCm.length;
        if (first === second || firstNext === second || secondNext === first) continue;
        if (first === 0 && secondNext === 0) continue;
        if (polygonSegmentsIntersect(rawPointsCm[first], rawPointsCm[firstNext], rawPointsCm[second], rawPointsCm[secondNext])) {
          errors.push(`Sisi ${polygonPointLabel(first)}${polygonPointLabel(firstNext)} menyilang sisi ${polygonPointLabel(second)}${polygonPointLabel(secondNext)}.`);
        }
      }
    }

    const xValues = rawPointsCm.map(point => point[0]);
    const yValues = rawPointsCm.map(point => point[1]);
    const minX = xValues.length ? Math.min(...xValues) : 0;
    const minY = yValues.length ? Math.min(...yValues) : 0;
    const maxX = xValues.length ? Math.max(...xValues) : 0;
    const maxY = yValues.length ? Math.max(...yValues) : 0;
    const widthCm = maxX - minX;
    const heightCm = maxY - minY;
    const signedAreaCm2 = polygonSignedArea(rawPointsCm);
    const areaCm2 = Math.abs(signedAreaCm2);
    if (rawPointsCm.length >= POLYGON_MIN_POINTS && areaCm2 <= POLYGON_TOLERANCE_CM) errors.push('Titik Polygon masih segaris; geser salah satu titik agar membentuk bidang.');
    const pointsCm = rawPointsCm.map(([x, y]) => [x - minX, y - minY]);
    return {
      valid: rawPointsCm.length >= POLYGON_MIN_POINTS && rawPointsCm.length <= POLYGON_MAX_POINTS && errors.length === 0,
      hasAny: rawPointsCm.length > 0,
      rawPointsCm,
      pointsCm,
      sideLengthsCm,
      sideConstraintsCm,
      distanceConstraintsCm,
      axisConstraints,
      lockedConstraints: polygonLockedConstraints(item, rawPointsCm.length),
      signedAreaCm2,
      areaCm2,
      perimeterCm: sideLengthsCm.reduce((sum, length) => sum + length, 0),
      minX,
      minY,
      maxX,
      maxY,
      widthCm,
      heightCm,
      errors: [...new Set(errors)],
    };
  }

  /** Caption: koordinat disimpan empat desimal agar drag halus tetapi payload Nota tetap ringkas. */
  function persistPolygonPoints(item, points) {
    if (!item || typeof item !== 'object') return polygonMetrics({});
    item.jenis = 'polygon';
    item.polygon_points = (Array.isArray(points) ? points : []).slice(0, POLYGON_MAX_POINTS).map(point => [
      Number(numberValue(point?.[0]).toFixed(4)),
      Number(numberValue(point?.[1]).toFixed(4)),
    ]);
    if (Array.isArray(item.polygon_side_lengths)) {
      persistPolygonSideConstraints(item, item.polygon_side_lengths, item.polygon_points.length);
    }
    if (Array.isArray(item.polygon_distance_constraints)) {
      persistPolygonDistanceConstraints(item, item.polygon_distance_constraints, item.polygon_points.length);
    }
    if (Array.isArray(item.polygon_axis_constraints)) {
      persistPolygonAxisConstraints(item, item.polygon_axis_constraints, item.polygon_points.length);
    }
    return polygonMetrics(item);
  }

  /** Caption: titik tekstur foto dibekukan sebelum geometri berubah agar koreksi berikutnya benar-benar mewarping gambar. */
  function ensurePolygonPhotoReferencePoints(item, points = polygonRawPoints(item)) {
    if (!item || String(item.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal') return [];
    const existing = Array.isArray(item.polygon_photo_reference_points)
      ? item.polygon_photo_reference_points.map(point => [numberValue(point?.[0]), numberValue(point?.[1])])
      : [];
    if (existing.length === points.length && existing.every(point => Number.isFinite(point[0]) && Number.isFinite(point[1]))) {
      return existing;
    }
    const xValues = points.map(point => numberValue(point?.[0]));
    const yValues = points.map(point => numberValue(point?.[1]));
    const minX = xValues.length ? Math.min(...xValues) : 0;
    const minY = yValues.length ? Math.min(...yValues) : 0;
    const width = Math.max(POLYGON_TOLERANCE_CM, (xValues.length ? Math.max(...xValues) : 1) - minX);
    const height = Math.max(POLYGON_TOLERANCE_CM, (yValues.length ? Math.max(...yValues) : 1) - minY);
    item.polygon_photo_reference_points = points.map(point => [
      Number(((numberValue(point?.[0]) - minX) / width).toFixed(8)),
      Number(((numberValue(point?.[1]) - minY) / height).toFixed(8)),
    ]);
    return item.polygon_photo_reference_points.map(point => [...point]);
  }

  /** Caption: ukuran pertama mal foto mengalibrasi seluruh outline dengan satu skala seragam tanpa mengubah sudutnya. */
  function calibratePhotoPolygonScale(item, points, firstIndex, secondIndex, targetLengthCm) {
    const pointCount = Array.isArray(points) ? points.length : 0;
    const previousMeasurements = polygonLockedConstraints(item, pointCount).length;
    const alreadyCalibrated = item?.polygon_photo_scale_calibrated === true || previousMeasurements > 0;
    if (String(item?.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal' || alreadyCalibrated) {
      return { points, applied: false };
    }
    const first = points[firstIndex];
    const second = points[secondIndex];
    const currentLength = first && second ? Math.hypot(second[0] - first[0], second[1] - first[1]) : 0;
    if (!(currentLength > POLYGON_TOLERANCE_CM)) return { points, applied: false };
    const scale = targetLengthCm / currentLength;
    const scaledPoints = points.map(point => [
      first[0] + ((point[0] - first[0]) * scale),
      first[1] + ((point[1] - first[1]) * scale),
    ]);
    item.polygon_photo_scale_calibrated = true;
    item.polygon_photo_calibration = {
      from: firstIndex,
      to: secondIndex,
      source_length_cm: Number(currentLength.toFixed(4)),
      target_length_cm: Number(targetLengthCm.toFixed(4)),
      scale: Number(scale.toFixed(8)),
    };
    return { points: scaledPoints, applied: true };
  }

  /** Caption: melepas seluruh ukuran mengizinkan operator mengulang kalibrasi bila angka pertama salah ketik. */
  function resetPhotoPolygonCalibrationWhenEmpty(item, pointCount) {
    if (String(item?.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal') return;
    if (polygonLockedConstraints(item, pointCount).length) return;
    delete item.polygon_photo_scale_calibrated;
    delete item.polygon_photo_calibration;
  }

  /** Caption: drag memproyeksikan titik ke seluruh jarak terkunci; kunci tidak pernah dilepas diam-diam. */
  function applyPolygonPoint(item, pointIndex, xCm, yCm) {
    const points = polygonRawPoints(item);
    const index = Math.floor(numberValue(pointIndex));
    if (!points[index]) return polygonMetrics(item);
    ensurePolygonPhotoReferencePoints(item, points);
    const previousPoint = [...points[index]];
    points[index] = [numberValue(xCm), numberValue(yCm)];
    const locked = polygonLockedConstraints(item, points.length);
    const axisConstraints = polygonAxisConstraints(item, points.length);
    // Semua titik selain yang ditarik menjadi patokan agar bentuk tidak berjalan menjauh dari sketsa operator.
    const pinned = points.map((_, point) => point).filter(point => point !== index);
    const solved = solvePolygonGeometryConstraints(points, locked, axisConstraints, pinned);
    const incidentLocks = locked.filter(constraint => constraint.from === index || constraint.to === index);
    const incidentAxes = axisConstraints.filter(constraint => constraint.from === index || constraint.to === index);
    const locksSatisfied = polygonConstraintsSatisfied(solved, incidentLocks)
      && polygonAxisConstraintsSatisfied(solved, incidentAxes);
    // Bentuk yang sudah kaku lebih baik menolak drag daripada merusak angka lapangan yang telah dikunci.
    if (!locksSatisfied) solved[index] = previousPoint;
    return persistPolygonPoints(item, solved);
  }

  /** Caption: ukuran pertama menskalakan foto; setiap koreksi berikutnya menggeser titik tanpa melepas ukuran lama. */
  function applyPolygonSideLength(item, sideIndex, lengthCm) {
    let points = polygonRawPoints(item);
    const index = Math.floor(numberValue(sideIndex));
    const target = roundStairInput(lengthCm);
    if (!points[index] || !(target > POLYGON_TOLERANCE_CM)) return polygonMetrics(item);
    const previousPoints = points.map(point => [...point]);
    const previousSides = polygonSideConstraints(item, points.length);
    const previousDistances = polygonDistanceConstraints(item, points.length);
    const previousAxes = polygonAxisConstraints(item, points.length);
    const nextIndex = (index + 1) % points.length;
    ensurePolygonPhotoReferencePoints(item, points);
    const photoCalibration = calibratePhotoPolygonScale(item, points, index, nextIndex, target);
    points = photoCalibration.applied ? photoCalibration.points.map(point => [...point]) : points;
    const start = points[index];
    const end = points[nextIndex];
    const currentLength = Math.hypot(end[0] - start[0], end[1] - start[1]);
    const directionX = currentLength > POLYGON_TOLERANCE_CM ? (end[0] - start[0]) / currentLength : 1;
    const directionY = currentLength > POLYGON_TOLERANCE_CM ? (end[1] - start[1]) / currentLength : 0;
    if (!photoCalibration.applied) {
      if (nextIndex === 0) points[index] = [end[0] - (directionX * target), end[1] - (directionY * target)];
      else points[nextIndex] = [start[0] + (directionX * target), start[1] + (directionY * target)];
    }
    const constraints = polygonSideConstraints(item, points.length);
    constraints[index] = target;
    persistPolygonSideConstraints(item, constraints, points.length);
    const locked = polygonLockedConstraints(item, points.length);
    const axisConstraints = polygonAxisConstraints(item, points.length);
    const result = persistPolygonPoints(item, solvePolygonGeometryConstraints(points, locked, axisConstraints, [index]));
    if (!polygonConstraintsSatisfied(result.rawPointsCm, result.lockedConstraints)
      || !polygonAxisConstraintsSatisfied(result.rawPointsCm, result.axisConstraints)) {
      return {
        ...restorePolygonConstraints(item, previousPoints, previousSides, previousDistances, previousAxes),
        constraintError: `Sisi ${polygonPointLabel(index)}${polygonPointLabel(nextIndex)} tidak dapat dikunci ke ${stairDisplayValue(target)} cm tanpa mengubah ukuran terkunci lain.`,
      };
    }
    return { ...result, photoScaleApplied: photoCalibration.applied };
  }

  /** Caption: diagonal baru menarik pasangan titik dan solver mempertahankan seluruh rusuk serta diagonal terdahulu. */
  function applyPolygonDistanceConstraint(item, firstIndex, secondIndex, lengthCm) {
    let points = polygonRawPoints(item);
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    const target = roundStairInput(lengthCm);
    if (!points[first] || !points[second] || first === second || !(target > POLYGON_TOLERANCE_CM)) return polygonMetrics(item);
    if ((first + 1) % points.length === second) return applyPolygonSideLength(item, first, target);
    if ((second + 1) % points.length === first) return applyPolygonSideLength(item, second, target);
    const previousPoints = points.map(point => [...point]);
    const previousSides = polygonSideConstraints(item, points.length);
    const previousDistances = polygonDistanceConstraints(item, points.length);
    const previousAxes = polygonAxisConstraints(item, points.length);

    ensurePolygonPhotoReferencePoints(item, points);
    const photoCalibration = calibratePhotoPolygonScale(item, points, first, second, target);
    points = photoCalibration.applied ? photoCalibration.points.map(point => [...point]) : points;

    const constraints = polygonDistanceConstraints(item, points.length).filter(constraint => !(
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    ));
    constraints.push({ from: first, to: second, length: target });
    persistPolygonDistanceConstraints(item, constraints, points.length);

    const start = points[first];
    const end = points[second];
    const currentLength = Math.hypot(end[0] - start[0], end[1] - start[1]);
    const directionX = currentLength > POLYGON_TOLERANCE_CM ? (end[0] - start[0]) / currentLength : 1;
    const directionY = currentLength > POLYGON_TOLERANCE_CM ? (end[1] - start[1]) / currentLength : 0;
    if (!photoCalibration.applied) points[second] = [start[0] + (directionX * target), start[1] + (directionY * target)];
    const locked = polygonLockedConstraints(item, points.length);
    const axisConstraints = polygonAxisConstraints(item, points.length);
    const result = persistPolygonPoints(item, solvePolygonGeometryConstraints(points, locked, axisConstraints, [first]));
    if (!polygonConstraintsSatisfied(result.rawPointsCm, result.lockedConstraints)
      || !polygonAxisConstraintsSatisfied(result.rawPointsCm, result.axisConstraints)) {
      return {
        ...restorePolygonConstraints(item, previousPoints, previousSides, previousDistances, previousAxes),
        constraintError: `Jarak ${polygonPointLabel(first)}${polygonPointLabel(second)} tidak dapat dikunci ke ${stairDisplayValue(target)} cm tanpa mengubah ukuran terkunci lain.`,
      };
    }
    return { ...result, photoScaleApplied: photoCalibration.applied };
  }

  /** Caption: pelepasan kunci selalu eksplisit agar operator tahu kapan sisi boleh berubah lagi. */
  function removePolygonDistanceConstraint(item, firstIndex, secondIndex) {
    const points = polygonRawPoints(item);
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    if (!points[first] || !points[second] || first === second) return polygonMetrics(item);
    if ((first + 1) % points.length === second || (second + 1) % points.length === first) {
      const sideIndex = (first + 1) % points.length === second ? first : second;
      const sideConstraints = polygonSideConstraints(item, points.length);
      sideConstraints[sideIndex] = 0;
      persistPolygonSideConstraints(item, sideConstraints, points.length);
      resetPhotoPolygonCalibrationWhenEmpty(item, points.length);
      return polygonMetrics(item);
    }
    const constraints = polygonDistanceConstraints(item, points.length).filter(constraint => !(
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    ));
    persistPolygonDistanceConstraints(item, constraints, points.length);
    resetPhotoPolygonCalibrationWhenEmpty(item, points.length);
    return polygonMetrics(item);
  }

  /** Caption: kunci horizontal/vertikal hanya dilepas melalui aksi operator pada pasangan yang sedang dipilih. */
  function removePolygonAxisConstraint(item, firstIndex, secondIndex) {
    const points = polygonRawPoints(item);
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    if (!points[first] || !points[second] || first === second) return polygonMetrics(item);
    const constraints = polygonAxisConstraints(item, points.length).filter(constraint => !(
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    ));
    persistPolygonAxisConstraints(item, constraints, points.length);
    return polygonMetrics(item);
  }

  /** Caption: titik baru membelah sisi terpanjang sehingga bentuk tidak meloncat jauh saat ditambah. */
  function addPolygonPoint(item) {
    const points = polygonRawPoints(item);
    if (points.length >= POLYGON_MAX_POINTS) return polygonMetrics(item);
    if (points.length < POLYGON_MIN_POINTS) return persistPolygonPoints(item, defaultPolygonPoints());
    const constraints = polygonSideConstraints(item, points.length);
    const oldPointCount = points.length;
    const axisConstraints = polygonAxisConstraints(item, oldPointCount);
    const lengths = points.map((point, index) => {
      const next = points[(index + 1) % points.length];
      return Math.hypot(next[0] - point[0], next[1] - point[1]);
    });
    const unlockedSides = lengths.map((_, index) => index).filter(index => !(constraints[index] > POLYGON_TOLERANCE_CM));
    if (!unlockedSides.length) {
      return { ...polygonMetrics(item), blockedReason: 'Semua sisi terkunci. Lepas salah satu sisi sebelum menambah titik.' };
    }
    const edgeIndex = unlockedSides.reduce((longest, index) => lengths[index] > lengths[longest] ? index : longest, unlockedSides[0]);
    const nextIndex = (edgeIndex + 1) % points.length;
    const midpoint = [
      (points[edgeIndex][0] + points[nextIndex][0]) / 2,
      (points[edgeIndex][1] + points[nextIndex][1]) / 2,
    ];
    const distances = polygonDistanceConstraints(item, points.length).map(constraint => ({
      ...constraint,
      from: constraint.from >= nextIndex ? constraint.from + 1 : constraint.from,
      to: constraint.to >= nextIndex ? constraint.to + 1 : constraint.to,
    }));
    const shiftedAxisConstraints = axisConstraints.flatMap(constraint => {
      const mappedFrom = constraint.from >= nextIndex ? constraint.from + 1 : constraint.from;
      const mappedTo = constraint.to >= nextIndex ? constraint.to + 1 : constraint.to;
      const isSplitEdge = (
        (constraint.from === edgeIndex && constraint.to === nextIndex)
        || (constraint.from === nextIndex && constraint.to === edgeIndex)
      );
      if (!isSplitEdge) return [{ ...constraint, from: mappedFrom, to: mappedTo }];
      return [
        { from: mappedFrom, to: nextIndex, orientation: constraint.orientation },
        { from: nextIndex, to: mappedTo, orientation: constraint.orientation },
      ];
    });
    constraints[edgeIndex] = 0;
    constraints.splice(nextIndex, 0, 0);
    points.splice(nextIndex, 0, midpoint);
    persistPolygonSideConstraints(item, constraints, points.length);
    persistPolygonDistanceConstraints(item, distances, points.length);
    persistPolygonAxisConstraints(item, shiftedAxisConstraints, points.length);
    return { ...persistPolygonPoints(item, points), insertedIndex: nextIndex };
  }

  /** Caption: penghapusan berhenti di tiga titik agar Polygon selalu memiliki bidang tertutup. */
  function removePolygonPoint(item, pointIndex) {
    const points = polygonRawPoints(item);
    if (points.length <= POLYGON_MIN_POINTS) return polygonMetrics(item);
    const index = Math.max(0, Math.min(points.length - 1, Math.floor(numberValue(pointIndex))));
    const constraints = polygonSideConstraints(item, points.length);
    const axisConstraints = polygonAxisConstraints(item, points.length)
      .filter(constraint => constraint.from !== index && constraint.to !== index)
      .map(constraint => ({
        ...constraint,
        from: constraint.from > index ? constraint.from - 1 : constraint.from,
        to: constraint.to > index ? constraint.to - 1 : constraint.to,
      }));
    const distances = polygonDistanceConstraints(item, points.length)
      .filter(constraint => constraint.from !== index && constraint.to !== index)
      .map(constraint => ({
        ...constraint,
        from: constraint.from > index ? constraint.from - 1 : constraint.from,
        to: constraint.to > index ? constraint.to - 1 : constraint.to,
      }));
    points.splice(index, 1);
    constraints.splice(index, 1);
    constraints[(index - 1 + points.length) % points.length] = 0;
    const remainingDistances = distances.filter(constraint => {
      if ((constraint.from + 1) % points.length === constraint.to) {
        constraints[constraint.from] = constraint.length;
        return false;
      }
      if ((constraint.to + 1) % points.length === constraint.from) {
        constraints[constraint.to] = constraint.length;
        return false;
      }
      return true;
    });
    persistPolygonSideConstraints(item, constraints, points.length);
    persistPolygonDistanceConstraints(item, remainingDistances, points.length);
    persistPolygonAxisConstraints(item, axisConstraints, points.length);
    return { ...persistPolygonPoints(item, points), removedIndex: index };
  }

  /** Caption: sudut rotasi dinormalisasi ke setengah putaran terdekat agar bentuk tidak berputar 180° tanpa kebutuhan. */
  function normalizePolygonRotationDegrees(angleDegrees) {
    const raw = numberValue(angleDegrees);
    const normalized = ((((raw + 90) % 180) + 180) % 180) - 90;
    return Math.abs(normalized) <= 0.000001 ? 0 : normalized;
  }

  /** Caption: rotasi kaku memakai satu poros sehingga seluruh sisi, diagonal, luas bentuk, dan urutan titik tetap utuh. */
  function rotatePolygonPoints(sourcePoints, angleDegrees, pivotPoint = null) {
    const points = (Array.isArray(sourcePoints) ? sourcePoints : []).map(point => [
      numberValue(point?.[0]),
      numberValue(point?.[1]),
    ]);
    if (!points.length) return [];
    const pivot = Array.isArray(pivotPoint) && pivotPoint.length >= 2
      ? [numberValue(pivotPoint[0]), numberValue(pivotPoint[1])]
      : points.reduce((sum, point) => [sum[0] + point[0], sum[1] + point[1]], [0, 0])
        .map(value => value / points.length);
    const radians = numberValue(angleDegrees) * (Math.PI / 180);
    const cosine = Math.cos(radians);
    const sine = Math.sin(radians);
    return points.map(([x, y]) => {
      const relativeX = x - pivot[0];
      const relativeY = y - pivot[1];
      return [
        pivot[0] + (relativeX * cosine) - (relativeY * sine),
        pivot[1] + (relativeX * sine) + (relativeY * cosine),
      ];
    });
  }

  /** Caption: penerapan rotasi hanya mengganti koordinat; seluruh kontrak ukuran terkunci tetap disimpan tanpa solver ulang. */
  function applyPolygonRotation(item, angleDegrees, sourcePoints = null, pivotPoint = null) {
    const points = Array.isArray(sourcePoints) ? sourcePoints : polygonRawPoints(item);
    if (points.length < POLYGON_MIN_POINTS) return polygonMetrics(item);
    return persistPolygonPoints(item, rotatePolygonPoints(points, angleDegrees, pivotPoint));
  }

  /** Caption: titik yang sudah terhubung ke kunci arah lama lebih layak menjadi engsel agar sketsa mapan tidak bergeser. */
  function polygonAxisAnchorPriority(pointIndex, axisConstraints) {
    const index = Math.floor(numberValue(pointIndex));
    return (Array.isArray(axisConstraints) ? axisConstraints : []).reduce((score, constraint) => (
      score + (constraint.from === index || constraint.to === index ? 1 : 0)
    ), 0);
  }

  /** Caption: total perpindahan menjadi pembanding objektif saat kedua ujung sama-sama dapat dijadikan engsel. */
  function polygonGeometryDisplacement(points, sourcePoints) {
    return (Array.isArray(points) ? points : []).reduce((total, point, index) => {
      const source = sourcePoints?.[index] || point;
      return total + Math.hypot(numberValue(point?.[0]) - numberValue(source?.[0]), numberValue(point?.[1]) - numberValue(source?.[1]));
    }, 0);
  }

  /** Caption: kunci pertama merotasi kaku; kunci berikutnya membentuk siku sambil mempertahankan seluruh kunci arah lama. */
  function alignPolygonPair(item, firstIndex, secondIndex, orientation = 'horizontal') {
    const points = polygonRawPoints(item);
    const first = Math.floor(numberValue(firstIndex));
    const second = Math.floor(numberValue(secondIndex));
    if (!points[first] || !points[second] || first === second) return polygonMetrics(item);
    const normalizedOrientation = orientation === 'vertical' ? 'vertical' : 'horizontal';
    const previousPoints = points.map(point => [...point]);
    const previousSides = polygonSideConstraints(item, points.length);
    const previousDistances = polygonDistanceConstraints(item, points.length);
    const previousAxes = polygonAxisConstraints(item, points.length);
    const remainingAxes = previousAxes.filter(constraint => !(
      (constraint.from === first && constraint.to === second)
      || (constraint.from === second && constraint.to === first)
    ));
    const nextAxes = [...remainingAxes, { from: first, to: second, orientation: normalizedOrientation }];
    const lineAngle = Math.atan2(points[second][1] - points[first][1], points[second][0] - points[first][0]) * (180 / Math.PI);
    const targetAngle = normalizedOrientation === 'vertical' ? 90 : 0;
    const rotationDeg = normalizePolygonRotationDegrees(targetAngle - lineAngle);
    if (!remainingAxes.length) {
      persistPolygonPoints(item, rotatePolygonPoints(points, rotationDeg, points[first]));
      persistPolygonAxisConstraints(item, nextAxes, points.length);
      return { ...polygonMetrics(item), rotationDeg, orientation: normalizedOrientation };
    }
    const locked = polygonLockedConstraints(item, points.length);
    /** Caption: kedua ujung diuji sebagai engsel; kandidat valid yang menjaga kunci lama dan paling sedikit menggeser sketsa dipilih. */
    const candidates = [first, second].map(anchorIndex => {
      const solvedPoints = solvePolygonGeometryConstraints(points, locked, nextAxes, [anchorIndex]);
      const metrics = polygonMetrics({
        ...item,
        polygon_points: solvedPoints,
        polygon_axis_constraints: nextAxes,
      });
      const valid = polygonConstraintsSatisfied(metrics.rawPointsCm, metrics.lockedConstraints)
        && polygonAxisConstraintsSatisfied(metrics.rawPointsCm, metrics.axisConstraints)
        && metrics.valid;
      return {
        anchorIndex,
        anchorPriority: polygonAxisAnchorPriority(anchorIndex, remainingAxes),
        displacement: polygonGeometryDisplacement(solvedPoints, points),
        solvedPoints,
        valid,
      };
    }).filter(candidate => candidate.valid).sort((left, right) => (
      right.anchorPriority - left.anchorPriority
      || left.displacement - right.displacement
    ));
    const selectedCandidate = candidates[0];
    if (!selectedCandidate) {
      return {
        ...restorePolygonConstraints(item, previousPoints, previousSides, previousDistances, previousAxes),
        constraintError: `Garis ${polygonPointLabel(first)}${polygonPointLabel(second)} tidak dapat dikunci ${normalizedOrientation === 'horizontal' ? 'horizontal' : 'vertikal'} tanpa merusak kunci lain.`,
      };
    }
    persistPolygonAxisConstraints(item, nextAxes, points.length);
    const result = persistPolygonPoints(item, selectedCandidate.solvedPoints);
    return {
      ...result,
      rotationDeg: 0,
      orientation: normalizedOrientation,
      anchorIndex: selectedCandidate.anchorIndex,
    };
  }

  /** Caption: ukuran kotak pembungkus menjadi dasar biaya bahan saat membandingkan kandidat orientasi. */
  function polygonBoundingSize(points) {
    const list = Array.isArray(points) ? points : [];
    if (!list.length) return { widthCm: 0, heightCm: 0, areaCm2: 0 };
    const xValues = list.map(point => numberValue(point?.[0]));
    const yValues = list.map(point => numberValue(point?.[1]));
    const widthCm = Math.max(...xValues) - Math.min(...xValues);
    const heightCm = Math.max(...yValues) - Math.min(...yValues);
    return { widthCm, heightCm, areaCm2: widthCm * heightCm };
  }

  /** Caption: convex hull mengambil selubung terluar agar lekukan Polygon tidak menghasilkan kandidat orientasi minimum yang keliru. */
  function polygonConvexHull(sourcePoints) {
    const unique = new Map();
    (Array.isArray(sourcePoints) ? sourcePoints : []).forEach(point => {
      const normalized = [numberValue(point?.[0]), numberValue(point?.[1])];
      unique.set(`${normalized[0]}:${normalized[1]}`, normalized);
    });
    const points = [...unique.values()].sort((first, second) => first[0] - second[0] || first[1] - second[1]);
    if (points.length <= 2) return points.map(point => [...point]);
    const cross = (origin, first, second) => (
      ((first[0] - origin[0]) * (second[1] - origin[1]))
      - ((first[1] - origin[1]) * (second[0] - origin[0]))
    );
    const lower = [];
    points.forEach(point => {
      while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], point) <= 0) lower.pop();
      lower.push(point);
    });
    const upper = [];
    [...points].reverse().forEach(point => {
      while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], point) <= 0) upper.pop();
      upper.push(point);
    });
    return lower.slice(0, -1).concat(upper.slice(0, -1)).map(point => [...point]);
  }

  /** Caption: sisi-sisi bentuk menjadi kandidat rotating-calipers; hanya hasil unik yang dekat ukuran minimum ditawarkan. */
  function polygonOrientationSuggestions(item, limit = 6) {
    const points = polygonRawPoints(item);
    if (points.length < POLYGON_MIN_POINTS) return [];
    const hull = polygonConvexHull(points);
    const rotations = [0];
    hull.forEach((point, index) => {
      const next = hull[(index + 1) % hull.length];
      const edgeAngle = Math.atan2(next[1] - point[1], next[0] - point[0]) * (180 / Math.PI);
      rotations.push(normalizePolygonRotationDegrees(-edgeAngle));
      rotations.push(normalizePolygonRotationDegrees(90 - edgeAngle));
    });
    const uniqueRotations = rotations.filter((rotation, index, list) => (
      list.findIndex(candidate => Math.abs(candidate - rotation) <= 0.001) === index
    ));
    const candidates = uniqueRotations.map(rotationDeg => {
      const size = polygonBoundingSize(rotatePolygonPoints(points, rotationDeg));
      return {
        rotationDeg: Number(rotationDeg.toFixed(4)),
        widthCm: Number(size.widthCm.toFixed(4)),
        heightCm: Number(size.heightCm.toFixed(4)),
        areaCm2: Number(size.areaCm2.toFixed(4)),
      };
    }).sort((first, second) => (
      first.areaCm2 - second.areaCm2
      || Math.max(first.widthCm, first.heightCm) - Math.max(second.widthCm, second.heightCm)
      || Math.abs(first.rotationDeg) - Math.abs(second.rotationDeg)
    ));
    const bestArea = candidates[0]?.areaCm2 || 0;
    const nearby = candidates.filter(candidate => candidate.areaCm2 <= (bestArea * 1.12) + 0.01);
    const maximum = Math.max(1, Math.min(12, Math.floor(numberValue(limit)) || 6));
    return nearby.slice(0, maximum).map((candidate, index) => ({
      ...candidate,
      rank: index + 1,
      best: index === 0,
    }));
  }

  // Caption: metode DT mempertahankan editor lama, sedangkan metode diagonal memakai empat sisi dan dua silang.
  const STAIR_PRIMARY_FIELDS = Object.freeze(['ab', 'at', 'bc', 'dt']);
  const STAIR_DIAGONAL_FIELDS = Object.freeze(['ac', 'bd']);
  const STAIR_DIAGONAL_INPUT_FIELDS = Object.freeze(['ab', 'bc', 'cd', 'da', 'ac', 'bd']);
  const STAIR_CUSTOM_FIELDS = Object.freeze(['cd', 'da', 'dh', 'ch']);
  // Caption: diagonal dh tetap dibaca untuk kompatibilitas data lama, tetapi tidak lagi ditawarkan pada editor.
  const STAIR_CUSTOM_EDIT_FIELDS = Object.freeze(['cd', 'da', 'ch']);
  const STAIR_CORE_FIELDS = Object.freeze(['ab', 'bc', 'cd', 'at', 'dt', 'da']);
  const STAIR_PROFILE_FIELDS = Object.freeze([...STAIR_PRIMARY_FIELDS, ...STAIR_CUSTOM_FIELDS]);
  const STAIR_STORED_FIELDS = Object.freeze([...STAIR_PROFILE_FIELDS, ...STAIR_DIAGONAL_FIELDS]);
  const STAIR_PROFILE_TOLERANCE_CM = 0.05;
  const STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM = 0.3;

  /** Caption: semua data lama dianggap memakai siku/DT kecuali metode diagonal tersimpan eksplisit. */
  function stairMeasurementMethod(item) {
    return String(item?.stair_measurement_method || item?.measurement_method || '').toLowerCase() === 'diagonal'
      ? 'diagonal'
      : 'dt';
  }

  /** Caption: kode tampilan mengikuti penanda T/T2, sedangkan nama field JSON lama tetap kompatibel. */
  function stairFieldLabel(field) {
    const code = String(field || '').toLowerCase();
    if (code === 'dh') return 'DIAGONAL';
    if (code === 'ch') return 'T2';
    return code.toUpperCase();
  }

  /** Caption: pemisah koma atau titik dipertahankan saat mengetik dan angka dibatasi satu desimal. */
  function stairInputValue(value) {
    const cleaned = String(value ?? '').replace(/[^0-9.,]/g, '');
    const separatorIndex = cleaned.search(/[.,]/);
    if (separatorIndex < 0) return cleaned;
    const separator = cleaned[separatorIndex];
    const whole = cleaned.slice(0, separatorIndex).replace(/[.,]/g, '') || '0';
    const fraction = cleaned.slice(separatorIndex + 1).replace(/[.,]/g, '').slice(0, 1);
    return `${whole}${separator}${fraction}`;
  }

  /** Caption: semua angka ukuran di layar memakai maksimal satu digit setelah koma. */
  function stairDisplayValue(value) {
    const parsed = numberValue(value);
    if (!(parsed > 0)) return '';
    return String(Math.round(parsed * 10) / 10);
  }

  /** Caption: nilai awal input memakai koma Indonesia tanpa mengubah angka internal yang tetap numerik. */
  function stairInputDisplayValue(value) {
    return stairDisplayValue(value).replace('.', ',');
  }

  function roundStairInput(value) {
    return Math.round(numberValue(stairInputValue(value)) * 10) / 10;
  }

  /** Caption: baca angka mentah tanpa mencampur nilai manual dengan hasil hitung otomatis. */
  function rawStairProfileDimensions(item) {
    const nested = item?.dimensi_tangga || item?.stair_dimensions || {};
    return {
      ab: numberValue(item?.stair_ab ?? item?.ab ?? nested.ab),
      bc: numberValue(item?.stair_bc ?? item?.bc ?? nested.bc),
      cd: numberValue(item?.stair_cd ?? item?.cd ?? nested.cd),
      at: numberValue(item?.stair_at ?? item?.at ?? nested.at),
      dt: numberValue(item?.stair_dt ?? item?.dt ?? nested.dt),
      da: numberValue(item?.stair_da ?? item?.da ?? nested.da),
      dh: numberValue(item?.stair_dh ?? item?.dh ?? nested.dh),
      ch: numberValue(item?.stair_ch ?? item?.ch ?? nested.ch),
      ac: numberValue(item?.stair_ac ?? item?.ac ?? nested.ac),
      bd: numberValue(item?.stair_bd ?? item?.bd ?? nested.bd),
    };
  }

  /** Caption: data lama diinferensikan; data baru menyimpan checkbox custom secara eksplisit. */
  function stairCustomFields(item, raw = rawStairProfileDimensions(item)) {
    if (Array.isArray(item?.stair_custom_fields)) {
      return item.stair_custom_fields.filter((field, index, fields) => (
        STAIR_CUSTOM_FIELDS.includes(field) && fields.indexOf(field) === index
      ));
    }
    const custom = [];
    if (raw.cd > 0 && raw.ab > 0 && Math.abs(raw.cd - raw.ab) > STAIR_PROFILE_TOLERANCE_CM) custom.push('cd');
    if (raw.da > 0 && raw.bc > 0 && Math.abs(raw.da - raw.bc) > STAIR_PROFILE_TOLERANCE_CM) custom.push('da');
    if (raw.dh > 0) custom.push('dh');
    if (raw.ch > 0 && raw.at > 0 && Math.abs(raw.ch - raw.at) > STAIR_PROFILE_TOLERANCE_CM) custom.push('ch');
    return custom;
  }

  /** Caption: daftar merah berasal dari input operator; field lain boleh dihitung dan tampil abu-abu. */
  function stairManualFields(item, raw) {
    if (Array.isArray(item?.stair_manual_fields)) {
      const limit = stairMeasurementMethod(item) === 'diagonal' ? STAIR_DIAGONAL_INPUT_FIELDS.length : 5;
      return item.stair_manual_fields.filter((field, index, fields) => (
        STAIR_STORED_FIELDS.includes(field) && raw[field] > 0 && fields.indexOf(field) === index
      )).slice(-limit);
    }
    if (stairMeasurementMethod(item) === 'diagonal') {
      return STAIR_DIAGONAL_INPUT_FIELDS.filter(field => raw[field] > 0);
    }
    // Caption: DA pada data lama selalu merupakan hasil hitung, sehingga tidak boleh mendadak menjadi input merah.
    return STAIR_CORE_FIELDS.filter(field => field !== 'da' && raw[field] > 0).slice(0, 4);
  }

  /** Caption: status link lama diinferensikan tanpa mengubah bentuk kustom yang sudah pernah disimpan. */
  function stairProfileLinks(item, raw = rawStairProfileDimensions(item), manualFields = stairManualFields(item, raw)) {
    const explicitAbCd = typeof item?.stair_link_ab_cd === 'boolean';
    const explicitBcDa = typeof item?.stair_link_bc_da === 'boolean';
    const close = (a, b) => a > 0 && b > 0 && Math.abs(a - b) <= STAIR_PROFILE_TOLERANCE_CM;
    const legacyCustomDrivers = manualFields.includes('bc') && manualFields.includes('dt');
    const abCd = explicitAbCd
      ? item.stair_link_ab_cd
      : (!legacyCustomDrivers && (!raw.cd || close(raw.ab, raw.cd)));
    const bcDa = explicitBcDa
      ? item.stair_link_bc_da
      : (!legacyCustomDrivers && (raw.da ? close(raw.bc, raw.da) : abCd));
    return { abCd: Boolean(abCd), bcDa: Boolean(bcDa) };
  }

  /** Caption: pilih tanda kemiringan kanan yang paling dekat dengan preview sebelumnya. */
  function preferredRightRun(raw, magnitude) {
    const previous = raw.dt + raw.ab - raw.cd;
    if (raw.dt > 0 && previous < -STAIR_PROFILE_TOLERANCE_CM) return -Math.abs(magnitude);
    return Math.abs(magnitude);
  }

  /**
   * Caption: profil beda tinggi memakai H sebagai alias internal titik T2 agar data lama tetap kompatibel.
   * Koordinat dasar: A(DT,0), B(DT+AB,0), H(Cx,0), C(Cx,CH), dan D(0,AT).
   */
  function resolveUnevenStairProfileDimensions(raw, initialManualFields, initialLinks, customFields) {
    let manualFields = initialManualFields.filter(field => (
      STAIR_CORE_FIELDS.includes(field) || customFields.includes(field)
    ));
    const links = { ...initialLinks };
    const values = { ...raw };
    const errors = [];
    const positive = field => values[field] > 0;
    const lastDriver = fields => [...manualFields].reverse().find(field => fields.includes(field));

    // Caption: ukuran custom yang mengubah bentuk melepas persamaan pasangan yang tidak lagi pasti sama.
    if (customFields.includes('cd') || customFields.includes('dh')) links.abCd = false;
    if (customFields.includes('da') || customFields.includes('ch') || customFields.includes('dh')) links.bcDa = false;

    values.ch = customFields.includes('ch') && raw.ch > 0 ? raw.ch : raw.at;
    const verticalDelta = values.ch - values.at;
    let cX = NaN;
    const horizontalDriver = lastDriver(['cd', 'dh']);

    if (horizontalDriver === 'dh' && raw.dh > 0) {
      if (raw.dh < raw.at) errors.push('Ukuran diagonal tersimpan tidak boleh lebih kecil dari AT.');
      else cX = Math.sqrt(Math.max(0, (raw.dh ** 2) - (raw.at ** 2)));
    } else if (customFields.includes('cd') && raw.cd > 0) {
      if (raw.cd < Math.abs(verticalDelta)) errors.push('CD terlalu pendek untuk selisih tinggi AT dan T2.');
      else cX = Math.sqrt(Math.max(0, (raw.cd ** 2) - (verticalDelta ** 2)));
    } else if (raw.ab > 0) {
      // Caption: tanpa CD/diagonal custom, panjang nyata CD tetap mengikuti AB walaupun C tidak setinggi D.
      if (raw.ab < Math.abs(verticalDelta)) errors.push('AB terlalu pendek untuk selisih tinggi AT dan T2.');
      else cX = Math.sqrt(Math.max(0, (raw.ab ** 2) - (verticalDelta ** 2)));
    }

    const slopeDriver = lastDriver(['bc', 'dt', 'da']);
    if (slopeDriver === 'bc' && positive('bc') && positive('ch') && Number.isFinite(cX)) {
      if (values.bc < values.ch) errors.push('BC tidak boleh lebih kecil dari T2.');
      else values.dt = cX - values.ab + Math.sqrt(Math.max(0, (values.bc ** 2) - (values.ch ** 2)));
    } else if (slopeDriver === 'da' && positive('da') && positive('at')) {
      if (values.da < values.at) errors.push('DA tidak boleh lebih kecil dari AT.');
      else values.dt = Math.sqrt(Math.max(0, (values.da ** 2) - (values.at ** 2)));
    } else if (!(positive('dt')) && positive('bc') && positive('ch') && Number.isFinite(cX)) {
      if (values.bc >= values.ch) {
        values.dt = cX - values.ab + Math.sqrt(Math.max(0, (values.bc ** 2) - (values.ch ** 2)));
      }
    }

    if (Number.isFinite(cX) && positive('at') && positive('ch') && positive('ab') && positive('dt')) {
      values.cd = Math.hypot(cX, verticalDelta);
      values.dh = Math.hypot(cX, values.at);
      values.da = Math.hypot(values.dt, values.at);
      values.bc = Math.hypot(values.dt + values.ab - cX, values.ch);
    }

    const complete = STAIR_PROFILE_FIELDS.every(field => values[field] > 0) && Number.isFinite(cX);
    if (values.dt < 0) errors.push('DT hasil perhitungan tidak boleh negatif.');
    if ((positive('bc') && positive('ch')) && values.bc < values.ch) errors.push('BC tidak boleh lebih kecil dari T2.');
    if ((positive('da') && positive('at')) && values.da < values.at) errors.push('DA tidak boleh lebih kecil dari AT.');
    if ((positive('dh') && positive('at')) && values.dh < values.at) errors.push('Ukuran diagonal tersimpan tidak boleh lebih kecil dari AT.');
    if (complete) {
      const expected = {
        bc: Math.hypot(values.dt + values.ab - cX, values.ch),
        cd: Math.hypot(cX, values.ch - values.at),
        da: Math.hypot(values.dt, values.at),
        dh: Math.hypot(cX, values.at),
      };
      ['bc', 'cd', 'da', 'dh'].forEach(field => {
        if (Math.abs(expected[field] - values[field]) > STAIR_PROFILE_TOLERANCE_CM) {
          errors.push(`Kombinasi ukuran ${stairFieldLabel(field)} tidak menutup profil tangga.`);
        }
      });
      if (links.abCd && Math.abs(values.ab - values.cd) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Link AB–CD tidak dapat dipertahankan.');
      if (links.bcDa && Math.abs(values.bc - values.da) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Link BC–DA tidak dapat dipertahankan.');
    }
    const uniqueErrors = [...new Set(errors)];
    return {
      values,
      manualFields,
      autoFields: STAIR_PROFILE_FIELDS.filter(field => !manualFields.includes(field) && values[field] > 0),
      hasAny: STAIR_PROFILE_FIELDS.some(field => raw[field] > 0),
      customFields,
      links,
      geometry: { cX },
      complete,
      valid: complete && uniqueErrors.length === 0,
      errors: uniqueErrors,
    };
  }

  /**
   * Caption: AB/BC/CD tanpa AT/DT diasumsikan sebagai trapesium seperti gambar kerja.
   * Bila DA belum diketik, BC dibuat tegak; bila DA manual, tinggi diselesaikan dari empat sisi.
   */
  function resolveParallelStairSides(raw, initialManualFields, customFields) {
    const manualFields = initialManualFields.filter(field => (
      STAIR_CORE_FIELDS.includes(field) || customFields.includes(field)
    ));
    const values = { ...raw };
    const errors = [];
    const baseDifference = values.cd - values.ab;
    const daIsManual = manualFields.includes('da') && values.da > 0;
    let leftRun = NaN;
    let height = NaN;

    if (!(baseDifference > 0)) {
      errors.push('CD harus lebih panjang dari AB untuk menghitung bentuk tanpa AT atau DT.');
    } else if (daIsManual) {
      // Caption: rumus trapesium memastikan keempat angka sisi benar-benar bertemu pada satu bidang.
      leftRun = ((values.da ** 2) - (values.bc ** 2) + (baseDifference ** 2)) / (2 * baseDifference);
      const heightSquared = (values.da ** 2) - (leftRun ** 2);
      if (!(leftRun > 0) || !(heightSquared > 0)) {
        const verticalDa = Math.hypot(baseDifference, values.bc);
        errors.push(`Kombinasi AB, BC, CD, dan DA tidak dapat ditutup. Jika BC tegak, DA harus ${stairDisplayValue(verticalDa)} cm.`);
      } else {
        height = Math.sqrt(heightSquared);
      }
    } else {
      // Caption: asumsi BC tegak sama dengan gambar kerja umum; DA, AT, dan DT menjadi hasil otomatis.
      leftRun = baseDifference;
      height = values.bc;
    }

    if (Number.isFinite(leftRun) && Number.isFinite(height) && !errors.length) {
      values.dt = leftRun;
      values.at = height;
      values.ch = height;
      values.da = Math.hypot(leftRun, height);
      values.dh = Math.hypot(values.cd, height);
      values.bc = Math.hypot(leftRun + values.ab - values.cd, height);
    }

    const complete = STAIR_PROFILE_FIELDS.every(field => values[field] > 0);
    return {
      values,
      manualFields,
      autoFields: STAIR_PROFILE_FIELDS.filter(field => !manualFields.includes(field) && values[field] > 0),
      hasAny: STAIR_PROFILE_FIELDS.some(field => raw[field] > 0),
      customFields,
      links: { abCd: false, bcDa: false },
      geometry: { cX: values.cd },
      complete,
      valid: complete && errors.length === 0,
      errors,
    };
  }

  /** Caption: syarat segitiga mencegah akar imajiner sebelum koordinat hasil ukur direkonstruksi. */
  function stairTriangleCloses(first, second, third) {
    return first + second > third
      && first + third > second
      && second + third > first;
  }

  /** Caption: tanda silang hanya sah untuk bidang cembung agar AC dan BD benar-benar berpotongan di dalam tangga. */
  function stairPointsAreConvex(points) {
    const signs = points.map((point, index) => {
      const next = points[(index + 1) % points.length];
      const after = points[(index + 2) % points.length];
      return ((next[0] - point[0]) * (after[1] - next[1]))
        - ((next[1] - point[1]) * (after[0] - next[0]));
    });
    return signs.every(value => value > STAIR_PROFILE_TOLERANCE_CM)
      || signs.every(value => value < -STAIR_PROFILE_TOLERANCE_CM);
  }

  /**
   * Caption: metode diagonal membangun C dari segitiga ABC dan D dari segitiga ABD.
   * Sisi CD menjadi kontrol penutupan lapangan sehingga salah ukur tidak diteruskan ke SVG/DXF.
   */
  function resolveDiagonalStairProfileDimensions(raw) {
    const values = { ...raw, at: 0, dt: 0, dh: 0, ch: 0 };
    const manualFields = STAIR_DIAGONAL_INPUT_FIELDS.filter(field => raw[field] > 0);
    const errors = [];
    const missing = STAIR_DIAGONAL_INPUT_FIELDS.filter(field => !(raw[field] > 0));
    let cX = NaN;
    let expectedCd = NaN;
    let closureToleranceCm = STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM;

    if (missing.length) {
      errors.push(`Lengkapi empat sisi dan dua diagonal: ${missing.map(stairFieldLabel).join(', ')}.`);
    } else if (!stairTriangleCloses(raw.ab, raw.bc, raw.ac)) {
      errors.push('AB, BC, dan AC tidak dapat membentuk segitiga. Periksa kembali ukuran AC.');
    } else if (!stairTriangleCloses(raw.ab, raw.da, raw.bd)) {
      errors.push('AB, DA, dan BD tidak dapat membentuk segitiga. Periksa kembali ukuran BD.');
    } else {
      // Caption: AB dijadikan sumbu datar; kedua titik bawah dipilih pada sisi yang sama dari AB.
      const cFromA = ((raw.ab ** 2) + (raw.ac ** 2) - (raw.bc ** 2)) / (2 * raw.ab);
      const dFromA = ((raw.ab ** 2) + (raw.da ** 2) - (raw.bd ** 2)) / (2 * raw.ab);
      const cHeightSquared = (raw.ac ** 2) - (cFromA ** 2);
      const dHeightSquared = (raw.da ** 2) - (dFromA ** 2);

      if (!(cHeightSquared > 0) || !(dHeightSquared > 0)) {
        errors.push('Diagonal terlalu lurus terhadap AB sehingga tinggi tangga tidak dapat dihitung.');
      } else {
        const cHeight = Math.sqrt(cHeightSquared);
        const dHeight = Math.sqrt(dHeightSquared);
        cX = cFromA - dFromA;
        expectedCd = Math.hypot(cFromA - dFromA, cHeight - dHeight);
        closureToleranceCm = Math.max(
          STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM,
          Math.max(...STAIR_DIAGONAL_INPUT_FIELDS.map(field => raw[field])) * 0.001,
        );
        const points = [[0, 0], [raw.ab, 0], [cFromA, cHeight], [dFromA, dHeight]];

        values.dt = -dFromA;
        values.at = dHeight;
        values.ch = cHeight;
        values.dh = Math.hypot(cX, dHeight);

        if (!(values.dt > 0)) {
          errors.push('Hasil diagonal menempatkan titik D tidak di kiri A. Periksa ukuran DA dan BD.');
        }
        if (!(cX > 0)) {
          errors.push('Hasil diagonal menempatkan C tidak di kanan D. Periksa seluruh ukuran.');
        }
        if (!stairPointsAreConvex(points)) {
          errors.push('Enam ukuran tidak membentuk bidang tangga cembung dengan diagonal yang bersilang.');
        }
        if (Math.abs(expectedCd - raw.cd) > closureToleranceCm) {
          errors.push(`Bidang tidak menutup: dari diagonal, CD seharusnya sekitar ${stairDisplayValue(expectedCd)} cm (terukur ${stairDisplayValue(raw.cd)} cm).`);
        }
      }
    }

    const complete = missing.length === 0
      && [values.ab, values.bc, values.cd, values.da, values.ac, values.bd, values.at, values.dt, values.ch, values.dh].every(value => value > 0)
      && Number.isFinite(cX);
    const customFields = ['cd', 'da'];
    if (values.at > 0 && values.ch > 0 && Math.abs(values.at - values.ch) > closureToleranceCm) customFields.push('ch');
    return {
      values,
      manualFields,
      autoFields: STAIR_PROFILE_FIELDS.filter(field => !manualFields.includes(field) && values[field] > 0),
      hasAny: STAIR_DIAGONAL_INPUT_FIELDS.some(field => raw[field] > 0),
      customFields,
      links: { abCd: false, bcDa: false },
      geometry: { cX },
      closure: { expectedCd, toleranceCm: closureToleranceCm },
      complete,
      valid: complete && errors.length === 0,
      errors,
      measurementMethod: 'diagonal',
    };
  }

  /**
   * Caption: selesaikan ukuran standar; field internal dh/ch dipertahankan tanpa menambah kolom editor.
   * Semua pemanggil preview, harga, SVG, dan DXF memakai hasil yang sama dari fungsi ini.
   */
  function resolveDtStairProfileDimensions(item) {
    const raw = rawStairProfileDimensions(item);
    let manualFields = stairManualFields(item, raw);
    const links = stairProfileLinks(item, raw, manualFields);
    const customFields = stairCustomFields(item, raw);
    // Caption: satu ukuran custom mengaktifkan mode bebas; kedua pasangan tidak boleh diam-diam terkunci.
    if (customFields.length) {
      links.abCd = false;
      links.bcDa = false;
    }
    const canResolveFromParallelSides = customFields.includes('cd')
      && raw.ab > 0 && raw.bc > 0 && raw.cd > 0
      && !manualFields.includes('at') && !manualFields.includes('dt')
      && !customFields.some(field => ['ch', 'dh'].includes(field));
    if (canResolveFromParallelSides) {
      return resolveParallelStairSides(raw, manualFields, customFields);
    }
    if (customFields.includes('ch') || customFields.includes('dh')) {
      return resolveUnevenStairProfileDimensions(raw, manualFields, links, customFields);
    }
    const values = { ...raw };
    const errors = [];
    const positive = field => values[field] > 0;
    const lastDriver = fields => [...manualFields].reverse().find(field => fields.includes(field));
    const sideFromHypotenuse = field => {
      if (!positive(field) || !positive('at') || values[field] < values.at) return NaN;
      return Math.sqrt(Math.max(0, (values[field] ** 2) - (values.at ** 2)));
    };

    // Caption: field pasangan yang terkunci tidak pernah dihitung sebagai input manual.
    if (links.abCd) manualFields = manualFields.filter(field => field !== 'cd');
    if (links.bcDa) manualFields = manualFields.filter(field => field !== 'da');

    if (links.abCd && positive('ab')) values.cd = values.ab;

    if (links.abCd) {
      // Caption: AB=CD memaksa kedua sisi miring sama; BC atau DT terakhir menjadi pengendali sudut.
      const slopeDriver = lastDriver(['bc', 'dt', 'da']);
      if (slopeDriver === 'dt' && positive('dt') && positive('at')) {
        values.bc = Math.hypot(values.at, values.dt);
        values.da = values.bc;
      } else {
        const lengthField = slopeDriver === 'da' ? 'da' : 'bc';
        const run = sideFromHypotenuse(lengthField);
        if (Number.isFinite(run)) {
          values.dt = run;
          values.bc = values[lengthField];
          values.da = values[lengthField];
        } else if (positive('dt') && positive('at')) {
          values.bc = Math.hypot(values.at, values.dt);
          values.da = values.bc;
        }
      }
    } else {
      // Caption: sisi kiri memakai DA atau DT terakhir; pasangannya selalu mengikuti trigonometri.
      const leftDriver = lastDriver(['dt', 'da']);
      if (leftDriver === 'da') {
        const run = sideFromHypotenuse('da');
        if (Number.isFinite(run)) values.dt = run;
      } else if (positive('dt') && positive('at')) {
        values.da = Math.hypot(values.at, values.dt);
      }

      if (links.bcDa) {
        // Caption: BC=DA memilih kemiringan kanan terdekat lalu menyesuaikan sisi bawah yang otomatis.
        if (positive('at')) {
          const linkedLength = positive('da') ? values.da : values.bc;
          const runMagnitude = linkedLength >= values.at
            ? Math.sqrt(Math.max(0, (linkedLength ** 2) - (values.at ** 2)))
            : NaN;
          if (Number.isFinite(runMagnitude)) {
            const run = preferredRightRun(raw, runMagnitude);
            values.bc = linkedLength;
            values.da = linkedLength;
            if (positive('ab') && positive('dt')) values.cd = values.dt + values.ab - run;
          }
        }
      } else {
        const bcIsManual = manualFields.includes('bc');
        if (bcIsManual) {
          const runMagnitude = sideFromHypotenuse('bc');
          if (Number.isFinite(runMagnitude)) {
            const run = preferredRightRun(raw, runMagnitude);
            const leftFixed = manualFields.includes('dt') || manualFields.includes('da');
            if (!leftFixed && manualFields.includes('cd') && positive('ab')) {
              values.dt = values.cd - values.ab + run;
              if (positive('at') && positive('dt')) values.da = Math.hypot(values.at, values.dt);
            } else if (positive('ab') && positive('dt')) {
              values.cd = values.dt + values.ab - run;
            }
          }
        } else if (['ab', 'cd', 'at', 'dt'].every(positive)) {
          values.bc = Math.hypot(values.at, values.dt + values.ab - values.cd);
        }
        if (!manualFields.includes('da') && positive('at') && positive('dt')) {
          values.da = Math.hypot(values.at, values.dt);
        }
      }
    }

    // Caption: pada profil sama tinggi, tinggi kanan internal otomatis sama dengan AT.
    values.ch = values.at;
    values.dh = positive('cd') && positive('at') ? Math.hypot(values.cd, values.at) : 0;
    const complete = STAIR_CORE_FIELDS.every(field => values[field] > 0);
    if ((positive('bc') && positive('at')) && values.bc < values.at) errors.push('BC tidak boleh lebih kecil dari AT.');
    if ((positive('da') && positive('at')) && values.da < values.at) errors.push('DA tidak boleh lebih kecil dari AT.');
    if (complete) {
      const expectedBc = Math.hypot(values.at, values.dt + values.ab - values.cd);
      const expectedDa = Math.hypot(values.at, values.dt);
      if (Math.abs(expectedBc - values.bc) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Kombinasi AB, BC, CD, AT, dan DT tidak membentuk profil yang sama.');
      if (Math.abs(expectedDa - values.da) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Kombinasi AT, DT, dan DA tidak membentuk sisi kiri yang sama.');
      if (links.abCd && Math.abs(values.ab - values.cd) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Link AB–CD tidak dapat dipertahankan.');
      if (links.bcDa && Math.abs(values.bc - values.da) > STAIR_PROFILE_TOLERANCE_CM) errors.push('Link BC–DA tidak dapat dipertahankan.');
    }
    if (STAIR_CORE_FIELDS.some(field => values[field] < 0)) errors.push('Hasil ukuran otomatis tidak boleh negatif.');
    const valid = complete && errors.length === 0;
    return {
      values,
      manualFields,
      autoFields: STAIR_PROFILE_FIELDS.filter(field => !manualFields.includes(field) && values[field] > 0),
      hasAny: STAIR_PROFILE_FIELDS.some(field => raw[field] > 0),
      customFields,
      links,
      geometry: { cX: values.cd },
      complete,
      valid,
      errors,
    };
  }

  /** Caption: diagonal otomatis metode DT disimpan agar perpindahan metode tidak mengubah bentuk yang sudah valid. */
  function attachResolvedStairDiagonals(resolved) {
    const values = { ...resolved.values, ac: 0, bd: 0 };
    const cX = resolved.geometry?.cX;
    if ([values.ab, values.at, values.dt, values.ch].every(value => value > 0) && Number.isFinite(cX)) {
      values.ac = Math.hypot(cX - values.dt, values.ch);
      values.bd = Math.hypot(values.dt + values.ab, values.at);
    }
    return { ...resolved, values, measurementMethod: 'dt' };
  }

  /** Caption: satu router solver memastikan preview, harga, SVG, dan DXF mengikuti metode yang dipilih operator. */
  function resolveStairProfileDimensions(item) {
    const raw = rawStairProfileDimensions(item);
    if (stairMeasurementMethod(item) === 'diagonal') {
      return resolveDiagonalStairProfileDimensions(raw);
    }
    return attachResolvedStairDiagonals(resolveDtStairProfileDimensions(item));
  }

  /** Caption: simpan hasil hitung ke item agar seluruh UI membaca angka dan sumber warna yang sama. */
  function persistResolvedStairProfile(item, resolved) {
    item.stair_measurement_method = resolved.measurementMethod === 'diagonal' ? 'diagonal' : 'dt';
    item.stair_manual_fields = [...(resolved.manualFields || [])];
    item.stair_custom_fields = [...(resolved.customFields || [])];
    item.stair_link_ab_cd = Boolean(resolved.links?.abCd);
    item.stair_link_bc_da = Boolean(resolved.links?.bcDa);
    Object.entries(resolved.values || {}).forEach(([field, value]) => {
      item[`stair_${field}`] = value > 0 ? Number(value.toFixed(4)) : '';
    });
    return resolved;
  }

  /** Caption: perpindahan metode mengisi ulang pengendali yang setara tanpa membuang geometri valid sebelumnya. */
  function applyStairMeasurementMethod(item, method) {
    const targetMethod = String(method || '').toLowerCase() === 'diagonal' ? 'diagonal' : 'dt';
    const current = resolveStairProfileDimensions(item);
    if (current.measurementMethod === targetMethod) return { ...current, releasedLinks: [] };
    persistResolvedStairProfile(item, current);
    item.stair_measurement_method = targetMethod;

    if (targetMethod === 'diagonal') {
      if (current.valid) {
        item.stair_manual_fields = STAIR_DIAGONAL_INPUT_FIELDS.filter(field => current.values[field] > 0);
      } else {
        // Caption: hasil otomatis parsial tidak boleh menyamar sebagai angka yang sudah diukur saat pindah metode.
        const priorManual = new Set(current.manualFields || []);
        STAIR_DIAGONAL_INPUT_FIELDS.forEach(field => {
          if (!priorManual.has(field)) item[`stair_${field}`] = '';
        });
        item.stair_manual_fields = STAIR_DIAGONAL_INPUT_FIELDS.filter(field => priorManual.has(field) && numberValue(item[`stair_${field}`]) > 0);
      }
      item.stair_custom_fields = ['cd', 'da'];
      item.stair_link_ab_cd = false;
      item.stair_link_bc_da = false;
    } else if (current.valid) {
      const sameHeight = Math.abs(current.values.at - current.values.ch) <= STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM;
      const standardPairs = sameHeight
        && Math.abs(current.values.ab - current.values.cd) <= STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM
        && Math.abs(current.values.bc - current.values.da) <= STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM;
      item.stair_custom_fields = standardPairs ? [] : ['cd', ...(sameHeight ? [] : ['ch'])];
      item.stair_link_ab_cd = standardPairs;
      item.stair_link_bc_da = standardPairs;
      item.stair_manual_fields = standardPairs
        ? ['ab', 'at', 'dt']
        : ['ab', 'at', 'dt', 'cd', ...(sameHeight ? [] : ['ch'])];
    } else {
      // Caption: input sisi yang sempat diukur tetap dibawa, sedangkan diagonal tersembunyi dibersihkan.
      const priorManual = new Set(current.manualFields || []);
      item.stair_ac = '';
      item.stair_bd = '';
      item.stair_manual_fields = STAIR_CORE_FIELDS.filter(field => priorManual.has(field) && numberValue(item[`stair_${field}`]) > 0).slice(0, 4);
      item.stair_custom_fields = item.stair_manual_fields.filter(field => ['cd', 'da'].includes(field));
      item.stair_link_ab_cd = item.stair_custom_fields.length === 0;
      item.stair_link_bc_da = item.stair_custom_fields.length === 0;
    }

    const resolved = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, resolved);
    return { ...resolved, releasedLinks: [] };
  }

  /** Caption: satu pintu perubahan dimensi menjaga perilaku desktop dan mobile tetap identik. */
  function applyStairProfileEdit(item, field, value) {
    const code = String(field || '').replace(/^stair_/, '').toLowerCase();
    const measurementMethod = stairMeasurementMethod(item);
    if (!STAIR_STORED_FIELDS.includes(code)) return { ...resolveStairProfileDimensions(item), releasedLinks: [] };
    const current = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, current);
    const parsed = roundStairInput(value);
    if (measurementMethod === 'diagonal') {
      if (!STAIR_DIAGONAL_INPUT_FIELDS.includes(code)) return { ...current, releasedLinks: [] };
      item[`stair_${code}`] = parsed > 0 ? parsed : '';
      item.stair_manual_fields = STAIR_DIAGONAL_INPUT_FIELDS.filter(field => numberValue(item[`stair_${field}`]) > 0);
      item.stair_custom_fields = ['cd', 'da'];
      item.stair_link_ab_cd = false;
      item.stair_link_bc_da = false;
      const resolved = resolveStairProfileDimensions(item);
      persistResolvedStairProfile(item, resolved);
      return { ...resolved, releasedLinks: [] };
    }
    if (!STAIR_PROFILE_FIELDS.includes(code)) return { ...current, releasedLinks: [] };
    let manual = [...(current.manualFields || [])].filter(name => name !== code);
    const links = { ...current.links };
    const releasedLinks = [];

    // Caption: tinggi kanan T2 memakai solver bersama; pengendali terakhir merah dan hasil otomatis abu-abu.
    const usesUnevenSolver = current.customFields?.some(name => ['ch', 'dh'].includes(name)) || ['ch', 'dh'].includes(code);
    if (usesUnevenSolver) {
      const custom = new Set(current.customFields || []);
      if (STAIR_CUSTOM_FIELDS.includes(code)) custom.add(code);
      item.stair_custom_fields = [...custom];
      item[`stair_${code}`] = parsed > 0 ? parsed : '';
      if (parsed > 0) manual.push(code);
      if (code === 'dt') manual = manual.filter(name => !['bc', 'da'].includes(name));
      if (code === 'bc') manual = manual.filter(name => !['dt', 'da'].includes(name));
      if (code === 'da') manual = manual.filter(name => name !== 'dt');
      if (code === 'cd') manual = manual.filter(name => name !== 'dh');
      if (code === 'dh') manual = manual.filter(name => name !== 'cd');
      while (manual.length > 5) {
        const demoted = manual.find(name => name !== code);
        manual = manual.filter(name => name !== demoted);
      }
      item.stair_manual_fields = manual;
      if (custom.has('cd') || custom.has('dh')) item.stair_link_ab_cd = false;
      if (custom.has('da') || custom.has('ch') || custom.has('dh')) item.stair_link_bc_da = false;
      const resolved = resolveStairProfileDimensions(item);
      persistResolvedStairProfile(item, resolved);
      return { ...resolved, releasedLinks };
    }

    if ((code === 'cd' && links.abCd) || (code === 'da' && links.bcDa)) {
      return { ...current, releasedLinks };
    }

    if (['cd', 'da'].includes(code)) {
      item.stair_custom_fields = [...new Set([...(current.customFields || []), code])];
    }

    item[`stair_${code}`] = parsed > 0 ? parsed : '';
    if (parsed > 0) manual.push(code);

    // Caption: pengendali sudut terakhir menggantikan nilai sisi miring yang sebelumnya manual.
    if (links.abCd && links.bcDa) {
      if (code === 'dt') manual = manual.filter(name => !['bc', 'da', 'cd'].includes(name));
      if (code === 'bc') manual = manual.filter(name => !['dt', 'da', 'cd'].includes(name));
    } else {
      const preferredDemotion = {
        dt: ['da', 'bc'], da: ['dt'], bc: manual.includes('da') ? ['cd', 'dt'] : ['dt'],
        cd: ['bc'], ab: ['bc'], at: [],
      }[code] || [];
      preferredDemotion.forEach(name => {
        if (manual.length > 4 && name !== code) manual = manual.filter(fieldName => fieldName !== name);
      });
    }
    while (manual.length > 4) {
      const demoted = manual.find(name => name !== code);
      manual = manual.filter(name => name !== demoted);
    }

    const raw = rawStairProfileDimensions(item);
    if (!links.abCd && links.bcDa && ['ab', 'cd'].includes(code) && raw.dt > 0) {
      const delta = raw.ab - raw.cd;
      const linkStillPossible = Math.abs(delta) <= STAIR_PROFILE_TOLERANCE_CM
        || Math.abs(delta + (2 * raw.dt)) <= STAIR_PROFILE_TOLERANCE_CM;
      if (!linkStillPossible) {
        links.bcDa = false;
        releasedLinks.push('bc_da');
      }
    }
    if (links.abCd && !links.bcDa && ['bc', 'da'].includes(code)) {
      const counterpart = code === 'bc' ? raw.da : raw.bc;
      if (counterpart > 0 && Math.abs(parsed - counterpart) > STAIR_PROFILE_TOLERANCE_CM) {
        links.abCd = false;
        releasedLinks.push('ab_cd');
      }
    }

    item.stair_manual_fields = manual;
    item.stair_link_ab_cd = links.abCd;
    item.stair_link_bc_da = links.bcDa;
    const resolved = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, resolved);
    return { ...resolved, releasedLinks };
  }

  /** Caption: checkbox custom hanya mengubah ukuran yang ditampilkan dan tidak menyentuh item sebelum modal disimpan. */
  function applyStairProfileCustomField(item, field, enabled) {
    const code = String(field || '').replace(/^stair_/, '').toLowerCase();
    const current = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, current);
    if (!STAIR_CUSTOM_FIELDS.includes(code)) return { ...current, releasedLinks: [] };
    const custom = new Set(current.customFields || []);
    if (enabled) custom.add(code);
    else custom.delete(code);
    item.stair_custom_fields = [...custom];
    item.stair_manual_fields = (item.stair_manual_fields || []).filter(name => enabled || name !== code);

    if (!enabled) {
      if (code === 'ch' || code === 'dh') item[`stair_${code}`] = '';
    }
    // Caption: selama ada checkbox custom, AB–CD dan BC–DA sama-sama bebas; mode standar pulih saat semuanya dilepas.
    item.stair_link_ab_cd = custom.size === 0;
    item.stair_link_bc_da = custom.size === 0;
    const resolved = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, resolved);
    return { ...resolved, releasedLinks: [] };
  }

  /** Caption: satu record ringkas menyimpan seluruh instruksi tangga di kolom JSON khusus. */
  function stairDetailRecord(item, rowIndex = 0) {
    if (itemType(item) !== 'tangga') return null;
    const resolved = resolveStairProfileDimensions(item);
    const dimensions = Object.fromEntries(STAIR_STORED_FIELDS.map(field => [
      field,
      resolved.values[field] > 0 ? Number(resolved.values[field].toFixed(4)) : null,
    ]));
    return {
      row_index: Number(rowIndex) || 0,
      direction: String(item?.arah_tangga || item?.direction || 'kanan').toLowerCase() === 'kiri' ? 'kiri' : 'kanan',
      measurement_method: resolved.measurementMethod,
      dimensions,
      manual_fields: [...(resolved.manualFields || [])],
      custom_fields: [...(resolved.customFields || [])],
      links: {
        ab_cd: Boolean(resolved.links?.abCd),
        bc_da: Boolean(resolved.links?.bcDa),
      },
    };
  }

  /** Caption: semua baris tangga dikumpulkan dalam satu payload JSON yang mudah diaudit seperti checklist QC. */
  function stairDetailsPayload(items) {
    const rows = (Array.isArray(items) ? items : [])
      .map((item, index) => stairDetailRecord(item, index))
      .filter(Boolean);
    return { version: 2, rows };
  }

  function stairDetailsJson(items) {
    return JSON.stringify(stairDetailsPayload(items));
  }

  /** Caption: kolom JSON khusus menjadi cadangan otoritatif saat detail lama tidak lengkap di ukuran_items. */
  function hydrateStairDetails(items, payload) {
    const target = Array.isArray(items) ? items : [];
    let parsed = payload;
    if (typeof parsed === 'string') {
      try { parsed = JSON.parse(parsed || '{}'); } catch (error) { parsed = {}; }
    }
    const rows = Array.isArray(parsed?.rows) ? parsed.rows : [];
    rows.forEach((record, fallbackIndex) => {
      const index = Number.isInteger(Number(record?.row_index)) ? Number(record.row_index) : fallbackIndex;
      if (!target[index] || !record || typeof record !== 'object') return;
      const item = target[index];
      item.jenis = 'tangga';
      item.arah_tangga = record.direction === 'kiri' ? 'kiri' : 'kanan';
      item.stair_measurement_method = record.measurement_method === 'diagonal' ? 'diagonal' : 'dt';
      const dimensions = record.dimensions && typeof record.dimensions === 'object' ? record.dimensions : {};
      STAIR_STORED_FIELDS.forEach(field => {
        const value = numberValue(dimensions[field]);
        item[`stair_${field}`] = value > 0 ? value : '';
      });
      item.stair_manual_fields = Array.isArray(record.manual_fields)
        ? record.manual_fields.filter(field => STAIR_STORED_FIELDS.includes(field))
        : [];
      item.stair_custom_fields = Array.isArray(record.custom_fields)
        ? record.custom_fields.filter(field => STAIR_CUSTOM_FIELDS.includes(field))
        : [];
      item.stair_link_ab_cd = item.stair_custom_fields.length ? false : Boolean(record.links?.ab_cd ?? true);
      item.stair_link_bc_da = item.stair_custom_fields.length ? false : Boolean(record.links?.bc_da ?? true);
    });
    return target;
  }

  /** Caption: tombol link mengubah pasangan tanpa membuang geometri yang sudah valid. */
  function applyStairProfileLink(item, pair, enabled) {
    const current = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, current);
    const isAbCd = pair === 'ab_cd';
    if (isAbCd) item.stair_link_ab_cd = Boolean(enabled);
    else if (pair === 'bc_da') item.stair_link_bc_da = Boolean(enabled);
    else return { ...current, releasedLinks: [] };
    if (enabled) {
      const lockedField = isAbCd ? 'cd' : 'da';
      item.stair_manual_fields = (item.stair_manual_fields || []).filter(field => field !== lockedField);
      // Caption: saat AB=CD aktif, satu pengendali sudut saja boleh tetap merah karena kedua sisi pasti sama.
      if (isAbCd) {
        const slopeFields = ['bc', 'dt', 'da'];
        const retained = [...item.stair_manual_fields].reverse().find(field => slopeFields.includes(field));
        item.stair_manual_fields = item.stair_manual_fields.filter(field => !slopeFields.includes(field) || field === retained);
      } else if (item.stair_link_ab_cd) {
        const slopeFields = ['bc', 'dt'];
        const retained = [...item.stair_manual_fields].reverse().find(field => slopeFields.includes(field));
        item.stair_manual_fields = item.stair_manual_fields.filter(field => !slopeFields.includes(field) || field === retained);
      }
    }
    const resolved = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, resolved);
    return { ...resolved, releasedLinks: [] };
  }

  /** Caption: nama properti lama dipertahankan agar pemanggil sebelumnya tetap kompatibel. */
  function stairProfileDimensions(item) {
    const resolved = resolveStairProfileDimensions(item);
    return {
      abCm: resolved.values.ab,
      bcCm: resolved.values.bc,
      cdCm: resolved.values.cd,
      atCm: resolved.values.at,
      dtCm: resolved.values.dt,
      daCm: resolved.values.da,
      dhCm: resolved.values.dh,
      chCm: resolved.values.ch,
      acCm: resolved.values.ac,
      bdCm: resolved.values.bd,
      measurementMethod: resolved.measurementMethod,
      manualFields: resolved.manualFields,
      autoFields: resolved.autoFields,
      customFields: resolved.customFields,
    };
  }

  /** Caption: hitung titik A-B-C-D-T langsung dari ukuran terselesaikan agar skala selalu nyata. */
  function stairProfileMetrics(item) {
    const resolved = resolveStairProfileDimensions(item);
    const dimensions = stairProfileDimensions(item);
    const { abCm, bcCm, cdCm, atCm, dtCm, chCm } = dimensions;
    if (!resolved.valid) return { ...dimensions, ...resolved, valid: false };

    const cX = resolved.geometry?.cX ?? cdCm;
    const bcRunCm = dtCm + abCm - cX;
    const rawNamedPointsCm = {
      A: [dtCm, 0],
      B: [dtCm + abCm, 0],
      H: [cX, 0],
      C: [cX, chCm],
      D: [0, atCm],
    };
    const rawX = Object.values(rawNamedPointsCm).map(point => point[0]);
    const minX = Math.min(...rawX);
    const maxX = Math.max(...rawX);
    const namedPointsCm = Object.fromEntries(Object.entries(rawNamedPointsCm).map(([name, [x, y]]) => (
      [name, [x - minX, y]]
    )));
    const widthCm = maxX - minX;
    const tPointCm = [namedPointsCm.A[0], atCm];
    const hPointCm = namedPointsCm.H;

    return {
      ...dimensions,
      ...resolved,
      valid: true,
      bcRunCm,
      widthCm,
      heightCm: Math.max(atCm, chCm),
      namedPointsCm,
      tPointCm,
      hPointCm,
      pointsCm: ['A', 'B', 'C', 'D'].map(name => namedPointsCm[name]),
    };
  }

  /** Caption: ukuran harga tangga mengikuti sumber bahan tanpa mengubah titik geometri produksi. */
  function stairBillingMetrics(item, materialSource = 'perusahaan', resolvedProfile = null) {
    const profile = resolvedProfile?.valid !== undefined ? resolvedProfile : stairProfileMetrics(item);
    const source = String(materialSource || 'perusahaan').trim().toLowerCase();
    const customerMaterial = source === 'pelanggan'
      || (source === 'campuran' && String(item?.opsi || '').toLowerCase() === 'jasa');
    const widthCm = customerMaterial ? numberValue(profile.abCm) : numberValue(profile.widthCm);
    const heightCm = customerMaterial ? numberValue(profile.atCm) : numberValue(profile.heightCm);
    return {
      valid: Boolean(profile.valid && widthCm > 0 && heightCm > 0),
      mode: customerMaterial ? 'ab_at' : 'bounding_box',
      customerMaterial,
      widthCm,
      heightCm,
      areaM2: (widthCm * heightCm) / 10000,
      label: customerMaterial ? 'Penagihan AB × AT' : 'Kebutuhan Bahan',
      profile,
    };
  }

  /** Caption: ubah profil sentimeter menjadi titik millimeter dan cerminkan untuk arah naik kiri. */
  function stairProfilePoints(item, direction = 'kanan') {
    const profile = item?.valid !== undefined && item?.namedPointsCm ? item : stairProfileMetrics(item);
    if (!profile.valid) return [];
    const mirror = String(direction).toLowerCase() === 'kiri' || String(direction).toLowerCase() === 'left';
    return profile.pointsCm.map(([x, y]) => [
      (mirror ? profile.widthCm - x : x) * 10,
      y * 10,
    ]);
  }

  /** Menyamakan berbagai nama properti lama menjadi struktur vektor tunggal. */
  function normalizeItem(item, index) {
    const legacyWidthCm = numberValue(item?.panjang ?? item?.width_cm ?? item?.width);
    const legacyHeightCm = numberValue(item?.lebar ?? item?.tinggi ?? item?.height_cm ?? item?.height);
    const rawQty = item?.qty ?? item?.quantity ?? item?.jumlah;
    const qty = rawQty === undefined || rawQty === null || rawQty === ''
      ? 1
      : Math.max(0, Math.floor(numberValue(rawQty)));
    const type = itemType(item);
    const steps = Math.max(1, Math.min(200, Math.floor(numberValue(
      item?.jumlah_anak_tangga ?? item?.jumlah_step ?? item?.steps ?? 5
    )) || 5));
    const directionRaw = String(item?.arah_tangga ?? item?.arah ?? item?.direction ?? 'kanan').toLowerCase();
    const direction = directionRaw === 'kiri' || directionRaw === 'left' ? 'kiri' : 'kanan';
    const stairProfile = type === 'tangga' ? stairProfileMetrics(item) : null;
    const polygonProfile = type === 'polygon' ? polygonMetrics(item) : null;
    // Caption: Tangga dan Polygon memakai bounding box titik; data lama tetap memakai P x T.
    const widthCm = stairProfile?.valid
      ? stairProfile.widthCm
      : (polygonProfile?.valid ? polygonProfile.widthCm : legacyWidthCm);
    const heightCm = stairProfile?.valid
      ? stairProfile.heightCm
      : (polygonProfile?.valid ? polygonProfile.heightCm : legacyHeightCm);

    return {
      sourceIndex: index,
      type,
      widthCm,
      heightCm,
      widthMm: widthCm * 10,
      heightMm: heightCm * 10,
      qty,
      steps,
      direction,
      stairProfile,
      polygonProfile,
      geometryMode: polygonProfile?.valid ? 'polygon' : (stairProfile?.valid ? 'profil' : 'step'),
      profileInvalid: Boolean((stairProfile?.hasAny && !stairProfile?.valid) || (type === 'polygon' && !polygonProfile?.valid)),
      note: itemNote(item),
    };
  }

  /** Mengambil hanya baris yang dimensinya lengkap dan bisa dijadikan vektor. */
  function normalizeItems(items) {
    if (!Array.isArray(items)) return [];
    return items
      .map(normalizeItem)
      .filter(item => !item.profileInvalid && item.widthMm > 0 && item.heightMm > 0 && item.qty > 0);
  }

  /** Menghasilkan titik poligon tangga dalam koordinat layar (Y ke bawah). */
  function staircasePoints(widthMm, heightMm, steps, direction) {
    const width = Math.max(0, numberValue(widthMm));
    const height = Math.max(0, numberValue(heightMm));
    const count = Math.max(1, Math.min(200, Math.floor(numberValue(steps)) || 1));
    if (!width || !height) return [];

    const run = width / count;
    const rise = height / count;
    const points = [[0, height], [width, height], [width, 0]];

    for (let step = count - 1; step >= 0; step--) {
      points.push([step * run, height - ((step + 1) * rise)]);
      points.push([step * run, height - (step * rise)]);
    }

    // Titik terakhir sama dengan titik awal; DXF sudah memakai flag closed.
    const first = points[0];
    const last = points[points.length - 1];
    if (first[0] === last[0] && first[1] === last[1]) points.pop();

    if (String(direction).toLowerCase() === 'kiri' || String(direction).toLowerCase() === 'left') {
      return points.map(([x, y]) => [width - x, y]);
    }
    return points;
  }

  /** Mengekspansi qty agar satu pcs selalu menjadi satu entitas SVG. */
  function expandPieces(items) {
    const normalized = normalizeItems(items);
    const total = normalized.reduce((sum, item) => sum + item.qty, 0);
    if (total > MAX_PIECES) {
      throw new Error(`Jumlah bentuk terlalu banyak (${total}). Maksimal ${MAX_PIECES} bentuk per file.`);
    }

    const pieces = [];
    normalized.forEach(item => {
      for (let copyIndex = 0; copyIndex < item.qty; copyIndex++) {
        pieces.push({ ...item, copyIndex });
      }
    });
    return pieces;
  }

  /** Menata bentuk berjajar tanpa mengubah ukuran asli atau membuat bentuk saling tumpang tindih. */
  function layoutPieces(items, options = {}) {
    const pieces = expandPieces(items);
    if (!pieces.length) throw new Error('Belum ada ukuran lengkap yang dapat dibuat menjadi vektor.');

    const averageHeightMm = pieces.reduce((sum, piece) => sum + piece.heightMm, 0) / pieces.length;
    // Caption: gap yang sama dipakai horizontal dan vertikal, yaitu 1/6 tinggi rata-rata.
    const gap = Math.max(0, numberValue(options.gapMm ?? (averageHeightMm * LAYOUT_GAP_RATIO)));
    const margin = Math.max(0, numberValue(options.marginMm ?? DEFAULT_MARGIN_MM));
    const widest = Math.max(...pieces.map(piece => piece.widthMm));
    const targetRowWidth = Math.max(widest, numberValue(options.rowWidthMm ?? DEFAULT_ROW_WIDTH_MM));

    let cursorX = margin;
    let cursorY = margin;
    let rowHeight = 0;
    let contentRight = margin;

    const placements = pieces.map(piece => {
      if (cursorX > margin && cursorX + piece.widthMm > margin + targetRowWidth) {
        cursorX = margin;
        cursorY += rowHeight + gap;
        rowHeight = 0;
      }

      const placement = { ...piece, x: cursorX, y: cursorY };
      cursorX += piece.widthMm + gap;
      rowHeight = Math.max(rowHeight, piece.heightMm);
      contentRight = Math.max(contentRight, placement.x + piece.widthMm);
      return placement;
    });

    return {
      placements,
      pieceCount: placements.length,
      widthMm: contentRight + margin,
      heightMm: cursorY + rowHeight + margin,
      gapMm: gap,
      averageHeightMm,
      marginMm: margin,
    };
  }

  /**
   * Menata DXF sebagai kolom adaptif: satu bentuk mewakili satu baris ukuran.
   * Kolom baru dibuat jika tinggi bentuk + gap melewati 150% panjang terpanjang.
   * Qty tetap disimpan sebagai metadata label, sehingga operator tidak menerima geometri duplikat.
   */
  function layoutDxfItems(items, options = {}) {
    const normalizedItems = normalizeItems(items);
    if (!normalizedItems.length) throw new Error('Belum ada ukuran lengkap yang dapat dibuat menjadi vektor.');

    const margin = Math.max(0, numberValue(options.marginMm ?? DEFAULT_MARGIN_MM));
    const averageHeightMm = normalizedItems.reduce((sum, item) => sum + item.heightMm, 0) / normalizedItems.length;
    const gap = Math.max(0, numberValue(options.dxfItemGapMm ?? (averageHeightMm * LAYOUT_GAP_RATIO)));
    const longestWidthMm = Math.max(...normalizedItems.map(item => item.widthMm));
    const requestedColumnHeightRatio = numberValue(options.dxfMaxColumnHeightRatio ?? DXF_MAX_COLUMN_HEIGHT_RATIO);
    const maxColumnHeightRatio = requestedColumnHeightRatio > 0
      ? requestedColumnHeightRatio
      : DXF_MAX_COLUMN_HEIGHT_RATIO;
    const maxColumnHeightMm = longestWidthMm * maxColumnHeightRatio;

    let columnIndex = 0;
    let columnX = margin;
    let columnVisualHeightMm = 0;
    let columnContentRight = margin;
    let tallestColumnMm = 0;
    let contentRight = margin;

    const placements = normalizedItems.map(item => {
      let itemOffsetY = columnVisualHeightMm > 0 ? columnVisualHeightMm + gap : 0;
      let proposedColumnHeightMm = itemOffsetY + item.heightMm;

      // Caption: item yang memicu overflow pindah utuh; item tunggal yang tinggi tetap boleh berdiri sendiri.
      if (columnVisualHeightMm > 0 && proposedColumnHeightMm > maxColumnHeightMm) {
        columnIndex += 1;
        columnX = columnContentRight + gap;
        columnVisualHeightMm = 0;
        columnContentRight = columnX;
        itemOffsetY = 0;
        proposedColumnHeightMm = item.heightMm;
      }

      const quantityLabel = item.qty > 1 ? `${item.qty}X` : '';
      // Caption: qty berada di kanan; jarak dan tinggi teks mengikuti 1/8 tinggi ukuran ini.
      const proportionalQtySize = item.heightMm * ANNOTATION_HEIGHT_RATIO;
      const labelGap = Math.max(0, numberValue(options.dxfLabelGapMm ?? proportionalQtySize));
      const textHeight = Math.max(0.01, numberValue(options.dxfTextHeightMm ?? proportionalQtySize));
      const placementY = margin + itemOffsetY;
      const labelX = columnX + item.widthMm + labelGap;
      const labelYDown = placementY + (item.heightMm / 2);
      const estimatedLabelWidth = quantityLabel ? quantityLabel.length * textHeight * 0.85 : 0;
      const placement = {
        ...item,
        copyIndex: 0,
        x: columnX,
        y: placementY,
        columnIndex,
        quantityLabel,
        labelX,
        labelYDown,
        textHeightMm: textHeight,
      };

      // Caption: posisi kolom selanjutnya menghormati batas kanan kotak sekaligus label qty yang nyata.
      const placementContentRight = Math.max(
        columnX + item.widthMm,
        quantityLabel ? labelX + estimatedLabelWidth : columnX + item.widthMm,
      );
      columnContentRight = Math.max(columnContentRight, placementContentRight);
      contentRight = Math.max(contentRight, placementContentRight);
      columnVisualHeightMm = proposedColumnHeightMm;
      tallestColumnMm = Math.max(tallestColumnMm, columnVisualHeightMm);
      return placement;
    });

    return {
      placements,
      shapeCount: placements.length,
      pieceCount: normalizedItems.reduce((sum, item) => sum + item.qty, 0),
      widthMm: contentRight + margin,
      heightMm: tallestColumnMm + (margin * 2),
      gapMm: gap,
      averageHeightMm,
      marginMm: margin,
      longestWidthMm,
      maxColumnHeightRatio,
      maxColumnHeightMm,
      columnCount: columnIndex + 1,
    };
  }

  /** Mengubah satu placement menjadi titik global yang dipakai SVG dan DXF. */
  function placementPoints(placement) {
    let local = [[0, 0], [placement.widthMm, 0], [placement.widthMm, placement.heightMm], [0, placement.heightMm]];
    if (placement.type === 'tangga') {
      local = placement.geometryMode === 'profil'
        ? stairProfilePoints(placement.stairProfile, placement.direction)
        : staircasePoints(placement.widthMm, placement.heightMm, placement.steps, placement.direction);
    } else if (placement.type === 'polygon' && placement.polygonProfile?.valid) {
      local = placement.polygonProfile.pointsCm.map(([x, y]) => [x * 10, y * 10]);
    }
    return local.map(([x, y]) => [x + placement.x, y + placement.y]);
  }

  function xmlEscape(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&apos;');
  }

  function decimal(value) {
    return Number(value.toFixed(4)).toString();
  }

  /** Caption: sudut tulisan dinormalisasi ke -90..90 derajat agar sejajar garis tanpa pernah terbalik. */
  function readableTextAngle(from, to) {
    let angle = Math.atan2(to[1] - from[1], to[0] - from[0]) * (180 / Math.PI);
    if (angle > 90) angle -= 180;
    if (angle < -90) angle += 180;
    return angle;
  }

  /** Caption: bungkus kalimat berdasarkan batas karakter konservatif untuk font TrueType. */
  function wrapNoteText(note, maxCharsPerLine) {
    const maxChars = Math.max(1, Math.floor(numberValue(maxCharsPerLine)));
    const paragraphs = String(note || '').split('\n');
    const lines = [];

    paragraphs.forEach(paragraph => {
      const words = paragraph.trim().split(/\s+/).filter(Boolean);
      let current = '';
      words.forEach(rawWord => {
        let wordChars = Array.from(rawWord);
        while (wordChars.length > maxChars) {
          if (current) { lines.push(current); current = ''; }
          lines.push(wordChars.splice(0, maxChars).join(''));
        }
        const word = wordChars.join('');
        if (!word) return;
        const candidate = current ? `${current} ${word}` : word;
        if (Array.from(candidate).length <= maxChars) current = candidate;
        else {
          if (current) lines.push(current);
          current = word;
        }
      });
      if (current) lines.push(current);
    });
    return lines;
  }

  /** Caption: estimasi satu em per karakter sengaja konservatif agar teks tidak keluar kotak. */
  function estimateNoteTextWidth(text, textHeightMm) {
    return Array.from(String(text || '')).length * Math.max(0, numberValue(textHeightMm)) * 1.02;
  }

  /**
   * Caption: cari font terbesar yang masih muat; wrap didahulukan, lalu font diperkecil.
   * Catatan ekstrem baru dipotong sebagai pengaman terakhir dan ditandai dengan elipsis.
   */
  function fitNoteText(note, widthMm, heightMm, options = {}) {
    const clean = itemNote({ catatan: note });
    const width = Math.max(0, numberValue(widthMm));
    const height = Math.max(0, numberValue(heightMm));
    if (!clean || !width || !height) return null;

    const requestedPadding = Math.max(0, numberValue(options.notePaddingMm ?? DEFAULT_NOTE_PADDING_MM));
    const paddingMm = Math.min(requestedPadding, width * 0.2, height * 0.2);
    const innerWidthMm = Math.max(0.01, width - (paddingMm * 2));
    const innerHeightMm = Math.max(0.01, height - (paddingMm * 2));
    const requestedMax = Math.max(0.01, numberValue(options.noteTextHeightMm ?? DEFAULT_NOTE_TEXT_HEIGHT_MM));
    const maxHeight = Math.min(requestedMax, innerHeightMm, innerWidthMm / 1.02);
    const candidates = [];
    for (let value = maxHeight; value >= Math.min(1, maxHeight); value -= 0.5) candidates.push(value);
    [0.75, 0.5, 0.25, 0.1].forEach(value => {
      if (value <= maxHeight && !candidates.some(existing => Math.abs(existing - value) < 0.001)) candidates.push(value);
    });
    if (!candidates.length) candidates.push(maxHeight);
    candidates.sort((a, b) => b - a);

    for (const textHeightMm of candidates) {
      const maxChars = Math.max(1, Math.floor(innerWidthMm / (textHeightMm * 1.02)));
      const lines = wrapNoteText(clean, maxChars);
      const lineHeightMm = textHeightMm * 1.25;
      const blockHeightMm = textHeightMm + (Math.max(0, lines.length - 1) * lineHeightMm);
      if (lines.length && blockHeightMm <= innerHeightMm + 0.0001) {
        return { lines, textHeightMm, lineHeightMm, blockHeightMm, paddingMm, innerWidthMm, innerHeightMm, truncated: false };
      }
    }

    const textHeightMm = candidates[candidates.length - 1];
    const lineHeightMm = textHeightMm * 1.25;
    const maxChars = Math.max(1, Math.floor(innerWidthMm / (textHeightMm * 1.02)));
    const allLines = wrapNoteText(clean, maxChars);
    const maxLines = Math.max(1, Math.floor((innerHeightMm - textHeightMm) / lineHeightMm) + 1);
    const lines = allLines.slice(0, maxLines);
    if (allLines.length > lines.length && lines.length) {
      const chars = Array.from(lines[lines.length - 1]);
      lines[lines.length - 1] = maxChars === 1 ? '…' : chars.slice(0, maxChars - 1).join('') + '…';
    }
    return {
      lines,
      textHeightMm,
      lineHeightMm,
      blockHeightMm: textHeightMm + (Math.max(0, lines.length - 1) * lineHeightMm),
      paddingMm,
      innerWidthMm,
      innerHeightMm,
      truncated: allLines.length > lines.length,
    };
  }

  /** Caption: tangga memakai bidang aman setengah bawah agar catatan tidak keluar poligon. */
  function itemNoteRegion(placement) {
    if (placement.type !== 'tangga') {
      return { x: placement.x, y: placement.y, widthMm: placement.widthMm, heightMm: placement.heightMm };
    }
    const widthMm = placement.widthMm / 2;
    return {
      x: placement.direction === 'kiri' ? placement.x : placement.x + widthMm,
      y: placement.y + (placement.heightMm / 2),
      widthMm,
      heightMm: placement.heightMm / 2,
    };
  }

  /** Caption: hasil akhir memuat pusat tiap baris teks dalam koordinat layar (Y ke bawah). */
  function itemNoteLayout(placement, options = {}) {
    if (!placement?.note) return null;
    const region = itemNoteRegion(placement);
    // Caption: tinggi awal catatan mengikuti qty, yaitu 1/8 tinggi ukuran asal.
    const proportionalNoteHeight = placement.heightMm * ANNOTATION_HEIGHT_RATIO;
    const fitted = fitNoteText(placement.note, region.widthMm, region.heightMm, {
      ...options,
      noteTextHeightMm: options.noteTextHeightMm ?? proportionalNoteHeight,
    });
    if (!fitted) return null;
    const centerX = region.x + (region.widthMm / 2);
    const centerY = region.y + (region.heightMm / 2);
    const firstY = centerY - ((fitted.lines.length - 1) * fitted.lineHeightMm / 2);
    return {
      ...fitted,
      region,
      positions: fitted.lines.map((line, index) => ({ line, x: centerX, yDown: firstY + (index * fitted.lineHeightMm) })),
    };
  }

  /** Caption: estimasi metrik Arial per karakter untuk memusatkan TEXT DXF tanpa alignment khusus. */
  function estimateDxfNoteTextWidth(text, textHeightMm) {
    const height = Math.max(0, numberValue(textHeightMm));
    const emWidth = Array.from(String(text || '')).reduce((sum, character) => {
      if (/\s/.test(character)) return sum + 0.35;
      if (/[.,:;!|'`ijlI()\[\]]/.test(character)) return sum + 0.32;
      if (/[MW@%&]/.test(character)) return sum + 0.95;
      if (/[A-Z]/.test(character)) return sum + 0.72;
      if (/[0-9]/.test(character)) return sum + 0.6;
      if (/[a-z]/.test(character)) return sum + 0.55;
      return sum + 0.65;
    }, 0);
    return emWidth * height;
  }

  /** Caption: Arial Black sedikit lebih lebar dari Arial biasa, terutama pada angka dan huruf m. */
  function estimateDxfDimensionTextWidth(text, textHeightMm) {
    return estimateDxfNoteTextWidth(text, textHeightMm) * 1.16;
  }

  /**
   * Caption: gunakan titik kiri/baseline agar pembaca DXF lama tidak menganggap titik tengah
   * sebagai awal teks. Posisi dijepit ke bidang aman sehingga catatan tidak keluar bentuk.
   */
  function dxfNoteTextPlacement(position, noteLayout, layoutHeightMm) {
    const regionLeft = noteLayout.region.x + noteLayout.paddingMm;
    const regionRight = noteLayout.region.x + noteLayout.region.widthMm - noteLayout.paddingMm;
    const availableWidthMm = Math.max(0.01, regionRight - regionLeft);
    const estimatedWidthMm = Math.min(
      availableWidthMm,
      estimateDxfNoteTextWidth(position.line, noteLayout.textHeightMm),
    );
    const centeredLeft = position.x - (estimatedWidthMm / 2);
    const x = Math.min(
      Math.max(centeredLeft, regionLeft),
      regionRight - estimatedWidthMm,
    );
    const y = numberValue(layoutHeightMm) - position.yDown - (noteLayout.textHeightMm * 0.35);
    return { x, y, estimatedWidthMm };
  }

  /** Caption: format dimensi mengikuti angka input dan memakai sentimeter tanpa nol tambahan. */
  function dimensionCmLabel(valueCm) {
    return `${decimal(numberValue(valueCm))} cm`;
  }

  /**
   * Caption: dimensi ditempatkan di atas dan kiri bentuk, masih di dalam ruang gap 1/6.
   * Teks dibatasi agar anotasi tidak menyentuh bentuk di baris atau kolom sebelumnya.
   */
  function itemDimensionLayout(placement, layoutGapMm, options = {}) {
    const gapMm = Math.max(0.01, numberValue(layoutGapMm));
    const horizontalLabel = dimensionCmLabel(placement.widthCm);
    const verticalLabel = dimensionCmLabel(placement.heightCm);
    const automaticTextHeightMm = Math.max(0.5, Math.min(
      placement.heightMm * ANNOTATION_HEIGHT_RATIO,
      gapMm * DIMENSION_TEXT_GAP_RATIO,
      DEFAULT_DIMENSION_MAX_TEXT_HEIGHT_MM,
    ));
    const requestedTextHeightMm = numberValue(options.dimensionTextHeightMm ?? automaticTextHeightMm);
    const preliminaryTextHeightMm = Math.max(0.5, Math.min(
      requestedTextHeightMm || automaticTextHeightMm,
      gapMm * 0.3,
      placement.heightMm * 0.2,
    ));
    const horizontalUnitWidth = estimateDxfDimensionTextWidth(horizontalLabel, 1);
    const verticalUnitWidth = estimateDxfDimensionTextWidth(verticalLabel, 1);
    // Caption: sisakan padding teks dan sedikit garis di kedua sisi meski ukurannya sangat pendek.
    const fitAllowanceRatio = 1.9;
    const textHeightMm = Math.max(0.1, Math.min(
      preliminaryTextHeightMm,
      placement.widthMm / Math.max(0.01, horizontalUnitWidth + fitAllowanceRatio),
      placement.heightMm / Math.max(0.01, verticalUnitWidth + fitAllowanceRatio),
    ));
    const lineOffsetMm = gapMm * DIMENSION_LINE_OFFSET_RATIO;
    const tickSizeMm = Math.max(0.05, Math.min(textHeightMm * 0.6, gapMm * 0.12));
    const horizontalTextWidthMm = estimateDxfDimensionTextWidth(horizontalLabel, textHeightMm);
    const verticalTextWidthMm = estimateDxfDimensionTextWidth(verticalLabel, textHeightMm);
    // Caption: beberapa CAD merender Arial Black lebih lebar; garis memakai zona aman 40% lebih besar.
    const horizontalClearanceWidthMm = horizontalTextWidthMm * 1.4;
    const verticalClearanceWidthMm = verticalTextWidthMm * 1.4;
    const textPaddingMm = Math.max(0.05, textHeightMm * DIMENSION_TEXT_PADDING_RATIO);
    const arrowLengthMm = Math.max(0.1, textHeightMm * 0.9);
    const arrowHalfWidthMm = Math.max(0.05, textHeightMm * 0.32);
    const horizontalSideSpaceMm = (placement.widthMm - horizontalClearanceWidthMm - (textPaddingMm * 2)) / 2;
    const verticalSideSpaceMm = (placement.heightMm - verticalClearanceWidthMm - (textPaddingMm * 2)) / 2;
    const horizontalUsesArrows = horizontalSideSpaceMm >= arrowLengthMm * 1.35;
    const verticalUsesArrows = verticalSideSpaceMm >= arrowLengthMm * 1.35;
    const horizontal = {
      x1: placement.x,
      x2: placement.x + placement.widthMm,
      lineY: placement.y - lineOffsetMm,
      labelX: placement.x + (placement.widthMm / 2),
      labelYDown: placement.y - lineOffsetMm,
      label: horizontalLabel,
      textWidthMm: horizontalTextWidthMm,
      clearanceWidthMm: horizontalClearanceWidthMm,
      gapStart: placement.x + (placement.widthMm / 2) - (horizontalClearanceWidthMm / 2) - textPaddingMm,
      gapEnd: placement.x + (placement.widthMm / 2) + (horizontalClearanceWidthMm / 2) + textPaddingMm,
      usesArrows: horizontalUsesArrows,
    };
    const vertical = {
      lineX: placement.x - lineOffsetMm,
      y1: placement.y,
      y2: placement.y + placement.heightMm,
      labelX: placement.x - lineOffsetMm,
      labelYDown: placement.y + (placement.heightMm / 2),
      label: verticalLabel,
      textWidthMm: verticalTextWidthMm,
      clearanceWidthMm: verticalClearanceWidthMm,
      gapStart: placement.y + (placement.heightMm / 2) - (verticalClearanceWidthMm / 2) - textPaddingMm,
      gapEnd: placement.y + (placement.heightMm / 2) + (verticalClearanceWidthMm / 2) + textPaddingMm,
      usesArrows: verticalUsesArrows,
    };
    const halfTick = tickSizeMm / 2;
    const rawSegments = [
      // Caption: garis utama diputus tepat di area angka supaya ada spasi bersih di kedua sisi.
      [horizontal.x1, horizontal.lineY, horizontal.gapStart, horizontal.lineY],
      [horizontal.gapEnd, horizontal.lineY, horizontal.x2, horizontal.lineY],
      [horizontal.x1, placement.y, horizontal.x1, horizontal.lineY],
      [horizontal.x2, placement.y, horizontal.x2, horizontal.lineY],
      [vertical.lineX, vertical.y1, vertical.lineX, vertical.gapStart],
      [vertical.lineX, vertical.gapEnd, vertical.lineX, vertical.y2],
      [placement.x, vertical.y1, vertical.lineX, vertical.y1],
      [placement.x, vertical.y2, vertical.lineX, vertical.y2],
    ];

    if (horizontalUsesArrows) {
      rawSegments.push(
        [horizontal.x1, horizontal.lineY, horizontal.x1 + arrowLengthMm, horizontal.lineY - arrowHalfWidthMm],
        [horizontal.x1, horizontal.lineY, horizontal.x1 + arrowLengthMm, horizontal.lineY + arrowHalfWidthMm],
        [horizontal.x2, horizontal.lineY, horizontal.x2 - arrowLengthMm, horizontal.lineY - arrowHalfWidthMm],
        [horizontal.x2, horizontal.lineY, horizontal.x2 - arrowLengthMm, horizontal.lineY + arrowHalfWidthMm],
      );
    } else {
      rawSegments.push(
        [horizontal.x1 - halfTick, horizontal.lineY + halfTick, horizontal.x1 + halfTick, horizontal.lineY - halfTick],
        [horizontal.x2 - halfTick, horizontal.lineY + halfTick, horizontal.x2 + halfTick, horizontal.lineY - halfTick],
      );
    }

    if (verticalUsesArrows) {
      rawSegments.push(
        [vertical.lineX, vertical.y1, vertical.lineX - arrowHalfWidthMm, vertical.y1 + arrowLengthMm],
        [vertical.lineX, vertical.y1, vertical.lineX + arrowHalfWidthMm, vertical.y1 + arrowLengthMm],
        [vertical.lineX, vertical.y2, vertical.lineX - arrowHalfWidthMm, vertical.y2 - arrowLengthMm],
        [vertical.lineX, vertical.y2, vertical.lineX + arrowHalfWidthMm, vertical.y2 - arrowLengthMm],
      );
    } else {
      rawSegments.push(
        [vertical.lineX - halfTick, vertical.y1 + halfTick, vertical.lineX + halfTick, vertical.y1 - halfTick],
        [vertical.lineX - halfTick, vertical.y2 + halfTick, vertical.lineX + halfTick, vertical.y2 - halfTick],
      );
    }

    const segments = rawSegments
      .filter(([x1, y1, x2, y2]) => Math.hypot(x2 - x1, y2 - y1) > 0.0001)
      .map(([x1, y1, x2, y2]) => ({ x1, y1, x2, y2 }));

    return {
      placement,
      textHeightMm,
      tickSizeMm,
      textPaddingMm,
      arrowLengthMm,
      horizontal,
      vertical,
      segments,
      bounds: {
        minX: Math.min(vertical.lineX - Math.max(halfTick, arrowHalfWidthMm), vertical.labelX - (textHeightMm / 2)),
        minY: Math.min(horizontal.lineY - Math.max(halfTick, arrowHalfWidthMm), horizontal.labelYDown - (textHeightMm / 2)),
        maxX: Math.max(horizontal.x2 + halfTick, placement.x + placement.widthMm),
        maxY: Math.max(vertical.y2 + halfTick, placement.y + placement.heightMm),
      },
    };
  }

  /** Caption: perluas viewBox SVG agar dimensi pertama di atas/kiri tidak terpotong. */
  function drawingBounds(layout, dimensionLayouts) {
    const dimensions = Array.isArray(dimensionLayouts) ? dimensionLayouts : [];
    const minX = Math.min(0, ...dimensions.map(dimension => dimension.bounds.minX));
    const minY = Math.min(0, ...dimensions.map(dimension => dimension.bounds.minY));
    const maxX = Math.max(layout.widthMm, ...dimensions.map(dimension => dimension.bounds.maxX));
    const maxY = Math.max(layout.heightMm, ...dimensions.map(dimension => dimension.bounds.maxY));
    return { minX, minY, maxX, maxY, widthMm: maxX - minX, heightMm: maxY - minY };
  }

  /** Caption: tulis LINE anotasi biru ACI 5 dengan konversi koordinat layar ke sumbu-Y DXF. */
  function appendDxfLine(lines, segment, layoutHeightMm, layer = 'DIMENSI_CM') {
    lines.push(
      '0', 'LINE',
      '8', layer,
      '62', '5',
      '10', decimal(segment.x1),
      '20', decimal(layoutHeightMm - segment.y1),
      '30', '0',
      '11', decimal(segment.x2),
      '21', decimal(layoutHeightMm - segment.y2),
      '31', '0',
    );
  }

  /** Caption: urutan group-code TEXT mengikuti DXF R12 agar center dibaca sama oleh CAD lama. */
  function appendDxfText(lines, textEntity) {
    lines.push(
      '0', 'TEXT',
      '8', textEntity.layer,
      '62', String(textEntity.color ?? 1),
      '10', decimal(textEntity.x),
      '20', decimal(textEntity.y),
      '30', '0',
      '40', decimal(textEntity.textHeightMm),
      '1', String(textEntity.text || ''),
    );
    if (textEntity.rotation) lines.push('50', decimal(textEntity.rotation));
    lines.push('7', textEntity.style || DXF_NOTE_TEXT_STYLE);
    if (Number.isFinite(textEntity.alignX) && Number.isFinite(textEntity.alignY)) {
      // Caption: flags ditulis sebelum titik alignment kedua sesuai urutan resmi entitas TEXT R12.
      lines.push(
        '72', '1',
        '11', decimal(textEntity.alignX),
        '21', decimal(textEntity.alignY),
        '31', '0',
        '73', '2',
      );
    }
  }

  /** Membuat SVG skala nyata; catatan berada di grup anotasi terpisah dari garis potong. */
  function toSvg(items, metadata = {}, options = {}) {
    const layout = layoutPieces(items, options);
    const title = metadata.documentNumber || metadata.title || 'Ukuran Pesanan';
    const customer = metadata.customerName || '';
    // Caption: SVG per-pcs cukup memberi dimensi pada salinan pertama setiap baris agar tidak ramai.
    const dimensionLayouts = options.includeDimensions === false
      ? []
      : layout.placements
        .filter(piece => piece.copyIndex === 0)
        .map(piece => itemDimensionLayout(piece, layout.gapMm, options));
    const shapes = layout.placements.map((piece, index) => {
      const typeLabel = piece.type === 'tangga' ? 'Tangga' : (piece.type === 'polygon' ? 'Polygon' : 'Kotak');
      const label = `${typeLabel} item ${piece.sourceIndex + 1}, pcs ${piece.copyIndex + 1}`;
      if (piece.type === 'kotak') {
        return `  <rect id="shape-${index + 1}" x="${decimal(piece.x)}" y="${decimal(piece.y)}" width="${decimal(piece.widthMm)}" height="${decimal(piece.heightMm)}"><title>${xmlEscape(label)}</title></rect>`;
      }
      const path = placementPoints(piece).map(([x, y], pointIndex) => `${pointIndex ? 'L' : 'M'} ${decimal(x)} ${decimal(y)}`).join(' ') + ' Z';
      return `  <path id="shape-${index + 1}" d="${path}"><title>${xmlEscape(label)}</title></path>`;
    }).join('\n');
    const noteTexts = layout.placements.flatMap((piece, pieceIndex) => {
      const noteLayout = itemNoteLayout(piece, options);
      if (!noteLayout) return [];
      return noteLayout.positions.map((position, lineIndex) =>
        `    <text id="note-${pieceIndex + 1}-${lineIndex + 1}" x="${decimal(position.x)}" y="${decimal(position.yDown)}" text-anchor="middle" dominant-baseline="middle" font-family="Arial, sans-serif" font-size="${decimal(noteLayout.textHeightMm)}" font-weight="700">${xmlEscape(position.line)}</text>`
      );
    }).join('\n');
    const annotations = noteTexts
      ? `\n  <g id="item-notes" fill="#ff0000" stroke="none">\n${noteTexts}\n  </g>`
      : '';
    const dimensionLines = dimensionLayouts.flatMap((dimension, dimensionIndex) =>
      dimension.segments.map((segment, segmentIndex) =>
        `    <line id="dimension-line-${dimensionIndex + 1}-${segmentIndex + 1}" x1="${decimal(segment.x1)}" y1="${decimal(segment.y1)}" x2="${decimal(segment.x2)}" y2="${decimal(segment.y2)}"/>`
      )
    ).join('\n');
    const dimensionTexts = dimensionLayouts.flatMap((dimension, dimensionIndex) => [
      `    <text id="dimension-width-${dimensionIndex + 1}" x="${decimal(dimension.horizontal.labelX)}" y="${decimal(dimension.horizontal.labelYDown)}" text-anchor="middle" dominant-baseline="middle" font-family="Arial, sans-serif" font-size="${decimal(dimension.textHeightMm)}">${xmlEscape(dimension.horizontal.label)}</text>`,
      `    <text id="dimension-height-${dimensionIndex + 1}" x="${decimal(dimension.vertical.labelX)}" y="${decimal(dimension.vertical.labelYDown)}" text-anchor="middle" dominant-baseline="middle" transform="rotate(-90 ${decimal(dimension.vertical.labelX)} ${decimal(dimension.vertical.labelYDown)})" font-family="Arial, sans-serif" font-size="${decimal(dimension.textHeightMm)}">${xmlEscape(dimension.vertical.label)}</text>`,
    ]).join('\n');
    const dimensions = dimensionLayouts.length
      ? `\n  <g id="dimensions" aria-label="Dimensi dalam sentimeter">\n  <g id="dimension-lines" fill="none" stroke="#0000ff" stroke-width="0.25" vector-effect="non-scaling-stroke">\n${dimensionLines}\n  </g>\n  <g id="dimension-text" fill="#000000" stroke="none">\n${dimensionTexts}\n  </g>\n  </g>`
      : '';
    const bounds = drawingBounds(layout, dimensionLayouts);

    return `<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" width="${decimal(bounds.widthMm)}mm" height="${decimal(bounds.heightMm)}mm" viewBox="${decimal(bounds.minX)} ${decimal(bounds.minY)} ${decimal(bounds.widthMm)} ${decimal(bounds.heightMm)}">
  <title>${xmlEscape(title)}</title>
  <desc>${xmlEscape(`${layout.pieceCount} bentuk dalam millimeter${customer ? ` untuk ${customer}` : ''}`)}</desc>
  <g id="cut-shapes" fill="none" stroke="#000000" stroke-width="0.2" vector-effect="non-scaling-stroke">
${shapes}
  </g>${annotations}${dimensions}
</svg>
`;
  }

  /** Membuat DXF R12: satu POLYLINE per ukuran dan label qty pada layer JUMLAH. */
  function toDxf(items, metadata = {}, options = {}) {
    const layout = layoutDxfItems(items, options);
    const dimensionLayouts = options.includeDimensions === false
      ? []
      : layout.placements.map(piece => itemDimensionLayout(piece, layout.gapMm, options));
    const lines = [
      '0', 'SECTION', '2', 'HEADER',
      '9', '$ACADVER', '1', 'AC1009',
      '9', '$INSUNITS', '70', '4',
      '9', '$MEASUREMENT', '70', '1',
      '0', 'ENDSEC',
      '0', 'SECTION', '2', 'TABLES',
      '0', 'TABLE', '2', 'LAYER', '70', '7',
      '0', 'LAYER', '2', 'KOTAK', '70', '0', '62', '7', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'TANGGA', '70', '0', '62', '3', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'POLYGON', '70', '0', '62', '4', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'JUMLAH', '70', '0', '62', '1', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'CATATAN', '70', '0', '62', '1', '6', 'CONTINUOUS',
      // Caption: ACI 5 mengembalikan warna biru/cyan seperti file dimensi yang dipilih pengguna.
      '0', 'LAYER', '2', 'DIMENSI_CM', '70', '0', '62', '5', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'DIMENSI_TEXT_CM', '70', '0', '62', '7', '6', 'CONTINUOUS',
      '0', 'ENDTAB',
      '0', 'TABLE', '2', 'STYLE', '70', '2',
      // Caption: TrueType Arial Black mencegah label qty tampil sebagai font garis tunggal.
      '0', 'STYLE', '2', DXF_QTY_TEXT_STYLE, '70', '0', '40', '0', '41', '1', '50', '0', '71', '0', '42', decimal(layout.averageHeightMm * ANNOTATION_HEIGHT_RATIO), '3', DXF_QTY_FONT_FILE, '4', '',
      // Caption: catatan memakai Arial TrueType agar wrap tetap ringkas dan mudah dibaca.
      '0', 'STYLE', '2', DXF_NOTE_TEXT_STYLE, '70', '0', '40', '0', '41', '1', '50', '0', '71', '0', '42', decimal(layout.averageHeightMm * ANNOTATION_HEIGHT_RATIO), '3', DXF_NOTE_FONT_FILE, '4', '',
      '0', 'ENDTAB', '0', 'ENDSEC',
      '0', 'SECTION', '2', 'ENTITIES',
      '999', `Dokumen: ${String(metadata.documentNumber || metadata.title || 'Ukuran Pesanan')}`,
      '999', `Jumlah ukuran: ${layout.shapeCount}; total qty: ${layout.pieceCount}; satuan: millimeter`,
      '999', 'Dimensi: garis biru ACI 5 DIMENSI_CM; teks hitam Arial Black DIMENSI_TEXT_CM; satuan sentimeter',
    ];

    layout.placements.forEach((piece, pieceIndex) => {
      const layer = piece.type === 'tangga' ? 'TANGGA' : (piece.type === 'polygon' ? 'POLYGON' : 'KOTAK');
      lines.push('0', 'POLYLINE', '8', layer, '66', '1', '70', '1');
      placementPoints(piece).forEach(([x, yDown]) => {
        const y = layout.heightMm - yDown;
        lines.push('0', 'VERTEX', '8', layer, '10', decimal(x), '20', decimal(y), '30', '0');
      });
      lines.push('0', 'SEQEND', '8', layer);
      if (piece.quantityLabel) {
        const labelY = layout.heightMm - piece.labelYDown - (piece.textHeightMm * 0.35);
        lines.push(
          '0', 'TEXT',
          '8', 'JUMLAH',
          '62', '1',
          '7', DXF_QTY_TEXT_STYLE,
          '10', decimal(piece.labelX),
          '20', decimal(labelY),
          '30', '0',
          '40', decimal(piece.textHeightMm),
          '1', piece.quantityLabel,
        );
      }
      const noteLayout = itemNoteLayout(piece, options);
      noteLayout?.positions.forEach(position => {
        const notePosition = dxfNoteTextPlacement(position, noteLayout, layout.heightMm);
        lines.push(
          '0', 'TEXT',
          '8', 'CATATAN',
          '62', '1',
          '7', DXF_NOTE_TEXT_STYLE,
          '10', decimal(notePosition.x),
          '20', decimal(notePosition.y),
          '30', '0',
          '40', decimal(noteLayout.textHeightMm),
          '1', position.line,
        );
      });

      const dimension = dimensionLayouts[pieceIndex];
      if (dimension) {
        dimension.segments.forEach(segment => appendDxfLine(lines, segment, layout.heightMm));
        appendDxfText(lines, {
          layer: 'DIMENSI_TEXT_CM',
          color: 7,
          style: DXF_DIMENSION_TEXT_STYLE,
          x: dimension.horizontal.labelX - (dimension.horizontal.textWidthMm / 2),
          y: layout.heightMm - dimension.horizontal.labelYDown - (dimension.textHeightMm * 0.35),
          alignX: dimension.horizontal.labelX,
          alignY: layout.heightMm - dimension.horizontal.labelYDown,
          textHeightMm: dimension.textHeightMm,
          text: dimension.horizontal.label,
        });
        // Caption: teks tinggi diputar 90° dan digeser setengah panjang teks agar tetap terpusat.
        appendDxfText(lines, {
          layer: 'DIMENSI_TEXT_CM',
          color: 7,
          style: DXF_DIMENSION_TEXT_STYLE,
          // Caption: kompensasi baseline font putar menjaga pusat glyph tepat pada garis vertikal.
          x: dimension.vertical.labelX + (dimension.textHeightMm * 0.35),
          y: layout.heightMm - (dimension.vertical.labelYDown + (dimension.vertical.textWidthMm / 2)),
          alignX: dimension.vertical.labelX,
          alignY: layout.heightMm - dimension.vertical.labelYDown,
          textHeightMm: dimension.textHeightMm,
          rotation: 90,
          text: dimension.vertical.label,
        });
      }
    });

    lines.push('0', 'ENDSEC', '0', 'EOF');
    return lines.join('\r\n') + '\r\n';
  }

  /** Caption: titik parsial dipetakan dengan satu skala seragam tanpa mengubah rasio ukuran yang sudah diketahui. */
  function mapPartialStairPoints(points, direction) {
    const corners = ['A', 'B', 'C', 'D'].map(name => points[name]);
    const minX = Math.min(...corners.map(point => point[0]));
    const maxX = Math.max(...corners.map(point => point[0]));
    const minY = Math.min(...corners.map(point => point[1]));
    const maxY = Math.max(...corners.map(point => point[1]));
    const width = Math.max(maxX - minX, STAIR_PROFILE_TOLERANCE_CM);
    const height = Math.max(maxY - minY, STAIR_PROFILE_TOLERANCE_CM);
    const scale = Math.min(314 / width, 106 / height);
    const renderedWidth = width * scale;
    const renderedHeight = height * scale;
    const originX = 53 + ((314 - renderedWidth) / 2);
    const originY = 52 + ((106 - renderedHeight) / 2);
    const mirror = String(direction || '').toLowerCase() === 'kiri';
    return Object.fromEntries(Object.entries(points).map(([name, [x, y]]) => {
      const screenX = originX + ((x - minX) * scale);
      return [name, [mirror ? 420 - screenX : screenX, originY + ((y - minY) * scale)]];
    }));
  }

  /**
   * Caption: relaksasi jarak membuat dua atau lebih ukuran diagonal langsung terlihat berskala.
   * Titik yang belum cukup datanya mempertahankan proporsi panduan dan tidak menjadi geometri produksi.
   */
  function partialDiagonalStairPoints(raw) {
    const unitPoints = { A: [0.22, 0], B: [1, 0], C: [0.82, 0.55], D: [0, 0.55] };
    const fieldPairs = {
      ab: ['A', 'B'], bc: ['B', 'C'], cd: ['C', 'D'], da: ['D', 'A'],
      ac: ['A', 'C'], bd: ['B', 'D'],
    };
    const constraints = STAIR_DIAGONAL_INPUT_FIELDS
      .filter(field => raw[field] > 0)
      .map(field => ({ field, pair: fieldPairs[field], target: raw[field] }));
    if (constraints.length < 2) return null;

    const ratios = constraints.map(({ pair: [first, second], target }) => {
      const source = Math.hypot(
        unitPoints[second][0] - unitPoints[first][0],
        unitPoints[second][1] - unitPoints[first][1],
      );
      return target / source;
    }).sort((first, second) => first - second);
    const unitAb = Math.hypot(unitPoints.B[0] - unitPoints.A[0], unitPoints.B[1] - unitPoints.A[1]);
    const initialScale = raw.ab > 0
      ? raw.ab / unitAb
      : (ratios[Math.floor(ratios.length / 2)] || 100);
    const points = Object.fromEntries(Object.entries(unitPoints).map(([name, [x, y]]) => (
      [name, [
        (x - unitPoints.A[0]) * initialScale,
        (y - unitPoints.A[1]) * initialScale,
      ]]
    )));
    const pinned = new Set(['A']);
    if (raw.ab > 0) {
      points.A = [0, 0];
      points.B = [raw.ab, 0];
      pinned.add('B');
    }

    // Caption: proyeksi berulang mendekatkan setiap ruas ke angka meteran tanpa memaksakan data yang belum ada.
    for (let iteration = 0; iteration < 160; iteration += 1) {
      constraints.forEach(({ pair: [firstName, secondName], target }) => {
        if (pinned.has(firstName) && pinned.has(secondName)) return;
        const first = points[firstName];
        const second = points[secondName];
        const deltaX = second[0] - first[0];
        const deltaY = second[1] - first[1];
        const distance = Math.hypot(deltaX, deltaY) || 1;
        const correctionX = deltaX * ((distance - target) / distance);
        const correctionY = deltaY * ((distance - target) / distance);
        if (pinned.has(firstName)) {
          second[0] -= correctionX;
          second[1] -= correctionY;
        } else if (pinned.has(secondName)) {
          first[0] += correctionX;
          first[1] += correctionY;
        } else {
          first[0] += correctionX / 2;
          first[1] += correctionY / 2;
          second[0] -= correctionX / 2;
          second[1] -= correctionY / 2;
        }
      });
    }

    // Caption: AB dinormalkan mendatar dan kedua titik bawah dijaga pada sisi layar yang sama.
    const anchor = points.A;
    const abAngle = Math.atan2(points.B[1] - anchor[1], points.B[0] - anchor[0]);
    const cos = Math.cos(-abAngle);
    const sin = Math.sin(-abAngle);
    const aligned = Object.fromEntries(Object.entries(points).map(([name, [x, y]]) => {
      const translatedX = x - anchor[0];
      const translatedY = y - anchor[1];
      return [name, [
        (translatedX * cos) - (translatedY * sin),
        (translatedX * sin) + (translatedY * cos),
      ]];
    }));
    if (aligned.C[1] + aligned.D[1] < 0) {
      aligned.C[1] *= -1;
      aligned.D[1] *= -1;
    }
    aligned.H = [aligned.C[0], 0];
    aligned.T = [aligned.A[0], aligned.D[1]];
    return aligned;
  }

  /** Caption: metode DT memakai nilai yang ada dan sudut panduan 3-4-5 hanya untuk ruas yang belum diukur. */
  function partialDtStairPoints(profile) {
    if ((profile.manualFields || []).length < 2) return null;
    const values = profile.values || {};
    const known = (profile.manualFields || []).map(field => values[field]).filter(value => value > 0);
    const characteristic = known.reduce((sum, value) => sum + value, 0) / Math.max(known.length, 1);
    const ab = values.ab > 0 ? values.ab : (values.cd > 0 ? values.cd : characteristic * 2.4);
    let at = values.at > 0 ? values.at : 0;
    if (!(at > 0)) {
      const slopedSide = values.bc > 0 ? values.bc : values.da;
      at = slopedSide > 0 ? slopedSide * 0.8 : (values.dt > 0 ? values.dt * 1.5 : characteristic * 0.75);
    }
    let dt = values.dt > 0 ? values.dt : 0;
    if (!(dt > 0)) {
      const slopedSide = values.da > 0 ? values.da : values.bc;
      dt = slopedSide >= at
        ? Math.sqrt(Math.max(0, (slopedSide ** 2) - (at ** 2)))
        : at * 0.65;
    }
    const ch = values.ch > 0 ? values.ch : at;
    const verticalDelta = ch - at;
    let cX = Number.isFinite(profile.geometry?.cX) && profile.geometry.cX > 0
      ? profile.geometry.cX
      : 0;
    if (!(cX > 0) && values.cd > Math.abs(verticalDelta)) {
      cX = Math.sqrt(Math.max(0, (values.cd ** 2) - (verticalDelta ** 2)));
    }
    if (!(cX > 0) && values.bc >= ch) {
      cX = dt + ab - Math.sqrt(Math.max(0, (values.bc ** 2) - (ch ** 2)));
    }
    if (!(cX > 0)) cX = ab;
    return {
      A: [dt, 0], B: [dt + ab, 0], H: [cX, 0],
      C: [cX, ch], D: [0, at], T: [dt, at],
    };
  }

  /** Caption: preview parsial aktif setelah dua angka manual, tetapi hasilnya tidak pernah menandai profil valid. */
  function stairPartialPreviewPoints(item, profile = resolveStairProfileDimensions(item)) {
    const worldPoints = profile.measurementMethod === 'diagonal'
      ? partialDiagonalStairPoints(rawStairProfileDimensions(item))
      : partialDtStairPoints(profile);
    if (!worldPoints) return null;
    return mapPartialStairPoints(worldPoints, item?.arah_tangga || item?.direction || 'kanan');
  }

  /** Preview profil tangga A-B-H-C-D-T; garis cyan utama adalah bentuk yang masuk file vektor. */
  function stairPreviewSvg(item, options = {}) {
    const normalized = normalizeItem(item || {}, 0);
    const inputProfile = stairProfileMetrics(item || {});
    const diagonalMode = inputProfile.measurementMethod === 'diagonal';
    const editable = Boolean(options.editable);
    const inputHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.inputHandler || '')) ? String(options.inputHandler) : '';
    const directionLabel = normalized.direction === 'kiri' ? 'naik ke kiri' : 'naik ke kanan';
    if (!inputProfile.valid) {
      // Caption: setelah dua input, preview memakai skala sementara; satu/zero input tetap memakai panduan tetap.
      const mirror = normalized.direction === 'kiri';
      const mirrorX = x => normalized.direction === 'kiri' ? 420 - x : x;
      const customFields = new Set(inputProfile.customFields || stairCustomFields(item || {}));
      const manualFields = inputProfile.manualFields || [];
      const editableFields = diagonalMode
        ? STAIR_DIAGONAL_INPUT_FIELDS
        : [...STAIR_PRIMARY_FIELDS, ...STAIR_CUSTOM_EDIT_FIELDS.filter(field => customFields.has(field))];
      const partialReference = stairPartialPreviewPoints(item || {}, inputProfile);
      const partialScale = Boolean(partialReference);
      const reference = partialReference || {
        A: [mirrorX(122), 52], B: [mirrorX(366), 52], H: [mirrorX(324), 52],
        C: [mirrorX(324), 158], D: [mirrorX(52), 158], T: [mirrorX(122), 158],
      };
      const referencePath = ['A', 'B', 'C', 'D'].map((name, index) => `${index ? 'L' : 'M'} ${reference[name][0]} ${reference[name][1]}`).join(' ') + ' Z';
      const labels = {
        A: [reference.A[0] + (normalized.direction === 'kiri' ? 10 : -10), reference.A[1] - 8],
        B: [reference.B[0] + (normalized.direction === 'kiri' ? -10 : 10), reference.B[1] - 8],
        C: [reference.C[0] + (normalized.direction === 'kiri' ? -10 : 10), reference.C[1] + 16],
        D: [reference.D[0] + (normalized.direction === 'kiri' ? 8 : -8), reference.D[1] + 16],
      };
      // Caption: penanda T selalu tetap; tinggi kanan custom hanya menambahkan T2.
      const guideLabels = diagonalMode
        ? {}
        : customFields.has('ch')
        ? {
            T: [reference.T[0], reference.T[1] + 16],
            T2: [reference.H[0] + (mirror ? 18 : -18), reference.H[1] + ((reference.C[1] - reference.H[1]) * 0.68)],
          }
        : { T: [reference.T[0], reference.T[1] + 16] };
      const referenceValue = field => numberValue(inputProfile.values?.[field] ?? inputProfile[`${field}Cm`]);
      const referenceMeasure = (field, x, y, transform = '') => {
        const value = referenceValue(field);
        if (editable && inputHandler && editableFields.includes(field)) {
          const fieldLabel = stairFieldLabel(field);
          const sourceClass = manualFields.includes(field) || !(value > 0) ? 'is-manual' : 'is-auto';
          return `<foreignObject class="stair-inline-control ${sourceClass}" data-stair-inline-holder="${field}" x="${decimal(x - 34)}" y="${decimal(y - 10)}" width="68" height="20"${transform ? ` transform="${transform}"` : ''}><div xmlns="http://www.w3.org/1999/xhtml" class="stair-inline-editor"><span>${fieldLabel}</span><input data-stair-detail-field="${field}" data-mobile-stair-field="${field}" type="text" inputmode="decimal" value="${xmlEscape(stairInputDisplayValue(value))}" placeholder="cm" aria-label="Ukuran ${fieldLabel} dalam sentimeter" onfocus="this.select()" oninput="this.value=VectorDesign.stairInputValue(this.value)" onchange="${inputHandler}('${field}',this.value)"/></div></foreignObject>`;
        }
        if (!(value > 0)) return '';
        const valueClass = manualFields.includes(field) ? 'stair-value-manual' : 'stair-value-auto';
        return `<text class="stair-measure-label stair-measure-${field}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle"${transform ? ` transform="${transform}"` : ''}><tspan class="${valueClass}">${xmlEscape(`${stairDisplayValue(value)} cm`)}</tspan></text>`;
      };
      const referenceAngle = (from, to) => {
        let angle = Math.atan2(to[1] - from[1], to[0] - from[0]) * (180 / Math.PI);
        if (angle > 90) angle -= 180;
        if (angle < -90) angle += 180;
        return angle;
      };
      const bcMid = [(reference.B[0] + reference.C[0]) / 2, (reference.B[1] + reference.C[1]) / 2];
      const cdMid = [(reference.D[0] + reference.C[0]) / 2, (reference.D[1] + reference.C[1]) / 2];
      const daMid = [(reference.D[0] + reference.A[0]) / 2, (reference.D[1] + reference.A[1]) / 2];
      // Caption: input diagonal dipindah ke 30% dari A/B agar AC dan BD tidak bertumpuk di titik silang.
      const acInputPoint = [reference.A[0] + ((reference.C[0] - reference.A[0]) * 0.3), reference.A[1] + ((reference.C[1] - reference.A[1]) * 0.3)];
      const bdInputPoint = [reference.B[0] + ((reference.D[0] - reference.B[0]) * 0.3), reference.B[1] + ((reference.D[1] - reference.B[1]) * 0.3)];
      return `<svg class="stair-design-svg stair-design-reference" viewBox="0 0 420 190" role="img" aria-label="Panduan titik tangga ${directionLabel}">
        <text x="210" y="20" text-anchor="middle" class="stair-reference-title">${partialScale ? 'Preview skala sementara' : (diagonalMode ? 'Panduan diagonal silang' : 'Panduan titik')} • ${directionLabel}</text>
        <path class="${partialScale ? 'stair-profile-partial' : 'stair-reference-outline'}" data-preview-scale="${partialScale ? 'partial' : 'guide'}" d="${referencePath}" fill="rgba(56,189,248,.07)" stroke="currentColor" stroke-width="1.7" opacity="0.78"/>
        ${diagonalMode ? `<line class="stair-diagonal-guide stair-diagonal-ac" x1="${reference.A[0]}" y1="${reference.A[1]}" x2="${reference.C[0]}" y2="${reference.C[1]}"/><line class="stair-diagonal-guide stair-diagonal-bd" x1="${reference.B[0]}" y1="${reference.B[1]}" x2="${reference.D[0]}" y2="${reference.D[1]}"/>` : `<line x1="${reference.A[0]}" y1="${reference.A[1]}" x2="${reference.T[0]}" y2="${reference.T[1]}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5"/><line x1="${reference.H[0]}" y1="${reference.H[1]}" x2="${reference.C[0]}" y2="${reference.C[1]}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5"/>`}
        ${referenceMeasure('ab', (reference.A[0] + reference.B[0]) / 2, Math.min(reference.A[1], reference.B[1]) - 15)}
        ${diagonalMode ? '' : referenceMeasure('at', reference.T[0] + (mirror ? -10 : 10), (reference.A[1] + reference.T[1]) / 2, `rotate(-90 ${decimal(reference.T[0] + (mirror ? -10 : 10))} ${decimal((reference.A[1] + reference.T[1]) / 2)})`)}
        ${referenceMeasure('bc', bcMid[0] + (mirror ? -14 : 14), bcMid[1], `rotate(${decimal(referenceAngle(reference.B, reference.C))} ${decimal(bcMid[0] + (mirror ? -14 : 14))} ${decimal(bcMid[1])})`)}
        ${diagonalMode ? '' : referenceMeasure('dt', (reference.D[0] + reference.T[0]) / 2, reference.D[1] - 8)}
        ${customFields.has('cd') ? referenceMeasure('cd', cdMid[0], cdMid[1] + 16, `rotate(${decimal(referenceAngle(reference.D, reference.C))} ${decimal(cdMid[0])} ${decimal(cdMid[1] + 16)})`) : ''}
        ${customFields.has('da') ? referenceMeasure('da', daMid[0] + (mirror ? 14 : -14), daMid[1], `rotate(${decimal(referenceAngle(reference.D, reference.A))} ${decimal(daMid[0] + (mirror ? 14 : -14))} ${decimal(daMid[1])})`) : ''}
        ${diagonalMode ? `${referenceMeasure('ac', acInputPoint[0], acInputPoint[1], `rotate(${decimal(referenceAngle(reference.A, reference.C))} ${decimal(acInputPoint[0])} ${decimal(acInputPoint[1])})`)}${referenceMeasure('bd', bdInputPoint[0], bdInputPoint[1], `rotate(${decimal(referenceAngle(reference.B, reference.D))} ${decimal(bdInputPoint[0])} ${decimal(bdInputPoint[1])})`)}` : (customFields.has('ch') ? referenceMeasure('ch', reference.H[0] + (mirror ? 10 : -10), (reference.H[1] + reference.C[1]) / 2, `rotate(-90 ${decimal(reference.H[0] + (mirror ? 10 : -10))} ${decimal((reference.H[1] + reference.C[1]) / 2)})`) : '')}
        ${Object.entries(labels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${x}" y="${y}" text-anchor="middle" fill="#ef4444">${name}</text>`).join('')}
        ${Object.entries(guideLabels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle" fill="#ef4444">${name}</text>`).join('')}
      </svg>`;
    }
    const displayProfile = inputProfile;
    const mirror = normalized.direction === 'kiri';
    const drawLeft = 48;
    const drawTop = 52;
    const drawWidth = 324;
    const drawHeight = 108;
    // Caption: satu skala seragam menjaga kemiringan dan perbandingan panjang/tinggi tetap nyata.
    const scale = Math.min(drawWidth / displayProfile.widthCm, drawHeight / displayProfile.heightCm);
    const renderedWidth = displayProfile.widthCm * scale;
    const renderedHeight = displayProfile.heightCm * scale;
    const originX = drawLeft + ((drawWidth - renderedWidth) / 2);
    const originY = drawTop + ((drawHeight - renderedHeight) / 2);
    const mapPoint = ([x, y]) => [
      originX + ((mirror ? displayProfile.widthCm - x : x) * scale),
      originY + (y * scale),
    ];
    const named = Object.fromEntries(Object.entries(displayProfile.namedPointsCm).map(([name, point]) => [name, mapPoint(point)]));
    const pointT = mapPoint(displayProfile.tPointCm);
    const cutPoints = ['A', 'B', 'C', 'D'].map(name => named[name]);
    const cutPath = cutPoints.map(([x, y], index) => `${index ? 'L' : 'M'} ${decimal(x)} ${decimal(y)}`).join(' ') + ' Z';
    // Caption: bounding box penuh dipakai saat bahan disediakan perusahaan.
    const billingLeft = Math.min(...cutPoints.map(point => point[0]));
    const billingTop = Math.min(...cutPoints.map(point => point[1]));
    const billingRight = Math.max(...cutPoints.map(point => point[0]));
    const billingBottom = Math.max(...cutPoints.map(point => point[1]));
    const billing = stairBillingMetrics(item, options.materialSource, inputProfile);
    // Caption: bahan pelanggan memakai persegi AB×AT; bahan perusahaan memakai bounding box seluruh potongan.
    const billingRect = billing.customerMaterial
      ? {
          left: Math.min(named.A[0], named.B[0]),
          top: Math.min(named.A[1], pointT[1]),
          right: Math.max(named.A[0], named.B[0]),
          bottom: Math.max(named.A[1], pointT[1]),
        }
      : { left: billingLeft, top: billingTop, right: billingRight, bottom: billingBottom };
    const manualFields = inputProfile.manualFields || [];
    const customFields = new Set(inputProfile.customFields || stairCustomFields(item || {}));
    const editableFields = diagonalMode
      ? STAIR_DIAGONAL_INPUT_FIELDS
      : [...STAIR_PRIMARY_FIELDS, ...STAIR_CUSTOM_EDIT_FIELDS.filter(field => customFields.has(field))];
    // Caption: preview hanya menampilkan angka; kode ukuran tetap berada di form input.
    const valueMarkup = (value, field) => {
      const valueClass = manualFields.includes(field) ? 'stair-value-manual' : 'stair-value-auto';
      const valueText = value > 0 ? `${stairDisplayValue(value)} cm` : '?';
      return `<tspan class="${valueClass}">${xmlEscape(valueText)}</tspan>`;
    };
    const abLabel = valueMarkup(inputProfile.abCm, 'ab');
    const bcLabel = valueMarkup(inputProfile.bcCm, 'bc');
    const cdLabel = valueMarkup(inputProfile.cdCm, 'cd');
    const atLabel = valueMarkup(inputProfile.atCm, 'at');
    const dtLabel = valueMarkup(inputProfile.dtCm, 'dt');
    const daLabel = valueMarkup(inputProfile.daCm, 'da');
    const chLabel = valueMarkup(inputProfile.chCm, 'ch');
    const acLabel = valueMarkup(inputProfile.acCm, 'ac');
    const bdLabel = valueMarkup(inputProfile.bdCm, 'bd');
    const bcMid = [(named.B[0] + named.C[0]) / 2, (named.B[1] + named.C[1]) / 2];
    const cdMid = [(named.D[0] + named.C[0]) / 2, (named.D[1] + named.C[1]) / 2];
    const daMid = [(named.D[0] + named.A[0]) / 2, (named.D[1] + named.A[1]) / 2];
    const chMid = [(named.H[0] + named.C[0]) / 2, (named.H[1] + named.C[1]) / 2];
    // Caption: input diagonal memakai bagian dekat A/B sehingga dua kotak tidak menutupi titik silang.
    const acInputPoint = [named.A[0] + ((named.C[0] - named.A[0]) * 0.3), named.A[1] + ((named.C[1] - named.A[1]) * 0.3)];
    const bdInputPoint = [named.B[0] + ((named.D[0] - named.B[0]) * 0.3), named.B[1] + ((named.D[1] - named.B[1]) * 0.3)];
    const bcTextAngle = readableTextAngle(named.B, named.C);
    const cdTextAngle = readableTextAngle(named.D, named.C);
    const daTextAngle = readableTextAngle(named.D, named.A);
    const acTextAngle = readableTextAngle(named.A, named.C);
    const bdTextAngle = readableTextAngle(named.B, named.D);
    const topDimensionY = Math.max(28, Math.min(named.A[1], named.B[1]) - 16);
    const bottomDimensionY = Math.max(named.C[1], named.D[1]) + 16;
    // Caption: angka DT dirapatkan tepat di bawah ruas D-T agar tidak menyisakan ruang kosong besar.
    const dtDimensionY = bottomDimensionY + 4;
    // Caption: angka AT berada di sisi dalam bidang; posisinya ikut tercermin saat arah naik dibalik.
    const atDimensionX = pointT[0] + (mirror ? -10 : 10);
    // Caption: penanda tinggi berada di dalam bidang agar tidak bertabrakan dengan angka ukuran di luar garis.
    const pointLabels = {
      A: [named.A[0] + (mirror ? 12 : -12), named.A[1] - 7],
      B: [named.B[0] + (mirror ? -15 : 15), named.B[1] - 7],
      C: [named.C[0] + (mirror ? -13 : 13), named.C[1] + 13],
      D: [named.D[0] + (mirror ? 8 : -8), named.D[1] + 13],
    };
    const guideLabels = diagonalMode
      ? {}
      : customFields.has('ch')
      ? {
          T: [pointT[0], bottomDimensionY + 4],
          T2: [named.H[0] + (mirror ? 18 : -18), named.H[1] + ((named.C[1] - named.H[1]) * 0.68)],
        }
      : { T: [pointT[0], bottomDimensionY + 4] };
    // Caption: saat modal edit aktif, kotak angka menggantikan teks ukuran tepat di posisi garisnya.
    const measureMarkup = (field, label, x, y, transform = '') => {
      if (editable && inputHandler && editableFields.includes(field)) {
        const fieldLabel = stairFieldLabel(field);
        const sourceClass = manualFields.includes(field) ? 'is-manual' : 'is-auto';
        return `<foreignObject class="stair-inline-control ${sourceClass}" data-stair-inline-holder="${field}" x="${decimal(x - 34)}" y="${decimal(y - 10)}" width="68" height="20"${transform ? ` transform="${transform}"` : ''}><div xmlns="http://www.w3.org/1999/xhtml" class="stair-inline-editor"><span>${fieldLabel}</span><input data-stair-detail-field="${field}" data-mobile-stair-field="${field}" type="text" inputmode="decimal" value="${xmlEscape(stairInputDisplayValue(inputProfile[`${field}Cm`]))}" placeholder="cm" aria-label="Ukuran ${fieldLabel} dalam sentimeter" onfocus="this.select()" oninput="this.value=VectorDesign.stairInputValue(this.value)" onchange="${inputHandler}('${field}',this.value)"/></div></foreignObject>`;
      }
      return `<text class="stair-measure-label stair-measure-${field}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle"${transform ? ` transform="${transform}"` : ''}>${label}</text>`;
    };

    return `<svg class="stair-design-svg" viewBox="0 0 420 225" role="img" aria-label="Preview profil tangga ${directionLabel}">
      <text x="210" y="18" text-anchor="middle">${diagonalMode ? 'Profil diagonal silang' : 'Profil tangga'} • ${directionLabel}</text>
      <rect class="stair-billing-box" data-billing-mode="${billing.mode}" x="${decimal(billingRect.left)}" y="${decimal(billingRect.top)}" width="${decimal(billingRect.right - billingRect.left)}" height="${decimal(billingRect.bottom - billingRect.top)}" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="6 6" vector-effect="non-scaling-stroke"><title>${billing.label} ${stairDisplayValue(billing.widthCm)} cm × ${stairDisplayValue(billing.heightCm)} cm</title></rect>
      <path class="stair-profile-cut" d="${cutPath}" fill="rgba(56,189,248,.10)" stroke="currentColor" stroke-width="2.2" vector-effect="non-scaling-stroke"/>
      ${diagonalMode ? `<line class="stair-diagonal-guide stair-diagonal-ac" x1="${decimal(named.A[0])}" y1="${decimal(named.A[1])}" x2="${decimal(named.C[0])}" y2="${decimal(named.C[1])}"/><line class="stair-diagonal-guide stair-diagonal-bd" x1="${decimal(named.B[0])}" y1="${decimal(named.B[1])}" x2="${decimal(named.D[0])}" y2="${decimal(named.D[1])}"/>` : `<line class="stair-at-guide" x1="${decimal(named.A[0])}" y1="${decimal(named.A[1])}" x2="${decimal(pointT[0])}" y2="${decimal(pointT[1])}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5" vector-effect="non-scaling-stroke"/><line class="stair-ch-guide" x1="${decimal(named.H[0])}" y1="${decimal(named.H[1])}" x2="${decimal(named.C[0])}" y2="${decimal(named.C[1])}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5" vector-effect="non-scaling-stroke"/>`}
      ${measureMarkup('ab', abLabel, (named.A[0] + named.B[0]) / 2, topDimensionY)}
      ${customFields.has('cd') ? measureMarkup('cd', cdLabel, cdMid[0], cdMid[1] + 16, `rotate(${decimal(cdTextAngle)} ${decimal(cdMid[0])} ${decimal(cdMid[1] + 16)})`) : ''}
      ${diagonalMode ? '' : `${measureMarkup('dt', dtLabel, (named.D[0] + pointT[0]) / 2, dtDimensionY)}${measureMarkup('at', atLabel, atDimensionX, (named.A[1] + pointT[1]) / 2, `rotate(-90 ${decimal(atDimensionX)} ${decimal((named.A[1] + pointT[1]) / 2)})`)}`}
      ${measureMarkup('bc', bcLabel, bcMid[0] + (mirror ? -16 : 16), bcMid[1], `rotate(${decimal(bcTextAngle)} ${decimal(bcMid[0] + (mirror ? -16 : 16))} ${decimal(bcMid[1])})`)}
      ${customFields.has('da') ? measureMarkup('da', daLabel, daMid[0] + (mirror ? 16 : -16), daMid[1], `rotate(${decimal(daTextAngle)} ${decimal(daMid[0] + (mirror ? 16 : -16))} ${decimal(daMid[1])})`) : ''}
      ${diagonalMode ? `${measureMarkup('ac', acLabel, acInputPoint[0], acInputPoint[1], `rotate(${decimal(acTextAngle)} ${decimal(acInputPoint[0])} ${decimal(acInputPoint[1])})`)}${measureMarkup('bd', bdLabel, bdInputPoint[0], bdInputPoint[1], `rotate(${decimal(bdTextAngle)} ${decimal(bdInputPoint[0])} ${decimal(bdInputPoint[1])})`)}` : (customFields.has('ch') ? measureMarkup('ch', chLabel, chMid[0] + (mirror ? -10 : 10), chMid[1], `rotate(-90 ${decimal(chMid[0] + (mirror ? -10 : 10))} ${decimal(chMid[1])})`) : '')}
      ${Object.entries(pointLabels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle" font-weight="700" fill="#ef4444">${name}</text>`).join('')}
      ${Object.entries(guideLabels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle" font-weight="700" fill="#ef4444">${name}</text>`).join('')}
    </svg>`;
  }

  /** Caption: kanvas lebar memakai ruang desktop, sedangkan mode ringkas menjaga kontrol tetap mudah disentuh di mobile/cetak. */
  function polygonPreviewLayout(item, options = {}) {
    const metrics = polygonMetrics(item);
    const rawPoints = metrics.rawPointsCm.length ? metrics.rawPointsCm : defaultPolygonPoints();
    const xValues = rawPoints.map(point => point[0]);
    const yValues = rawPoints.map(point => point[1]);
    const minX = Math.min(...xValues);
    const minY = Math.min(...yValues);
    const maxX = Math.max(...xValues);
    const maxY = Math.max(...yValues);
    const widthCm = Math.max(maxX - minX, 1);
    const heightCm = Math.max(maxY - minY, 1);
    const referencePoints = String(item?.polygon_measurement_mode || '').toLowerCase() === 'photo-diagonal'
      ? ensurePolygonPhotoReferencePoints(item, rawPoints)
      : [];
    const photoWorldCornersCm = polygonPhotoDestinationCorners(referencePoints, rawPoints);
    const fitPoints = photoWorldCornersCm.length === 4 ? [...rawPoints, ...photoWorldCornersCm] : rawPoints;
    const fitMinX = Math.min(...fitPoints.map(point => point[0]));
    const fitMinY = Math.min(...fitPoints.map(point => point[1]));
    const fitMaxX = Math.max(...fitPoints.map(point => point[0]));
    const fitMaxY = Math.max(...fitPoints.map(point => point[1]));
    const fitWidthCm = Math.max(fitMaxX - fitMinX, 1);
    const fitHeightCm = Math.max(fitMaxY - fitMinY, 1);
    const wide = options.layout === 'wide';
    const editable = Boolean(options.editable);
    const viewWidth = wide ? 1040 : 520;
    const viewHeight = wide ? 560 : 310;
    const drawLeft = wide ? 72 : 70;
    const drawTop = wide ? (editable ? 36 : 58) : (editable ? 38 : 62);
    const drawWidth = wide ? 896 : 380;
    const drawHeight = wide ? (editable ? 488 : 430) : (editable ? 230 : 196);
    const scale = Math.min(drawWidth / fitWidthCm, drawHeight / fitHeightCm);
    const renderedWidth = fitWidthCm * scale;
    const renderedHeight = fitHeightCm * scale;
    const fitOriginX = drawLeft + ((drawWidth - renderedWidth) / 2);
    const fitOriginY = drawTop + ((drawHeight - renderedHeight) / 2);
    const mapPoint = ([x, y]) => [fitOriginX + ((x - fitMinX) * scale), fitOriginY + ((y - fitMinY) * scale)];
    const screenPoints = rawPoints.map(mapPoint);
    const photoScreenCorners = photoWorldCornersCm.map(mapPoint);
    const originX = fitOriginX + ((minX - fitMinX) * scale);
    const originY = fitOriginY + ((minY - fitMinY) * scale);
    return {
      ...metrics,
      rawPointsCm: rawPoints,
      screenPoints,
      minX,
      minY,
      maxX,
      maxY,
      widthCm,
      heightCm,
      fitMinX,
      fitMinY,
      fitMaxX,
      fitMaxY,
      fitWidthCm,
      fitHeightCm,
      photoWorldCornersCm,
      photoScreenCorners,
      scale,
      originX,
      originY,
      viewWidth,
      viewHeight,
      wide,
    };
  }

  /** Caption: ear clipping membagi bentuk cekung menjadi segitiga tanpa membuat tekstur keluar dari jalur potong. */
  function polygonTextureTriangles(points) {
    const source = Array.isArray(points) ? points : [];
    if (source.length < 3) return [];
    const orientation = polygonSignedArea(source) >= 0 ? 1 : -1;
    const remaining = source.map((_, index) => index);
    const triangles = [];
    const cross = (a, b, c) => ((b[0] - a[0]) * (c[1] - a[1])) - ((b[1] - a[1]) * (c[0] - a[0]));
    const inside = (point, a, b, c) => {
      const first = cross(a, b, point) * orientation;
      const second = cross(b, c, point) * orientation;
      const third = cross(c, a, point) * orientation;
      return first >= -1e-9 && second >= -1e-9 && third >= -1e-9;
    };
    let guard = source.length * source.length;
    while (remaining.length > 3 && guard > 0) {
      guard -= 1;
      let clipped = false;
      for (let cursor = 0; cursor < remaining.length; cursor += 1) {
        const previous = remaining[(cursor - 1 + remaining.length) % remaining.length];
        const current = remaining[cursor];
        const next = remaining[(cursor + 1) % remaining.length];
        if ((cross(source[previous], source[current], source[next]) * orientation) <= 1e-10) continue;
        const containsPoint = remaining.some(index => (
          index !== previous && index !== current && index !== next
          && inside(source[index], source[previous], source[current], source[next])
        ));
        if (containsPoint) continue;
        triangles.push([previous, current, next]);
        remaining.splice(cursor, 1);
        clipped = true;
        break;
      }
      if (!clipped) break;
    }
    if (remaining.length === 3) triangles.push([...remaining]);
    return triangles;
  }

  /** Caption: matriks affine memetakan satu potongan foto ke tiga titik tujuan secara deterministik. */
  function polygonTriangleAffineMatrix(source, destination) {
    if (!Array.isArray(source) || !Array.isArray(destination) || source.length !== 3 || destination.length !== 3) return null;
    const [[x0, y0], [x1, y1], [x2, y2]] = source;
    const denominator = (x0 * (y1 - y2)) + (x1 * (y2 - y0)) + (x2 * (y0 - y1));
    if (Math.abs(denominator) <= 1e-12) return null;
    const coefficient = values => ({
      x: ((values[0] * (y1 - y2)) + (values[1] * (y2 - y0)) + (values[2] * (y0 - y1))) / denominator,
      y: ((values[0] * (x2 - x1)) + (values[1] * (x0 - x2)) + (values[2] * (x1 - x0))) / denominator,
      offset: ((values[0] * ((x1 * y2) - (x2 * y1))) + (values[1] * ((x2 * y0) - (x0 * y2))) + (values[2] * ((x0 * y1) - (x1 * y0)))) / denominator,
    });
    const horizontal = coefficient(destination.map(point => point[0]));
    const vertical = coefficient(destination.map(point => point[1]));
    return [horizontal.x, vertical.x, horizontal.y, vertical.y, horizontal.offset, vertical.offset];
  }

  /** Caption: eliminasi Gauss menyelesaikan delapan koefisien homografi tanpa dependency browser tambahan. */
  function polygonProjectiveMatrix(source, destination) {
    if (!Array.isArray(source) || !Array.isArray(destination) || source.length !== 4 || destination.length !== 4) return null;
    const rows = [];
    for (let index = 0; index < 4; index += 1) {
      const [x, y] = source[index];
      const [targetX, targetY] = destination[index];
      if (![x, y, targetX, targetY].every(Number.isFinite)) return null;
      rows.push([x, y, 1, 0, 0, 0, -x * targetX, -y * targetX, targetX]);
      rows.push([0, 0, 0, x, y, 1, -x * targetY, -y * targetY, targetY]);
    }
    for (let column = 0; column < 8; column += 1) {
      let pivot = column;
      for (let row = column + 1; row < 8; row += 1) {
        if (Math.abs(rows[row][column]) > Math.abs(rows[pivot][column])) pivot = row;
      }
      if (Math.abs(rows[pivot][column]) <= 1e-12) return null;
      if (pivot !== column) [rows[pivot], rows[column]] = [rows[column], rows[pivot]];
      const divisor = rows[column][column];
      for (let entry = column; entry <= 8; entry += 1) rows[column][entry] /= divisor;
      for (let row = 0; row < 8; row += 1) {
        if (row === column) continue;
        const factor = rows[row][column];
        for (let entry = column; entry <= 8; entry += 1) rows[row][entry] -= factor * rows[column][entry];
      }
    }
    const solved = rows.map(row => row[8]);
    return [...solved, 1];
  }

  /** Caption: normal equation mencari perspektif umum saat jumlah titik foto lebih dari empat. */
  function polygonProjectiveFitMatrix(source, destination) {
    if (!Array.isArray(source) || !Array.isArray(destination) || source.length !== destination.length || source.length < 4) return null;
    if (source.length === 4) return polygonProjectiveMatrix(source, destination);
    const normal = Array.from({ length: 8 }, () => Array(9).fill(0));
    const addEquation = (coefficients, target) => {
      for (let row = 0; row < 8; row += 1) {
        normal[row][8] += coefficients[row] * target;
        for (let column = 0; column < 8; column += 1) normal[row][column] += coefficients[row] * coefficients[column];
      }
    };
    for (let index = 0; index < source.length; index += 1) {
      const [x, y] = source[index];
      const [targetX, targetY] = destination[index];
      if (![x, y, targetX, targetY].every(Number.isFinite)) return null;
      addEquation([x, y, 1, 0, 0, 0, -x * targetX, -y * targetX], targetX);
      addEquation([0, 0, 0, x, y, 1, -x * targetY, -y * targetY], targetY);
    }
    for (let column = 0; column < 8; column += 1) {
      let pivot = column;
      for (let row = column + 1; row < 8; row += 1) {
        if (Math.abs(normal[row][column]) > Math.abs(normal[pivot][column])) pivot = row;
      }
      if (Math.abs(normal[pivot][column]) <= 1e-12) return null;
      if (pivot !== column) [normal[pivot], normal[column]] = [normal[column], normal[pivot]];
      const divisor = normal[column][column];
      for (let entry = column; entry <= 8; entry += 1) normal[column][entry] /= divisor;
      for (let row = 0; row < 8; row += 1) {
        if (row === column) continue;
        const factor = normal[row][column];
        for (let entry = column; entry <= 8; entry += 1) normal[row][entry] -= factor * normal[column][entry];
      }
    }
    return [...normal.map(row => row[8]), 1];
  }

  /** Caption: proyeksi titik dipakai tes dan diagnostik untuk membuktikan setiap sudut tiba di koordinat tujuan. */
  function polygonMapProjectivePoint(matrix, point) {
    if (!Array.isArray(matrix) || matrix.length !== 9 || !Array.isArray(point)) return null;
    const denominator = (matrix[6] * point[0]) + (matrix[7] * point[1]) + matrix[8];
    if (Math.abs(denominator) <= 1e-12) return null;
    return [
      ((matrix[0] * point[0]) + (matrix[1] * point[1]) + matrix[2]) / denominator,
      ((matrix[3] * point[0]) + (matrix[4] * point[1]) + matrix[5]) / denominator,
    ];
  }

  /** Caption: sudut foto penuh diproyeksikan untuk memberi ruang kanvas pada konteks di luar garis potong. */
  function polygonPhotoDestinationCorners(referencePoints, destinationPoints) {
    if (!Array.isArray(referencePoints) || !Array.isArray(destinationPoints)
      || referencePoints.length !== destinationPoints.length || referencePoints.length < 3) return [];
    const source = referencePoints.map(point => [numberValue(point?.[0]), numberValue(point?.[1])]);
    const destination = destinationPoints.map(point => [numberValue(point?.[0]), numberValue(point?.[1])]);
    const corners = [[0,0],[1,0],[1,1],[0,1]];
    let mapped = [];
    if (source.length === 3) {
      const affine = polygonTriangleAffineMatrix(source, destination);
      if (!affine) return [];
      mapped = corners.map(([x,y]) => [
        (affine[0] * x) + (affine[2] * y) + affine[4],
        (affine[1] * x) + (affine[3] * y) + affine[5],
      ]);
    } else {
      const projective = polygonProjectiveFitMatrix(source, destination);
      if (!projective) return [];
      mapped = corners.map(point => polygonMapProjectivePoint(projective, point));
    }
    return mapped.length === 4 && mapped.every(point => Array.isArray(point) && point.every(Number.isFinite)) ? mapped : [];
  }

  /** Caption: triangulasi Delaunay menutup seluruh bidang foto agar titik tambahan tetap mengoreksi tekstur tanpa crop. */
  function polygonDelaunayTriangles(points) {
    const source = Array.isArray(points) ? points.map(point => [numberValue(point?.[0]), numberValue(point?.[1])]) : [];
    if (source.length < 3 || source.some(point => !point.every(Number.isFinite))) return [];
    const xs = source.map(point => point[0]);
    const ys = source.map(point => point[1]);
    const minX = Math.min(...xs);
    const maxX = Math.max(...xs);
    const minY = Math.min(...ys);
    const maxY = Math.max(...ys);
    const span = Math.max(maxX - minX, maxY - minY, 1);
    const centerX = (minX + maxX) / 2;
    const centerY = (minY + maxY) / 2;
    const extended = [
      ...source,
      [centerX - (24 * span), centerY - (2 * span)],
      [centerX, centerY + (24 * span)],
      [centerX + (24 * span), centerY - (2 * span)],
    ];
    const pointCount = source.length;
    let triangles = [[pointCount, pointCount + 1, pointCount + 2]];
    const circumcircle = triangle => {
      const [a,b,c] = triangle.map(index => extended[index]);
      const divisor = 2 * ((a[0] * (b[1] - c[1])) + (b[0] * (c[1] - a[1])) + (c[0] * (a[1] - b[1])));
      if (Math.abs(divisor) <= 1e-10) return null;
      const a2 = (a[0] * a[0]) + (a[1] * a[1]);
      const b2 = (b[0] * b[0]) + (b[1] * b[1]);
      const c2 = (c[0] * c[0]) + (c[1] * c[1]);
      const x = ((a2 * (b[1] - c[1])) + (b2 * (c[1] - a[1])) + (c2 * (a[1] - b[1]))) / divisor;
      const y = ((a2 * (c[0] - b[0])) + (b2 * (a[0] - c[0])) + (c2 * (b[0] - a[0]))) / divisor;
      return { x, y, radiusSquared: ((x - a[0]) ** 2) + ((y - a[1]) ** 2) };
    };
    for (let pointIndex = 0; pointIndex < pointCount; pointIndex += 1) {
      const point = extended[pointIndex];
      const bad = [];
      triangles.forEach((triangle,index) => {
        const circle = circumcircle(triangle);
        if (!circle) return;
        const distanceSquared = ((point[0] - circle.x) ** 2) + ((point[1] - circle.y) ** 2);
        if (distanceSquared <= circle.radiusSquared + 1e-7) bad.push(index);
      });
      const boundary = new Map();
      bad.forEach(index => {
        const triangle = triangles[index];
        [[triangle[0],triangle[1]],[triangle[1],triangle[2]],[triangle[2],triangle[0]]].forEach(edge => {
          const key = edge[0] < edge[1] ? `${edge[0]}:${edge[1]}` : `${edge[1]}:${edge[0]}`;
          const current = boundary.get(key);
          boundary.set(key, current ? { edge: current.edge, count: current.count + 1 } : { edge, count: 1 });
        });
      });
      const badSet = new Set(bad);
      triangles = triangles.filter((_,index) => !badSet.has(index));
      boundary.forEach(({ edge, count }) => {
        if (count !== 1) return;
        const area = polygonSignedArea([extended[edge[0]], extended[edge[1]], point]);
        if (Math.abs(area) > 1e-9) triangles.push([edge[0], edge[1], pointIndex]);
      });
    }
    return triangles.filter(triangle => triangle.every(index => index < pointCount));
  }

  /** Caption: offset tepi paralel memberi overlap antialias yang merata tanpa mengubah matriks tekstur. */
  function polygonExpandedClip(points, padding = .8) {
    const source = Array.isArray(points) ? points : [];
    if (source.length < 3) return source.map(point => [...point]);
    const orientation = polygonSignedArea(source) >= 0 ? 1 : -1;
    const outwardNormal = (first, second) => {
      const deltaX = second[0] - first[0];
      const deltaY = second[1] - first[1];
      const length = Math.hypot(deltaX, deltaY) || 1;
      return orientation > 0 ? [deltaY / length, -deltaX / length] : [-deltaY / length, deltaX / length];
    };
    return source.map((point, index) => {
      const previous = source[(index - 1 + source.length) % source.length];
      const next = source[(index + 1) % source.length];
      const previousNormal = outwardNormal(previous, point);
      const nextNormal = outwardNormal(point, next);
      const bisectorX = previousNormal[0] + nextNormal[0];
      const bisectorY = previousNormal[1] + nextNormal[1];
      const bisectorLength = Math.hypot(bisectorX, bisectorY) || 1;
      const unitX = bisectorX / bisectorLength;
      const unitY = bisectorY / bisectorLength;
      const projection = Math.max(.15, Math.abs((unitX * nextNormal[0]) + (unitY * nextNormal[1])));
      const distance = padding / projection;
      return [point[0] + (unitX * distance), point[1] + (unitY * distance)];
    });
  }

  /** Caption: URL gambar SVG dibatasi pada alamat web dan path aplikasi agar atribut href tidak menerima skema asing. */
  function polygonReferenceImageUrl(item) {
    const value = String(item?.perspective_reference_url || '').trim();
    if (/^https?:\/\//i.test(value) || /^\/(?!\/)/.test(value) || /^[A-Za-z0-9_.][A-Za-z0-9_./?=&%#-]*$/.test(value)) return value;
    return '';
  }

  let polygonReferenceSequence = 0;

  /** Caption: homografi empat titik membawa seluruh foto, bukan hanya isi garis potong, ke bidang produksi. */
  function polygonProjectiveReferenceSvg(imageUrl, referencePoints, layout, textureSize = 1024) {
    if (referencePoints.length !== 4 || layout.screenPoints.length !== 4) return '';
    const source = referencePoints.map(point => [point[0] * textureSize, point[1] * textureSize]);
    const matrix = polygonProjectiveMatrix(source, layout.screenPoints);
    if (!matrix) return '';
    const matrix3d = [
      matrix[0], matrix[3], 0, matrix[6],
      matrix[1], matrix[4], 0, matrix[7],
      0, 0, 1, 0,
      matrix[2], matrix[5], 0, matrix[8],
    ].map(value => Number(value.toFixed(12))).join(',');
    return `<foreignObject class="polygon-photo-reference polygon-photo-reference-full polygon-photo-projective" data-photo-coverage="full" data-reference-role="adjusted-photo" x="0" y="0" width="${layout.viewWidth}" height="${layout.viewHeight}" aria-hidden="true"><div xmlns="http://www.w3.org/1999/xhtml" class="polygon-photo-projective-frame" style="width:${layout.viewWidth}px;height:${layout.viewHeight}px"><img class="polygon-photo-projective-image" src="${xmlEscape(imageUrl)}" alt="" draggable="false" width="${textureSize}" height="${textureSize}" style="transform:matrix3d(${matrix3d})"/></div></foreignObject>`;
  }

  /** Caption: mesh foto penuh menjaga konteks luar sambil membuat setiap titik bentuk bebas tetap tepat. */
  function polygonReferenceWarpSvg(item, layout) {
    const imageUrl = polygonReferenceImageUrl(item);
    if (!imageUrl || String(item?.polygon_measurement_mode || '').toLowerCase() !== 'photo-diagonal') return '';
    const referencePoints = ensurePolygonPhotoReferencePoints(item, layout.rawPointsCm);
    if (referencePoints.length !== layout.screenPoints.length) return '';
    const projectiveReference = polygonProjectiveReferenceSvg(imageUrl, referencePoints, layout);
    if (projectiveReference) return projectiveReference;
    const textureSize = 1024;
    const photoCorners = polygonPhotoDestinationCorners(referencePoints, layout.screenPoints);
    if (photoCorners.length !== 4) return '';
    const sourceNodes = [];
    const destinationNodes = [];
    const upsertNode = (source, destination, exact = false) => {
      const existing = sourceNodes.findIndex(point => Math.hypot(point[0] - source[0], point[1] - source[1]) <= 1e-7);
      if (existing >= 0) {
        if (exact) destinationNodes[existing] = [...destination];
        return existing;
      }
      sourceNodes.push([...source]);
      destinationNodes.push([...destination]);
      return sourceNodes.length - 1;
    };
    [[0,0],[textureSize,0],[textureSize,textureSize],[0,textureSize]].forEach((point,index) => upsertNode(point, photoCorners[index]));
    referencePoints.forEach((point,index) => upsertNode(
      [point[0] * textureSize, point[1] * textureSize],
      layout.screenPoints[index],
      true,
    ));
    const triangles = polygonDelaunayTriangles(sourceNodes);
    if (!triangles.length) return '';
    polygonReferenceSequence += 1;
    const prefix = `polygon-photo-${polygonReferenceSequence}`;
    const clips = [];
    const images = [];
    triangles.forEach((indices, triangleIndex) => {
      // Bidang tekstur besar mencegah browser meraster foto menjadi satu piksel sebelum matriks diterapkan.
      const source = indices.map(index => sourceNodes[index]);
      const destination = indices.map(index => destinationNodes[index]);
      const matrix = polygonTriangleAffineMatrix(source, destination);
      if (!matrix) return;
      const clipId = `${prefix}-${triangleIndex}`;
      // Sedikit overlap menutup celah antialias tanpa memotong konteks foto di luar Polygon.
      const expandedDestination = polygonExpandedClip(destination, .8);
      clips.push(`<clipPath id="${clipId}" clipPathUnits="userSpaceOnUse"><polygon points="${expandedDestination.map(point => `${decimal(point[0])},${decimal(point[1])}`).join(' ')}"/></clipPath>`);
      // Clip berada pada koordinat tujuan; matriks hanya mengubah tekstur di dalamnya agar tidak tertransformasi dua kali.
      images.push(`<g class="polygon-photo-reference-piece" clip-path="url(#${clipId})"><image class="polygon-photo-reference-image" href="${xmlEscape(imageUrl)}" x="0" y="0" width="${textureSize}" height="${textureSize}" preserveAspectRatio="none" transform="matrix(${matrix.map(decimal).join(' ')})"/></g>`);
    });
    if (!images.length) return '';
    return `<g class="polygon-photo-reference polygon-photo-reference-full polygon-photo-reference-mesh" data-photo-coverage="full" data-reference-role="adjusted-photo" aria-hidden="true"><defs>${clips.join('')}</defs>${images.join('')}</g>`;
  }

  /** Caption: angka sisi hanya dibuka pada garis terpilih agar bidang Polygon tidak tertutup banyak kotak input. */
  function polygonPreviewSvg(item, options = {}) {
    const layout = polygonPreviewLayout(item || {}, options);
    const editable = Boolean(options.editable);
    const selectedPoint = Math.max(0, Math.min(layout.screenPoints.length - 1, Math.floor(numberValue(options.selectedPoint))));
    const selectedPoints = (Array.isArray(options.selectedPoints) ? options.selectedPoints : [])
      .map(value => Math.floor(numberValue(value)))
      .filter((value, index, values) => value >= 0 && value < layout.screenPoints.length && values.indexOf(value) === index)
      .slice(0, 2);
    const selectedPointSet = new Set(selectedPoints);
    const hasSelectedSide = options.selectedSide !== undefined
      && options.selectedSide !== null
      && String(options.selectedSide).trim() !== '';
    const selectedSideCandidate = hasSelectedSide ? Math.floor(numberValue(options.selectedSide)) : -1;
    const selectedSide = selectedSideCandidate >= 0 && selectedSideCandidate < layout.screenPoints.length
      ? selectedSideCandidate
      : -1;
    const inputHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.inputHandler || '')) ? String(options.inputHandler) : '';
    const distanceInputHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.distanceInputHandler || '')) ? String(options.distanceInputHandler) : '';
    const pointHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.pointHandler || '')) ? String(options.pointHandler) : '';
    const pointKeyboardHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.pointKeyboardHandler || '')) ? String(options.pointKeyboardHandler) : '';
    const sideHandler = /^[A-Za-z_$][\w$]*$/.test(String(options.sideHandler || '')) ? String(options.sideHandler) : '';
    const path = layout.screenPoints.map(([x, y], index) => `${index ? 'L' : 'M'} ${decimal(x)} ${decimal(y)}`).join(' ') + ' Z';
    const center = layout.screenPoints.reduce((sum, point) => [sum[0] + point[0], sum[1] + point[1]], [0, 0])
      .map(value => value / Math.max(layout.screenPoints.length, 1));
    const selectedPairKey = selectedPoints.length === 2 ? [...selectedPoints].sort((a, b) => a - b).join(':') : '';
    const distanceGuideMap = new Map(layout.distanceConstraintsCm.map(constraint => [
      [constraint.from, constraint.to].sort((a, b) => a - b).join(':'),
      { ...constraint, locked: true },
    ]));
    if (selectedPoints.length === 2 && !distanceGuideMap.has(selectedPairKey)) {
      const [from, to] = selectedPoints;
      const first = layout.rawPointsCm[from];
      const second = layout.rawPointsCm[to];
      distanceGuideMap.set(selectedPairKey, {
        from,
        to,
        length: Math.hypot(second[0] - first[0], second[1] - first[1]),
        locked: Boolean(polygonConstraintBetween(item, from, to)),
      });
    }
    /** Caption: diagonal terpilih menerima angka langsung di garis; diagonal terkunci tetap terlihat sebagai patokan sudut. */
    const distanceGuides = [...distanceGuideMap.entries()].map(([key, constraint]) => {
      const first = layout.screenPoints[constraint.from];
      const second = layout.screenPoints[constraint.to];
      if (!first || !second) return '';
      const midpoint = [(first[0] + second[0]) / 2, (first[1] + second[1]) / 2];
      const angle = readableTextAngle(first, second);
      const selected = key === selectedPairKey;
      const pairLabel = `${polygonPointLabel(constraint.from)}${polygonPointLabel(constraint.to)}`;
      const label = `${constraint.locked ? 'KUNCI ' : ''}${polygonPointLabel(constraint.from)}${polygonPointLabel(constraint.to)} ${stairDisplayValue(constraint.length)} cm`;
      const showInlineInput = editable && selected && distanceInputHandler;
      const showLabel = !editable || (selected && !showInlineInput);
      const controlWidth = layout.wide ? 96 : 112;
      const controlHeight = layout.wide ? 50 : 84;
      const inlineInput = showInlineInput
        ? `<foreignObject class="polygon-distance-control is-active ${constraint.locked ? 'is-locked' : ''}" data-polygon-distance-control="${constraint.from}:${constraint.to}" x="${decimal(midpoint[0] - (controlWidth / 2))}" y="${decimal(midpoint[1] - (controlHeight / 2))}" width="${controlWidth}" height="${controlHeight}" transform="rotate(${decimal(angle)} ${decimal(midpoint[0])} ${decimal(midpoint[1])})"><div xmlns="http://www.w3.org/1999/xhtml" class="polygon-distance-editor"><span>${pairLabel}</span><input data-polygon-distance-input="${constraint.from}:${constraint.to}" data-polygon-distance-original="${xmlEscape(stairInputDisplayValue(constraint.length))}" type="text" inputmode="decimal" value="${xmlEscape(stairInputDisplayValue(constraint.length))}" aria-label="Jarak titik ${pairLabel} dalam sentimeter, tekan Enter untuk menerapkan" onfocus="this.select()" oninput="this.value=VectorDesign.stairInputValue(this.value)" onblur="this.value=this.dataset.polygonDistanceOriginal" onkeydown="if(event.key==='Enter'){event.preventDefault();${distanceInputHandler}(${constraint.from},${constraint.to},this.value)}"/><em>cm</em></div></foreignObject>`
        : '';
      return `<g class="polygon-distance-constraint ${selected ? 'is-selected' : ''} ${constraint.locked ? 'is-locked' : ''}" data-polygon-distance="${constraint.from}:${constraint.to}"><line class="polygon-distance-guide" x1="${decimal(first[0])}" y1="${decimal(first[1])}" x2="${decimal(second[0])}" y2="${decimal(second[1])}"/>${showLabel ? `<text class="polygon-distance-label" x="${decimal(midpoint[0])}" y="${decimal(midpoint[1] - 7)}" text-anchor="middle" transform="rotate(${decimal(angle)} ${decimal(midpoint[0])} ${decimal(midpoint[1] - 7)})">${xmlEscape(label)}</text>` : ''}${inlineInput}</g>`;
    }).join('');
    const lockedSideGuides = layout.screenPoints.map((point, index) => {
      if (!(layout.sideConstraintsCm[index] > POLYGON_TOLERANCE_CM)) return '';
      const next = layout.screenPoints[(index + 1) % layout.screenPoints.length];
      return `<line class="polygon-locked-side-guide" data-polygon-locked-side="${index}" x1="${decimal(point[0])}" y1="${decimal(point[1])}" x2="${decimal(next[0])}" y2="${decimal(next[1])}"/>`;
    }).join('');
    /** Caption: garis cyan putus-putus dan ikon sumbu menunjukkan arah yang tetap aktif setelah garis lain dipilih. */
    const axisGuides = layout.axisConstraints.map(constraint => {
      const first = layout.screenPoints[constraint.from];
      const second = layout.screenPoints[constraint.to];
      if (!first || !second) return '';
      const midpoint = [(first[0] + second[0]) / 2, (first[1] + second[1]) / 2];
      const icon = constraint.orientation === 'horizontal' ? '↔' : '↕';
      const label = constraint.orientation === 'horizontal' ? 'horizontal' : 'vertikal';
      return `<g class="polygon-axis-constraint is-${constraint.orientation}" data-polygon-axis="${constraint.from}:${constraint.to}" aria-label="Garis ${polygonPointLabel(constraint.from)}${polygonPointLabel(constraint.to)} terkunci ${label}"><line class="polygon-axis-lock-guide" x1="${decimal(first[0])}" y1="${decimal(first[1])}" x2="${decimal(second[0])}" y2="${decimal(second[1])}"/><text class="polygon-axis-lock-label" x="${decimal(midpoint[0])}" y="${decimal(midpoint[1] - 8)}" text-anchor="middle">${icon}</text></g>`;
    }).join('');
    const sideControls = layout.screenPoints.map((point, index) => {
      const nextIndex = (index + 1) % layout.screenPoints.length;
      const next = layout.screenPoints[nextIndex];
      const midpoint = [(point[0] + next[0]) / 2, (point[1] + next[1]) / 2];
      const deltaX = next[0] - point[0];
      const deltaY = next[1] - point[1];
      const length = Math.hypot(deltaX, deltaY) || 1;
      let normal = [-deltaY / length, deltaX / length];
      const toCenter = [center[0] - midpoint[0], center[1] - midpoint[1]];
      if ((normal[0] * toCenter[0]) + (normal[1] * toCenter[1]) > 0) normal = [-normal[0], -normal[1]];
      const controlWidth = layout.wide ? 96 : 112;
      const controlHeight = layout.wide ? 50 : 84;
      const controlOffset = layout.wide ? 20 : 24;
      const textAngle = readableTextAngle(point, next);
      const angleRadians = textAngle * (Math.PI / 180);
      // Caption: batas memakai ukuran kotak setelah rotasi supaya input tegak/miring tidak terpotong tepi SVG.
      const rotatedHalfWidth = (Math.abs(Math.cos(angleRadians)) * controlWidth / 2)
        + (Math.abs(Math.sin(angleRadians)) * controlHeight / 2);
      const rotatedHalfHeight = (Math.abs(Math.sin(angleRadians)) * controlWidth / 2)
        + (Math.abs(Math.cos(angleRadians)) * controlHeight / 2);
      const boundaryX = editable ? rotatedHalfWidth + 2 : 45;
      const boundaryY = editable ? rotatedHalfHeight + 2 : 26;
      const labelX = Math.max(boundaryX, Math.min(layout.viewWidth - boundaryX, midpoint[0] + (normal[0] * controlOffset)));
      const labelY = Math.max(boundaryY, Math.min(layout.viewHeight - boundaryY, midpoint[1] + (normal[1] * controlOffset)));
      const sideLabel = `${polygonPointLabel(index)}${polygonPointLabel(nextIndex)}`;
      const locked = layout.sideConstraintsCm[index] > POLYGON_TOLERANCE_CM;
      const lengthCm = (locked ? layout.sideConstraintsCm[index] : layout.sideLengthsCm[index]) || Math.hypot(
        layout.rawPointsCm[nextIndex][0] - layout.rawPointsCm[index][0],
        layout.rawPointsCm[nextIndex][1] - layout.rawPointsCm[index][1],
      );
      if (!editable || !inputHandler) {
        return `<text class="polygon-side-label${locked ? ' is-locked' : ''}" x="${decimal(labelX)}" y="${decimal(labelY)}" text-anchor="middle" transform="rotate(${decimal(textAngle)} ${decimal(labelX)} ${decimal(labelY)})">${locked ? 'KUNCI ' : ''}${sideLabel} ${xmlEscape(stairDisplayValue(lengthCm))} cm</text>`;
      }
      if (index !== selectedSide) return '';
      return `<foreignObject class="polygon-side-control is-active ${locked ? 'is-locked' : ''}" data-polygon-side="${index}" data-polygon-side-locked="${locked ? '1' : '0'}" x="${decimal(labelX - (controlWidth / 2))}" y="${decimal(labelY - (controlHeight / 2))}" width="${controlWidth}" height="${controlHeight}" transform="rotate(${decimal(textAngle)} ${decimal(labelX)} ${decimal(labelY)})"><div xmlns="http://www.w3.org/1999/xhtml" class="polygon-side-editor"><span>${sideLabel}</span><input data-polygon-side-input="${index}" data-polygon-side-original="${xmlEscape(stairInputDisplayValue(lengthCm))}" type="text" inputmode="decimal" value="${xmlEscape(stairInputDisplayValue(lengthCm))}" aria-label="Panjang sisi ${sideLabel} dalam sentimeter, tekan Enter untuk menerapkan" onfocus="this.select()" oninput="this.value=VectorDesign.stairInputValue(this.value)" onblur="this.value=this.dataset.polygonSideOriginal" onkeydown="if(event.key==='Enter'){event.preventDefault();${inputHandler}(${index},this.value)}"/><em>cm</em></div></foreignObject>`;
    }).join('');
    const sideHitTargets = editable && sideHandler
      ? layout.screenPoints.map((point, index) => {
          const next = layout.screenPoints[(index + 1) % layout.screenPoints.length];
          const sideLabel = `${polygonPointLabel(index)}${polygonPointLabel((index + 1) % layout.screenPoints.length)}`;
          return `<line class="polygon-side-hit ${index === selectedSide ? 'is-selected' : ''} ${layout.sideConstraintsCm[index] > POLYGON_TOLERANCE_CM ? 'is-locked' : ''}" data-polygon-side-hit="${index}" x1="${decimal(point[0])}" y1="${decimal(point[1])}" x2="${decimal(next[0])}" y2="${decimal(next[1])}" role="button" tabindex="0" aria-label="Ubah panjang sisi ${sideLabel}" onpointerdown="${sideHandler}(event,${index})" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();${sideHandler}(event,${index})}"/>`;
        }).join('')
      : '';
    const pointControls = layout.screenPoints.map(([x, y], index) => {
      const fromCenterX = x - center[0];
      const fromCenterY = y - center[1];
      const distance = Math.hypot(fromCenterX, fromCenterY) || 1;
      const labelX = x + ((fromCenterX / distance) * 15);
      const labelY = y + ((fromCenterY / distance) * 15) + 4;
      const interactionAttributes = editable && pointHandler
        ? ` role="button" tabindex="0" aria-label="Geser titik ${polygonPointLabel(index)}" onpointerdown="${pointHandler}(event,${index})"${pointKeyboardHandler ? ` onkeydown="${pointKeyboardHandler}(event,${index})"` : ''}`
        : '';
      const hitTarget = editable && pointHandler
        ? `<circle class="polygon-point-hit" cx="${decimal(x)}" cy="${decimal(y)}" r="${layout.wide ? 20 : 32}"${interactionAttributes}/>`
        : '';
      return `<circle class="polygon-point-handle ${editable ? 'is-draggable' : ''} ${editable && index === selectedPoint ? 'is-selected' : ''} ${selectedPointSet.has(index) ? 'is-pair-selected' : ''}" data-polygon-point-index="${index}" cx="${decimal(x)}" cy="${decimal(y)}" r="${editable ? 7 : 4}" aria-hidden="true"/>${hitTarget}<text class="polygon-point-label" data-polygon-point-label="${index}" x="${decimal(labelX)}" y="${decimal(labelY)}" text-anchor="middle">${polygonPointLabel(index)}</text>`;
    }).join('');
    const billingWidth = (layout.maxX - layout.minX) * layout.scale;
    const billingHeight = (layout.maxY - layout.minY) * layout.scale;
    const referenceWarp = polygonReferenceWarpSvg(item, layout);
    const hasPhotoReference = Boolean(referenceWarp);
    /** Caption: watermark ditempatkan setelah foto agar status referensi terlihat tanpa menutupi garis produksi. */
    const referenceTitle = hasPhotoReference
      ? `<g class="polygon-reference-label" aria-hidden="true"><rect class="polygon-reference-label-backdrop" x="${decimal((layout.viewWidth / 2) - 44)}" y="4" width="88" height="21" rx="2"/><text class="polygon-reference-title is-photo-reference" x="${decimal(layout.viewWidth / 2)}" y="19" text-anchor="middle">REFERENSI</text></g>`
      : (editable ? '' : `<text class="polygon-reference-title" x="${decimal(layout.viewWidth / 2)}" y="20" text-anchor="middle">Polygon bebas • ${layout.screenPoints.length} titik</text>`);
    const ariaLabel = `${editable ? 'Editor ' : ''}Polygon ${layout.screenPoints.length} titik${hasPhotoReference ? ' dengan foto referensi' : ''}`;
    return `<svg xmlns="http://www.w3.org/2000/svg" class="polygon-design-svg" viewBox="0 0 ${layout.viewWidth} ${layout.viewHeight}" role="${editable ? 'group' : 'img'}" aria-label="${ariaLabel}" data-polygon-view-width="${layout.viewWidth}" data-polygon-view-height="${layout.viewHeight}" data-polygon-min-x="${decimal(layout.minX)}" data-polygon-min-y="${decimal(layout.minY)}" data-polygon-origin-x="${decimal(layout.originX)}" data-polygon-origin-y="${decimal(layout.originY)}" data-polygon-scale="${decimal(layout.scale)}">
      ${referenceWarp}
      ${referenceTitle}
      <rect class="polygon-billing-box" x="${decimal(layout.originX)}" y="${decimal(layout.originY)}" width="${decimal(billingWidth)}" height="${decimal(billingHeight)}"/>
      <path class="polygon-cut-path" data-polygon-cut-path d="${path}"/>
      ${lockedSideGuides}
      ${axisGuides}
      ${distanceGuides}
      ${sideHitTargets}
      ${sideControls}
      ${pointControls}
    </svg>`;
  }

  const POLYGON_VIEWPORT_MIN_ZOOM = 1;
  const POLYGON_VIEWPORT_MAX_ZOOM = 10;

  /** Caption: frame viewport membatasi zoom-out pada tampilan pas dan mencegah pan keluar dari kanvas dasar. */
  function polygonViewportFrame(source = {}, baseWidth = source?.baseWidth, baseHeight = source?.baseHeight, maxZoom = source?.maxZoom) {
    const safeBaseWidth = Math.max(1, numberValue(baseWidth) || 1);
    const safeBaseHeight = Math.max(1, numberValue(baseHeight) || 1);
    const safeMaxZoom = Math.max(POLYGON_VIEWPORT_MIN_ZOOM, numberValue(maxZoom) || POLYGON_VIEWPORT_MAX_ZOOM);
    const zoom = Math.min(safeMaxZoom, Math.max(POLYGON_VIEWPORT_MIN_ZOOM, numberValue(source?.zoom) || POLYGON_VIEWPORT_MIN_ZOOM));
    const width = safeBaseWidth / zoom;
    const height = safeBaseHeight / zoom;
    const rawCenterX = Number(source?.centerX);
    const rawCenterY = Number(source?.centerY);
    const requestedCenterX = Number.isFinite(rawCenterX) ? rawCenterX : safeBaseWidth / 2;
    const requestedCenterY = Number.isFinite(rawCenterY) ? rawCenterY : safeBaseHeight / 2;
    const centerX = Math.max(width / 2, Math.min(safeBaseWidth - (width / 2), requestedCenterX));
    const centerY = Math.max(height / 2, Math.min(safeBaseHeight - (height / 2), requestedCenterY));
    const left = centerX - (width / 2);
    const top = centerY - (height / 2);
    return {
      baseWidth: safeBaseWidth,
      baseHeight: safeBaseHeight,
      maxZoom: safeMaxZoom,
      zoom,
      centerX,
      centerY,
      left,
      top,
      width,
      height,
      viewBox: `${decimal(left)} ${decimal(top)} ${decimal(width)} ${decimal(height)}`,
    };
  }

  /** Caption: zoom berporos pada posisi kursor atau titik tengah cubitan supaya objek tidak meloncat dari jari. */
  function polygonViewportZoomState(source, nextZoom, focusX = null, focusY = null, focusRatioX = 0.5, focusRatioY = 0.5) {
    const current = polygonViewportFrame(source);
    const zoom = Math.min(current.maxZoom, Math.max(POLYGON_VIEWPORT_MIN_ZOOM, numberValue(nextZoom) || POLYGON_VIEWPORT_MIN_ZOOM));
    const width = current.baseWidth / zoom;
    const height = current.baseHeight / zoom;
    const rawFocusX = Number(focusX);
    const rawFocusY = Number(focusY);
    const safeFocusX = Number.isFinite(rawFocusX) ? rawFocusX : current.centerX;
    const safeFocusY = Number.isFinite(rawFocusY) ? rawFocusY : current.centerY;
    const ratioX = Math.max(0, Math.min(1, numberValue(focusRatioX)));
    const ratioY = Math.max(0, Math.min(1, numberValue(focusRatioY)));
    return polygonViewportFrame({
      ...current,
      zoom,
      centerX: safeFocusX + ((0.5 - ratioX) * width),
      centerY: safeFocusY + ((0.5 - ratioY) * height),
    });
  }

  /** Caption: pan menggeser kamera berlawanan arah gerak koordinat dunia sehingga kanvas terasa mengikuti tangan. */
  function polygonViewportPanState(source, deltaWorldX, deltaWorldY) {
    const current = polygonViewportFrame(source);
    return polygonViewportFrame({
      ...current,
      centerX: current.centerX - numberValue(deltaWorldX),
      centerY: current.centerY - numberValue(deltaWorldY),
    });
  }

  /**
   * Caption: controller viewport bersama menangani wheel, drag area kosong, dan pinch tanpa mengubah koordinat produksi.
   * Garis SVG tetap memakai vector-effect non-scaling-stroke sehingga ketebalannya konstan pada semua zoom.
   */
  function attachPolygonViewport(svg, sharedState = {}, options = {}) {
    if (!svg || typeof svg.addEventListener !== 'function') return null;
    if (svg.__polygonViewportController) {
      svg.__polygonViewportController.render();
      return svg.__polygonViewportController;
    }
    const state = sharedState && typeof sharedState === 'object' ? sharedState : {};
    const baseWidth = numberValue(svg.dataset?.polygonViewWidth) || numberValue(svg.viewBox?.baseVal?.width) || 1;
    const baseHeight = numberValue(svg.dataset?.polygonViewHeight) || numberValue(svg.viewBox?.baseVal?.height) || 1;
    state.baseWidth = baseWidth;
    state.baseHeight = baseHeight;
    state.maxZoom = Math.max(POLYGON_VIEWPORT_MIN_ZOOM, numberValue(options.maxZoom) || POLYGON_VIEWPORT_MAX_ZOOM);
    const pointers = new Map();
    let panPointerId = null;
    let lastPanPoint = null;
    let pinch = null;

    const syncState = frame => {
      Object.assign(state, {
        baseWidth: frame.baseWidth,
        baseHeight: frame.baseHeight,
        maxZoom: frame.maxZoom,
        zoom: frame.zoom,
        centerX: frame.centerX,
        centerY: frame.centerY,
      });
      svg.setAttribute('viewBox', frame.viewBox);
      svg.classList.toggle('is-zoomed', frame.zoom > POLYGON_VIEWPORT_MIN_ZOOM + 0.0001);
      if (typeof options.onChange === 'function') options.onChange({ ...frame });
      return frame;
    };
    const render = () => syncState(polygonViewportFrame(state, baseWidth, baseHeight, state.maxZoom));
    const clientToSvg = (clientX, clientY) => {
      const matrix = svg.getScreenCTM?.();
      if (!matrix || typeof svg.createSVGPoint !== 'function') return null;
      const point = svg.createSVGPoint();
      point.x = clientX;
      point.y = clientY;
      return point.matrixTransform(matrix.inverse());
    };
    const zoomTo = (nextZoom, clientX = null, clientY = null) => {
      const current = polygonViewportFrame(state, baseWidth, baseHeight, state.maxZoom);
      const hasClientFocus = Number.isFinite(Number(clientX)) && Number.isFinite(Number(clientY));
      const focus = hasClientFocus ? clientToSvg(Number(clientX), Number(clientY)) : null;
      const focusX = focus?.x ?? current.centerX;
      const focusY = focus?.y ?? current.centerY;
      const ratioX = current.width > 0 ? (focusX - current.left) / current.width : 0.5;
      const ratioY = current.height > 0 ? (focusY - current.top) / current.height : 0.5;
      return syncState(polygonViewportZoomState(current, nextZoom, focusX, focusY, ratioX, ratioY));
    };
    const zoomBy = (factor, clientX = null, clientY = null) => zoomTo((state.zoom || 1) * numberValue(factor), clientX, clientY);
    const panByClient = (deltaClientX, deltaClientY, clientX, clientY) => {
      const currentPoint = clientToSvg(clientX, clientY);
      const previousPoint = clientToSvg(clientX - deltaClientX, clientY - deltaClientY);
      if (!currentPoint || !previousPoint) return render();
      return syncState(polygonViewportPanState(state, currentPoint.x - previousPoint.x, currentPoint.y - previousPoint.y));
    };
    const reset = () => syncState(polygonViewportFrame({
      baseWidth,
      baseHeight,
      maxZoom: state.maxZoom,
      zoom: POLYGON_VIEWPORT_MIN_ZOOM,
      centerX: baseWidth / 2,
      centerY: baseHeight / 2,
    }));
    const interactiveTarget = target => Boolean(target?.closest?.('.polygon-point-handle,.polygon-side-hit,.polygon-side-control,.polygon-distance-control,foreignObject,input,button'));
    const pointerPair = () => [...pointers.values()].slice(0, 2);
    const pairMetrics = pair => {
      const first = pair[0];
      const second = pair[1];
      return {
        distance: Math.max(1, Math.hypot(second.x - first.x, second.y - first.y)),
        midpoint: { x: (first.x + second.x) / 2, y: (first.y + second.y) / 2 },
      };
    };
    const capturePointer = pointerId => {
      try { svg.setPointerCapture?.(pointerId); } catch (_) { /* Browser lama tetap memakai event biasa. */ }
    };
    const releasePointer = pointerId => {
      try { if (svg.hasPointerCapture?.(pointerId)) svg.releasePointerCapture(pointerId); } catch (_) { /* Aman diabaikan saat node diganti. */ }
    };
    const beginPointer = event => {
      const interactive = interactiveTarget(event.target);
      if (event.pointerType === 'touch') {
        pointers.set(event.pointerId, { id: event.pointerId, x: event.clientX, y: event.clientY, interactive });
        if (pointers.size >= 2) {
          if (typeof options.cancelActiveEdit === 'function') options.cancelActiveEdit();
          pointers.forEach(pointer => capturePointer(pointer.id));
          pinch = pairMetrics(pointerPair());
          panPointerId = null;
          lastPanPoint = null;
          svg.classList.add('is-panning');
          event.preventDefault();
          event.stopPropagation();
          return;
        }
        if (!interactive && state.zoom > POLYGON_VIEWPORT_MIN_ZOOM + 0.0001) {
          panPointerId = event.pointerId;
          lastPanPoint = { x: event.clientX, y: event.clientY };
          capturePointer(event.pointerId);
          svg.classList.add('is-panning');
          event.preventDefault();
        }
        return;
      }
      if (event.button === 0 && !interactive && state.zoom > POLYGON_VIEWPORT_MIN_ZOOM + 0.0001) {
        panPointerId = event.pointerId;
        lastPanPoint = { x: event.clientX, y: event.clientY };
        capturePointer(event.pointerId);
        svg.classList.add('is-panning');
        event.preventDefault();
      }
    };
    const movePointer = event => {
      if (event.pointerType === 'touch' && pointers.has(event.pointerId)) {
        const previous = pointers.get(event.pointerId);
        pointers.set(event.pointerId, { ...previous, x: event.clientX, y: event.clientY });
      }
      if (event.pointerType === 'touch' && pointers.size >= 2) {
        if (typeof options.cancelActiveEdit === 'function') options.cancelActiveEdit();
        const currentPinch = pairMetrics(pointerPair());
        if (pinch) {
          zoomBy(currentPinch.distance / pinch.distance, pinch.midpoint.x, pinch.midpoint.y);
          panByClient(
            currentPinch.midpoint.x - pinch.midpoint.x,
            currentPinch.midpoint.y - pinch.midpoint.y,
            currentPinch.midpoint.x,
            currentPinch.midpoint.y,
          );
        }
        pinch = currentPinch;
        event.preventDefault();
        event.stopPropagation();
        return;
      }
      if (event.pointerId === panPointerId && lastPanPoint) {
        panByClient(event.clientX - lastPanPoint.x, event.clientY - lastPanPoint.y, event.clientX, event.clientY);
        lastPanPoint = { x: event.clientX, y: event.clientY };
        event.preventDefault();
        event.stopPropagation();
      }
    };
    const endPointer = event => {
      pointers.delete(event.pointerId);
      releasePointer(event.pointerId);
      if (event.pointerId === panPointerId) {
        panPointerId = null;
        lastPanPoint = null;
      }
      if (pointers.size < 2) pinch = null;
      if (!pointers.size && panPointerId === null) svg.classList.remove('is-panning');
    };
    const wheel = event => {
      if (interactiveTarget(event.target)) return;
      event.preventDefault();
      const boundedDelta = Math.max(-160, Math.min(160, numberValue(event.deltaY)));
      zoomBy(Math.exp(-boundedDelta * 0.0022), event.clientX, event.clientY);
    };

    svg.addEventListener('wheel', wheel, { passive: false });
    svg.addEventListener('pointerdown', beginPointer, true);
    svg.addEventListener('pointermove', movePointer, true);
    svg.addEventListener('pointerup', endPointer, true);
    svg.addEventListener('pointercancel', endPointer, true);
    const controller = { state, render, zoomTo, zoomBy, reset };
    svg.__polygonViewportController = controller;
    render();
    return controller;
  }

  function safeFilename(value) {
    const clean = String(value || 'pesanan')
      .normalize('NFKD')
      .replace(/[^A-Za-z0-9_-]+/g, '-')
      .replace(/^-+|-+$/g, '');
    return clean || 'pesanan';
  }

  /** Caption: nama DXF ukuran selalu memuat pelanggan dan nomor JO agar mudah dicari produksi. */
  function sizeVectorFilename(metadata = {}, fallbackDocumentNumber = '', format = 'dxf') {
    const normalizedFormat = String(format || 'dxf').toLowerCase();
    const customer = safeFilename(metadata.customerName || 'pelanggan');
    const documentNumber = safeFilename(metadata.documentNumber || fallbackDocumentNumber || 'nota');
    return `ukuran-${customer}-${documentNumber}.${normalizedFormat}`;
  }

  /** Memicu unduhan lokal di browser tanpa menyimpan file sementara ke server. */
  function download(items, format, filename, metadata = {}, options = {}) {
    const normalizedFormat = String(format || '').toLowerCase();
    if (!['svg', 'dxf'].includes(normalizedFormat)) throw new Error('Format vektor harus SVG atau DXF.');
    if (typeof document === 'undefined' || typeof Blob === 'undefined') throw new Error('Unduhan hanya tersedia di browser.');

    const content = normalizedFormat === 'svg'
      ? toSvg(items, metadata, options)
      : toDxf(items, metadata, options);
    const layout = normalizedFormat === 'svg'
      ? layoutPieces(items, options)
      : layoutDxfItems(items, options);
    const mime = normalizedFormat === 'svg' ? 'image/svg+xml;charset=utf-8' : 'application/dxf;charset=utf-8';
    const blob = new Blob([content], { type: mime });
    const href = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = href;
    anchor.download = sizeVectorFilename(metadata, filename, normalizedFormat);
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(href), 1000);
    return layout;
  }

  return Object.freeze({
    MAX_PIECES,
    LAYOUT_GAP_RATIO,
    ANNOTATION_HEIGHT_RATIO,
    DXF_MAX_COLUMN_HEIGHT_RATIO,
    numberValue,
    stairInputValue,
    stairInputDisplayValue,
    stairDisplayValue,
    stairFieldLabel,
    stairMeasurementMethod,
    itemType,
    itemNote,
    isBlankSizeItem,
    firstBlankSizeItemIndex,
    placeSizeItemAtFirstBlank,
    POLYGON_MIN_POINTS,
    POLYGON_MAX_POINTS,
    POLYGON_TOLERANCE_CM,
    POLYGON_HISTORY_LIMIT,
    DEFAULT_POLYGON_POINTS_CM,
    defaultPolygonPoints,
    polygonRawPoints,
    polygonHistorySnapshot,
    createPolygonHistory,
    recordPolygonHistory,
    stepPolygonHistory,
    polygonSideConstraints,
    persistPolygonSideConstraints,
    polygonDistanceConstraints,
    persistPolygonDistanceConstraints,
    polygonAxisConstraints,
    persistPolygonAxisConstraints,
    polygonLockedConstraints,
    polygonMeasurementProgress,
    polygonConstraintBetween,
    polygonAxisConstraintBetween,
    solvePolygonDistanceConstraints,
    solvePolygonGeometryConstraints,
    solvePolygonSideConstraints,
    polygonSignedArea,
    polygonPointLabel,
    polygonMetrics,
    persistPolygonPoints,
    ensurePolygonPhotoReferencePoints,
    applyPolygonPoint,
    applyPolygonSideLength,
    applyPolygonDistanceConstraint,
    removePolygonDistanceConstraint,
    removePolygonAxisConstraint,
    addPolygonPoint,
    removePolygonPoint,
    normalizePolygonRotationDegrees,
    rotatePolygonPoints,
    applyPolygonRotation,
    alignPolygonPair,
    polygonBoundingSize,
    polygonConvexHull,
    polygonOrientationSuggestions,
    STAIR_PRIMARY_FIELDS,
    STAIR_DIAGONAL_FIELDS,
    STAIR_DIAGONAL_INPUT_FIELDS,
    STAIR_CUSTOM_FIELDS,
    STAIR_CUSTOM_EDIT_FIELDS,
    STAIR_CORE_FIELDS,
    STAIR_PROFILE_FIELDS,
    STAIR_STORED_FIELDS,
    STAIR_PROFILE_TOLERANCE_CM,
    STAIR_DIAGONAL_CLOSURE_MIN_TOLERANCE_CM,
    rawStairProfileDimensions,
    stairCustomFields,
    stairProfileLinks,
    resolveStairProfileDimensions,
    persistResolvedStairProfile,
    applyStairMeasurementMethod,
    applyStairProfileEdit,
    applyStairProfileCustomField,
    stairDetailRecord,
    stairDetailsPayload,
    stairDetailsJson,
    hydrateStairDetails,
    applyStairProfileLink,
    stairProfileDimensions,
    stairProfileMetrics,
    stairBillingMetrics,
    stairProfilePoints,
    normalizeItem,
    normalizeItems,
    staircasePoints,
    expandPieces,
    layoutPieces,
    layoutDxfItems,
    placementPoints,
    wrapNoteText,
    estimateNoteTextWidth,
    fitNoteText,
    itemNoteRegion,
    itemNoteLayout,
    estimateDxfNoteTextWidth,
    dxfNoteTextPlacement,
    dimensionCmLabel,
    itemDimensionLayout,
    drawingBounds,
    toSvg,
    toDxf,
    stairPartialPreviewPoints,
    stairPreviewSvg,
    polygonPreviewLayout,
    polygonTextureTriangles,
    polygonDelaunayTriangles,
    polygonTriangleAffineMatrix,
    polygonProjectiveMatrix,
    polygonProjectiveFitMatrix,
    polygonMapProjectivePoint,
    polygonPhotoDestinationCorners,
    polygonPreviewSvg,
    POLYGON_VIEWPORT_MIN_ZOOM,
    POLYGON_VIEWPORT_MAX_ZOOM,
    polygonViewportFrame,
    polygonViewportZoomState,
    polygonViewportPanState,
    attachPolygonViewport,
    safeFilename,
    sizeVectorFilename,
    download,
  });
});
