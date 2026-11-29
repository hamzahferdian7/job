import {randomInt} from 'node:crypto';
import {execFile} from 'node:child_process';
import {copyFile, mkdir, mkdtemp, readFile, rename, rm, stat, chmod} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {promisify} from 'node:util';
import {fileURLToPath} from 'node:url';
import {bundle} from '@remotion/bundler';
import {renderMedia, selectComposition} from '@remotion/renderer';
import {
  COMPOSITION_ID,
  pickAudioStartSeconds,
  pickReferenceEntryDirections,
} from '../src/render-rules.mjs';
import {hashRenderIdentity} from './output-hash.mjs';

const execFileAsync = promisify(execFile);
const packageRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let licenseKeyForRedaction = '';

const argumentValue = (name) => {
  const index = process.argv.indexOf(name);
  return index >= 0 ? process.argv[index + 1] : '';
};

const requireFile = async (candidate, label) => {
  const resolved = path.resolve(String(candidate || ''));
  const info = await stat(resolved).catch(() => null);
  if (!info?.isFile() || info.size <= 0) throw new Error(`${label} tidak ditemukan atau kosong`);
  return {path: resolved, size: info.size, mtimeMs: Math.floor(info.mtimeMs)};
};

/** Caption validasi: manifest hanya menerima tiga babak resmi dan path file lokal hasil PHP. */
const validateManifest = async (manifest) => {
  if (!manifest || manifest.version !== 2) throw new Error('Versi manifest Remotion tidak didukung');
  if (!Array.isArray(manifest.stages) || manifest.stages.length < 1 || manifest.stages.length > 3) {
    throw new Error('Manifest harus memuat satu sampai tiga babak');
  }
  const allowedLabels = ['Desain Referensi', 'Drawing', 'Hasil Produksi'];
  const durationSeconds = Number(manifest.duration_seconds);
  if (!Number.isInteger(durationSeconds) || durationSeconds < 4 || durationSeconds > 30) {
    throw new Error('Durasi video harus antara 4 dan 30 detik');
  }
  const stages = [];
  for (const stage of manifest.stages) {
    if (!allowedLabels.includes(stage.label)) throw new Error(`Label babak tidak valid: ${stage.label}`);
    const sources = Array.isArray(stage.sources) ? stage.sources : [];
    if (sources.length < 1 || sources.length > 20) throw new Error(`Jumlah aset ${stage.label} tidak valid`);
    if (stage.label !== 'Desain Referensi' && sources.length !== 1) {
      throw new Error(`${stage.label} hanya boleh memiliki satu aset`);
    }
    const files = [];
    for (const [index, source] of sources.entries()) {
      const width = Number(source?.width);
      const height = Number(source?.height);
      if (!Number.isInteger(width) || !Number.isInteger(height) || width < 1 || height < 1 || width > 20000 || height > 20000) {
        throw new Error(`Dimensi aset ${stage.label} #${index + 1} tidak valid`);
      }
      files.push({
        ...(await requireFile(source.source, `Aset ${stage.label} #${index + 1}`)),
        width,
        height,
      });
    }
    stages.push({label: stage.label, files});
  }
  const audio = await requireFile(manifest.audio?.source, 'Audio');
  const logo = manifest.logo?.source ? await requireFile(manifest.logo.source, 'Logo BCM') : null;
  const outputDir = path.resolve(String(manifest.output_dir || ''));
  if (path.extname(outputDir) !== '') throw new Error('Folder output Remotion tidak valid');
  const orderNumber = String(manifest.job?.order_number || '').trim();
  if (!orderNumber) throw new Error('Nomor order wajib ada di manifest');
  const speedLabel = String(manifest.speed_promo?.label || '').trim();
  const speedVisible = manifest.speed_promo?.visible === true && speedLabel !== '';
  return {stages, audio, logo, outputDir, orderNumber, speedLabel, speedVisible, durationSeconds};
};

/** Caption variasi render: arah masuk disimpan bersama aset agar hash dan ringkasan dapat melacak hasil acak. */
const assignReferenceDirections = (stages) => stages.map((stage) => {
  if (stage.label !== 'Desain Referensi') return stage;
  const directions = pickReferenceEntryDirections(stage.files.length, randomInt);
  return {
    ...stage,
    files: stage.files.map((file, index) => ({...file, entryDirection: directions[index]})),
  };
});

const probeAudioDuration = async (audioPath) => {
  const {stdout} = await execFileAsync('/usr/bin/ffprobe', [
    '-v', 'error',
    '-show_entries', 'format=duration',
    '-of', 'default=noprint_wrappers=1:nokey=1',
    audioPath,
  ]);
  const duration = Number.parseFloat(stdout.trim());
  if (!Number.isFinite(duration) || duration <= 0) throw new Error('Durasi audio tidak dapat dibaca');
  return duration;
};

const copyIntoPublic = async (source, publicDir, targetName) => {
  const target = path.join(publicDir, targetName);
  await copyFile(source, target);
  return targetName;
};

/** Caption hash: menit audio ikut identitas output agar tiap potongan dapat ditelusuri dari nama file. */
const outputHash = (validated, audioStartSeconds, audioDurationSeconds) => {
  const identity = {
    renderer: 'bcm-remotion-v7',
    composition: COMPOSITION_ID,
    duration: validated.durationSeconds,
    job: validated.orderNumber,
    stages: validated.stages.map((stage) => ({
      label: stage.label,
      files: stage.files.map((file) => ({
        size: file.size,
        mtimeMs: file.mtimeMs,
        width: file.width,
        height: file.height,
        entryDirection: file.entryDirection || '',
      })),
    })),
    audio: {
      size: validated.audio.size,
      mtimeMs: validated.audio.mtimeMs,
      durationSeconds: Number(audioDurationSeconds.toFixed(6)),
      startSeconds: audioStartSeconds,
    },
    logo: validated.logo ? {size: validated.logo.size, mtimeMs: validated.logo.mtimeMs} : null,
    speedPromo: {visible: validated.speedVisible, label: validated.speedLabel},
  };
  return hashRenderIdentity(identity);
};

const main = async () => {
  const manifestPath = argumentValue('--manifest');
  if (!manifestPath) throw new Error('Argumen --manifest wajib diisi');
  const configuredLicenseKey = String(process.env.REMOTION_LICENSE_KEY || '').trim();
  // Caption lisensi: usaha hingga tiga orang memakai token resmi Free License; key perusahaan tetap menang bila tersedia.
  const licenseKey = configuredLicenseKey || 'free-license';
  licenseKeyForRedaction = configuredLicenseKey;

  const manifest = JSON.parse(await readFile(path.resolve(manifestPath), 'utf8'));
  const validatedManifest = await validateManifest(manifest);
  const validated = {...validatedManifest, stages: assignReferenceDirections(validatedManifest.stages)};
  const audioDurationSeconds = await probeAudioDuration(validated.audio.path);
  const audioStartSeconds = pickAudioStartSeconds(audioDurationSeconds, validated.durationSeconds, randomInt);
  const hash = outputHash(validated, audioStartSeconds, audioDurationSeconds);
  const outputFile = path.join(validated.outputDir, `qc-music-${hash}.mp4`);
  const partialFile = path.join(validated.outputDir, `.qc-music-${hash}.${process.pid}.partial.mp4`);
  const stagingRoot = await mkdtemp(path.join(tmpdir(), 'bcm-remotion-'));
  const publicDir = path.join(stagingRoot, 'public');
  const cacheDir = path.join(stagingRoot, 'cache');

  await mkdir(validated.outputDir, {recursive: true, mode: 0o775});
  await mkdir(publicDir, {recursive: true, mode: 0o750});
  await mkdir(path.join(cacheDir, 'fontconfig'), {recursive: true, mode: 0o750});
  // Caption runtime: cache font per render memberi Chromium lokasi tulis yang pasti untuk akun www-data.
  process.env.XDG_CACHE_HOME = cacheDir;

  try {
    const stages = [];
    for (const [index, stage] of validated.stages.entries()) {
      const items = [];
      for (const [itemIndex, file] of stage.files.entries()) {
        const extension = path.extname(file.path).toLowerCase() || '.jpg';
        const src = await copyIntoPublic(file.path, publicDir, `stage-${index}-${itemIndex}${extension}`);
        items.push({
          src,
          width: file.width,
          height: file.height,
          entryDirection: file.entryDirection || '',
        });
      }
      stages.push({label: stage.label, src: items[0].src, items});
    }
    const audioExtension = path.extname(validated.audio.path).toLowerCase() || '.mp3';
    const audioSrc = await copyIntoPublic(validated.audio.path, publicDir, `music${audioExtension}`);
    const logoSrc = validated.logo
      ? await copyIntoPublic(validated.logo.path, publicDir, `logo${path.extname(validated.logo.path).toLowerCase() || '.png'}`)
      : '';

    const inputProps = {
      job: {orderNumber: validated.orderNumber},
      stages,
      logoSrc,
      audio: {
        src: audioSrc,
        durationSeconds: audioDurationSeconds,
        startSeconds: audioStartSeconds,
        loop: audioDurationSeconds < validated.durationSeconds,
      },
      speedPromo: {visible: validated.speedVisible, label: validated.speedLabel},
      durationSeconds: validated.durationSeconds,
    };

    const serveUrl = await bundle({
      entryPoint: path.join(packageRoot, 'src/index.jsx'),
      publicDir,
      webpackOverride: (config) => config,
    });
    const composition = await selectComposition({serveUrl, id: COMPOSITION_ID, inputProps, logLevel: 'error'});
    await renderMedia({
      composition,
      serveUrl,
      inputProps,
      codec: 'h264',
      audioCodec: 'aac',
      audioBitrate: '192k',
      pixelFormat: 'yuv420p',
      x264Preset: 'medium',
      crf: 18,
      outputLocation: partialFile,
      logLevel: 'error',
      licenseKey,
      // Caption stabilitas: satu tab dan capture biasa mencegah tile Chromium terpotong pada frame keluaran.
      concurrency: 1,
      disallowParallelEncoding: true,
    });
    const rendered = await stat(partialFile).catch(() => null);
    if (!rendered?.isFile() || rendered.size <= 1024) throw new Error('Remotion tidak menghasilkan MP4 yang valid');
    await rename(partialFile, outputFile);
    await chmod(outputFile, 0o664);
    process.stdout.write(`REMOTION_SUMMARY=${JSON.stringify({
      output_path: outputFile,
      output_hash: hash,
      audio_start_seconds: audioStartSeconds,
      audio_duration_seconds: Number(audioDurationSeconds.toFixed(3)),
      duration_seconds: validated.durationSeconds,
      looped_audio: audioDurationSeconds < validated.durationSeconds,
      reference_entry_directions: stages
        .find((stage) => stage.label === 'Desain Referensi')?.items
        .map((item) => item.entryDirection) || [],
    })}\n`);
  } finally {
    await rm(partialFile, {force: true}).catch(() => undefined);
    await rm(stagingRoot, {recursive: true, force: true}).catch(() => undefined);
  }
};

main().catch((error) => {
  const rawMessage = error instanceof Error ? error.message : String(error);
  const message = licenseKeyForRedaction
    ? rawMessage.split(licenseKeyForRedaction).join('[key dirahasiakan]')
    : rawMessage;
  process.stderr.write(`Render Remotion gagal: ${message}\n`);
  process.exitCode = 1;
});
