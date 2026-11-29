import React from 'react';
import {Composition} from 'remotion';
import {TikTokShowcase} from './tiktok-showcase.jsx';
import {
  COMPOSITION_ID,
  VIDEO_DURATION_FRAMES,
  VIDEO_FPS,
  VIDEO_HEIGHT,
  VIDEO_WIDTH,
} from './render-rules.mjs';

const defaultProps = {
  job: {orderNumber: 'JOB'},
  stages: [
    {
      label: 'Desain Referensi',
      src: 'stage-0.jpg',
      items: [{src: 'stage-0.jpg', width: 1080, height: 1920, entryDirection: 'left'}],
    },
    {label: 'Drawing', src: 'stage-1.jpg', items: [{src: 'stage-1.jpg', width: 1080, height: 1920}]},
    {label: 'Hasil Produksi', src: 'stage-2.jpg', items: [{src: 'stage-2.jpg', width: 1080, height: 1920}]},
  ],
  logoSrc: 'logo.png',
  audio: {
    src: 'music.mp3',
    durationSeconds: 180,
    startSeconds: 60,
    loop: false,
  },
  speedPromo: {visible: false, label: ''},
  durationSeconds: 27,
};

/** Caption komposisi: ukuran dan durasi dikunci agar semua output sesuai kontrak TikTok BCM. */
export const RemotionRoot = () => (
  <Composition
    id={COMPOSITION_ID}
    component={TikTokShowcase}
    durationInFrames={VIDEO_DURATION_FRAMES}
    fps={VIDEO_FPS}
    width={VIDEO_WIDTH}
    height={VIDEO_HEIGHT}
    defaultProps={defaultProps}
    calculateMetadata={({props}) => ({durationInFrames: Math.round(props.durationSeconds * VIDEO_FPS)})}
  />
);
