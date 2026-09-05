/**
 * Parser DXF ASCII ringan untuk viewer dashboard.
 *
 * Caption arsitektur:
 * - Hanya mengubah entitas gambar menjadi perintah canvas; file asli tidak dimodifikasi.
 * - Dipakai sebagai fallback saat file sudah dipindah dari inbox CNC ke folder Nota.
 * - Mendukung entitas laser-cut umum: LINE, CIRCLE, ARC, ELLIPSE, LWPOLYLINE,
 *   POLYLINE/VERTEX, dan SPLINE.
 */
(function attachDxfViewerParser(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.DxfViewerParser = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function createDxfViewerParser() {
  'use strict';

  const MAX_TEXT_LENGTH = 30 * 1024 * 1024;
  const MAX_COMMANDS = 100000;
  const TAU = Math.PI * 2;

  function numberValue(value) {
    const parsed = Number.parseFloat(String(value ?? '').trim().replace(',', '.'));
    return Number.isFinite(parsed) ? parsed : 0;
  }

  function dxfPairs(text) {
    const lines = String(text || '').replace(/^\uFEFF/, '').split(/\r\n|\r|\n/);
    const pairs = [];
    for (let i = 0; i + 1 < lines.length; i += 2) {
      const code = Number.parseInt(lines[i].trim(), 10);
      if (!Number.isFinite(code)) continue;
      pairs.push({ code, value: lines[i + 1].trim() });
    }
    return pairs;
  }

  function first(groups, code, fallback = 0) {
    const found = groups.find(group => group.code === code);
    return found ? found.value : fallback;
  }

  /** Mengubah unit DXF menjadi millimeter untuk ruler viewer. */
  function unitScaleMm(pairs) {
    for (let i = 0; i < pairs.length; i++) {
      if (pairs[i].code !== 9 || String(pairs[i].value).toUpperCase() !== '$INSUNITS') continue;
      for (let j = i + 1; j < Math.min(pairs.length, i + 8); j++) {
        if (pairs[j].code !== 70) continue;
        const unit = Number.parseInt(pairs[j].value, 10);
        return ({ 1: 25.4, 2: 304.8, 4: 1, 5: 10, 6: 1000 })[unit] || 1;
      }
    }
    return 1;
  }

  function groupedEntity(pairs, start) {
    const groups = [];
    let index = start + 1;
    while (index < pairs.length && pairs[index].code !== 0) groups.push(pairs[index++]);
    return { groups, next: index };
  }

  function polylinePoints(groups, scale) {
    const points = [];
    let current = null;
    groups.forEach(group => {
      if (group.code === 10) {
        if (current && Number.isFinite(current.x) && Number.isFinite(current.y)) points.push(current);
        current = { x: numberValue(group.value) * scale, y: 0, bulge: 0 };
      } else if (group.code === 20 && current) {
        current.y = numberValue(group.value) * scale;
      } else if (group.code === 42 && current) {
        current.bulge = numberValue(group.value);
      }
    });
    if (current && Number.isFinite(current.x) && Number.isFinite(current.y)) points.push(current);
    return points;
  }

  function commandFromEntity(type, groups, scale) {
    const n = code => numberValue(first(groups, code, 0)) * scale;
    if (type === 'LINE') return { t: 'L', x1: n(10), y1: n(20), x2: n(11), y2: n(21) };
    if (type === 'CIRCLE') return { t: 'C', cx: n(10), cy: n(20), r: Math.abs(n(40)) };
    if (type === 'ARC') {
      const sa = numberValue(first(groups, 50, 0)) * Math.PI / 180;
      let ea = numberValue(first(groups, 51, 0)) * Math.PI / 180;
      while (ea <= sa) ea += TAU;
      return { t: 'A', cx: n(10), cy: n(20), r: Math.abs(n(40)), sa, ea };
    }
    if (type === 'ELLIPSE') {
      const majorX = n(11), majorY = n(21);
      const rx = Math.hypot(majorX, majorY);
      const ratio = Math.abs(numberValue(first(groups, 40, 1))) || 1;
      let sa = numberValue(first(groups, 41, 0));
      let ea = numberValue(first(groups, 42, TAU));
      while (ea <= sa) ea += TAU;
      return { t: 'E', cx: n(10), cy: n(20), rx, ry: rx * ratio, rot: Math.atan2(majorY, majorX), sa, ea };
    }
    if (type === 'LWPOLYLINE') {
      return { t: 'P', pts: polylinePoints(groups, scale), closed: (Number.parseInt(first(groups, 70, 0), 10) & 1) === 1 };
    }
    if (type === 'SPLINE') {
      return { t: 'S', pts: polylinePoints(groups, scale), closed: (Number.parseInt(first(groups, 70, 0), 10) & 1) === 1 };
    }
    return null;
  }

  function bulgeCircle(a, b) {
    const bulge = numberValue(a?.bulge);
    const dx = b.x - a.x, dy = b.y - a.y;
    const chord = Math.hypot(dx, dy);
    if (!chord || Math.abs(bulge) < 1e-9) return null;
    const theta = 4 * Math.atan(Math.abs(bulge));
    const radius = chord / (2 * Math.sin(theta / 2));
    const direction = bulge > 0 ? 1 : -1;
    return {
      cx: a.x + dx / 2 - direction * dy / 2 / Math.tan(theta / 2),
      cy: a.y + dy / 2 + direction * dx / 2 / Math.tan(theta / 2),
      radius,
    };
  }

  function calculateBounds(commands) {
    let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
    const point = (x, y) => {
      if (!Number.isFinite(x) || !Number.isFinite(y)) return;
      minX = Math.min(minX, x); minY = Math.min(minY, y);
      maxX = Math.max(maxX, x); maxY = Math.max(maxY, y);
    };
    const circle = (cx, cy, radiusX, radiusY = radiusX) => {
      point(cx - radiusX, cy - radiusY); point(cx + radiusX, cy + radiusY);
    };

    commands.forEach(command => {
      if (command.t === 'L') { point(command.x1, command.y1); point(command.x2, command.y2); }
      if (command.t === 'C' || command.t === 'A') circle(command.cx, command.cy, command.r);
      if (command.t === 'E') circle(command.cx, command.cy, command.rx, command.ry);
      if (command.t === 'P' || command.t === 'S') {
        command.pts.forEach(pointValue => point(pointValue.x, pointValue.y));
        if (command.t === 'P') command.pts.forEach((current, index) => {
          const next = command.pts[index + 1] || (command.closed ? command.pts[0] : null);
          const arc = next ? bulgeCircle(current, next) : null;
          if (arc) circle(arc.cx, arc.cy, arc.radius);
        });
      }
    });
    return Number.isFinite(minX) ? { minX, minY, maxX, maxY } : { minX: 0, minY: 0, maxX: 1, maxY: 1 };
  }

  function parse(text) {
    const source = String(text || '');
    if (!source.trim()) throw new Error('File DXF kosong.');
    if (source.length > MAX_TEXT_LENGTH) throw new Error('File DXF terlalu besar untuk viewer.');
    const pairs = dxfPairs(source);
    const scale = unitScaleMm(pairs);
    const commands = [];
    let inEntities = false;

    for (let i = 0; i < pairs.length;) {
      const pair = pairs[i];
      const type = String(pair.value || '').toUpperCase();
      if (pair.code === 2 && type === 'ENTITIES') { inEntities = true; i++; continue; }
      if (inEntities && pair.code === 0 && type === 'ENDSEC') { inEntities = false; i++; continue; }
      if (!inEntities || pair.code !== 0) { i++; continue; }

      if (type === 'POLYLINE') {
        const header = groupedEntity(pairs, i);
        const points = [];
        const closed = (Number.parseInt(first(header.groups, 70, 0), 10) & 1) === 1;
        i = header.next;
        while (i < pairs.length && pairs[i].code === 0) {
          const childType = String(pairs[i].value || '').toUpperCase();
          if (childType === 'VERTEX') {
            const vertex = groupedEntity(pairs, i);
            points.push({
              x: numberValue(first(vertex.groups, 10, 0)) * scale,
              y: numberValue(first(vertex.groups, 20, 0)) * scale,
              bulge: numberValue(first(vertex.groups, 42, 0)),
            });
            i = vertex.next;
            continue;
          }
          if (childType === 'SEQEND') { i = groupedEntity(pairs, i).next; break; }
          break;
        }
        if (points.length >= 2) commands.push({ t: 'P', pts: points, closed });
      } else {
        const entity = groupedEntity(pairs, i);
        const command = commandFromEntity(type, entity.groups, scale);
        if (command && (!(command.pts) || command.pts.length >= 2)) commands.push(command);
        i = entity.next;
      }

      if (commands.length > MAX_COMMANDS) throw new Error('Entitas DXF terlalu banyak untuk viewer.');
    }

    if (!commands.length) throw new Error('Tidak ada garis DXF yang didukung viewer.');
    return { cmds: commands, bounds: calculateBounds(commands), unit: 'mm' };
  }

  return Object.freeze({ parse, dxfPairs, unitScaleMm, calculateBounds });
});
