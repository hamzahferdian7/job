/** Caption: daftar calon SQ memuat rincian chat hanya ketika sales memilih satu baris. */
function waIntakeLayout(title, content, controls = '') {
  return `<section class="job-list-panel wa-intake" aria-label="${esc(title)}">
    <div class="job-list-header"><h3>${esc(title)}</h3>
      <div class="wa-intake-controls">${controls}<button type="button" class="btn btn-ghost" onclick="closeJobList()">Tutup</button></div>
    </div>
    <div class="job-list-body">${content}</div>
  </section>`;
}

/** Caption: baris menunjukkan spesifikasi tanpa mencampur estimasi AI dengan angka penawaran. */
async function showWaQuoteIntakes(options = {}) {
  const panel = document.getElementById('jobListPanel');
  const scroll = panel.querySelector('.job-list-body')?.scrollTop || 0;
  const context = { type: 'wa-quote-intakes' };
  activeJobListContext = context;
  if (!options.preserveScroll) {
    panel.innerHTML = waIntakeLayout('WA Intake', '<p class="job-list-state" role="status">Memuat calon SQ WhatsApp…</p>');
    scrollToJobList();
  }
  try {
    const response = await apiFetch(API_WA_QUOTE_INTAKES);
    if (activeJobListContext !== context) return;
    const rows = response.data || [];
    panel.innerHTML = waIntakeLayout('WA Intake', rows.length ? rows.map(row => {
      const title = row.name || 'Nama pelanggan belum diketahui';
      const dimensions = row.length && row.height ? `${row.length} × ${row.height} cm` : '';
      const detail = [row.product, dimensions, row.quantity ? `${row.quantity} pcs` : 'Jumlah belum pasti'].filter(Boolean).join(' · ');
      return `<div class="wa-intake-row">
        <div><strong>${esc(title)}</strong><p>${esc(detail)}</p></div>
        <button type="button" class="btn btn-ghost" aria-label="Tinjau calon SQ ${attrEsc(title)}"
          onclick="showWaQuoteIntakeDetail(${Number(row.id)})">Tinjau</button>
      </div>`;
    }).join('') : '<p class="job-list-state">Belum ada calon SQ WhatsApp yang menunggu review.</p>');
    if (options.preserveScroll) panel.querySelector('.job-list-body').scrollTop = scroll;
    if (options.focus) panel.querySelector('button')?.focus();
  } catch (error) {
    if (activeJobListContext !== context) return;
    panel.innerHTML = waIntakeLayout('WA Intake',
      `<div class="job-list-state is-error" role="alert">${esc(error.message)} <button type="button" class="btn btn-ghost" onclick="showWaQuoteIntakes()">Coba lagi</button></div>`);
  }
}

/** Caption: referensi berasal dari normalisasi worker, tanpa kontrol sumber gambar baru. */
function waIntakePhoto(intake) {
  return /^\/designs\/wa-intake\/[a-f0-9]{64}\.(?:jpg|png|webp)$/.test(intake.photo || '') ? intake.photo : '';
}

/** Caption rute chat: pakai ID sumber termasuk LID, dalam fragmen yang tidak dikirim ke server web. */
function waIntakeChatLink(intake) {
  const { session_id: session, chat_key: chat } = intake;
  if (!/^[a-z0-9_-]{1,40}$/i.test(session || '') || !/^(?:\d{8,15}|\d{6,24}@lid)$/.test(chat || '')) return '';
  const fragment = new URLSearchParams({ session, chat });
  return `https://whatsapp.barokahcncmadura.my.id/chat/#${fragment}`;
}

async function showWaQuoteIntakeDetail(id) {
  const panel = document.getElementById('jobListPanel');
  const context = { type: 'wa-quote-intake-detail', id };
  activeJobListContext = context;
  const back = '<button type="button" class="btn btn-ghost" onclick="showWaQuoteIntakes({focus:true})">Kembali</button>';
  panel.innerHTML = waIntakeLayout('Tinjau calon SQ', '<p class="job-list-state" role="status">Memuat rincian WhatsApp…</p>', back);
  try {
    const intake = await apiFetch(`${API_WA_QUOTE_INTAKES}?id=${id}`);
    if (activeJobListContext !== context) return;
    const photo = waIntakePhoto(intake);
    const chatLink = waIntakeChatLink(intake);
    const lines = (intake.items || []).map(item => `<li>${esc([
      item.product, `${item.length} × ${item.height} cm`, item.quantity ? `${item.quantity} pcs` : 'Jumlah perlu diisi',
      item.material, item.thickness ? `${item.thickness} mm` : '',
    ].filter(Boolean).join(' · '))}</li>`).join('');
    const delivery = ({PICKUP: 'Dijemput', DELIVERY: 'Diantar'})[intake.delivery] || 'Belum dikonfirmasi';
    panel.innerHTML = waIntakeLayout('Tinjau calon SQ', `<div class="wa-intake-review">
      <div>
        <h4>${esc(intake.name || 'Nama pelanggan belum diketahui')}</h4>
        <p>${esc([intake.phone || 'Nomor belum terverifikasi', intake.address, delivery].filter(Boolean).join(' · '))}</p>
        <ul>${lines}</ul>
        <p><strong>Bahan dari</strong> · ${intake.bahan_dari === 'pelanggan' ? 'Pelanggan, sesuai chat'
          : intake.bahan_dari === 'perusahaan' ? 'Perusahaan, sesuai chat' : 'Perusahaan, pilihan awal'}</p>
        <p><strong>Estimasi di chat</strong> · ${esc(intake.estimate || 'Belum disebut')}</p>
        ${intake.estimate_stale ? '<p>Jumlah berubah. Periksa ulang estimasi.</p>' : ''}
        ${intake.quantity_for_review ? `<p>Pelanggan menyebut revisi ke ${Number(intake.quantity_for_review)} pcs. Cek item yang dimaksud.</p>` : ''}
        <div class="wa-intake-chat">
          ${chatLink ? `<a class="btn btn-ghost" href="${attrEsc(chatLink)}" target="_blank" rel="noopener noreferrer">Lihat di chat</a>` : '<p>Chat sumber tidak tersedia untuk calon SQ ini.</p>'}
        </div>
      </div>
      ${photo ? `<figure><img src="${attrEsc(photo)}" alt="Foto referensi dari chat pelanggan"><figcaption>Foto referensi dari chat</figcaption></figure>` : ''}
      <div class="wa-intake-controls">
        ${intake.converted_sq_id
          ? `<button type="button" class="btn btn-primary" onclick="openSQDetail(${Number(intake.converted_sq_id)})">Lihat SQ</button>`
          : `<button type="button" id="waIntakeQuote" class="btn btn-primary">Jadikan SQ</button>`}
      </div>
    </div>`, back);
    panel.querySelector('#waIntakeQuote')?.addEventListener('click', async event => {
      const button = event.currentTarget;
      if (!_priceDBLoaded) {
        button.disabled = true;
        button.textContent = 'Memuat Daftar Harga…';
        await loadPriceDB();
        button.disabled = false;
        button.textContent = 'Jadikan SQ';
      }
      if (button.isConnected && activeJobListContext === context) openWaIntakeQuotation(intake);
    });
    panel.querySelector('.job-list-header button')?.focus();
  } catch (error) {
    if (activeJobListContext !== context) return;
    panel.innerHTML = waIntakeLayout('Tinjau calon SQ',
      `<div class="job-list-state is-error" role="alert">${esc(error.message)} <button type="button" class="btn btn-ghost" onclick="showWaQuoteIntakeDetail(${id})">Coba lagi</button></div>`, back);
  }
}

/** Caption editor: isi spesifikasi chat dan serahkan tarif setiap baris ke Daftar Harga yang dipakai SQ. */
function openWaIntakeQuotation(intake) {
  const items = intake.items || [];
  const material = items[0]?.material || '';
  const sameMaterial = items.every(item => item.material === material);
  openQuotationModal({
    customer_name: intake.name || '',
    customer_phone: intake.phone || '',
    customer_address: intake.address || '',
    delivery_method: intake.delivery || '',
    material_type: sameMaterial ? material : '',
    bahan_dari: intake.bahan_dari === 'pelanggan' ? 'pelanggan' : 'perusahaan',
    referensi_motif: JSON.stringify([waIntakePhoto(intake)].filter(Boolean)),
    ukuran_items: JSON.stringify({ items: items.map(item => ({
      ...createOrderItem(),
      panjang: item.length, lebar: item.height, qty: item.quantity ?? '',
      tebal: item.thickness ?? '', catatan: [item.product, !sameMaterial ? item.material : ''].filter(Boolean).join(' · '),
    })) }),
  }, { waIntake: { id: Number(intake.id), revision: Number(intake.revision) } });
  document.querySelector('.modal-overlay:last-child #qtName')?.focus();
}

/** Caption sumber bahan: panduan jasa hanya muncul jika bahan pelanggan ikut dalam penawaran. */
function renderWaIntakePricingNotice(materialSource) {
  const notice = document.getElementById('waIntakePricingNotice');
  if (!notice) return;
  const message = {
    pelanggan: 'Bahan dari pelanggan. Periksa kondisi dan kecukupan bahan serta tarif jasa sebelum simpan.',
    campuran: 'Bahan campuran. Periksa sumber bahan dan tarif pada setiap baris sebelum simpan.',
  }[materialSource] || '';
  notice.hidden = !message;
  if (notice.textContent !== message) notice.textContent = message;
}
