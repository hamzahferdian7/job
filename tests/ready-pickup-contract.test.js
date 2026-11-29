const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');

// Caption: kontrak sumber menjaga UI lembur dan marker pengiriman tetap terpasang
// tanpa membutuhkan login admin atau mengirim pesan WhatsApp saat pengujian.
function assertContract(condition, message) {
  if (!condition) throw new Error(message);
}

const html = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const upload = fs.readFileSync(path.join(root, 'upload-qc-photo.php'), 'utf8');
const delayed = fs.readFileSync(path.join(root, 'wa-delayed-customer.php'), 'utf8');
const database = fs.readFileSync(path.join(root, 'db.php'), 'utf8');

// Caption: setiap script inline dikompilasi agar kesalahan sintaks UI tertangkap oleh npm test.
const scriptPattern = /<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi;
let scriptMatch;
let scriptCount = 0;
while ((scriptMatch = scriptPattern.exec(html))) {
  scriptCount++;
  new Function(scriptMatch[1]);
}
assertContract(scriptCount > 0, 'Script inline dashboard tidak ditemukan.');

for (const expected of [
  'id="pickupOpen"',
  'id="pickupClose"',
  'id="pickupBreakStart"',
  'id="pickupBreakEnd"',
  'id="pickupOvertimeDate"',
  'function addPickupOvertime()',
  '/japi/holidays.php?schedule=1',
]) {
  assertContract(html.includes(expected), `Kontrak UI jadwal hilang: ${expected}`);
}

assertContract(upload.includes("'_ready_pickup_job_id' => $jobId"), 'Marker antrean harus ada pada upload QC.');
const statusSendAt = upload.indexOf('bfSendPreparedQcStatus($preparedMedia, $queueId)');
const bufferQueueAt = upload.indexOf('bfAutoQueueTikTokQcItem($pdo, $queueId, $preparedMedia)');
assertContract(statusSendAt >= 0, 'Foto Siap Jemput harus langsung dikirim ke Status WA.');
assertContract(bufferQueueAt > statusSendAt, 'Upload Status WA harus selesai dicoba sebelum upload Buffer dimulai.');
assertContract(!upload.includes('Video masuk antrean Status WA.'), 'Respons upload tidak boleh menyebut antrean Status WA.');
assertContract(delayed.includes("'_ready_pickup_job_id' => $jobId"), 'Marker antrean harus ada pada worker pelanggan.');
assertContract(
  database.split('readyPickupPrepareWaPayload').length >= 3,
  'Kiriman langsung dan retry antrean harus sama-sama menyegarkan jadwal pickup.'
);

console.log('ready-pickup-contract: UI, sintaks, dan pengiriman langsung terjaga');
