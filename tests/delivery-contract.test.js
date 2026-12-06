const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

/** Caption: assertion kontrak memastikan UI, API, dan privasi perjalanan tidak terpisah. */
function mustContain(file, needles) {
  const source = read(file);
  for (const needle of needles) {
    if (!source.includes(needle)) throw new Error(`${file} kehilangan kontrak: ${needle}`);
  }
}

/** Caption: elemen form lama tidak boleh muncul lagi setelah alamat pelanggan menjadi tujuan tunggal. */
function mustNotContain(file, needles) {
  const source = read(file);
  for (const needle of needles) {
    if (source.includes(needle)) throw new Error(`${file} masih memuat kontrak lama: ${needle}`);
  }
}

mustContain('db.php', ["'DALAM_PENGANTARAN'", "'delivery_tracking_active'", "'delivery_maps_url'", "'delivery_load_checklist'"]);
mustContain('japi/jobs.php', ['redactDeliveryLocation', "unset($job[$field])", 'delivery_scheduled_date', "$body['delivery_scheduled_date'] = $value === '' ? null : $value;", 'Alamat pelanggan wajib diisi untuk pengantaran', 'Pilih titik tujuan pada peta', "$body['delivery_address'] = trim"]);
// Caption: SQ dan nota menormalisasi tanggal kosong agar MySQL strict mode tidak menggagalkan penyimpanan.
mustContain('japi/sq.php', ["$body['delivery_scheduled_date'] = $value === '' ? null : $value;", 'sqStorageErrorMessage', 'Tanggal pengantaran tidak valid']);
mustContain('japi/delivery.php', ["action === 'start'", "action === 'load'", "action === 'location'", "action === 'arrive'", 'Foto barang saat tiba wajib diambil', 'Muatan belum lengkap:', 'Plat nomor {$number} belum diluluskan QC', "status NOT IN ('SELESAI','DELETE')", 'deliveryQcApprovedQuantities', 'deliveryGuardLoadChecklist', 'delivery_load_limits', 'FOR UPDATE', 'deliveryLoadSummary', 'deliveryLoadChecklistProgress', 'deliveryEstimatedDate', 'delivery_estimated_date', 'approved_design_url', 'payment_paid']);
mustContain('index.html', ['fDeliveryMethod', 'qtDeliveryMethod', 'fDeliveryMap', 'qtDeliveryMap', 'initDeliveryMap', 'tile.openstreetmap.org', 'map.attributionControl.setPrefix(false)', 'fDeliveryAreaQuery', 'qtDeliveryAreaQuery', '<label>Cari Lokasi</label>', 'Contoh: Pusat Plat Ukir Madura', 'searchDeliveryArea', 'showDeliveryArea', 'directPoint', 'parseMapsCoordinates(query)', '!3d(-?', 'Link tidak memuat koordinat', 'nominatim.openstreetmap.org/search', 'DELIVERY_GEOCODE_CACHE_KEY', '1000 - (Date.now()', 'isSpecificPlace', 'toggleDeliveryMapLayer', "L.control({ position:'topright' })", 'leaflet-control-layers-toggle', 'currentlySatellite', 'Tampilkan peta biasa', 'World_Imagery/MapServer/tile', 'World_Boundaries_and_Places/MapServer/tile', 'satelliteLabelsPane', 'delivery-place-label', "prefix === 'qt' ? 'qtAddress' : 'fAddress'", "delivery_scheduled_date: method === 'DELIVERY' ? (document.getElementById(prefix + 'DeliveryScheduleValue')?.value || null) : null", 'id="btnSaveSQ"', "toast('Gagal menyimpan SQ: ' + e.message", 'deliveryLive_', "id: 'DALAM_PENGANTARAN'", 'QC per Lembar', 'Qty yang sudah lolos dapat langsung dinaikkan', 'customer-fields-grid', 'customer-name-field', 'customer-address-field', 'data-delivery-selected', 'delivery-fields-panel', 'translateX(calc(100% + 4px))', 'prefers-reduced-motion:reduce', "toggleAttribute('inert'", "setAttribute('aria-pressed'", "job_driver"]);
mustNotContain('index.html', ['id="fDeliveryScheduled"', 'id="qtDeliveryScheduled"', 'Alamat Tujuan', 'Alamat pelanggan di atas otomatis dipakai sebagai tujuan.', 'Cari Dusun / Desa / Tempat / Toko', 'Pilih hasilnya, lalu ketuk', 'Area ditemukan.', 'DeliveryModeStreet', 'DeliveryModeSatellite', 'setDeliveryMapStyle', 'L.control.layers', 'DeliveryStreetViewLink', 'map_action=pano', 'oninput="searchDeliveryArea', "layer:'address'", "if (panel) panel.style.display = method === 'DELIVERY' ? 'grid' : 'none'"]);
mustContain('tracking.php', ["'DALAM_PENGANTARAN'", 'Dalam Perjalanan', "unset($statusFlow['DALAM_PENGANTARAN'])"]);
mustContain('upload-qc-photo.php', ['muatan parsial yang sudah lolos QC dipertahankan']);
mustNotContain('upload-qc-photo.php', ['delivery_load_checklist=NULL']);
// Caption: tabel qty menggantikan ringkasan muatan agar driver melihat hitungan tepat di samping setiap ukuran.
mustContain('driver/index.html', ['watchPosition', 'Plat/barang dinaikkan', 'Foto Tiba & Selesaikan', 'Akan diantar', 'BELUM LUNAS', 'Estimasi berat muatan =', 'Estimasi kirim', 'Bisa maju jika selesai lebih cepat', 'dari Perusahaan', 'adjustLoad', 'persistLoad', 'canEditLoad', 'approvedLoadQty', 'showLoadWarning', 'Halo, ${user.name', 'belum diluluskan QC', 'loadAlert_', 'Lengkapi muatan', 'load-table', 'size-qty', '>Qty</th>', 'expandedDeliveryJobs', 'toggleDeliveryCard', 'approved_design_url', 'job.delivery_address||job.customer_address', 'encodeURIComponent(address)']);
mustNotContain('driver/index.html', ['Berat proporsional sebelum ukir', 'Menunggu ${esc(status)}', 'Target selesai', 'job.job_name', "item.jenis&&item.jenis", 'Muatan naik', '🔒 Semua muatan lengkap']);
mustContain('app/Delivery/DeliveryLoadEstimator.php', ['120.0 * 240.0', "'1.2' => 22.0", "'5.0' => 95.0", 'float $finishedRatio = 0.75', '$uncutKg * $finishedRatio', 'deliveryNormalizeLoadChecklist', 'deliveryLoadChecklistProgress']);

// Caption: script inline aplikasi driver dikompilasi agar kesalahan sintaks tertangkap sebelum dipakai di jalan.
const driverHtml = read('driver/index.html');
const scripts = [...driverHtml.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)];
if (!scripts.length) throw new Error('Script aplikasi driver tidak ditemukan');
scripts.forEach(match => new Function(match[1]));

console.log('Delivery contract tests passed');
