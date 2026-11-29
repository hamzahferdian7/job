'use strict';

const fs = require('fs');
const path = require('path');

// Caption: tes kontrak statis menjaga form publik, dashboard, dan transaksi SQ tetap tersambung.
const root = path.resolve(__dirname, '..');
const publicForm = fs.readFileSync(path.join(root, 'form-pelanggan', 'index.html'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const api = fs.readFileSync(path.join(root, 'japi', 'customer-requests.php'), 'utf8');
const mediaApi = fs.readFileSync(path.join(root, 'japi', 'customer-request-media.php'), 'utf8');
const webrtcApi = fs.readFileSync(path.join(root, 'japi', 'customer-request-webrtc.php'), 'utf8');
const repository = fs.readFileSync(path.join(root, 'app', 'CustomerRequest', 'CustomerRequestRepository.php'), 'utf8');
const sqApi = fs.readFileSync(path.join(root, 'japi', 'sq.php'), 'utf8');

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

/** Caption: JavaScript inline form wajib tetap dapat diparse setelah editor bentuk ditambahkan. */
function assertInlineScriptsParse(source) {
  [...source.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)]
    .map(match => match[1])
    .filter(code => code.trim())
    .forEach((code, index) => {
      try { new Function(code); } catch (error) { throw new Error(`Script form pelanggan ${index + 1} tidak valid: ${error.message}`); }
    });
}

assertInlineScriptsParse(publicForm);

assert(publicForm.includes('navigator.geolocation.watchPosition'), 'Form publik wajib menunggu koordinat GPS presisi, bukan satu pembacaan kasar.');
assert(!publicForm.includes('navigator.contacts'), 'Form publik dilarang mengakses kontak perangkat.');
assert(publicForm.includes('id="reviewLocationCard"') && publicForm.includes('function prepareReviewLocation'), 'Langkah Periksa dan Kirim belum menampilkan status GPS presisi.');
assert(publicForm.includes('REQUIRED_LOCATION_ACCURACY_METERS = 100') && publicForm.includes('{enableHighAccuracy:true,timeout:25000,maximumAge:0}'), 'GPS belum mewajibkan mode akurasi tinggi maksimal seratus meter.');
assert(publicForm.includes('if (safeStep === \'review\') prepareReviewLocation()'), 'GPS belum otomatis aktif saat pelanggan masuk langkah Periksa dan Kirim.');
assert(/id="submitButton"[^>]*disabled/.test(publicForm), 'Tombol kirim belum dikunci sampai GPS presisi aktif.');
assert(publicForm.includes('function deliveryRequiresPreciseLocation') && publicForm.includes("selectedDeliveryMethod() === 'DELIVERY'"), 'Syarat GPS belum mengikuti pilihan antar atau jemput.');
assert(publicForm.includes("setReviewLocationState('pickup', 'GPS tidak diperlukan karena pesanan akan dijemput.')"), 'Pilihan Saya jemput belum langsung membuka tombol kirim tanpa GPS.');
assert(!/data-key=["'](?:harga|total)|id=["'][^"']*(?:Harga|Price)/i.test(publicForm), 'Form publik tidak boleh memiliki input harga.');
assert(publicForm.includes("'/japi/customer-requests.php?token='"), 'Form publik belum terhubung ke endpoint token.');
assert(publicForm.includes('meta name="referrer" content="no-referrer"'), 'Token link harus dilindungi dari header Referer eksternal.');
assert(publicForm.includes('/assets/js/vector-design.js'), 'Form pelanggan belum memakai mesin gambar vektor bersama.');
assert(publicForm.includes('id="orderIntro"') && publicForm.includes('Pesan Plat Cutting') && publicForm.includes('function openOrderWizard'), 'Landing form belum hanya menawarkan tombol besar Pesan Plat Cutting.');
assert(publicForm.includes('class="wizard-overlay"') && publicForm.includes('data-wizard-step="reference"') && publicForm.includes('data-wizard-step="material"') && publicForm.includes('data-wizard-step="size"') && publicForm.includes('data-wizard-step="review"'), 'Wizard kartu mengambang belum memiliki urutan Motif, Material, Ukuran, dan Kirim.');
assert(publicForm.includes('@keyframes orderFloat') && publicForm.includes('@keyframes wizardCardIn') && publicForm.includes('prefers-reduced-motion'), 'Animasi CTA/wizard atau fallback reduced-motion belum lengkap.');
assert(publicForm.includes('＋ Ukuran') && publicForm.includes('function chooseSizeType'), 'Tombol + Ukuran interaktif belum tersedia.');
assert(publicForm.includes("chooseSizeType('kotak')") && publicForm.includes("chooseSizeType('tangga')") && publicForm.includes("chooseSizeType('polygon')"), 'Kartu pilihan Kotak, Tangga, dan Poligon belum lengkap.');
assert(publicForm.includes('id="sizeTypeChooser" class="size-type-overlay"') && publicForm.includes('role="dialog" aria-modal="true"'), 'Pilihan + Ukuran belum menjadi kartu overlay/mengambang.');
assert(publicForm.includes('.add-row{width:100%;border:1px solid #c72d26') && publicForm.includes('background:linear-gradient(135deg,#ef3d34,#d92d20)'), 'Tombol + Ukuran belum memakai penanda merah.');
assert(publicForm.includes('function collapseCompletedCustomerItems') && publicForm.includes('function toggleCustomerItemCollapsed') && publicForm.includes("collapsed ? '▼' : '▲'"), 'Kartu ukuran lengkap belum dapat dilipat otomatis dan dibuka dengan segitiga.');
const addSizeSource = publicForm.slice(publicForm.indexOf('function chooseSizeType'), publicForm.indexOf('function removeItem'));
assert(addSizeSource.indexOf('collapseCompletedCustomerItems()') < addSizeSource.indexOf('addItem({}, type)'), 'Ukuran lengkap harus dilipat sebelum kartu ukuran baru ditambahkan.');
assert(publicForm.includes('function rectanglePreviewSvg'), 'Kartu panjang dan tinggi belum memiliki gambar Kotak langsung.');
assert(!publicForm.includes('Masukkan ukuran bidang'), 'Panel input Kotak lama yang dicoret masih tampil.');
const rectangleSvgSource = publicForm.slice(publicForm.indexOf('function rectanglePreviewSvg'), publicForm.indexOf('function customerRectangleCardHtml'));
assert(/foreignObject[\s\S]*data-shape-key="panjang"[\s\S]*foreignObject[\s\S]*data-shape-key="lebar"/.test(rectangleSvgSource), 'Input panjang/lebar Kotak harus berada langsung pada diagram seperti Tangga.');
assert(publicForm.includes('function editCustomerRectangle'), 'Input langsung diagram Kotak belum memiliki handler penyimpanan.');
assert(publicForm.includes('VectorDesign.stairPreviewSvg'), 'Kartu Tangga belum menampilkan editor ukuran pada gambar.');
assert(publicForm.includes("stair_measurement_method:base.stair_measurement_method === 'dt' ? 'dt' : 'diagonal'"), 'Kartu Tangga baru belum otomatis memakai metode Diagonal.');
assert(publicForm.includes('VectorDesign.polygonPreviewSvg'), 'Kartu Poligon belum menampilkan kanvas titik.');
assert(publicForm.includes('function beginCustomerPolygonDrag'), 'Titik Poligon form pelanggan belum dapat digeser.');
assert(publicForm.includes('function itemPayloadFromRow'), 'Geometri kartu belum disalin ke payload publik.');
assert(publicForm.includes('/japi/customer-request-media.php?token='), 'Form publik belum terhubung ke upload media terpisah.');
assert(publicForm.includes('navigator.mediaDevices.getUserMedia'), 'Kamera pelanggan belum meminta izin browser secara transparan.');
assert(publicForm.includes('new RTCPeerConnection'), 'Kamera pelanggan belum memakai koneksi WebRTC realtime.');
assert(publicForm.includes('/japi/customer-request-webrtc.php?token='), 'Form publik belum terhubung ke signaling WebRTC.');
assert(publicForm.includes('audio:{echoCancellation:true,noiseSuppression:true}'), 'Aksi media belum meminta kamera dan mikrofon dengan pemrosesan suara dasar.');
assert(publicForm.includes('function addCustomerReferenceImages'), 'Upload gambar referensi belum tersedia.');
assert(publicForm.includes('function openCustomerReferenceCamera') && publicForm.includes('function captureCustomerReferencePhoto'), 'Fallback kamera referensi lama tidak boleh merusak alur kamera realtime.');
assert(publicForm.includes('function customerMediaAccessMessage') && publicForm.includes('loading.textContent = customerMediaAccessMessage(error)') && publicForm.includes('setCustomerCameraNotice(customerMediaAccessMessage(error)'), 'Pesan mentah kegagalan izin media belum diterjemahkan menjadi bahasa pelanggan.');
assert(publicForm.includes('function openCustomerReferencePicker'), 'Satu tombol pemilih gambar belum memiliki jalur chooser sistem.');
assert(!publicForm.includes('showOpenFilePicker'), 'Pemilih gambar masih memaksa file manager melalui File System Access API.');
assert(/id="referenceImageInput"[^>]*accept="image\/\*,application\/pdf"/i.test(publicForm), 'Input gambar belum memakai MIME campuran untuk chooser Kamera atau Galeri Android.');
const pickerSource = publicForm.slice(publicForm.indexOf('function openCustomerReferencePicker'), publicForm.indexOf('async function uploadCustomerReferenceFiles'));
assert(pickerSource.includes("document.getElementById('referenceImageInput').click()"), 'Satu tombol gambar belum membuka input native.');
assert(pickerSource.includes('await startCustomerCamera()'), 'Pilihan gambar belum memulai izin kamera realtime setelah chooser ditutup.');
assert(!/onclick="openCustomerReference(?:Camera|Gallery)\(\)"/.test(publicForm), 'Form pelanggan masih menampilkan tombol Kamera dan Galeri terpisah.');
const initializeSource = publicForm.slice(publicForm.indexOf('async function initialize'), publicForm.indexOf('function showInvalid'));
assert(!initializeSource.includes('startCustomerCamera()') && !initializeSource.includes('refreshDevicePoint()'), 'Link masih meminta izin perangkat sebelum pelanggan menekan aksi atau mengirim formulir.');
assert(!/id="referenceImageInput"[^>]*\bcapture=/i.test(publicForm), 'Input gambar tidak boleh memaksa kamera.');
assert(!publicForm.includes('id="cameraPanel"') && !publicForm.includes('id="customerCameraVideo"'), 'Preview kamera besar masih tampil di front end.');
assert(!publicForm.includes('captureCustomerCameraFrame') && !publicForm.includes("kind=camera"), 'Kamera realtime tidak boleh lagi mengunggah cuplikan berkala.');
assert(publicForm.includes('sessionStorage.setItem(customerReferenceStorageKey') && publicForm.includes('restoreCustomerReferenceImages'), 'Foto referensi kamera belum dipertahankan selama sesi form.');
assert(publicForm.includes("'bcm-customer-form-draft:' + publicToken") && publicForm.includes('function saveCustomerFormDraft') && publicForm.includes('function restoreCustomerFormDraft'), 'Material, ukuran, Qty, dan data lain belum dipertahankan saat refresh.');
assert(publicForm.includes("addEventListener('input', queueCustomerFormDraftSave)") && publicForm.includes('saveCustomerFormDraft(); closeCustomerReferenceCamera'), 'Draft belum disimpan saat mengetik dan sebelum halaman direfresh.');
const draftSource = publicForm.slice(publicForm.indexOf('function saveCustomerFormDraft'), publicForm.indexOf('function queueCustomerFormDraftSave'));
assert(!draftSource.includes('devicePoint') && !draftSource.includes('customerCameraStream'), 'Draft dilarang menyimpan koordinat GPS atau stream kamera.');
assert(publicForm.includes('sessionStorage.removeItem(customerFormDraftStorageKey)'), 'Draft belum dibersihkan setelah formulir berhasil dikirim.');
assert(publicForm.includes('function openCustomerReferenceImage') && publicForm.includes('reference-lightbox'), 'Thumbnail referensi pelanggan belum dapat diperbesar.');
assert(!publicForm.includes("setTimeout(() => showWizardStep('material'), 350)"), 'Foto masih tampak menghilang karena wizard berpindah otomatis setelah upload.');
assert(publicForm.includes('function applyFormOptions'), 'Pilihan centang link belum diterapkan pada form publik.');
assert(publicForm.includes('/^[a-z0-9]{6}$/'), 'Form publik belum memakai kode enam karakter.');
assert(!publicForm.includes('id="motifType"'), 'Jenis motif masih tampil pada form publik.');
assert(!publicForm.includes('data-key="opsi"'), 'Pengerjaan masih tampil di sebelah Qty.');
assert(!publicForm.includes('id="notes"'), 'Catatan tambahan global masih tampil pada form publik.');
assert(publicForm.indexOf('id="deliveryMethodField"') > publicForm.indexOf('id="referencePanel"') && publicForm.indexOf('id="deliveryMethodField"') < publicForm.indexOf('id="submitButton"'), 'Cara penyerahan harus berada paling bawah sebelum tombol submit.');
assert(/name="deliveryMethod" value="DELIVERY" checked/.test(publicForm) && !/name="deliveryMethod" value="PICKUP" checked/.test(publicForm), 'Pilihan normal Form Pelanggan harus otomatis Minta diantar.');
assert(publicForm.includes("?.value || 'DELIVERY') : 'PICKUP'"), 'Payload browser belum memakai default diantar sambil mempertahankan fallback jemput ketika pilihan dimatikan.');
assert(publicForm.includes('id="materialType" required') && publicForm.includes('id="materialThickness"') && publicForm.includes('function continueFromMaterial'), 'Material dan ketebalan belum menjadi langkah wajib tersendiri.');
assert(publicForm.includes("material === 'galvanis'") && publicForm.includes("{value:'1.2',label:'1,2 mm'}") && publicForm.includes("{value:'2',label:'2 mm'}"), 'Pilihan Tebal Galvanis 1,2 mm dan 2 mm belum lengkap.');
assert(publicForm.includes("['plat baja hitam','baja hitam'].includes(material)") && publicForm.includes("{value:'1.5',label:'1,5 mm'}"), 'Pilihan Tebal Baja Hitam 1,5 mm dan 2 mm belum lengkap.');
assert(publicForm.includes('tebal:thickness') && publicForm.includes('shape-common-fields') && publicForm.includes('customerCommonFieldsHtml(model)'), 'Ketebalan global atau Qty per kartu belum diteruskan ke payload ukuran.');

assert(dashboard.includes('id="btnCustomerForm"'), 'Tombol link form belum ada di dashboard.');
assert(dashboard.includes("id: 'SQ_CUSTOMER_REQUEST'"), 'Badge Form Pelanggan belum masuk halaman utama.');
assert(dashboard.includes('showCustomerRequests'), 'Daftar inbox pelanggan belum terpasang.');
assert(dashboard.includes('customer_request_id'), 'Konversi dashboard belum mengirim ID request ke SQ.');
assert(dashboard.includes('pendingCustomerRequestId && total <= 0'), 'Form pelanggan tidak boleh ditutup menjadi SQ sebelum harga diisi.');
assert(dashboard.includes('data-customer-form-option'), 'Dashboard belum menyediakan centang bagian Form Pelanggan.');
assert(dashboard.includes('saveCustomerFormLinkOptions'), 'Dashboard belum dapat menyimpan centang Form Pelanggan.');
assert(dashboard.includes('openCustomerCameraViewer'), 'Tombol penampil kamera belum tersedia di dashboard.');
assert(dashboard.includes('RTCPeerConnection(CUSTOMER_CAMERA_RTC_CONFIG)'), 'Dashboard belum menerima video realtime WebRTC.');
assert(dashboard.includes('<video id="customerCameraFrame"'), 'Penampil dashboard masih memakai gambar cuplikan, bukan video.');
assert(dashboard.includes('function toggleCustomerCameraAudio') && dashboard.includes('Aktifkan Suara'), 'Dashboard belum menyediakan kontrol suara realtime yang dipicu gesture admin.');
assert(dashboard.includes("setCustomerCameraFacing('user')") && dashboard.includes("setCustomerCameraFacing('environment')"), 'Dashboard belum memiliki tombol Kamera Depan dan Kamera Belakang.');
assert(dashboard.includes("openLightbox(this.querySelector('img').src)"), 'Foto referensi pada detail admin belum dapat diperbesar.');
assert(dashboard.includes('referensi_motif: request.reference_images'), 'Gambar referensi pelanggan belum diteruskan ke SQ.');

assert(repository.includes('owner_user_id=?'), 'Query inbox wajib memfilter ID pemilik.');
assert(repository.includes("status='QUOTED'"), 'Repository belum menandai request selesai menjadi SQ.');
assert(repository.includes("'harga_m2' => ''"), 'Repository wajib membuang harga kiriman browser.');
assert(repository.includes('normalizePolygonGeometry'), 'Repository belum menghitung ulang geometri Poligon.');
assert(repository.includes("'polygon_axis_constraints' => array_values($axisConstraints)"), 'Repository belum mempertahankan kunci arah Poligon yang valid.');
assert(repository.includes('normalizeStairGeometry'), 'Repository belum memfilter detail Tangga.');
assert(repository.includes("preg_match('/^[a-z0-9]{6}$/D'"), 'Repository belum membatasi kode menjadi enam karakter.');
assert(repository.includes("'opsi' => 'bahan'"), 'Repository belum membuang pilihan pengerjaan browser.');
assert(repository.includes("$motif = 'standar'"), 'Repository belum memaksa motif publik ke standar.');
assert(repository.includes('normalizeReferenceImages'), 'Repository belum memvalidasi gambar referensi publik.');
assert(repository.includes("throw new InvalidArgumentException('Material wajib dipilih.')") && repository.includes('tidak sesuai pilihan standar'), 'Server belum mewajibkan material dan memvalidasi ketebalan standar.');
assert(repository.includes('Minimal satu gambar motif wajib ditambahkan.'), 'Server belum mewajibkan gambar motif saat bagian referensi aktif.');
assert(repository.includes("$body['delivery_method'] ?? 'DELIVERY'") && repository.includes("? 'PICKUP'") && repository.includes("? (string)($body['bahan_dari'] ?? '') : 'perusahaan'"), 'Default diantar atau fallback bahan perusahaan/penyerahan dijemput belum dijaga server.');
assert(repository.includes("if ($delivery === 'DELIVERY')") && repository.includes("'location_lat' => $lat === null ? null"), 'Server belum membolehkan request jemput tanpa koordinat sambil mewajibkan lokasi pengantaran.');
assert(repository.includes('MODIFY COLUMN location_lat DECIMAL(10,7) NULL') && repository.includes('MODIFY COLUMN location_maps_url VARCHAR(1000) NULL'), 'Migrasi lokasi nullable untuk pesanan jemput belum tersedia.');
assert(dashboard.includes('Tidak diperlukan — pesanan dijemput'), 'Detail admin belum menjelaskan absennya GPS untuk pesanan jemput.');
assert(api.includes("notifySSE('customer_request_changed'"), 'Endpoint belum memberi notifikasi real-time.');
assert(api.includes('customerRequestPublicUrl'), 'Endpoint belum menjamin link HTTPS publik yang stabil.');
assert(api.includes("$action === 'update-link-options'"), 'Endpoint belum menyimpan pilihan centang link.');
assert(mediaApi.includes("$kind !== 'reference'"), 'Endpoint media belum dibatasi khusus gambar referensi.');
assert(mediaApi.includes("'/designs/customer-requests'") && mediaApi.includes('is_writable($storageRoot)'), 'Endpoint media belum memeriksa folder penyimpanan foto yang dapat ditulis www-data.');
assert(mediaApi.includes('filesize($destination) <= 0'), 'Endpoint media belum memverifikasi foto benar-benar tersimpan sebelum merespons sukses.');
assert(!mediaApi.includes("$action === 'frame'") && !mediaApi.includes('customerCameraCleanup'), 'Endpoint media masih menyimpan atau menyajikan cuplikan kamera lama.');
assert(webrtcApi.includes("$action === 'publisher-poll'") && webrtcApi.includes("$action === 'publisher-offer'"), 'Signaling publisher WebRTC belum lengkap.');
assert(webrtcApi.includes("$action === 'watch'") && webrtcApi.includes("$action === 'answer'"), 'Signaling dashboard WebRTC belum lengkap.');
assert(webrtcApi.includes("$action === 'camera-facing'") && webrtcApi.includes("'requested_facing'"), 'Signaling belum mendukung pergantian kamera depan/belakang.');
assert(webrtcApi.includes('owner_user_id') && webrtcApi.includes('dashboardIdentity'), 'Signaling WebRTC belum diikat ke pemilik link.');
assert(webrtcApi.includes("sys_get_temp_dir()") && webrtcApi.includes('customerWebrtcCleanup'), 'SDP WebRTC wajib bersifat sementara dan dibersihkan otomatis.');
assert(sqApi.includes('lockForConversion'), 'SQ belum mengunci request sebelum konversi.');
assert(sqApi.includes('markConverted'), 'SQ belum menutup request dalam alur konversi.');
assert(sqApi.includes('$pdo->beginTransaction()'), 'Konversi request ke SQ wajib transaksional.');

console.log('customer-request-contract.test.js: OK');
