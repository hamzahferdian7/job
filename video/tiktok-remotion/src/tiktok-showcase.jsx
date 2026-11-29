import React from 'react';
import {Audio} from '@remotion/media';
import {
  AbsoluteFill,
  Easing,
  Img,
  Sequence,
  interpolate,
  staticFile,
  useCurrentFrame,
  useVideoConfig,
} from 'remotion';
import {LEGACY_FFMPEG_LAYOUT, referenceRowIndexes, sceneWindows} from './render-rules.mjs';

const colors = {
  navy: '#0b1220',
  panel: '#111c30',
  yellow: '#facc15',
  orange: '#f97316',
  white: '#f8fafc',
  muted: '#cbd5e1',
};

const clamp = {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'};
const ease = Easing.bezier(0.22, 1, 0.36, 1);
const referenceArea = {left: 72, top: 330, width: 876, height: 1150};
const glitterPalette = ['#fff7b2', '#facc15', '#fb7185', '#f472b6', '#c084fc', '#60a5fa', '#22d3ee', '#34d399', '#fb923c'];

/** Caption arah: nilai acak dari renderer diterjemahkan menjadi gerak masuk yang stabil pada setiap frame. */
const directionVector = (direction) => ({
  left: [-1, 0],
  right: [1, 0],
  top: [0, -1],
  bottom: [0, 1],
  'top-left': [-0.82, -0.72],
  'top-right': [0.82, -0.72],
  'bottom-left': [-0.82, 0.72],
  'bottom-right': [0.82, 0.72],
}[direction] || [-1, 0]);

/** Caption layout: baris terakhir melebar untuk mengisi bidang tanpa crop, distorsi, atau kotak kosong. */
const referenceLayout = (items) => {
  const rows = referenceRowIndexes(Math.max(1, items.length));
  const gap = items.length === 1 ? 0 : 28;
  const naturalRows = rows.map((indexes) => {
    const slotWidth = (referenceArea.width - (gap * (indexes.length - 1))) / indexes.length;
    const boxes = indexes.map((itemIndex) => {
      const item = items[itemIndex];
      const sourceWidth = Math.max(1, Number(item.width) || 1);
      const sourceHeight = Math.max(1, Number(item.height) || 1);
      return {
        itemIndex,
        width: slotWidth,
        height: slotWidth * (sourceHeight / sourceWidth),
      };
    });
    return {boxes, height: Math.max(...boxes.map((box) => box.height))};
  });
  const availableHeight = referenceArea.height - (gap * (naturalRows.length - 1));
  const naturalHeight = naturalRows.reduce((total, row) => total + row.height, 0);
  const scale = Math.min(1, availableHeight / naturalHeight);
  const scaledHeight = (naturalHeight * scale) + (gap * (naturalRows.length - 1));
  const layout = Array(items.length);
  let rowY = (referenceArea.height - scaledHeight) / 2;

  naturalRows.forEach((row) => {
    const rowHeight = row.height * scale;
    const rowWidth = row.boxes.reduce((total, box) => total + (box.width * scale), 0)
      + (gap * (row.boxes.length - 1));
    let boxX = (referenceArea.width - rowWidth) / 2;
    row.boxes.forEach((box) => {
      const width = box.width * scale;
      const height = box.height * scale;
      layout[box.itemIndex] = {
        x: boxX,
        y: rowY + ((rowHeight - height) / 2),
        width,
        height,
      };
      boxX += width + gap;
    });
    rowY += rowHeight + gap;
  });

  return layout;
};

/** Caption referensi: gambar datang bergiliran dari arah acak dan menetap pada grid tanpa panel tambahan. */
const ReferenceGallery = ({stage, frame, progress}) => {
  const items = Array.isArray(stage.items) && stage.items.length > 0
    ? stage.items
    : [{src: stage.src, width: 1, height: 1, entryDirection: 'left'}];
  const layout = referenceLayout(items);
  const arrivalGap = Math.max(16, Math.min(30, Math.floor(116 / items.length)));

  return (
    <div style={{position: 'absolute', ...referenceArea}}>
      {items.map((item, index) => {
        const arrivalStart = 14 + (index * arrivalGap);
        const arrival = interpolate(frame, [arrivalStart, arrivalStart + 24], [0, 1], {...clamp, easing: ease});
        const [directionX, directionY] = directionVector(item.entryDirection);
        const drift = Math.sin((progress * Math.PI) + (index * 0.7)) * 4;
        const box = layout[index];
        return (
          <div
            key={`${item.src}-${index}`}
            style={{
              position: 'absolute',
              left: box.x,
              top: box.y,
              width: box.width,
              height: box.height,
              overflow: 'hidden',
              border: '2px solid rgba(250,204,21,0.82)',
              opacity: arrival,
              transform: `translate(${directionX * (1 - arrival) * 250 + drift}px, ${directionY * (1 - arrival) * 210}px) scale(${interpolate(arrival, [0, 1], [0.965, 1])})`,
            }}
          >
            <Img src={staticFile(item.src)} style={{display: 'block', width: '100%', height: '100%'}} />
          </div>
        );
      })}
    </div>
  );
};

/** Caption Drawing: warna padat mempertegas gangguan reveal, lalu berhenti sebelum babak berakhir agar drawing kembali bersih. */
const DrawingInterference = ({frame}) => {
  const envelope = interpolate(frame, [4, 14, 190, 235], [0, 1, 0.86, 0], clamp);
  const bands = [8, 19, 30, 41, 52, 63, 74, 85, 94];
  return (
    <AbsoluteFill style={{pointerEvents: 'none', opacity: envelope}}>
      {bands.map((top, index) => {
        const bandColor = glitterPalette[(index * 2) % glitterPalette.length];
        const bandAccent = glitterPalette[((index * 2) + 3) % glitterPalette.length];
        return (
          <div
            key={`band-${top}`}
            style={{
              position: 'absolute',
              left: -90 + (Math.sin((frame * 0.42) + index) * 76),
              top: `${top}%`,
              width: '118%',
              height: index % 3 === 0 ? 5 : 2,
              background: `linear-gradient(90deg, transparent 0%, ${bandColor} 24%, ${bandAccent} 54%, transparent 86%)`,
              boxShadow: `0 0 10px ${bandColor}`,
              transform: `skewX(-16deg) scaleX(${0.72 + (0.28 * Math.abs(Math.sin((frame + index) * 0.24)))})`,
            }}
          />
        );
      })}
      {Array.from({length: 120}, (_, index) => {
        const phase = (frame * (0.13 + ((index % 4) * 0.018)) + (index * 0.31)) % 1;
        const blink = 1 - Math.abs((phase * 2) - 1);
        const size = 5 + ((index * 7) % 13);
        const glitterColor = glitterPalette[(index * 5) % glitterPalette.length];
        return (
          <div
            key={`glitter-${index}`}
            style={{
              position: 'absolute',
              left: `${7 + ((index * 29) % 87)}%`,
              top: `${6 + ((index * 43) % 88)}%`,
              width: size,
              height: size,
              backgroundColor: glitterColor,
              clipPath: index % 3 === 0
                ? 'polygon(50% 0, 61% 38%, 100% 50%, 61% 62%, 50% 100%, 39% 62%, 0 50%, 39% 38%)'
                : 'polygon(50% 0, 100% 50%, 50% 100%, 0 50%)',
              boxShadow: `0 0 ${size * 2.8}px ${glitterColor}`,
              opacity: 0.28 + (blink * 0.72),
              transform: `rotate(${45 + (frame * (2.4 + ((index % 5) * 0.35)))}deg) scale(${0.42 + (blink * 0.88)})`,
            }}
          />
        );
      })}
    </AbsoluteFill>
  );
};

/** Caption visual: lapisan foto yang sama memberi kedalaman tanpa menambah aset dekoratif. */
const Scene = ({stage, index, durationInFrames, overlap}) => {
  const frame = useCurrentFrame();
  const enter = interpolate(frame, [0, overlap || 1], [0, 1], {...clamp, easing: ease});
  const titleDuration = Math.min(durationInFrames - 1, Math.max(1, (overlap || 18) * 4));
  const titleEnter = interpolate(frame, [0, titleDuration], [0, 1], {...clamp, easing: ease});
  const exitStart = Math.max(overlap, durationInFrames - overlap);
  const exit = interpolate(frame, [exitStart, durationInFrames], [1, 0], {...clamp, easing: Easing.inOut(Easing.cubic)});
  const progress = interpolate(frame, [0, durationInFrames], [0, 1], clamp);
  const direction = index % 2 === 0 ? 1 : -1;
  const backgroundX = interpolate(progress, [0, 1], [-18 * direction, 18 * direction]);
  const foregroundX = interpolate(progress, [0, 1], [12 * direction, -12 * direction]);
  const scale = interpolate(progress, [0, 1], [1.075, 1.025]);
  const mask = interpolate(enter, [0, 1], [100, 0]);
  const isReference = stage.label === 'Desain Referensi';
  const isDrawing = stage.label === 'Drawing';
  // Caption transisi: babak baru memudar di atas babak lama agar batas waktu tidak berubah menjadi layar kosong.
  const layerOpacity = index === 0 ? exit : enter * exit;

  return (
    <AbsoluteFill style={{backgroundColor: colors.navy, opacity: layerOpacity}}>
      <Img
        src={staticFile(stage.src)}
        style={{
          position: 'absolute',
          inset: -50,
          width: 1180,
          height: 2020,
          objectFit: 'cover',
          filter: 'blur(34px) saturate(0.8) brightness(0.4)',
          transform: `translateX(${backgroundX}px) scale(1.06)`,
        }}
      />
      <AbsoluteFill style={{background: 'linear-gradient(180deg, rgba(7,12,22,0.5) 0%, rgba(7,12,22,0.08) 42%, rgba(7,12,22,0.76) 100%)'}} />

      {isReference ? (
        <ReferenceGallery stage={stage} frame={frame} progress={progress} />
      ) : (
        <div
          style={{
            position: 'absolute',
            ...referenceArea,
            overflow: 'hidden',
            borderRadius: 34,
            clipPath: `inset(0 ${mask}% 0 0 round 34px)`,
            boxShadow: '0 34px 90px rgba(0,0,0,0.38)',
            border: '1px solid rgba(255,255,255,0.28)',
            backgroundColor: colors.panel,
          }}
        >
          <Img
            src={staticFile(stage.src)}
            style={{
              width: '100%',
              height: '100%',
              objectFit: 'contain',
              transform: `translateX(${foregroundX}px) scale(${scale})`,
            }}
          />
          {isDrawing ? <DrawingInterference frame={frame} /> : null}
        </div>
      )}

      <div
        style={{
          position: 'absolute',
          left: 72,
          top: 234,
          color: colors.yellow,
          fontFamily: 'DejaVu Sans, Arial, sans-serif',
          fontSize: 48,
          fontWeight: 700,
          letterSpacing: -1.6,
          opacity: titleEnter,
          transform: `translateX(${interpolate(titleEnter, [0, 1], [-180, 0])}px)`,
        }}
      >
        {stage.label}
      </div>
      <div
        style={{
          position: 'absolute',
          right: 132,
          top: 260,
          width: 405,
          height: 2,
          backgroundColor: colors.yellow,
          transformOrigin: 'left center',
          transform: `scaleX(${titleEnter})`,
        }}
      />
    </AbsoluteFill>
  );
};

/** Caption identitas: No. JO dua kali lebih tinggi, lebih rendah, dan memakai RGB bergerak yang tetap terang di latar gelap. */
const Header = ({logoSrc, orderNumber}) => {
  const frame = useCurrentFrame();
  const {durationInFrames} = useVideoConfig();
  const rainbowPosition = interpolate(frame, [0, durationInFrames - 1], [0, 600], clamp);
  return (
    <>
      {logoSrc ? (
        <Img
          src={staticFile(logoSrc)}
          style={{
            position: 'absolute',
            left: LEGACY_FFMPEG_LAYOUT.logo.left,
            top: LEGACY_FFMPEG_LAYOUT.logo.top,
            width: LEGACY_FFMPEG_LAYOUT.logo.width,
            height: 'auto',
          }}
        />
      ) : null}
      <div
        style={{
          position: 'absolute',
          right: 72,
          top: 164,
          color: 'transparent',
          fontFamily: 'Algerian, "URW Bookman", "DejaVu Serif", serif',
          fontSize: 50,
          fontWeight: 700,
          lineHeight: 1,
          letterSpacing: 0.8,
          backgroundImage: 'linear-gradient(90deg, #ff365f 0%, #ffd84a 18%, #57ff92 38%, #45ddff 58%, #7c74ff 78%, #ff5cde 100%)',
          backgroundSize: '260% 100%',
          backgroundPosition: `${rainbowPosition}% 50%`,
          backgroundClip: 'text',
          WebkitBackgroundClip: 'text',
          WebkitTextFillColor: 'transparent',
          filter: 'drop-shadow(0 2px 8px rgba(0,0,0,0.78))',
        }}
      >
        {orderNumber}
      </div>
    </>
  );
};

/** Caption api panel: lidah api berada di atas pelat promo dan tidak mengganggu keterbacaan teks. */
const PanelFire = ({frame, reveal}) => {
  const fireReveal = interpolate(frame, [22, 42], [0, 1], clamp) * reveal;
  return (
    <div style={{position: 'absolute', left: 30, top: -40, width: 335, height: 48, zIndex: 5, pointerEvents: 'none'}}>
      <div
        style={{
          position: 'absolute',
          left: 5,
          right: 5,
          bottom: 0,
          height: 8,
          background: 'linear-gradient(90deg, transparent, rgba(249,115,22,0.85) 18%, #facc15 50%, rgba(249,115,22,0.85) 82%, transparent)',
          filter: 'blur(4px)',
          opacity: fireReveal,
        }}
      />
      {Array.from({length: 26}, (_, index) => {
        const phase = ((frame * 0.052) + (index * 0.091)) % 1;
        const width = 8 + (index % 5);
        return (
          <div
            key={`panel-flame-${index}`}
            style={{
              position: 'absolute',
              left: 4 + (index * 12.6),
              bottom: 1 + (phase * 7),
              width,
              height: 20 + ((index * 7) % 18),
              background: `linear-gradient(180deg, #fff8a6 0%, ${colors.yellow} 34%, ${colors.orange} 68%, #dc2626 100%)`,
              clipPath: 'polygon(50% 0, 86% 35%, 100% 72%, 70% 100%, 25% 94%, 0 66%, 20% 32%)',
              filter: 'drop-shadow(0 0 4px rgba(249,115,22,0.9))',
              opacity: fireReveal * (0.52 + ((1 - phase) * 0.46)),
              transformOrigin: 'bottom center',
              transform: `skewX(${index % 2 === 0 ? -10 : 10}deg) scaleY(${0.7 + ((1 - phase) * 0.46)})`,
            }}
          />
        );
      })}
    </div>
  );
};

/** Caption promosi: badge FFmpeg menjadi pelat industrial; kilat membuka panel dan api menyala di atasnya. */
const SpeedBadge = ({label}) => {
  const frame = useCurrentFrame();
  const reveal = interpolate(frame, [8, 26], [0, 1], {...clamp, easing: ease});
  const strike = interpolate(frame, [4, 12, 20, 28], [0, 1, 0.72, 0], clamp);
  const layout = LEGACY_FFMPEG_LAYOUT.speedBadge;
  return (
    <div
      style={{
        position: 'absolute',
        left: layout.left,
        top: layout.top,
        width: layout.width,
        height: layout.height,
        fontFamily: 'DejaVu Sans, Arial, sans-serif',
      }}
    >
      <div
        style={{
          position: 'absolute',
          left: 13,
          top: 0,
          width: 369,
          height: 105,
          background: 'linear-gradient(135deg, #fff3a0 0%, #facc15 36%, #f97316 100%)',
          clipPath: 'polygon(0 0, 92% 0, 100% 28%, 100% 100%, 8% 100%, 0 72%)',
          filter: 'drop-shadow(0 11px 18px rgba(0,0,0,0.5))',
          opacity: reveal,
          transformOrigin: 'left center',
          transform: `scaleX(${interpolate(reveal, [0, 1], [0.08, 1])})`,
        }}
      >
        <div
          style={{
            position: 'absolute',
            left: 3,
            top: 3,
            width: 363,
            height: 99,
            overflow: 'hidden',
            background: 'linear-gradient(118deg, #08101e 0%, #111f36 58%, #07101e 100%)',
            clipPath: 'polygon(0 0, 92% 0, 100% 27%, 100% 100%, 8% 100%, 0 72%)',
          }}
        >
          <div style={{position: 'absolute', left: 0, top: 0, width: 168, height: 99, background: 'linear-gradient(105deg, rgba(255,255,255,0.12), transparent 62%)', transform: 'skewX(-18deg) translateX(-34px)'}} />
          <div style={{position: 'absolute', left: 15, right: 26, bottom: 7, height: 3, background: 'linear-gradient(90deg, #facc15 0%, #f97316 68%, transparent 100%)'}} />
        </div>
      </div>

      <svg
        width="395"
        height="155"
        viewBox="0 0 395 155"
        style={{position: 'absolute', left: 0, top: -30, opacity: strike, overflow: 'visible'}}
      >
        <path
          d="M 8 6 L 60 58 L 38 74 L 104 128"
          fill="none"
          stroke="#fff7b2"
          strokeWidth="5"
          strokeLinecap="round"
          strokeLinejoin="round"
          strokeDasharray="190"
          strokeDashoffset={190 * (1 - strike)}
          style={{filter: 'drop-shadow(0 0 10px #facc15)'}}
        />
      </svg>

      <div
        style={{
          position: 'absolute',
          left: 17.5,
          top: 24,
          width: 56,
          height: 56,
          background: 'linear-gradient(145deg, #fff7a8 0%, #facc15 46%, #f97316 100%)',
          clipPath: 'polygon(25% 0, 75% 0, 100% 25%, 100% 75%, 75% 100%, 25% 100%, 0 75%, 0 25%)',
          border: '1px solid rgba(255,255,255,0.72)',
          boxShadow: `0 0 ${8 + (strike * 24)}px rgba(250,204,21,${0.35 + (strike * 0.55)})`,
          opacity: reveal,
        }}
      >
        <div
          style={{
            position: 'absolute',
            left: 14,
            top: 8,
            width: 30,
            height: 40,
            backgroundColor: colors.navy,
            clipPath: 'polygon(48% 0, 100% 0, 64% 42%, 88% 42%, 20% 100%, 37% 56%, 8% 56%)',
          }}
        />
      </div>

      <div
        style={{
          position: 'absolute',
          left: 85,
          top: 14,
          color: colors.white,
          fontSize: 18,
          fontWeight: 700,
          lineHeight: '24px',
          letterSpacing: 0.6,
          opacity: reveal,
        }}
      >
        Pengerjaan cepat
      </div>
      <div
        style={{
          position: 'absolute',
          left: 85,
          top: 43,
          color: colors.yellow,
          fontSize: 25,
          fontWeight: 800,
          lineHeight: '30px',
          letterSpacing: 0.3,
          textTransform: 'uppercase',
          textShadow: '0 2px 8px rgba(0,0,0,0.72)',
          opacity: reveal,
        }}
      >
        Hanya {label}
      </div>
      <PanelFire frame={frame} reveal={reveal} />
    </div>
  );
};

/** Caption audio: fade memakai timeline global agar loop tidak mengulang fade di tengah video. */
const Music = ({audio}) => {
  const frame = useCurrentFrame();
  const {fps, durationInFrames} = useVideoConfig();
  const fadeFrames = Math.round(fps * 0.65);
  const volume = interpolate(
    frame,
    [0, fadeFrames, durationInFrames - fadeFrames, durationInFrames - 1],
    [0, 0.72, 0.72, 0],
    clamp,
  );
  const sourceFrames = Math.max(1, Math.floor(audio.durationSeconds * fps));
  return (
    <Audio
      src={staticFile(audio.src)}
      trimBefore={Math.round(audio.startSeconds * fps)}
      durationInFrames={audio.loop ? sourceFrames : durationInFrames}
      loop={audio.loop}
      volume={volume}
      onError={() => 'fail'}
    />
  );
};

/** Caption utama: seluruh lapisan tetap di ruang aman agar UI TikTok tidak menutup informasi penting. */
export const TikTokShowcase = ({job, stages, logoSrc, audio, speedPromo}) => {
  const {durationInFrames} = useVideoConfig();
  const windows = sceneWindows(stages.length, durationInFrames);
  return (
    <AbsoluteFill style={{backgroundColor: colors.navy}}>
      {stages.map((stage, index) => (
        <Sequence key={`${stage.label}-${index}`} from={windows[index].from} durationInFrames={windows[index].durationInFrames}>
          <Scene
            stage={stage}
            index={index}
            durationInFrames={windows[index].durationInFrames}
            overlap={windows[index].overlap}
          />
        </Sequence>
      ))}
      <Header logoSrc={logoSrc} orderNumber={job.orderNumber} />
      {speedPromo.visible ? <SpeedBadge label={speedPromo.label} /> : null}
      <Music audio={audio} />
    </AbsoluteFill>
  );
};
