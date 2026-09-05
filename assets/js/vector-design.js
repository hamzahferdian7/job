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

  /** Menentukan apakah sebuah baris adalah desain tangga atau kotak biasa. */
  function itemType(item) {
    const raw = String(item?.jenis || item?.type || item?.tipe_bentuk || '').toLowerCase();
    return raw === 'tangga' || raw === 'stair' || raw === 'stairs' ? 'tangga' : 'kotak';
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

  // Caption: field JSON dh tetap dibaca untuk kompatibilitas, tetapi editor hanya menawarkan CD/DA/T2.
  const STAIR_PRIMARY_FIELDS = Object.freeze(['ab', 'at', 'bc', 'dt']);
  const STAIR_CUSTOM_FIELDS = Object.freeze(['cd', 'da', 'dh', 'ch']);
  // Caption: diagonal dh tetap dibaca untuk kompatibilitas data lama, tetapi tidak lagi ditawarkan pada editor.
  const STAIR_CUSTOM_EDIT_FIELDS = Object.freeze(['cd', 'da', 'ch']);
  const STAIR_CORE_FIELDS = Object.freeze(['ab', 'bc', 'cd', 'at', 'dt', 'da']);
  const STAIR_PROFILE_FIELDS = Object.freeze([...STAIR_PRIMARY_FIELDS, ...STAIR_CUSTOM_FIELDS]);
  const STAIR_PROFILE_TOLERANCE_CM = 0.05;

  /** Caption: kode tampilan mengikuti penanda T/T2, sedangkan nama field JSON lama tetap kompatibel. */
  function stairFieldLabel(field) {
    const code = String(field || '').toLowerCase();
    if (code === 'dh') return 'DIAGONAL';
    if (code === 'ch') return 'T2';
    return code.toUpperCase();
  }

  /** Caption: input lapangan dibatasi maksimal satu angka desimal tanpa mengganggu proses mengetik. */
  function stairInputValue(value) {
    const cleaned = String(value ?? '').replace(',', '.').replace(/[^0-9.]/g, '');
    const dotIndex = cleaned.indexOf('.');
    if (dotIndex < 0) return cleaned;
    const whole = cleaned.slice(0, dotIndex) || '0';
    const fraction = cleaned.slice(dotIndex + 1).replace(/\./g, '').slice(0, 1);
    return `${whole}.${fraction}`;
  }

  /** Caption: semua angka ukuran di layar memakai maksimal satu digit setelah koma. */
  function stairDisplayValue(value) {
    const parsed = numberValue(value);
    if (!(parsed > 0)) return '';
    return String(Math.round(parsed * 10) / 10);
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
      return item.stair_manual_fields.filter((field, index, fields) => (
        STAIR_PROFILE_FIELDS.includes(field) && raw[field] > 0 && fields.indexOf(field) === index
      )).slice(-5);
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

  /**
   * Caption: selesaikan ukuran standar; field internal dh/ch dipertahankan tanpa menambah kolom editor.
   * Semua pemanggil preview, harga, SVG, dan DXF memakai hasil yang sama dari fungsi ini.
   */
  function resolveStairProfileDimensions(item) {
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

  /** Caption: simpan hasil hitung ke item agar seluruh UI membaca angka dan sumber warna yang sama. */
  function persistResolvedStairProfile(item, resolved) {
    item.stair_manual_fields = [...(resolved.manualFields || [])];
    item.stair_custom_fields = [...(resolved.customFields || [])];
    item.stair_link_ab_cd = Boolean(resolved.links?.abCd);
    item.stair_link_bc_da = Boolean(resolved.links?.bcDa);
    Object.entries(resolved.values || {}).forEach(([field, value]) => {
      item[`stair_${field}`] = value > 0 ? Number(value.toFixed(4)) : '';
    });
    return resolved;
  }

  /** Caption: satu pintu perubahan dimensi menjaga perilaku desktop dan mobile tetap identik. */
  function applyStairProfileEdit(item, field, value) {
    const code = String(field || '').replace(/^stair_/, '').toLowerCase();
    if (!STAIR_PROFILE_FIELDS.includes(code)) return { ...resolveStairProfileDimensions(item), releasedLinks: [] };
    const current = resolveStairProfileDimensions(item);
    persistResolvedStairProfile(item, current);
    const parsed = roundStairInput(value);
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
    const dimensions = Object.fromEntries(STAIR_PROFILE_FIELDS.map(field => [
      field,
      resolved.values[field] > 0 ? Number(resolved.values[field].toFixed(4)) : null,
    ]));
    return {
      row_index: Number(rowIndex) || 0,
      direction: String(item?.arah_tangga || item?.direction || 'kanan').toLowerCase() === 'kiri' ? 'kiri' : 'kanan',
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
    return { version: 1, rows };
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
      const dimensions = record.dimensions && typeof record.dimensions === 'object' ? record.dimensions : {};
      STAIR_PROFILE_FIELDS.forEach(field => {
        const value = numberValue(dimensions[field]);
        item[`stair_${field}`] = value > 0 ? value : '';
      });
      item.stair_manual_fields = Array.isArray(record.manual_fields)
        ? record.manual_fields.filter(field => STAIR_PROFILE_FIELDS.includes(field))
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
    // Caption: profil baru memakai bounding box hasil titik; tangga lama tetap memakai P x T lama.
    const widthCm = stairProfile?.valid ? stairProfile.widthCm : legacyWidthCm;
    const heightCm = stairProfile?.valid ? stairProfile.heightCm : legacyHeightCm;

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
      geometryMode: stairProfile?.valid ? 'profil' : 'step',
      profileInvalid: Boolean(stairProfile?.hasAny && !stairProfile?.valid),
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
    const local = placement.type === 'tangga'
      ? (placement.geometryMode === 'profil'
        ? stairProfilePoints(placement.stairProfile, placement.direction)
        : staircasePoints(placement.widthMm, placement.heightMm, placement.steps, placement.direction))
      : [[0, 0], [placement.widthMm, 0], [placement.widthMm, placement.heightMm], [0, placement.heightMm]];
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
      const label = `${piece.type === 'tangga' ? 'Tangga' : 'Kotak'} item ${piece.sourceIndex + 1}, pcs ${piece.copyIndex + 1}`;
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
      '0', 'TABLE', '2', 'LAYER', '70', '6',
      '0', 'LAYER', '2', 'KOTAK', '70', '0', '62', '7', '6', 'CONTINUOUS',
      '0', 'LAYER', '2', 'TANGGA', '70', '0', '62', '3', '6', 'CONTINUOUS',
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
      const layer = piece.type === 'tangga' ? 'TANGGA' : 'KOTAK';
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

  /** Preview profil tangga A-B-H-C-D-T; garis cyan utama adalah bentuk yang masuk file vektor. */
  function stairPreviewSvg(item, options = {}) {
    const normalized = normalizeItem(item || {}, 0);
    const inputProfile = stairProfileMetrics(item || {});
    const directionLabel = normalized.direction === 'kiri' ? 'naik ke kiri' : 'naik ke kanan';
    if (!inputProfile.valid) {
      // Caption: diagram referensi tetap menunjukkan nama titik, tetapi tidak mengaku sebagai bentuk berskala dari input invalid.
      const mirror = normalized.direction === 'kiri';
      const mirrorX = x => normalized.direction === 'kiri' ? 420 - x : x;
      const customFields = new Set(inputProfile.customFields || stairCustomFields(item || {}));
      const manualFields = inputProfile.manualFields || [];
      const reference = {
        A: [mirrorX(122), 52], B: [mirrorX(366), 52], H: [mirrorX(324), 52],
        C: [mirrorX(324), 158], D: [mirrorX(52), 158], T: [mirrorX(122), 158],
      };
      const referencePath = ['A', 'B', 'C', 'D'].map((name, index) => `${index ? 'L' : 'M'} ${reference[name][0]} ${reference[name][1]}`).join(' ') + ' Z';
      const labels = {
        A: [reference.A[0] + (normalized.direction === 'kiri' ? 10 : -10), 44],
        B: [reference.B[0] + (normalized.direction === 'kiri' ? -10 : 10), 44],
        C: [reference.C[0] + (normalized.direction === 'kiri' ? -10 : 10), 174],
        D: [reference.D[0] + (normalized.direction === 'kiri' ? 8 : -8), 174],
      };
      // Caption: penanda T selalu tetap; tinggi kanan custom hanya menambahkan T2.
      const guideLabels = customFields.has('ch')
        ? {
            T: [reference.T[0], 174],
            T2: [reference.H[0] + (mirror ? 18 : -18), reference.H[1] + ((reference.C[1] - reference.H[1]) * 0.68)],
          }
        : { T: [reference.T[0], 174] };
      const referenceValue = field => numberValue(inputProfile.values?.[field] ?? inputProfile[`${field}Cm`]);
      const referenceMeasure = (field, x, y, transform = '') => {
        const value = referenceValue(field);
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
      const daMid = [(reference.D[0] + reference.A[0]) / 2, (reference.D[1] + reference.A[1]) / 2];
      return `<svg class="stair-design-svg stair-design-reference" viewBox="0 0 420 190" role="img" aria-label="Panduan titik tangga ${directionLabel}">
        <text x="210" y="20" text-anchor="middle" class="stair-reference-title">Panduan titik • ${directionLabel}</text>
        <path d="${referencePath}" fill="rgba(56,189,248,.07)" stroke="currentColor" stroke-width="1.7" opacity="0.78"/>
        <line x1="${reference.A[0]}" y1="${reference.A[1]}" x2="${reference.T[0]}" y2="${reference.T[1]}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5"/>
        <line x1="${reference.H[0]}" y1="${reference.H[1]}" x2="${reference.C[0]}" y2="${reference.C[1]}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5"/>
        ${referenceMeasure('ab', (reference.A[0] + reference.B[0]) / 2, 37)}
        ${referenceMeasure('at', reference.T[0] + (mirror ? -10 : 10), (reference.A[1] + reference.T[1]) / 2, `rotate(-90 ${decimal(reference.T[0] + (mirror ? -10 : 10))} ${decimal((reference.A[1] + reference.T[1]) / 2)})`)}
        ${referenceMeasure('bc', bcMid[0] + (mirror ? -14 : 14), bcMid[1], `rotate(${decimal(referenceAngle(reference.B, reference.C))} ${decimal(bcMid[0] + (mirror ? -14 : 14))} ${decimal(bcMid[1])})`)}
        ${referenceMeasure('dt', (reference.D[0] + reference.T[0]) / 2, reference.D[1] - 8)}
        ${customFields.has('cd') ? referenceMeasure('cd', (reference.D[0] + reference.C[0]) / 2, 181) : ''}
        ${customFields.has('da') ? referenceMeasure('da', daMid[0] + (mirror ? 14 : -14), daMid[1], `rotate(${decimal(referenceAngle(reference.D, reference.A))} ${decimal(daMid[0] + (mirror ? 14 : -14))} ${decimal(daMid[1])})`) : ''}
        ${customFields.has('ch') ? referenceMeasure('ch', reference.H[0] + (mirror ? 10 : -10), (reference.H[1] + reference.C[1]) / 2, `rotate(-90 ${decimal(reference.H[0] + (mirror ? 10 : -10))} ${decimal((reference.H[1] + reference.C[1]) / 2)})`) : ''}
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
    const bcMid = [(named.B[0] + named.C[0]) / 2, (named.B[1] + named.C[1]) / 2];
    const cdMid = [(named.D[0] + named.C[0]) / 2, (named.D[1] + named.C[1]) / 2];
    const daMid = [(named.D[0] + named.A[0]) / 2, (named.D[1] + named.A[1]) / 2];
    const chMid = [(named.H[0] + named.C[0]) / 2, (named.H[1] + named.C[1]) / 2];
    // Caption: sudut teks sisi dinormalisasi agar tetap terbaca dan searah garis miringnya.
    const readableTextAngle = (from, to) => {
      let angle = Math.atan2(to[1] - from[1], to[0] - from[0]) * (180 / Math.PI);
      if (angle > 90) angle -= 180;
      if (angle < -90) angle += 180;
      return angle;
    };
    const bcTextAngle = readableTextAngle(named.B, named.C);
    const cdTextAngle = readableTextAngle(named.D, named.C);
    const daTextAngle = readableTextAngle(named.D, named.A);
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
    const guideLabels = customFields.has('ch')
      ? {
          T: [pointT[0], bottomDimensionY + 4],
          T2: [named.H[0] + (mirror ? 18 : -18), named.H[1] + ((named.C[1] - named.H[1]) * 0.68)],
        }
      : { T: [pointT[0], bottomDimensionY + 4] };

    return `<svg class="stair-design-svg" viewBox="0 0 420 225" role="img" aria-label="Preview profil tangga ${directionLabel}">
      <text x="210" y="18" text-anchor="middle">Profil tangga • ${directionLabel}</text>
      <rect class="stair-billing-box" data-billing-mode="${billing.mode}" x="${decimal(billingRect.left)}" y="${decimal(billingRect.top)}" width="${decimal(billingRect.right - billingRect.left)}" height="${decimal(billingRect.bottom - billingRect.top)}" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="6 6" vector-effect="non-scaling-stroke"><title>${billing.label} ${stairDisplayValue(billing.widthCm)} cm × ${stairDisplayValue(billing.heightCm)} cm</title></rect>
      <path class="stair-profile-cut" d="${cutPath}" fill="rgba(56,189,248,.10)" stroke="currentColor" stroke-width="2.2" vector-effect="non-scaling-stroke"/>
      <line class="stair-at-guide" x1="${decimal(named.A[0])}" y1="${decimal(named.A[1])}" x2="${decimal(pointT[0])}" y2="${decimal(pointT[1])}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5" vector-effect="non-scaling-stroke"/>
      <line class="stair-ch-guide" x1="${decimal(named.H[0])}" y1="${decimal(named.H[1])}" x2="${decimal(named.C[0])}" y2="${decimal(named.C[1])}" stroke="#94a3b8" stroke-width="0.6" stroke-dasharray="4 4" opacity="0.5" vector-effect="non-scaling-stroke"/>
      <text class="stair-measure-label stair-measure-ab" x="${decimal((named.A[0] + named.B[0]) / 2)}" y="${decimal(topDimensionY)}" text-anchor="middle">${abLabel}</text>
      ${customFields.has('cd') ? `<text class="stair-measure-label stair-measure-cd" x="${decimal(cdMid[0])}" y="${decimal(cdMid[1] + 16)}" text-anchor="middle" transform="rotate(${decimal(cdTextAngle)} ${decimal(cdMid[0])} ${decimal(cdMid[1] + 16)})">${cdLabel}</text>` : ''}
      <text class="stair-measure-label stair-measure-dt" x="${decimal((named.D[0] + pointT[0]) / 2)}" y="${decimal(dtDimensionY)}" text-anchor="middle">${dtLabel}</text>
      <text class="stair-measure-label stair-measure-at" x="${decimal(atDimensionX)}" y="${decimal((named.A[1] + pointT[1]) / 2)}" text-anchor="middle" transform="rotate(-90 ${decimal(atDimensionX)} ${decimal((named.A[1] + pointT[1]) / 2)})">${atLabel}</text>
      <text class="stair-measure-label stair-measure-bc" x="${decimal(bcMid[0] + (mirror ? -16 : 16))}" y="${decimal(bcMid[1])}" text-anchor="middle" transform="rotate(${decimal(bcTextAngle)} ${decimal(bcMid[0] + (mirror ? -16 : 16))} ${decimal(bcMid[1])})">${bcLabel}</text>
      ${customFields.has('da') ? `<text class="stair-measure-label stair-measure-da" x="${decimal(daMid[0] + (mirror ? 16 : -16))}" y="${decimal(daMid[1])}" text-anchor="middle" transform="rotate(${decimal(daTextAngle)} ${decimal(daMid[0] + (mirror ? 16 : -16))} ${decimal(daMid[1])})">${daLabel}</text>` : ''}
      ${customFields.has('ch') ? `<text class="stair-measure-label stair-measure-ch" x="${decimal(chMid[0] + (mirror ? -10 : 10))}" y="${decimal(chMid[1])}" text-anchor="middle" transform="rotate(-90 ${decimal(chMid[0] + (mirror ? -10 : 10))} ${decimal(chMid[1])})">${chLabel}</text>` : ''}
      ${Object.entries(pointLabels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle" font-weight="700" fill="#ef4444">${name}</text>`).join('')}
      ${Object.entries(guideLabels).map(([name, [x, y]]) => `<text class="stair-point-label stair-point-${name.toLowerCase()}" x="${decimal(x)}" y="${decimal(y)}" text-anchor="middle" font-weight="700" fill="#ef4444">${name}</text>`).join('')}
    </svg>`;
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
    stairDisplayValue,
    stairFieldLabel,
    itemType,
    itemNote,
    STAIR_PRIMARY_FIELDS,
    STAIR_CUSTOM_FIELDS,
    STAIR_CUSTOM_EDIT_FIELDS,
    STAIR_CORE_FIELDS,
    STAIR_PROFILE_FIELDS,
    STAIR_PROFILE_TOLERANCE_CM,
    rawStairProfileDimensions,
    stairCustomFields,
    stairProfileLinks,
    resolveStairProfileDimensions,
    persistResolvedStairProfile,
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
    stairPreviewSvg,
    safeFilename,
    sizeVectorFilename,
    download,
  });
});
