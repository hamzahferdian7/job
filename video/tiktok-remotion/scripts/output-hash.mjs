import {createHash} from 'node:crypto';

/** Caption audit: hash identitas memudahkan penelusuran aset dan menit audio tanpa menyimpan path mentah. */
export const hashRenderIdentity = (identity) => (
  createHash('sha1').update(JSON.stringify(identity)).digest('hex').slice(0, 24)
);
