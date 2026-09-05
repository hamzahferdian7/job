'use strict';

const fs = require('fs');
const path = require('path');

// Caption: tes kontrak statis menjaga form publik, dashboard, dan transaksi SQ tetap tersambung.
const root = path.resolve(__dirname, '..');
const publicForm = fs.readFileSync(path.join(root, 'form-pelanggan', 'index.html'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const api = fs.readFileSync(path.join(root, 'japi', 'customer-requests.php'), 'utf8');
const repository = fs.readFileSync(path.join(root, 'app', 'CustomerRequest', 'CustomerRequestRepository.php'), 'utf8');
const sqApi = fs.readFileSync(path.join(root, 'japi', 'sq.php'), 'utf8');

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

assert(publicForm.includes('navigator.geolocation.getCurrentPosition'), 'Form publik wajib mengambil koordinat perangkat.');
assert(!publicForm.includes('navigator.contacts'), 'Form publik dilarang mengakses kontak perangkat.');
assert(!publicForm.includes('id="gpsCard"') && !publicForm.includes('Izinkan & Ambil GPS'), 'Form pelanggan tidak boleh menampilkan panel atau tombol GPS.');
assert(!/data-key=["'](?:harga|total)|id=["'][^"']*(?:Harga|Price)/i.test(publicForm), 'Form publik tidak boleh memiliki input harga.');
assert(publicForm.includes("'/japi/customer-requests.php?token='"), 'Form publik belum terhubung ke endpoint token.');
assert(publicForm.includes('meta name="referrer" content="no-referrer"'), 'Token link harus dilindungi dari header Referer eksternal.');

assert(dashboard.includes('id="btnCustomerForm"'), 'Tombol link form belum ada di dashboard.');
assert(dashboard.includes("id: 'SQ_CUSTOMER_REQUEST'"), 'Badge Form Pelanggan belum masuk halaman utama.');
assert(dashboard.includes('showCustomerRequests'), 'Daftar inbox pelanggan belum terpasang.');
assert(dashboard.includes('customer_request_id'), 'Konversi dashboard belum mengirim ID request ke SQ.');
assert(dashboard.includes('pendingCustomerRequestId && total <= 0'), 'Form pelanggan tidak boleh ditutup menjadi SQ sebelum harga diisi.');

assert(repository.includes('owner_user_id=?'), 'Query inbox wajib memfilter ID pemilik.');
assert(repository.includes("status='QUOTED'"), 'Repository belum menandai request selesai menjadi SQ.');
assert(repository.includes("'harga_m2' => ''"), 'Repository wajib membuang harga kiriman browser.');
assert(api.includes("notifySSE('customer_request_changed'"), 'Endpoint belum memberi notifikasi real-time.');
assert(api.includes('customerRequestPublicUrl'), 'Endpoint belum menjamin link HTTPS publik yang stabil.');
assert(sqApi.includes('lockForConversion'), 'SQ belum mengunci request sebelum konversi.');
assert(sqApi.includes('markConverted'), 'SQ belum menutup request dalam alur konversi.');
assert(sqApi.includes('$pdo->beginTransaction()'), 'Konversi request ke SQ wajib transaksional.');

console.log('customer-request-contract.test.js: OK');
