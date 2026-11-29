export const COMPOSITION_ID = 'BcmTikTokShowcase';
export const VIDEO_WIDTH = 1080;
export const VIDEO_HEIGHT = 1920;
export const VIDEO_FPS = 30;
export const VIDEO_DURATION_SECONDS = 27;
export const VIDEO_DURATION_FRAMES = VIDEO_FPS * VIDEO_DURATION_SECONDS;

/** Caption warisan FFmpeg: koordinat yang disetujui dikunci agar logo dan badge tidak bergeser pada revisi berikutnya. */
export const LEGACY_FFMPEG_LAYOUT = Object.freeze({
  logo: Object.freeze({left: 55, top: 40, width: 180}),
  speedBadge: Object.freeze({left: 342.5, top: 1535, width: 395, height: 105}),
});

export const REFERENCE_ENTRY_DIRECTIONS = Object.freeze([
  'left',
  'right',
  'top',
  'bottom',
  'top-left',
  'top-right',
  'bottom-left',
  'bottom-right',
]);

/**
 * Caption galeri: satu dan dua gambar memakai baris lebar, sedangkan jumlah
 * lebih besar dipasangkan agar gambar terakhir dapat mengisi satu baris penuh.
 */
export const referenceRowIndexes = (count) => {
  if (!Number.isInteger(count) || count < 1 || count > 20) {
    throw new Error('Jumlah referensi harus antara satu dan dua puluh');
  }
  if (count === 1) return [[0]];
  if (count === 2) return [[0], [1]];

  const rows = [];
  for (let index = 0; index < count; index += 2) {
    rows.push(index + 1 < count ? [index, index + 1] : [index]);
  }
  return rows;
};

/**
 * Aturan bisnis: lagu di atas dua menit dimulai pada menit utuh yang masih
 * menyisakan durasi cukup untuk video, sehingga audio tidak berakhir mendadak.
 */
export const audioStartCandidates = (audioDurationSeconds, videoDurationSeconds) => {
  if (!Number.isFinite(audioDurationSeconds) || audioDurationSeconds <= 0) {
    throw new Error('Durasi audio harus lebih dari nol');
  }
  if (!Number.isFinite(videoDurationSeconds) || videoDurationSeconds <= 0) {
    throw new Error('Durasi video harus lebih dari nol');
  }
  if (audioDurationSeconds <= 120) return [0];

  const latestMinute = Math.floor((audioDurationSeconds - videoDurationSeconds) / 60);
  if (latestMinute < 1) return [0];
  return Array.from({length: latestMinute}, (_, index) => (index + 1) * 60);
};

/** Caption troubleshooting: pemilih dapat disuntikkan agar batas acak dapat diuji deterministik. */
export const pickAudioStartSeconds = (
  audioDurationSeconds,
  videoDurationSeconds,
  pickIndex = (length) => Math.floor(Math.random() * length),
) => {
  const candidates = audioStartCandidates(audioDurationSeconds, videoDurationSeconds);
  const index = pickIndex(candidates.length);
  if (!Number.isInteger(index) || index < 0 || index >= candidates.length) {
    throw new Error('Pemilih offset audio menghasilkan indeks tidak valid');
  }
  return candidates[index];
};

/** Caption variasi: arah referensi dipilih ulang per render dan arah berurutan tidak pernah sama. */
export const pickReferenceEntryDirections = (
  count,
  pickIndex = (length) => Math.floor(Math.random() * length),
) => {
  if (!Number.isInteger(count) || count < 1 || count > 20) {
    throw new Error('Jumlah referensi harus antara satu dan dua puluh');
  }
  const result = [];
  for (let index = 0; index < count; index += 1) {
    const candidates = REFERENCE_ENTRY_DIRECTIONS.filter((direction) => direction !== result[index - 1]);
    const selectedIndex = pickIndex(candidates.length);
    if (!Number.isInteger(selectedIndex) || selectedIndex < 0 || selectedIndex >= candidates.length) {
      throw new Error('Pemilih arah referensi menghasilkan indeks tidak valid');
    }
    result.push(candidates[selectedIndex]);
  }
  return result;
};

/** Caption animasi: setiap babak berbagi ritme yang sama dan bertumpuk 18 frame saat transisi. */
export const sceneWindows = (stageCount, durationInFrames = VIDEO_DURATION_FRAMES) => {
  if (!Number.isInteger(stageCount) || stageCount < 1 || stageCount > 3) {
    throw new Error('Jumlah babak harus antara satu dan tiga');
  }
  const baseDuration = Math.floor(durationInFrames / stageCount);
  const overlap = stageCount > 1 ? 18 : 0;
  return Array.from({length: stageCount}, (_, index) => {
    const from = index * baseDuration;
    const remaining = durationInFrames - from;
    return {
      from,
      durationInFrames: Math.min(remaining, baseDuration + (index < stageCount - 1 ? overlap : 0)),
      overlap,
    };
  });
};
