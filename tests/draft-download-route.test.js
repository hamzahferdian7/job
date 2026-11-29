'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const route = require('../assets/js/draft-size-download.js');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const designer = fs.readFileSync(path.join(root, 'desainer', 'index.html'), 'utf8');
const sender = fs.readFileSync(path.join(root, 'send-draft.php'), 'utf8');
const resolver = fs.readFileSync(path.join(root, 'draft-size-access.php'), 'utf8');
const access = fs.readFileSync(path.join(root, 'app', 'WhatsApp', 'DraftSizeAccess.php'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const pickup = fs.readFileSync(path.join(root, 'konfirmasi-jemput.php'), 'utf8');

/** Caption: semua JavaScript inline portal desainer harus tetap valid setelah alur link ditambahkan. */
const inlineScripts = [...designer.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)]
  .map(match => match[1])
  .filter(code => code.trim());
inlineScripts.forEach((code, index) => assert.doesNotThrow(
  () => new Function(code),
  `Script inline desainer ${index + 1} harus valid`,
));

// Caption: kode hanya menerima konsonan kapital dan angka agar URL pendek tampil bersih tanpa encoding simbol.
assert.equal(route.codeFromPath('/d/339'), '339');
assert.equal(route.codeFromPath('/d/A39'), '');
assert.equal(route.codeFromPath('/d/B7K'), 'B7K');
assert.equal(route.codeFromPath('/d/B%23K'), '');
assert.equal(route.codeFromSearch('?d=Q%40W'), '');
assert.deepEqual(route.itemsFromPayload('{"items":[{"panjang":10}]}'), [{ panjang: 10 }]);
assert.equal(route.hasMalReference([{ perspective_reference_url:'/designs/mal.jpg' }]), true);
assert.equal(route.hasMalReference([{ panjang:10, lebar:20 }]), false);

// Caption: pengirim menerbitkan capability server-side dan tidak membentuk link dari job_id.
assert.match(sender, /draftSizeAccessIssue\(\$pdo, \$jobOrderId\)/);
assert.match(sender, /draftDesignSizeDownloadUrl\(\$BASE_URL, \$downloadUkuranCode\)/);
assert.doesNotMatch(sender, /draftDesignSizeDownloadUrl\(\$BASE_URL, \$jobOrderId\)/);

// Caption: dashboard dan portal hanya meneruskan kode ke resolver bersama.
assert.match(dashboard, /downloadSizeFileFromCode\(_requestedSizeDownloadCode\)/);
assert.match(designer, /DraftSizeDownload\.download\(\{ code: _requestedSizeDownloadCode, token \}\)/);
assert.doesNotMatch(dashboard + designer, /_requestedSizeDxf/);
assert.match(dashboard, /draft-size-download\.js\?v=2\.34\.13/);
assert.match(designer, /draft-size-download\.js\?v=2\.34\.13/);
assert.ok(dashboard.indexOf('reference-pdf.js') < dashboard.indexOf('draft-size-download.js'), 'Dashboard harus memuat generator PDF lebih dahulu.');
assert.ok(designer.indexOf('reference-pdf.js') < designer.indexOf('draft-size-download.js'), 'Portal Desainer harus memuat generator PDF lebih dahulu.');
assert.match(dashboard, /result\.downloadType === 'pdf'/);
assert.match(designer, /result\.downloadType === 'pdf'/);

// Caption: server mewajibkan login/role, rate limit, dan reset sesudah riwayat Selesai.
assert.match(resolver, /draftSizeVerifyJwt/);
assert.match(resolver, /draftSizeAccessRateLimited/);
assert.match(resolver, /draftSizeAccessAcquireGuards/);
assert.match(access, /h\.to_status='SELESAI'/);
assert.match(access, /SET access_code=NULL, invalidated_at=NOW\(\)/);
assert.match(access, /GET_LOCK\(\?, 3\)/);
assert.match(jobsApi, /in_array\(\$to, \['SELESAI', 'DELETE'\]/);
assert.match(pickup, /draftSizeAccessInvalidate\(\$pdo, \$jobId, 'SELESAI'\)/);

// Caption: generator menerima hanya payload job hasil resolver, bukan ID dari URL.
(async () => {
  let downloaded = null;
  const result = await route.download({
    code: 'B7K',
    token: 'jwt-test',
    fetchImpl: async (url, options) => {
      assert.equal(url, '/draft-size-access.php?c=B7K');
      assert.equal(options.headers.Authorization, 'Bearer jwt-test');
      return {
        ok: true,
        status: 200,
        json: async () => ({
          job: {
            order_number: 'JO-TEST',
            customer_name: 'Pelanggan',
            ukuran_items: '{"items":[{"panjang":10,"lebar":20,"qty":1}]}',
          },
        }),
      };
    },
    vectorDesign: {
      download: (...args) => {
        downloaded = args;
        return { shapeCount: 1, pieceCount: 1 };
      },
    },
  });
  assert.ok(Array.isArray(downloaded[0]));
  assert.equal(downloaded[1], 'dxf');
  assert.equal(downloaded[2], 'JO-TEST');
  assert.equal(result.downloadType, 'dxf');
  assert.equal(result.job.order_number, 'JO-TEST');

  /** Caption: satu URL +Mal harus memilih PDF dan tidak boleh menjalankan generator DXF. */
  let pdfArguments = null;
  const pdfResult = await route.download({
    code: 'B7K',
    token: 'jwt-test',
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      json: async () => ({
        job: {
          order_number: 'JO-MAL',
          customer_name: 'Pelanggan Mal',
          ukuran_items: JSON.stringify({ items:[{
            panjang:10,
            lebar:20,
            perspective_reference_url:'/designs/mal.jpg',
          }] }),
        },
      }),
    }),
    vectorDesign: { download: () => { throw new Error('DXF tidak boleh dibuat untuk +Mal.'); } },
    referencePdf: {
      download: async (...args) => {
        pdfArguments = args;
        return { imageCount:1, pageCount:1, filename:'foto-referensi-1x1-ringan-JO-MAL.pdf' };
      },
    },
  });
  assert.equal(pdfResult.downloadType, 'pdf');
  assert.equal(pdfResult.document.filename, 'foto-referensi-1x1-ringan-JO-MAL.pdf');
  assert.equal(pdfArguments[1].documentNumber, 'JO-MAL');
  assert.equal(pdfArguments[1].customerName, 'Pelanggan Mal');

  /** Caption: +Mal gagal terlihat jika modul PDF belum termuat, bukan diam-diam berubah menjadi DXF. */
  await assert.rejects(() => route.download({
    code: 'B7K',
    token: 'jwt-test',
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      json: async () => ({ job: {
        order_number:'JO-MAL',
        ukuran_items:'{"items":[{"perspective_reference_url":"/designs/mal.jpg"}]}',
      } }),
    }),
    vectorDesign: { download: () => ({}) },
  }), /Modul PDF \+Mal belum siap/);

  console.log('draft-download-route: capability aman memilih PDF +Mal atau DXF sesuai isi order');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
