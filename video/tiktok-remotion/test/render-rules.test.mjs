import assert from 'node:assert/strict';
import test from 'node:test';
import {
  LEGACY_FFMPEG_LAYOUT,
  VIDEO_DURATION_FRAMES,
  audioStartCandidates,
  pickAudioStartSeconds,
  pickReferenceEntryDirections,
  referenceRowIndexes,
  sceneWindows,
} from '../src/render-rules.mjs';
import {hashRenderIdentity} from '../scripts/output-hash.mjs';

test('audio 120 detik selalu mulai dari awal', () => {
  assert.deepEqual(audioStartCandidates(120, 27), [0]);
});

test('audio 121 detik hanya memilih menit yang menyisakan video penuh', () => {
  assert.deepEqual(audioStartCandidates(121, 27), [60]);
});

test('audio 150 detik dapat mulai pada menit satu atau dua', () => {
  assert.deepEqual(audioStartCandidates(150, 27), [60, 120]);
});

test('audio 519,6 detik memilih menit satu sampai delapan', () => {
  const candidates = audioStartCandidates(519.6, 27);
  assert.deepEqual(candidates, [60, 120, 180, 240, 300, 360, 420, 480]);
  assert.ok(candidates.every((seconds) => seconds % 60 === 0));
  assert.ok(candidates.every((seconds) => 519.6 - seconds >= 27));
});

test('pemilihan ulang dapat menghasilkan menit berbeda', () => {
  const first = pickAudioStartSeconds(519.6, 27, () => 0);
  const second = pickAudioStartSeconds(519.6, 27, () => 7);
  assert.equal(first, 60);
  assert.equal(second, 480);
  assert.notEqual(first, second);
  assert.notEqual(
    hashRenderIdentity({job: 'JO-1', audioStartSeconds: first}),
    hashRenderIdentity({job: 'JO-1', audioStartSeconds: second}),
  );
});

test('ukuran logo dan badge terkunci sama dengan renderer FFmpeg', () => {
  assert.deepEqual(LEGACY_FFMPEG_LAYOUT.logo, {left: 55, top: 40, width: 180});
  assert.deepEqual(LEGACY_FFMPEG_LAYOUT.speedBadge, {left: 342.5, top: 1535, width: 395, height: 105});
  assert.ok(Object.isFrozen(LEGACY_FFMPEG_LAYOUT));
  assert.ok(Object.isFrozen(LEGACY_FFMPEG_LAYOUT.logo));
});

test('referensi berurutan selalu datang dari arah berbeda', () => {
  const picks = [0, 0, 0, 0, 0];
  const directions = pickReferenceEntryDirections(5, () => picks.shift());
  assert.equal(directions.length, 5);
  for (let index = 1; index < directions.length; index += 1) {
    assert.notEqual(directions[index], directions[index - 1]);
  }
});

test('galeri mengisi bidang dengan gambar terakhir satu baris penuh', () => {
  assert.deepEqual(referenceRowIndexes(1), [[0]]);
  assert.deepEqual(referenceRowIndexes(2), [[0], [1]]);
  assert.deepEqual(referenceRowIndexes(3), [[0, 1], [2]]);
  assert.deepEqual(referenceRowIndexes(5), [[0, 1], [2, 3], [4]]);
});

test('tiga babak mengisi 27 detik dengan transisi tumpang tindih', () => {
  const windows = sceneWindows(3);
  assert.deepEqual(windows, [
    {from: 0, durationInFrames: 288, overlap: 18},
    {from: 270, durationInFrames: 288, overlap: 18},
    {from: 540, durationInFrames: 270, overlap: 18},
  ]);
  for (let index = 1; index < windows.length; index += 1) {
    const previousEnd = windows[index - 1].from + windows[index - 1].durationInFrames;
    assert.equal(windows[index].from, previousEnd - windows[index].overlap);
  }
  assert.equal(VIDEO_DURATION_FRAMES, 810);
});
