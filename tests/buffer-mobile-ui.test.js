const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const bufferApiSource = fs.readFileSync(path.join(__dirname, '..', 'japi', 'buffer.php'), 'utf8');

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

// Caption: kontrak ini menjaga navigasi Pengaturan tetap dapat digeser pada layar ponsel.
assert(source.includes('class="modal settings-modal"'), 'Modal Pengaturan wajib memakai layout responsif');
assert(source.includes('class="settings-tabs"'), 'Tab Pengaturan wajib memakai wadah scroll horizontal');
assert(/@media \(max-width:640px\)[\s\S]*?\.buffer-form-grid,[\s\S]*?grid-template-columns:minmax\(0,1fr\)/.test(source), 'Grid Buffer wajib menjadi satu kolom di HP');

// Caption: empat judul berikut mencegah koneksi, channel, musik, dan composer bercampur dalam satu kartu padat.
for (const title of [
  '1. Koneksi Buffer',
  '2. Channel &amp; Publikasi',
  '3. Musik Video TikTok',
  '4. Kirim Manual (Composer)',
]) {
  assert(source.includes(title), `Grup Buffer hilang: ${title}`);
}

// Caption: semua kontrol penyimpanan lama harus tetap tersedia setelah markup dikelompokkan ulang.
for (const id of [
  'bufferApiKey',
  'bufferOrganizationId',
  'bufferDefaultMode',
  'bufferPublicBaseUrl',
  'bufferTikTokMusicVideoEnabled',
  'bufferTikTokMusicAudioPath',
  'bufferTikTokMusicDuration',
  'bufferTikTokMusicVideoMode',
  'bufferAudioUpload',
  'bufferComposeText',
  'bufferComposeImageUrl',
  'bufferComposeMode',
  'bufferComposeDue',
]) {
  assert(source.includes(`id="${id}"`), `Kontrol Buffer hilang: ${id}`);
}

// Caption: tombol segitiga, state permanen, masking key, dan pratinjau audio wajib tetap terhubung ke UI.
assert(source.includes("const BUFFER_GROUP_STATE_KEY = 'bufferGroupCollapsedV1'"), 'State buka/tutup Buffer wajib disimpan permanen');
assert(source.includes('class="buffer-group-toggle"'), 'Tombol segitiga show/hide wajib tersedia');
assert(source.includes('localStorage.setItem(BUFFER_GROUP_STATE_KEY'), 'Perubahan show/hide wajib disimpan ke localStorage');
assert(source.includes("cfg.api_key_masked || '********'"), 'API key tersimpan wajib tampil dalam bentuk tersamarkan');
assert(source.includes('toggleBufferAudioPreview'), 'Daftar lagu wajib menyediakan aksi putar/jeda');
assert(source.includes('Apa fungsi Composer?'), 'Composer wajib memiliki penjelasan di dalam aplikasi');

// Caption: dashboard hanya menampilkan alur Buffer yang aktif; pintu masuk TikTok langsung yang gagal tidak boleh muncul kembali.
assert(!source.includes('id="btnTikTokQc"'), 'Menu TikTok QC lama harus dihapus');
assert(!source.includes("setTimeout(() => { openTikTokQcModal(); }, 500)"), 'Callback OAuth lama tidak boleh membuka modal TikTok QC');
assert(source.includes('TikTok Buffer ke Status WhatsApp'), 'Lokasi toggle Status WA wajib dijelaskan di pengaturan Buffer');
assert(source.includes('href="https://whatsapp.barokahcncmadura.my.id/chat/?settings=buffer-status"'), 'Tombol Job wajib membuka toggle Status WA secara langsung');

// Caption: video yang sama wajib masuk callback WA dan tetap menghormati toggle milik layanan WhatsApp.
assert(bufferApiSource.includes('function bfMirrorTikTokVideoToWhatsApp'), 'Bridge video TikTok ke Status WA wajib tersedia');
assert(bufferApiSource.includes("/integrations/buffer/tiktok-video"), 'Bridge wajib memakai endpoint upload Status WA');
assert(bufferApiSource.includes('function bfSendPreparedQcStatus'), 'Foto Siap Jemput wajib punya jalur Status langsung sebelum Buffer');
assert(bufferApiSource.includes('CURLOPT_TIMEOUT => 600'), 'Bridge langsung wajib menunggu hasil kirim seluruh sesi');

console.log('buffer-mobile-ui: grup pengaturan dan layout HP terjaga');
