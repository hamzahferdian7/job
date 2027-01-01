/**
 * Mesin data dan dokumen RAB untuk Portal Asisten Sales.
 *
 * Caption arsitektur: fungsi murni ditempatkan di file terpisah agar perhitungan
 * biaya tambahan dan hasil cetak dapat diuji tanpa membuka browser.
 */
(function assistantQuotationModule(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.AssistantQuotation = api;
})(typeof window !== 'undefined' ? window : globalThis, function createAssistantQuotation() {
  'use strict';

  const EXTRA_CHARGE_TYPES = ['Ongkir', 'Bending', 'Pengelasan', 'Pengecatan', 'Pemasangan', 'Packing', 'Lainnya'];

  /** Caption keamanan: seluruh data pelanggan di-escape sebelum masuk dokumen cetak. */
  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /** Caption nominal: input bertitik atau berawalan Rp disimpan sebagai bilangan bulat non-negatif. */
  function moneyNumber(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? Math.max(0, Math.round(value)) : 0;
    return Math.max(0, parseInt(String(value ?? '').replace(/[^0-9]/g, ''), 10) || 0);
  }

  /** Caption kontrak data: nama lama tetap dibaca agar penawaran terdahulu tidak kehilangan biaya. */
  function normalizeExtraCharge(charge = {}) {
    return {
      name: String(charge.name || charge.label || '').trim(),
      amount: moneyNumber(charge.amount ?? charge.nominal ?? 0),
      note: String(charge.note || charge.notes || '').trim(),
      included: charge.included === false ? false : true,
    };
  }

  /** Caption parser aman: JSON rusak menghasilkan daftar kosong dan tidak memutus halaman Asisten. */
  function parseExtraCharges(raw) {
    if (!raw) return [];
    try {
      const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
      if (!Array.isArray(parsed)) return [];
      return parsed.map(normalizeExtraCharge).filter(charge => charge.name || charge.amount > 0);
    } catch (error) {
      return [];
    }
  }

  /** Caption total tambahan: baris “info saja” dicetak tetapi sengaja tidak menambah tagihan. */
  function extraChargesTotal(charges) {
    return parseExtraCharges(charges).reduce((sum, charge) => sum + (charge.included ? charge.amount : 0), 0);
  }

  /** Caption kompatibilitas harga: total lama dihormati, sedangkan baris baru dapat dihitung dari luas. */
  function itemPrice(item = {}) {
    const quantity = Math.max(1, parseInt(item.qty, 10) || 1);
    const stored = Number(item.harga_pcs);
    if (Number.isFinite(stored) && stored > 0) return stored;
    const total = Number(item.total);
    if (Number.isFinite(total) && total > 0) return total / quantity;
    const length = Number(String(item.panjang ?? '').replace(',', '.')) || 0;
    const height = Number(String(item.lebar ?? item.tinggi ?? '').replace(',', '.')) || 0;
    const cm2Price = Number(String(item.harga_cm2 ?? '').replace(',', '.')) || 0;
    return Math.round(length * height * cm2Price);
  }

  /** Caption subtotal ukuran: satu rumus dipakai editor, detail, penyimpanan, dan cetak. */
  function itemSubtotal(items) {
    return (Array.isArray(items) ? items : []).reduce((sum, item) => {
      const stored = Number(item?.total);
      if (Number.isFinite(stored) && stored >= 0) return sum + stored;
      return sum + itemPrice(item) * Math.max(1, parseInt(item?.qty, 10) || 1);
    }, 0);
  }

  /** Caption grand total: hanya biaya yang dicentang “dihitung” masuk nilai penawaran. */
  function quotationTotal(items, charges) {
    return itemSubtotal(items) + extraChargesTotal(charges);
  }

  /** Caption pembacaan item: format object dan array lama tetap didukung. */
  function parseItems(raw) {
    if (!raw) return [];
    try {
      const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
      return Array.isArray(parsed) ? parsed : (Array.isArray(parsed?.items) ? parsed.items : []);
    } catch (error) {
      return [];
    }
  }

  /** Caption tampilan: Rupiah Indonesia pada dokumen selalu dibulatkan agar mudah dicocokkan dengan DB. */
  function rupiah(value) {
    return 'Rp ' + Math.round(Number(value) || 0).toLocaleString('id-ID');
  }

  /** Caption ukuran: angka cetak ringkas maksimal satu desimal tanpa mengubah nilai tersimpan. */
  function dimension(value) {
    const number = Number(String(value ?? '').replace(',', '.'));
    if (!Number.isFinite(number)) return '';
    return (Math.round(number * 10) / 10).toLocaleString('id-ID', { maximumFractionDigits: 1 });
  }

  /** Caption tanggal: nilai DB ditampilkan dalam zona dan bahasa operator Indonesia. */
  function longDate(value) {
    const date = value ? new Date(String(value).replace(' ', 'T')) : new Date();
    const safeDate = Number.isNaN(date.getTime()) ? new Date() : date;
    return safeDate.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
  }

  /** Caption syarat bisnis: ongkir dan jasa tambahan mengikuti baris aktual agar RAB tidak menyesatkan. */
  function quotationTerms(sq, charges) {
    const source = String(sq.bahan_dari || sq.bahan_status || '').toLowerCase();
    const isDelivery = String(sq.delivery_method || '').toUpperCase() === 'DELIVERY';
    const hasDeliveryFee = charges.some(charge => charge.included && /ongkir|kirim|antar/i.test(charge.name));
    const hasBending = charges.some(charge => charge.included && /bending/i.test(charge.name));
    const start = source.includes('pelanggan') || source.includes('campuran')
      ? 'Pengerjaan desain dimulai setelah bahan diantar atau DP masuk.'
      : 'Pengerjaan dimulai setelah DP masuk.';
    return [
      'RAB berlaku 3 hari setelah diterbitkan.',
      'Harga termasuk bahan tidak mengikat, bisa berubah mengikuti harga di pasaran.',
      isDelivery
        ? (hasDeliveryFee ? 'Ongkos kirim sudah tercantum dalam penawaran.' : 'Pesanan diantar; ongkos kirim belum tercantum dalam penawaran.')
        : 'Pesanan dijemput di tempat produksi.',
      hasBending ? 'Jasa bending tercantum sebagai biaya tambahan.' : 'Harga tidak termasuk bending/pengelasan/pengecatan/pemasangan.',
      start,
      'DP minimal 50% di depan, pelunasan sebelum barang diambil/dikirim.',
    ];
  }

  /**
   * Caption dokumen: RAB Asisten mengikuti susunan RAB Premium dashboard utama,
   * termasuk subtotal ukuran, biaya tambahan, DP, rekening sales, dan grand total.
   */
  function buildRabHtml(sq = {}) {
    const items = parseItems(sq.ukuran_items || sq.size || sq.items || []).filter(item => item.panjang || item.lebar || item.total);
    const charges = parseExtraCharges(sq.extra_charges || sq.extraCharges || []);
    const itemSum = itemSubtotal(items);
    const calculatedTotal = quotationTotal(items, charges);
    const storedTotal = Number(sq.total_price ?? sq.grandTotal);
    const subTotal = Number.isFinite(storedTotal) && storedTotal > 0 ? storedTotal : calculatedTotal;
    const discount = Math.max(0, Number(sq.diskon) || 0);
    const grandTotal = Math.max(0, subTotal - discount);
    const minimumDp = Math.round(grandTotal * 0.5);
    const quantityTotal = items.reduce((sum, item) => sum + (parseInt(item.qty, 10) || 1), 0);
    const materialSource = ({ perusahaan: 'Dari Perusahaan', pelanggan: 'Dari Pelanggan', campuran: 'Campuran' })[sq.bahan_dari || sq.bahan_status] || sq.bahan_dari || sq.bahan_status || '-';
    const salesName = sq.assist_for_sales || sq.sales_name || sq.salesName || '-';
    const bank = sq.bank || {};
    const noteHtml = escapeHtml(sq.notes || '').replace(/\r?\n/g, '<br>');

    const itemRows = items.length ? items.map((item, index) => {
      const quantity = Math.max(1, parseInt(item.qty, 10) || 1);
      const descriptions = [
        item.panjang ? 'Panjang ' + dimension(item.panjang) + 'cm' : '',
        item.lebar ? 'Tinggi ' + dimension(item.lebar) + 'cm' : '',
        item.tebal ? 'Tebal ' + dimension(item.tebal) + 'mm' : '',
      ].filter(Boolean).join(' × ');
      return `<tr>
        <td class="center">${index + 1}</td>
        <td>${escapeHtml(descriptions || '-')}</td>
        <td class="center">${quantity}</td>
        <td class="money">${rupiah(itemPrice(item))}</td>
        <td class="money strong">${rupiah(Number(item.total) || itemPrice(item) * quantity)}</td>
      </tr>`;
    }).join('') : '<tr><td colspan="5" class="empty">Belum ada item</td></tr>';

    const chargeRows = charges.map(charge => `<tr class="charge-row">
      <td colspan="4" class="charge-label">${escapeHtml(charge.name || 'Biaya tambahan')}${charge.note ? `<br><span>${escapeHtml(charge.note)}</span>` : ''}${charge.included ? '' : '<br><em>Info saja</em>'}</td>
      <td class="money strong">${charge.included ? rupiah(charge.amount) : '-'}</td>
    </tr>`).join('');

    const terms = quotationTerms(sq, charges).map(term => `&rsaquo; ${escapeHtml(term)}`).join('<br>');
    const deliveryText = String(sq.delivery_method || '').toUpperCase() === 'DELIVERY'
      ? `Diantar ke ${escapeHtml(sq.delivery_address || sq.customer_address || '-')}`
      : 'Dijemput di tempat produksi';

    return `<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>RAB ${escapeHtml(sq.quote_number || sq.customer_name || '')}</title>
      <style>
        *{box-sizing:border-box;margin:0;padding:0;-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
        html,body{font-family:'Segoe UI',Arial,sans-serif;font-size:13px;color:#222;width:210mm;min-height:297mm;margin:0 auto;background:#fff}
        table{border-spacing:0}.page{min-height:297mm;display:flex;flex-direction:column}.header,.footer{position:relative;background:linear-gradient(135deg,#0f172a,#1e293b 60%,#334155);color:#fff;overflow:hidden}.header{padding:28px 34px 48px}.header table{position:relative;z-index:1;width:100%}.wave-bottom{position:absolute;bottom:-1px;left:0;width:100%;height:50px}.content{padding:20px 34px 30px;flex:1}.identity{width:100%;margin-bottom:22px}.identity>tbody>tr>td{vertical-align:top;width:50%}.eyebrow{font-size:11px;font-weight:700;text-transform:uppercase;color:#64748b;margin-bottom:6px}.customer{font-size:16px;font-weight:700;color:#0f172a;margin-bottom:2px}.muted{font-size:12px;color:#475569}.meta{float:right;font-size:12px}.meta td{padding:2px 0 2px 10px}.meta td:first-child{font-weight:700;padding-right:10px;color:#475569}.items{width:100%;border-collapse:collapse;margin-bottom:16px}.items th{padding:9px 10px;background:#1e293b;color:#fff;font-size:12px;font-weight:600}.items td{padding:8px 10px;border-bottom:1px solid #e5e7eb}.center{text-align:center}.money{text-align:right}.strong{font-weight:700}.empty{padding:20px!important;text-align:center;color:#999}.charge-row td{padding:7px 10px}.charge-label{text-align:right;color:#475569}.charge-label span{font-size:10px;color:#94a3b8}.charge-label em{font-size:10px;color:#f59e0b}.summary td{padding:9px 10px;background:#f1f5f9;border-top:2px solid #1e293b;font-weight:700}.payment{width:100%;margin-bottom:20px}.payment>tbody>tr>td{vertical-align:top;width:50%}.totals{float:right;min-width:280px}.totals td{padding:5px 0}.totals td:first-child{padding-right:16px;color:#475569}.grand td{padding:9px 14px;background:#1e293b;color:#fff;font-size:14px;font-weight:700}.grand td:last-child{color:#fbbf24;font-size:16px}.terms{margin-top:18px;padding-top:14px;border-top:1px solid #e2e8f0}.terms-body{font-size:10.5px;color:#64748b;line-height:1.8;padding-left:4px}.note{margin-top:12px;background:#fffbeb;border:1px solid #fcd34d;border-radius:5px;padding:8px 14px;font-size:12px}.footer{padding:40px 34px 24px;margin-top:10px;text-align:center}.wave-top{position:absolute;top:-1px;left:0;width:100%;height:50px}.footer-copy{position:relative;padding-top:10px}.signature{border-bottom:1px solid rgba(255,255,255,.3);display:inline-block;padding-bottom:4px;margin-bottom:6px;min-width:200px}
        @media print{@page{size:A4;margin:0}html,body,.page{width:210mm;min-height:297mm;margin:0}.summary{break-inside:avoid;page-break-inside:avoid}}
      </style></head><body><main class="page">
        <header class="header">
          <svg class="wave-bottom" viewBox="0 0 1440 100" preserveAspectRatio="none"><path fill="#fff" d="M0,60 C320,100 520,20 720,50 C920,80 1200,10 1440,40 L1440,100 L0,100Z"/></svg>
          <table><tr><td><div style="font-size:15px;font-weight:700;letter-spacing:.5px">Barokah CNC Madura</div><div style="font-size:11px;opacity:.8;margin-top:2px">Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan</div><div style="font-size:11px;opacity:.8">085732750877</div></td><td style="text-align:right"><div style="font-size:26px;font-weight:900;letter-spacing:1px;text-transform:uppercase">Rincian<br>Anggaran Biaya</div></td></tr></table>
        </header>
        <section class="content">
          <table class="identity"><tr><td style="padding-right:20px"><div class="eyebrow">Kepada Yth</div><div class="customer">${escapeHtml(sq.customer_name || '-')}</div><div class="muted">${escapeHtml(sq.customer_address || '-')}</div><div class="muted">${escapeHtml(sq.customer_phone || '-')}</div></td><td><table class="meta"><tr><td>NO. PENAWARAN</td><td>${escapeHtml(sq.quote_number || '-')}</td></tr><tr><td>TANGGAL</td><td>${longDate(sq.createdAt)}</td></tr><tr><td>MATERIAL</td><td>${escapeHtml(sq.material_type || '-')}</td></tr><tr><td>BAHAN DARI</td><td>${escapeHtml(materialSource)}</td></tr><tr><td>SALES</td><td>${escapeHtml(salesName)}</td></tr><tr><td>PENYERAHAN</td><td>${deliveryText}</td></tr></table></td></tr></table>
          <table class="items"><thead><tr><th style="width:40px">No</th><th style="text-align:left">Deskripsi</th><th style="width:55px">Qty</th><th style="text-align:right;width:120px">Harga / PCS</th><th style="text-align:right;width:120px">Jumlah</th></tr></thead><tbody>${itemRows}</tbody><tbody class="summary">${chargeRows ? `<tr><td colspan="4" class="charge-label">Subtotal Ukuran</td><td class="money strong">${rupiah(itemSum)}</td></tr>${chargeRows}` : ''}<tr><td colspan="2" style="text-align:right">Total Qty</td><td class="center">${quantityTotal}</td><td class="money">Sub Total</td><td class="money">${rupiah(subTotal)}</td></tr></tbody></table>
          <table class="payment"><tr><td><div style="font-size:12px;font-weight:700;color:#0f172a;margin-bottom:6px">Cara Pembayaran</div><div class="muted" style="line-height:1.6">Rekening ${escapeHtml(bank.bank_name || 'BRI')} ${escapeHtml(bank.bank_account || '-')}<br>A.N “${escapeHtml(bank.bank_holder || '-')}”</div></td><td><table class="totals">${discount > 0 ? `<tr><td style="color:#16a34a">Diskon</td><td class="money strong" style="color:#16a34a">-${rupiah(discount)}</td></tr>` : ''}<tr><td>DP Minimal (50%)</td><td class="money strong">${rupiah(minimumDp)}</td></tr><tr class="grand"><td>GRAND TOTAL</td><td class="money">${rupiah(grandTotal)}</td></tr></table></td></tr></table>
          <div class="terms"><div style="font-size:11.5px;font-weight:700;color:#0f172a;margin-bottom:8px">Syarat &amp; Ketentuan</div><div class="terms-body">${terms}</div></div>
          ${noteHtml ? `<div class="note"><strong style="color:#92400e">Catatan:</strong> ${noteHtml}</div>` : ''}
        </section>
        <footer class="footer"><svg class="wave-top" viewBox="0 0 1440 100" preserveAspectRatio="none"><path fill="#fff" d="M0,0 L0,60 C320,20 520,80 720,50 C920,20 1200,90 1440,60 L1440,0Z"/></svg><div class="footer-copy"><div class="signature"><span style="font-size:12px;font-weight:600;letter-spacing:.5px">Barokah CNC Madura</span></div><div style="font-size:10px;opacity:.6">Jasa Laser Cutting &amp; CNC Router</div></div></footer>
      </main></body></html>`;
  }

  /** Harga resmi berlaku hanya untuk pasangan material dan tebal yang sama. */
  function priceRows(data) {
    return data.map(p => ({
      id: p.id, material: p.material, tebal: Number(p.tebal),
      jasa: Number(p.harga_jasa), bahan: Number(p.harga_bahan),
      jasaR: Number(p.harga_jasa_reseller), bahanR: Number(p.harga_bahan_reseller),
    }));
  }

  /** Kolom reseller lama menyimpan tarif standar. Reseller tetap mendapat bahan standar. */
  function officialPrice(rows, material, thickness, type, motif, reseller = false) {
    const mm = Number(String(thickness).replace(',', '.'));
    if (!material || !(mm > 0) || !['jasa', 'bahan'].includes(type)) return 0;
    const row = rows.find(p => p.material === material && p.tebal === mm);
    if (!row) return 0;
    const complex = (motif === 'rumit' || motif === true) && !(reseller && type === 'bahan');
    const value = complex ? row[type] : (row[type + 'R'] || row[type]);
    return Number.isFinite(value) && value > 0 ? value : 0;
  }

  /** Tampilkan nomor baris di luar tabel agar pesan terbaca di HP. */
  function priceNotice(table, items, loaded) {
    const id = table.id + 'PriceNotice';
    let notice = document.getElementById(id);
    if (!notice) {
      notice = document.createElement('div');
      notice.id = id;
      notice.setAttribute('role', 'status');
      notice.style.cssText = 'margin:8px 0;line-height:1.45;white-space:normal';
      table.closest('table').parentElement.before(notice);
    }
    const missing = items.flatMap((it, i) => it.tebal && !(it.harga_m2 > 0) ? [i + 1] : []);
    notice.hidden = !missing.length;
    notice.textContent = missing.length
      ? (loaded ? 'Harga belum tersedia' : 'Daftar harga belum dimuat') + ' untuk baris ' + missing.join(', ') + '. Periksa material, sumber bahan dan tebal atau isi harga manual.'
      : '';
  }

  return {
    priceRows, officialPrice, priceNotice,
    EXTRA_CHARGE_TYPES,
    normalizeExtraCharge,
    parseExtraCharges,
    extraChargesTotal,
    itemSubtotal,
    quotationTotal,
    parseItems,
    buildRabHtml,
  };
});

/** Hubungkan formulir portal Asisten Sales dengan tarif RAB yang sama seperti Dashboard. */
if (typeof window !== 'undefined') window.addEventListener('DOMContentLoaded', function bindAssistantPricing() {
  if (typeof openSQForm !== 'function' || typeof recalcAllQt !== 'function') return;
  const openForm = openSQForm;
  const renderRows = renderQtRows;
  const updateRow = updateQtItem;
  const field = id => document.getElementById(id);
  const motif = () => field('qtMotifLevel')?.value || 'standar';
  let prices = [];
  let ready = false;
  if (!MATERIALS.includes('Titanium')) MATERIALS.splice(MATERIALS.indexOf('Lainnya'), 0, 'Titanium');

  /** Muat empat tarif saat membuka RAB karena daftar ringkas portal hanya berisi dua tarif. */
  openSQForm = async function(sq) {
    await openForm(sq);
    const bahan = field('qtBahan');
    if (!bahan || field('qtMotifLevel')) return;
    let saved = {};
    try { saved = JSON.parse(sq?.ukuran_items || sq?.size || '{}') || {}; } catch {}
    bahan.parentElement.insertAdjacentHTML('afterend',
      '<div class="form-group"><label for="qtMotifLevel">Jenis Motif</label><select id="qtMotifLevel" style="min-height:44px"><option value="standar">Standar</option><option value="rumit">Rumit</option></select></div>');
    const select = field('qtMotifLevel');
    select.value = (saved.motif_tipe || qtItems[0]?.motif_tipe) === 'rumit' ? 'rumit' : 'standar';
    select.onchange = recalcAllQt;
    ready = false;
    prices = [];
    renderQtRows();
    try {
      const result = await apiFetch(API_PRICES);
      if (!select.isConnected) return;
      prices = AssistantQuotation.priceRows(result.data);
      ready = true;
    } catch {
      if (select.isConnected) toast('Daftar harga gagal dimuat. Isi harga manual.', 'error');
      return;
    }
    // Pertahankan tarif historis ketika hanya membuka dokumen lama.
    qtItems.forEach((it, i) => { if (it.tebal && !it.harga_m2) autoQtPrice(i); });
    renderQtRows();
  };

  /** Hitung per m² terlebih dahulu agar konversi ke cm² sama untuk semua sumber bahan. */
  autoQtPrice = function(i) {
    const it = qtItems[i];
    if (!it) return;
    const source = field('qtBahan')?.value;
    const type = source === 'pelanggan' ? 'jasa' : source === 'perusahaan' ? 'bahan'
      : source === 'campuran' ? (it.opsi || 'bahan') : '';
    if (!it.harga_manual) {
      it.harga_cm2 = AssistantQuotation.officialPrice(prices, field('qtMaterial')?.value, it.tebal, type, motif()) / 10000;
    }
    calcQtRow(i);
  };

  /** Simpan motif per baris dalam format items portal, termasuk baris hasil pemindaian. */
  renderQtRows = function() {
    renderRows();
    const body = field('qtItemsBody');
    if (!body || !field('qtMotifLevel')) return;
    qtItems.forEach((it, i) => {
      it.motif_tipe = motif();
      if (field('qtBahan').value !== 'campuran') return;
      const choice = document.createElement('select');
      choice.setAttribute('aria-label', 'Opsi baris ' + (i + 1));
      choice.style.cssText = 'min-height:44px;min-width:86px';
      choice.add(new Option('Bahan', 'bahan'));
      choice.add(new Option('Jasa', 'jasa'));
      choice.value = it.opsi === 'jasa' ? 'jasa' : 'bahan';
      choice.onchange = () => { it.opsi = choice.value; autoQtPrice(i); renderQtRows(); };
      body.rows[i].cells[5].append(choice);
    });
    AssistantQuotation.priceNotice(body, qtItems, ready);
  };

  /** Menghapus harga manual mengaktifkan kembali lookup pada baris tersebut. */
  updateQtItem = function(i, key, value) {
    if (key === 'harga_cm2' && qtItems[i]) qtItems[i].harga_manual = pf(value) > 0;
    updateRow(i, key, value);
    if (key === "harga_cm2" && !qtItems[i].harga_manual) {
      const input = field("qtItemsBody").rows[i].querySelector(".col-hcm2 input");
      input.onblur = () => { if (!qtItems[i].harga_manual) { autoQtPrice(i); renderQtRows(); } };
    }
    AssistantQuotation.priceNotice(field('qtItemsBody'), qtItems, ready);
  };
});
