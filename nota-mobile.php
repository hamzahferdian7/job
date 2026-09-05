<?php
/**
 * Halaman mobile untuk buat nota via QR
 * Standalone HTML — tidak memerlukan login dashboard.
 * Auth: wa_username + wa_password dari WASales
 */
require_once __DIR__ . '/db.php';

$baseUrl  = rtrim((file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true)['base_url'] ?? '') : ''), '/');
if (!$baseUrl) $baseUrl = 'https://job.barokahcncmadura.my.id';
$japiBase = $baseUrl . '/japi';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<title>Buat Nota – Barokah CNC</title>
<script src="/assets/js/vector-design.js?v=2.27.11"></script>
<style>
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#0f0e17;color:#e2e2ef;min-height:100vh;padding-bottom:60px;font-size:15px}
.top-bar{background:#1a1625;padding:12px 16px;display:flex;align-items:center;gap:10px;border-bottom:1px solid #2a2540;position:sticky;top:0;z-index:10}
.top-bar .logo{font-weight:700;font-size:1rem;color:#fff;letter-spacing:.5px}
.top-bar .logo span{color:#06b6d4}
.badge{font-size:.65rem;background:#2a2540;color:#a78bfa;padding:2px 8px;border-radius:20px;font-weight:600}
.section{background:#1a1625;border-radius:14px;border:1px solid #2a2540;padding:16px;margin:14px 12px}
.section-title{font-size:.8rem;font-weight:700;color:#a78bfa;text-transform:uppercase;letter-spacing:.5px;margin-bottom:14px;padding-bottom:8px;border-bottom:1px solid #2a2540}
.field{margin-bottom:12px}
.field label{display:block;font-size:.72rem;color:#9994b3;margin-bottom:5px;font-weight:600;text-transform:uppercase;letter-spacing:.3px}
.field input,.field select,.field textarea{width:100%;background:#0f0e17;border:1px solid #2a2540;color:#e2e2ef;border-radius:8px;padding:11px 13px;font-size:.9rem;outline:none;-webkit-appearance:none;appearance:none}
.field input:focus,.field select:focus,.field textarea:focus{border-color:#7c3aed;box-shadow:0 0 0 2px rgba(124,58,237,.15)}
.field select{background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath fill='%239994b3' d='M1 1l5 5 5-5'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 13px center;padding-right:36px}
.field textarea{min-height:70px;resize:vertical}
.row-2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.req{color:#f87171}
.required-note{font-size:.68rem;color:#f87171;margin-top:3px;display:none}
.field.invalid input,.field.invalid select,.field.invalid textarea{border-color:#ef4444}
.field.invalid .required-note{display:block}

/* Items */
.item-card{background:#0f0e17;border:1px solid #2a2540;border-radius:10px;padding:12px;margin-bottom:10px;position:relative}
.item-card .item-no{font-size:.68rem;color:#a78bfa;font-weight:700;margin-bottom:8px}
.item-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.item-field label{display:block;font-size:.65rem;color:#9994b3;margin-bottom:4px;font-weight:600;text-transform:uppercase}
.item-field input,.item-field select{width:100%;background:#1a1625;border:1px solid #2a2540;color:#e2e2ef;border-radius:6px;padding:9px 10px;font-size:.85rem;outline:none;-webkit-appearance:none;appearance:none;text-align:right}
.item-field input:focus,.item-field select:focus{border-color:#7c3aed}
.item-total{font-size:.8rem;font-weight:700;color:#22c55e;margin-top:8px;text-align:right}
.item-del{position:absolute;top:10px;right:10px;background:none;border:none;color:#6b7280;font-size:1.1rem;cursor:pointer;padding:2px 6px;border-radius:4px;line-height:1}
.item-del:active{background:#2a2540}
.grand-total{background:#14291e;border:1px solid #166534;border-radius:8px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;margin-top:4px}
.grand-total .label{font-size:.78rem;color:#86efac}
.grand-total .value{font-size:1rem;font-weight:700;color:#22c55e}
.btn-add-item{width:100%;padding:10px;background:#2a2540;border:1px dashed #3d3560;color:#a78bfa;border-radius:8px;font-size:.85rem;cursor:pointer;margin-top:4px}
.btn-add-item:active{background:#3d3560}
.item-add-actions{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.item-card.is-stair{background:rgba(6,182,212,.055);border-color:rgba(6,182,212,.42);box-shadow:inset 3px 0 0 #06b6d4}
.mobile-stair-preview{color:#22d3ee;background:#0f0e17;border:1px solid rgba(6,182,212,.3);border-radius:7px;overflow:hidden}
.mobile-stair-preview .stair-design-svg{display:block;width:100%;height:auto}
.mobile-stair-preview .stair-design-svg text{fill:#b8b5ca;font:11px 'Segoe UI',sans-serif}
.mobile-stair-preview .stair-value-manual{fill:#ef4444!important;font-weight:700}
.mobile-stair-preview .stair-value-auto{fill:#94a3b8!important;font-weight:600}
.mobile-stair-preview .stair-point-label{fill:#ef4444!important;font-weight:700}
.mobile-stair-controls{display:grid;gap:7px;margin-top:10px}
.mobile-stair-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
.mobile-stair-controls .item-field{min-width:0}
.mobile-stair-controls .item-field label{font-size:.62rem;white-space:nowrap}
.mobile-stair-controls .item-field input{min-width:0;padding:8px 3px;font-size:.72rem}
.mobile-stair-controls .item-field.is-manual input{color:#f87171;border-color:rgba(239,68,68,.65)}
.mobile-stair-controls .item-field.is-auto input{color:#94a3b8;border-color:rgba(148,163,184,.38)}
.mobile-stair-direction{grid-column:1/-1}
.mobile-stair-custom{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}
.mobile-stair-custom label{display:flex!important;align-items:center;justify-content:center;gap:4px;padding:8px 4px;background:#151827;border:1px solid #2a2540;border-radius:7px;color:#b8b5ca!important;font-size:.65rem!important}
.mobile-stair-custom input{width:auto!important;margin:0}
.mobile-stair-status{grid-column:1/-1;padding:8px;border-radius:6px;background:#151827;color:#9994b3;font-size:.7rem}
.mobile-stair-status.is-valid{color:#22c55e}.mobile-stair-status.is-error{color:#f87171}.mobile-stair-status.is-info{color:#fbbf24}
.mobile-stair-open{margin-top:9px;width:100%;padding:9px;border:1px solid rgba(6,182,212,.45);border-radius:7px;background:#151827;color:#22d3ee;font-weight:700;font-size:.78rem}
.mobile-stair-open.is-ready{color:#22c55e;border-color:rgba(34,197,94,.45)}
.mobile-stair-overlay{position:fixed;inset:0;z-index:100;background:rgba(0,0,0,.72);display:flex;align-items:flex-end}
.mobile-stair-modal{width:100%;max-height:96vh;display:flex;flex-direction:column;background:#1a1625;border:1px solid #2a2540;border-radius:16px 16px 0 0;overflow:hidden}
.mobile-stair-head{display:flex;align-items:center;gap:8px;padding:13px 14px;border-bottom:1px solid #2a2540}.mobile-stair-head h2{font-size:.95rem;flex:1}.mobile-stair-close{background:none;border:none;color:#9994b3;font-size:1.5rem;padding:2px 6px}
.mobile-stair-body{padding:10px;overflow-y:auto}.mobile-stair-foot{display:grid;grid-template-columns:1fr 1.5fr;gap:8px;padding:10px;border-top:1px solid #2a2540}.mobile-stair-foot .btn{padding:11px;font-size:.82rem}
.item-field input[readonly]{color:#22d3ee;background:#121a24}

/* Images */
.img-grid{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.img-thumb{position:relative;width:72px;height:72px;border-radius:8px;overflow:hidden;border:1px solid #2a2540}
.img-thumb img{width:100%;height:100%;object-fit:cover}
.img-thumb .img-rm{position:absolute;top:2px;right:2px;background:rgba(0,0,0,.7);color:#fff;border:none;border-radius:50%;width:20px;height:20px;font-size:.65rem;cursor:pointer;display:flex;align-items:center;justify-content:center}
.img-upload-btn{width:72px;height:72px;border:1px dashed #3d3560;background:#0f0e17;border-radius:8px;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#9994b3;font-size:.6rem;cursor:pointer;gap:3px}
.img-upload-btn span:first-child{font-size:1.4rem}

/* Buttons */
.btn{width:100%;padding:14px;border:none;border-radius:10px;font-size:.95rem;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;transition:.12s}
.btn-primary{background:linear-gradient(135deg,#7c3aed,#06b6d4);color:#fff}
.btn-primary:active{opacity:.85}
.btn-ghost{background:#2a2540;color:#e2e2ef}
.btn-ghost:active{opacity:.8}
.btn:disabled{opacity:.5;cursor:not-allowed}
.btn-row{display:flex;gap:10px;margin:0 12px}
.btn-row .btn{width:auto;flex:1}

/* Alerts */
.err{background:#2d1515;border:1px solid #7f1d1d;color:#fca5a5;border-radius:8px;padding:10px 13px;font-size:.82rem;margin-bottom:12px;display:none}
.wa-hint{background:#14291e;border:1px solid #166534;border-radius:10px;padding:14px;margin:14px 12px;font-size:.78rem;color:#86efac;display:flex;gap:10px;align-items:flex-start}
.wa-hint a{color:#34d399;text-decoration:none;font-weight:600}
.spinner{width:18px;height:18px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite;display:inline-block}
@keyframes spin{to{transform:rotate(360deg)}}

/* Success */
.success-screen{text-align:center;padding:48px 20px}
.success-screen .icon{font-size:4rem;margin-bottom:16px}
.success-screen h2{font-size:1.2rem;margin-bottom:8px}
.success-screen p{font-size:.82rem;color:#9994b3;margin-bottom:24px;line-height:1.5}
select option{background:#1a1625}
</style>
</head>
<body>

<div class="top-bar">
  <div class="logo">BAROKAH <span>CNC</span></div>
  <div id="userName" class="badge" style="display:none"></div>
  <button id="btnLogout" onclick="doLogout()" style="margin-left:auto;background:none;border:none;color:#9994b3;font-size:.75rem;cursor:pointer;display:none">Keluar</button>
</div>

<!-- ═══════════════ LOGIN ═══════════════ -->
<div id="screenLogin">
  <div class="section" style="margin-top:20px">
    <div class="section-title">🔐 Masuk sebagai Sales</div>
    <div class="field" style="margin-bottom:6px;font-size:.78rem;color:#9994b3">Gunakan akun WA yang terdaftar untuk membuat nota.</div>
    <div id="loginErr" class="err"></div>
    <div class="field">
      <label>Username</label>
      <input id="loginUser" type="text" placeholder="Username WA" autocomplete="username" autocapitalize="none" />
    </div>
    <div class="field">
      <label>Password</label>
      <input id="loginPass" type="password" placeholder="Password" autocomplete="current-password"
             onkeydown="if(event.key==='Enter')doLogin()" />
    </div>
    <button class="btn btn-primary" id="btnLogin" onclick="doLogin()">🔑 Masuk</button>
  </div>

  <div class="wa-hint">
    <span style="font-size:1.3rem">💬</span>
    <div>
      Belum punya akun? Hubungi admin untuk didaftarkan sebagai sales.<br>
      <a href="<?= htmlspecialchars($baseUrl) ?>" target="_blank">Atau minta admin buka dashboard</a>
    </div>
  </div>
</div>

<!-- ═══════════════ FORM NOTA ═══════════════ -->
<div id="screenForm" style="display:none">

  <!-- Data Pelanggan -->
  <div class="section" style="margin-top:14px">
    <div class="section-title">👤 Data Pelanggan</div>
    <div id="formErr" class="err"></div>
    <div class="field" id="field_name">
      <label>Nama Pelanggan <span class="req">*</span></label>
      <input id="f_name" type="text" placeholder="Nama lengkap pelanggan" autocapitalize="words" oninput="clearInvalid('field_name')" />
      <div class="required-note">Wajib diisi</div>
    </div>
    <div class="row-2">
      <div class="field">
        <label>No. HP / WA</label>
        <input id="f_phone" type="tel" placeholder="08xxxxxxxxxx" inputmode="numeric" oninput="formatPhone()" />
      </div>
      <div class="field">
        <label>Email (opsional)</label>
        <input id="f_email" type="email" placeholder="email@..." autocapitalize="none" inputmode="email" />
      </div>
    </div>
    <div class="field">
      <label>Alamat</label>
      <input id="f_address" type="text" placeholder="Alamat pelanggan" autocapitalize="sentences" />
    </div>
  </div>

  <!-- Material -->
  <div class="section">
    <div class="section-title">🔧 Detail Pekerjaan</div>
    <div class="row-2">
      <div class="field" id="field_material">
        <label>Material <span class="req">*</span></label>
        <select id="f_material" oninput="clearInvalid('field_material')">
          <option value="">-- Pilih --</option>
          <option value="Stainless Steel">Stainless Steel</option>
          <option value="Plat Baja Hitam">Plat Baja Hitam</option>
          <option value="Galvanis">Galvanis</option>
          <option value="Lainnya">Lainnya</option>
        </select>
        <div class="required-note">Wajib dipilih</div>
      </div>
      <div class="field" id="field_bahan">
        <label>Status Bahan <span class="req">*</span></label>
        <select id="f_bahan" oninput="clearInvalid('field_bahan');onMobileBahanChange()">
          <option value="">-- Pilih --</option>
          <option value="perusahaan">Dari Perusahaan</option>
          <option value="pelanggan">Dari Pelanggan</option>
          <option value="campuran">Campuran</option>
        </select>
        <div class="required-note">Wajib dipilih</div>
      </div>
    </div>
  </div>

  <!-- Detail Ukuran -->
  <div class="section">
    <div class="section-title">📐 Detail Ukuran &amp; Harga</div>
    <div id="itemsList"></div>
    <div class="item-add-actions">
      <button class="btn-add-item" onclick="addItem()">＋ Baris Ukuran</button>
      <button class="btn-add-item" onclick="addStairItem()" style="color:#22d3ee">＋ Tangga</button>
    </div>
    <div class="grand-total" style="margin-top:12px">
      <span class="label">Total Keseluruhan</span>
      <span class="value" id="grandTotalDisp">Rp 0</span>
    </div>
  </div>

  <!-- Jadwal & Pembayaran -->
  <div class="section">
    <div class="section-title">📅 Jadwal &amp; Pembayaran</div>
    <div class="row-2">
      <div class="field">
        <label>Tanggal Masuk</label>
        <input id="f_date_in" type="date" />
      </div>
      <div class="field" id="field_deadline">
        <label>Estimasi Selesai <span class="req">*</span></label>
        <input id="f_deadline" type="date" oninput="clearInvalid('field_deadline')" />
        <div class="required-note">Wajib diisi</div>
      </div>
    </div>
    <div class="row-2">
      <div class="field">
        <label>Diskon (Rp)</label>
        <input id="f_diskon" type="text" placeholder="0" inputmode="numeric" oninput="formatRp(this)" />
      </div>
      <div class="field">
        <label>Jumlah DP (Rp)</label>
        <input id="f_dp" type="text" placeholder="0" inputmode="numeric" oninput="formatRp(this)" />
      </div>
    </div>
    <div class="row-2">
      <div class="field">
        <label>Pembayaran</label>
        <select id="f_paid">
          <option value="0">Belum Lunas</option>
          <option value="1">Lunas</option>
        </select>
      </div>
    </div>
    <div class="field">
      <label>Prioritas</label>
      <select id="f_priority">
        <option value="normal">Normal</option>
        <option value="urgent">Urgent 🔴</option>
        <option value="low">Rendah ⬇️</option>
      </select>
    </div>
  </div>

  <!-- Catatan -->
  <div class="section">
    <div class="section-title">📝 Catatan</div>
    <div class="field">
      <textarea id="f_notes" placeholder="Catatan umum..."></textarea>
    </div>
    <div class="field">
      <label>Catatan untuk Desainer</label>
      <textarea id="f_catatan_desainer" placeholder="Instruksi khusus untuk desainer (ukuran font, warna, referensi dll)..."></textarea>
    </div>
    <div class="field" style="margin-bottom:0">
      <label>Catatan untuk Produksi</label>
      <textarea id="f_catatan_produksi" placeholder="Instruksi khusus untuk tim produksi (finishing, pengiriman dll)..."></textarea>
    </div>
  </div>

  <!-- Gambar Referensi -->
  <div class="section">
    <div class="section-title">📷 Gambar Referensi (opsional, maks 5)</div>
    <input type="file" id="imgInput" accept="image/*" multiple onchange="handleImgs(this)" style="display:none">
    <div class="img-grid" id="imgGrid">
      <div class="img-upload-btn" onclick="document.getElementById('imgInput').click()">
        <span>📷</span><span>Tambah</span>
      </div>
    </div>
  </div>

  <!-- Submit -->
  <div class="btn-row" style="margin-top:4px">
    <button class="btn btn-ghost" onclick="resetForm()" style="flex:.4">🗑 Reset</button>
    <button class="btn btn-primary" id="btnSubmit" onclick="doSubmit()">✅ Buat Nota</button>
  </div>

</div>

<!-- ═══════════════ SUCCESS ═══════════════ -->
<div id="screenSuccess" style="display:none">
  <div class="success-screen">
    <div class="icon">✅</div>
    <h2>Nota Berhasil Dibuat!</h2>
    <p id="successMsg">Nota telah masuk ke dashboard produksi.</p>
    <button class="btn btn-primary" onclick="buatLagi()" style="max-width:280px;margin:0 auto 14px">
      ➕ Buat Nota Lagi
    </button>
  </div>
</div>

<script>
const JAPI = '<?= $japiBase ?>';
let TOKEN = null, USER_NAME = '';
let mItems = [];   // [{panjang,lebar,tebal,qty,opsi,harga_m2,total,jenis?...}]
let mImages = [];  // [dataUrl, ...]

// ─── Init ────────────────────────────────────────────────────────────────────
(function init() {
  TOKEN = localStorage.getItem('notaMobileToken');
  if (TOKEN && !isExpired(TOKEN)) {
    try {
      const p = JSON.parse(atob(TOKEN.split('.')[1]));
      USER_NAME = p.name || p.username || 'Sales';
      showForm();
    } catch(e) { doLogout(); }
  } else { showLogin(); }

  // Default dates
  const today = new Date();
  document.getElementById('f_date_in').value = today.toISOString().split('T')[0];
  const dl = new Date(today); dl.setDate(dl.getDate() + 3);
  document.getElementById('f_deadline').value = dl.toISOString().split('T')[0];

  // Init items
  mItems = [newItem()];
  renderItems();
})();

function isExpired(t) {
  try { const p = JSON.parse(atob(t.split('.')[1])); return p.exp && p.exp < Date.now()/1000; }
  catch(e) { return true; }
}
/** Caption: factory yang sama menjaga item kotak dan tangga mudah dibedakan saat troubleshooting. */
function newItem(type = 'kotak') {
  const item = { panjang:'', lebar:'', tebal:'', qty:1, opsi:'bahan', harga_m2:'', total:0 };
  // Caption: sumber manual disimpan supaya angka input merah dan hasil hitung abu-abu.
  if (type === 'tangga') Object.assign(item, {
    jenis:'tangga', arah_tangga:'kanan',
    stair_ab:'', stair_bc:'', stair_cd:'', stair_at:'', stair_dt:'', stair_da:'', stair_dh:'', stair_ch:'', stair_manual_fields:[], stair_custom_fields:[],
    stair_link_ab_cd:true, stair_link_bc_da:true,
  });
  return item;
}

let _mobileStairDraft = null;

// ─── Screens ─────────────────────────────────────────────────────────────────
function showLogin() {
  show('screenLogin'); hide('screenForm'); hide('screenSuccess');
  hide('btnLogout'); hide('userName');
  setTimeout(() => document.getElementById('loginUser').focus(), 300);
}
function showForm() {
  hide('screenLogin'); show('screenForm'); hide('screenSuccess');
  document.getElementById('userName').textContent = '👤 ' + USER_NAME;
  show('userName'); show('btnLogout');
  hide('formErr');
}
function show(id){ const el=document.getElementById(id); if(el) el.style.display=''; }
function hide(id){ const el=document.getElementById(id); if(el) el.style.display='none'; }

function doLogout() {
  localStorage.removeItem('notaMobileToken');
  TOKEN = null; showLogin();
}

// ─── Login ───────────────────────────────────────────────────────────────────
async function doLogin() {
  const btn = document.getElementById('btnLogin');
  const errEl = document.getElementById('loginErr');
  const user = document.getElementById('loginUser').value.trim();
  const pass = document.getElementById('loginPass').value.trim();
  if (!user || !pass) { showErr(errEl, 'Username dan password wajib diisi'); return; }
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner"></span> Memverifikasi...';
  errEl.style.display = 'none';
  try {
    const r = await fetch('/nota-api.php', {
      method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({ action:'login', username:user, password:pass })
    });
    const d = await r.json();
    if (!d.success) throw new Error(d.error || 'Login gagal');
    TOKEN = d.token; USER_NAME = d.name || user;
    localStorage.setItem('notaMobileToken', TOKEN);
    showForm();
  } catch(e) {
    let msg = e.message;
    if (msg.includes('tidak terdaftar')) msg += '<br><br>💬 <a href="https://wa.me/?text=Daftarkan+saya+sebagai+sales+nota+Barokah+CNC" style="color:#34d399;font-weight:600">Hubungi admin via WA →</a>';
    showErr(errEl, msg);
  } finally {
    btn.disabled = false; btn.textContent = '🔑 Masuk';
  }
}

// ─── Phone format ─────────────────────────────────────────────────────────────
function formatPhone() {
  const el = document.getElementById('f_phone');
  let v = el.value.replace(/\D/g, '');
  if (v.startsWith('08')) v = '628' + v.slice(1);
  else if (v.startsWith('8') && !v.startsWith('62')) v = '62' + v;
  el.value = v;
}

// ─── Currency format ─────────────────────────────────────────────────────────
function formatRp(el) {
  let raw = el.value.replace(/\D/g, '');
  el.value = raw ? Number(raw).toLocaleString('id-ID') : '';
}
function parseRp(el) { return parseFloat((el.value || '0').replace(/\D/g, '')) || 0; }
function dispRp(n) { return 'Rp ' + Math.round(n).toLocaleString('id-ID'); }

// ─── Items ────────────────────────────────────────────────────────────────────
function addItem() { mItems.push(newItem()); renderItems(); }
function addStairItem() {
  mItems.push(newItem('tangga'));
  renderItems();
  requestAnimationFrame(() => openMobileStairDetail(mItems.length - 1));
}
function removeItem(i) { if (mItems.length > 1) { mItems.splice(i,1); renderItems(); } }

/** Caption: sumber bahan mobile menentukan bidang harga tanpa mengubah bentuk produksi. */
function mobileStairMaterialSource() {
  return document.getElementById('f_bahan')?.value || 'perusahaan';
}

function onMobileBahanChange() {
  renderItems();
}

/** Caption: samakan P/T mobile dengan bidang penagihan sesuai sumber bahan. */
function syncMobileStairTotals(item, materialSource = mobileStairMaterialSource()) {
  if (item?.jenis !== 'tangga' || !window.VectorDesign) return null;
  const profile = VectorDesign.stairProfileMetrics(item);
  const billing = VectorDesign.stairBillingMetrics(item, materialSource, profile);
  if (profile.hasAny) {
    item.stair_manual_fields = [...(profile.manualFields || [])];
    item.stair_custom_fields = [...(profile.customFields || [])];
    item.stair_link_ab_cd = Boolean(profile.links?.abCd);
    item.stair_link_bc_da = Boolean(profile.links?.bcDa);
    Object.entries(profile.values || {}).forEach(([code, value]) => {
      item[`stair_${code}`] = value > 0 ? Number(value.toFixed(4)) : '';
    });
  }
  if (billing.valid) {
    item.panjang = Number(billing.widthCm.toFixed(4));
    item.lebar = Number(billing.heightCm.toFixed(4));
    const price = parseFloat(item.harga_m2) || 0;
    item.harga_pcs = Math.round(billing.areaM2 * price);
    item.total = Math.round(item.harga_pcs * (parseFloat(item.qty) || 1));
  } else if (profile.hasAny) {
    item.panjang = '';
    item.lebar = '';
    item.harga_pcs = 0;
    item.total = 0;
  }
  return { ...profile, billing };
}

/** Caption: modal mobile memakai empat input utama dan checkbox custom supaya layar tidak sesak. */
function mobileStairDetailHtml(item) {
  const profile = VectorDesign.stairProfileMetrics(item);
  const materialSource = mobileStairMaterialSource();
  const billing = VectorDesign.stairBillingMetrics(item, materialSource, profile);
  const manual = new Set(profile.manualFields || []);
  const custom = new Set(profile.customFields || VectorDesign.stairCustomFields(item));
  const customEditFields = VectorDesign.STAIR_CUSTOM_EDIT_FIELDS;
  const visibleCustomFields = customEditFields.filter(code => custom.has(code));
  const displayCode = code => VectorDesign.stairFieldLabel(code);
  const input = code => {
    const sourceClass = manual.has(code) ? 'is-manual' : (VectorDesign.numberValue(item[`stair_${code}`]) > 0 ? 'is-auto' : '');
    return `<div class="item-field ${sourceClass}" data-mobile-stair-holder="${code}"><label>${displayCode(code)}</label><input data-mobile-stair-field="${code}" type="text" inputmode="decimal" value="${VectorDesign.stairDisplayValue(item[`stair_${code}`])}" placeholder="cm" oninput="this.value=VectorDesign.stairInputValue(this.value);editMobileStairDraft('${code}',this.value)"></div>`;
  };
  const toggle = code => `<label><input type="checkbox" ${custom.has(code) ? 'checked' : ''} onchange="toggleMobileStairCustom('${code}',this.checked)">${displayCode(code)}</label>`;
  return `<div class="mobile-stair-preview" id="mobileStairPreview">${VectorDesign.stairPreviewSvg(item, { materialSource })}</div><div class="mobile-stair-controls"><div class="mobile-stair-fields">${VectorDesign.STAIR_PRIMARY_FIELDS.map(input).join('')}</div><div class="mobile-stair-custom">${customEditFields.map(toggle).join('')}</div>${visibleCustomFields.length ? `<div class="mobile-stair-fields">${visibleCustomFields.map(input).join('')}</div>` : ''}<div class="item-field mobile-stair-direction"><label>ARAH</label><select id="mobileStairDirection" onchange="changeMobileStairDirection(this.value)"><option value="kanan" ${item.arah_tangga !== 'kiri' ? 'selected' : ''}>Naik ke Kanan</option><option value="kiri" ${item.arah_tangga === 'kiri' ? 'selected' : ''}>Naik ke Kiri</option></select></div><div id="mobileStairStatus" class="mobile-stair-status ${billing.valid ? 'is-valid' : 'is-error'}">${billing.valid ? `${billing.label}: ${VectorDesign.stairDisplayValue(billing.widthCm)} × ${VectorDesign.stairDisplayValue(billing.heightCm)} cm` : (profile.errors?.[0] || 'Isi AB, AT, dan BC atau DT.')}</div></div>`;
}

function openMobileStairDetail(index) {
  const source = mItems[index];
  if (!source || source.jenis !== 'tangga' || !window.VectorDesign) return;
  const item = JSON.parse(JSON.stringify(source));
  VectorDesign.persistResolvedStairProfile(item, VectorDesign.resolveStairProfileDimensions(item));
  _mobileStairDraft = { index, item };
  document.getElementById('mobileStairOverlay')?.remove();
  const overlay = document.createElement('div');
  overlay.id = 'mobileStairOverlay';
  overlay.className = 'mobile-stair-overlay';
  overlay.innerHTML = `<div class="mobile-stair-modal"><div class="mobile-stair-head"><h2>📐 Detail Tangga — Baris ${index + 1}</h2><button class="mobile-stair-close" onclick="closeMobileStairDetail()">×</button></div><div class="mobile-stair-body">${mobileStairDetailHtml(item)}</div><div class="mobile-stair-foot"><button class="btn btn-ghost" onclick="closeMobileStairDetail()">Batal</button><button class="btn btn-primary" onclick="saveMobileStairDetail()">Simpan Detail</button></div></div>`;
  // Caption: tap area gelap tidak menutup modal supaya input tangga tidak hilang tanpa sengaja.
  document.body.appendChild(overlay);
}

function closeMobileStairDetail() {
  document.getElementById('mobileStairOverlay')?.remove();
  _mobileStairDraft = null;
}

/** Caption: pembaruan parsial menjaga keyboard dan fokus input mobile tetap terbuka. */
function refreshMobileStairDetail(result = null) {
  const item = _mobileStairDraft?.item;
  const overlay = document.getElementById('mobileStairOverlay');
  if (!item || !overlay) return;
  const profile = VectorDesign.stairProfileMetrics(item);
  const materialSource = mobileStairMaterialSource();
  const billing = VectorDesign.stairBillingMetrics(item, materialSource, profile);
  const manual = new Set(profile.manualFields || []);
  const preview = overlay.querySelector('#mobileStairPreview');
  if (preview) preview.innerHTML = VectorDesign.stairPreviewSvg(item, { materialSource });
  VectorDesign.STAIR_PROFILE_FIELDS.forEach(code => {
    const input = overlay.querySelector(`[data-mobile-stair-field="${code}"]`);
    const holder = input?.closest('[data-mobile-stair-holder]');
    if (input && input !== document.activeElement) input.value = VectorDesign.stairDisplayValue(item[`stair_${code}`]);
    holder?.classList.toggle('is-manual', manual.has(code));
    holder?.classList.toggle('is-auto', !manual.has(code) && VectorDesign.numberValue(item[`stair_${code}`]) > 0);
  });
  const status = overlay.querySelector('#mobileStairStatus');
  if (status) {
    const released = result?.releasedLinks?.map(pair => pair === 'ab_cd' ? 'AB–CD' : 'BC–DA') || [];
    status.textContent = released.length ? `Kunci ${released.join(' dan ')} dilepas otomatis.` : (billing.valid ? `${billing.label}: ${VectorDesign.stairDisplayValue(billing.widthCm)} × ${VectorDesign.stairDisplayValue(billing.heightCm)} cm` : (profile.errors?.[0] || 'Lengkapi ukuran tangga.'));
    status.className = `mobile-stair-status ${released.length ? 'is-info' : (profile.valid ? 'is-valid' : 'is-error')}`;
  }
}

function editMobileStairDraft(code, value) {
  if (!_mobileStairDraft?.item) return;
  refreshMobileStairDetail(VectorDesign.applyStairProfileEdit(_mobileStairDraft.item, code, value));
}
function toggleMobileStairLink(pair, enabled) {
  if (!_mobileStairDraft?.item) return;
  refreshMobileStairDetail(VectorDesign.applyStairProfileLink(_mobileStairDraft.item, pair, enabled));
}
function toggleMobileStairCustom(code, enabled) {
  if (!_mobileStairDraft?.item) return;
  const result = VectorDesign.applyStairProfileCustomField(_mobileStairDraft.item, code, enabled);
  const body = document.querySelector('#mobileStairOverlay .mobile-stair-body');
  if (body) body.innerHTML = mobileStairDetailHtml(_mobileStairDraft.item);
  refreshMobileStairDetail(result);
}
function changeMobileStairDirection(value) {
  if (!_mobileStairDraft?.item) return;
  _mobileStairDraft.item.arah_tangga = value === 'kiri' ? 'kiri' : 'kanan';
  refreshMobileStairDetail();
}
function saveMobileStairDetail() {
  if (!_mobileStairDraft?.item) return;
  const { index, item } = _mobileStairDraft;
  const profile = syncMobileStairTotals(item, mobileStairMaterialSource());
  if (!profile?.valid) return refreshMobileStairDetail();
  mItems[index] = item;
  calcItemTotal(index);
  closeMobileStairDetail();
  renderItems();
}

function updateItem(i, field, value) {
  mItems[i][field] = value;
  calcItemTotal(i);
  renderItems();
}

function calcItemTotal(i) {
  const it = mItems[i];
  const p = parseFloat(it.panjang) || 0;
  const l = parseFloat(it.lebar)   || 0;
  const q = parseFloat(it.qty)     || 1;
  const h = parseFloat(it.harga_m2)|| 0;
  // m² = (panjang/100) × (lebar/100)
  it.total = h > 0 ? Math.round((p/100) * (l/100) * q * h) : 0;
}

function calcGrandTotal() {
  return mItems.reduce((s, it) => s + (it.total || 0), 0);
}

function renderItems() {
  // Caption: hitung ulang total profil dari sumber bahan sebelum kartu ditampilkan.
  const materialSource = mobileStairMaterialSource();
  mItems.forEach(item => syncMobileStairTotals(item, materialSource));
  const gt = calcGrandTotal();
  document.getElementById('grandTotalDisp').textContent = dispRp(gt);

  const list = document.getElementById('itemsList');
  list.innerHTML = mItems.map((it, i) => {
    const stair = it.jenis === 'tangga';
    const profile = stair && window.VectorDesign ? VectorDesign.stairProfileMetrics(it) : null;
    const billing = stair && profile ? VectorDesign.stairBillingMetrics(it, materialSource, profile) : null;
    const sizeReadonly = stair ? 'readonly aria-readonly="true"' : '';
    const lengthEvents = stair ? '' : `onchange="updateItem(${i},'panjang',this.value)" oninput="liveItem(${i},'panjang',this.value)"`;
    const heightEvents = stair ? '' : `onchange="updateItem(${i},'lebar',this.value)" oninput="liveItem(${i},'lebar',this.value)"`;
    return `
    <div class="item-card ${stair ? 'is-stair' : ''}">
      <div class="item-no">Baris ${i+1}</div>
      ${mItems.length > 1 ? `<button class="item-del" onclick="removeItem(${i})" title="Hapus baris">✕</button>` : ''}
      <div class="item-grid">
        <div class="item-field">
          <label>${stair ? (billing?.customerMaterial ? 'AB Penagihan' : 'Panjang Kebutuhan') : 'Panjang'} (cm)</label>
          <input type="text" inputmode="decimal" value="${stair ? VectorDesign.stairDisplayValue(it.panjang) : it.panjang}" placeholder="${stair ? 'otomatis' : '0'}" ${sizeReadonly} ${lengthEvents}>
        </div>
        <div class="item-field">
          <label>${stair ? (billing?.customerMaterial ? 'AT Penagihan' : 'Tinggi Kebutuhan') : 'Tinggi'} (cm)</label>
          <input type="text" inputmode="decimal" value="${stair ? VectorDesign.stairDisplayValue(it.lebar) : it.lebar}" placeholder="${stair ? 'otomatis' : '0'}" ${sizeReadonly} ${heightEvents}>
        </div>
        <div class="item-field">
          <label>Tebal (mm)</label>
          <input type="text" inputmode="decimal" value="${it.tebal}" placeholder="0"
            onchange="updateItem(${i},'tebal',this.value)" oninput="liveItem(${i},'tebal',this.value)">
        </div>
        <div class="item-field">
          <label>Qty</label>
          <input type="number" inputmode="numeric" value="${it.qty}" min="1"
            onchange="updateItem(${i},'qty',this.value)" oninput="liveItem(${i},'qty',this.value)">
        </div>
        <div class="item-field" style="grid-column:1/-1">
          <label>Harga /m² (Rp)</label>
          <input type="text" inputmode="numeric" value="${it.harga_m2 ? Number(it.harga_m2).toLocaleString('id-ID') : ''}" placeholder="0"
            onchange="updateItemPrice(${i},this.value)" oninput="liveItemPrice(${i},this.value)">
        </div>
      </div>
      ${stair ? `<button type="button" class="mobile-stair-open ${profile?.valid ? 'is-ready' : ''}" onclick="openMobileStairDetail(${i})">📐 ${profile?.valid ? 'Edit' : 'Lengkapi'} Detail Tangga</button>` : ''}
      <div class="item-total">${it.total > 0 ? '= ' + dispRp(it.total) : ''}</div>
    </div>`;
  }).join('');
}

function liveItem(i, field, val) {
  mItems[i][field] = val;
  calcItemTotal(i);
  document.getElementById('grandTotalDisp').textContent = dispRp(calcGrandTotal());
}
function liveItemPrice(i, val) {
  mItems[i].harga_m2 = parseFloat((val||'').replace(/\D/g,'')) || '';
  calcItemTotal(i);
  document.getElementById('grandTotalDisp').textContent = dispRp(calcGrandTotal());
}
function updateItemPrice(i, val) {
  mItems[i].harga_m2 = parseFloat((val||'').replace(/\D/g,'')) || '';
  calcItemTotal(i);
  renderItems();
}

// ─── Images ──────────────────────────────────────────────────────────────────
function handleImgs(input) {
  const files = Array.from(input.files);
  const remaining = 5 - mImages.length;
  files.slice(0, remaining).forEach(f => {
    const reader = new FileReader();
    reader.onload = e => { mImages.push(e.target.result); renderImgs(); };
    reader.readAsDataURL(f);
  });
  input.value = '';
}
function removeImg(i) { mImages.splice(i,1); renderImgs(); }
function renderImgs() {
  const grid = document.getElementById('imgGrid');
  const thumbs = mImages.map((src,i) => `
    <div class="img-thumb">
      <img src="${src}" loading="lazy">
      <button class="img-rm" onclick="removeImg(${i})">✕</button>
    </div>`).join('');
  const addBtn = mImages.length < 5 ? `<div class="img-upload-btn" onclick="document.getElementById('imgInput').click()"><span>📷</span><span>Tambah</span></div>` : '';
  grid.innerHTML = thumbs + addBtn;
}

// ─── Validation helpers ───────────────────────────────────────────────────────
function clearInvalid(fieldId) {
  document.getElementById(fieldId)?.classList.remove('invalid');
}
function markInvalid(fieldId) {
  document.getElementById(fieldId)?.classList.add('invalid');
}

// ─── Submit ───────────────────────────────────────────────────────────────────
async function doSubmit() {
  const btn    = document.getElementById('btnSubmit');
  const errEl  = document.getElementById('formErr');
  errEl.style.display = 'none';

  // Validate
  let ok = true;
  const name = document.getElementById('f_name').value.trim();
  if (!name) { markInvalid('field_name'); ok = false; }

  const material = document.getElementById('f_material').value;
  if (!material) { markInvalid('field_material'); ok = false; }

  const bahan = document.getElementById('f_bahan').value;
  if (!bahan) { markInvalid('field_bahan'); ok = false; }

  const deadline = document.getElementById('f_deadline').value;
  if (!deadline) { markInvalid('field_deadline'); ok = false; }

  if (!ok) {
    showErr(errEl, 'Harap lengkapi field yang ditandai merah.');
    document.getElementById('screenForm').scrollIntoView({behavior:'smooth'});
    return;
  }

  // Caption: profil tangga baru tidak boleh terkirim sebagian karena hasil DXF akan ambigu.
  const invalidStairIndex = mItems.findIndex(item => {
    if (item?.jenis !== 'tangga') return false;
    const usesProfile = ['stair_ab','stair_bc','stair_cd','stair_at','stair_dt','stair_da','stair_dh','stair_ch'].some(field => Object.prototype.hasOwnProperty.call(item, field));
    return usesProfile && !VectorDesign.stairProfileMetrics(item).valid;
  });
  if (invalidStairIndex >= 0) {
    const profile = VectorDesign.stairProfileMetrics(mItems[invalidStairIndex]);
    showErr(errEl, `Tangga baris ${invalidStairIndex + 1}: ${profile.errors[0] || 'isi ukuran profil sampai satu ukuran lain dapat dihitung otomatis.'}`);
    document.getElementById('itemsList')?.scrollIntoView({behavior:'smooth'});
    return;
  }

  btn.disabled = true;
  btn.innerHTML = '<span class="spinner"></span> Menyimpan...';

  // Compute items / totals
  // Caption: pilihan bahan terakhir wajib diterapkan sebelum payload harga dibuat.
  mItems.forEach(item => syncMobileStairTotals(item, bahan || 'perusahaan'));
  mItems.forEach((_,i) => calcItemTotal(i));
  const grandTotal  = calcGrandTotal();
  const firstTebal  = mItems[0]?.tebal || null;
  const totalQty    = mItems.reduce((s,it) => s + (parseInt(it.qty)||1), 0);
  const itemCount   = mItems.filter(it => it.panjang || it.lebar).length;

  const payload = {
    customer_name:    name,
    customer_phone:   document.getElementById('f_phone').value.trim() || null,
    customer_email:   document.getElementById('f_email').value.trim() || null,
    customer_address: document.getElementById('f_address').value.trim() || null,
    job_name:         `${material} ${itemCount || mItems.length} item - ${name}`,
    material_type:    material,
    bahan_dari:       bahan || null,
    ukuran_items:     JSON.stringify({ items: mItems }),
    stair_details:    window.VectorDesign ? VectorDesign.stairDetailsJson(mItems) : JSON.stringify({ version: 1, rows: [] }),
    qty_total:        totalQty || 1,
    priority:         document.getElementById('f_priority').value,
    date_in:          document.getElementById('f_date_in').value,
    deadline:         deadline,
    total_price:      grandTotal,
    diskon:           parseRp(document.getElementById('f_diskon')),
    dp_amount:        parseRp(document.getElementById('f_dp')),
    is_paid:          document.getElementById('f_paid').value === '1' ? 1 : 0,
    notes:            document.getElementById('f_notes').value.trim() || null,
    catatan_desainer: document.getElementById('f_catatan_desainer').value.trim() || null,
    catatan_produksi: document.getElementById('f_catatan_produksi').value.trim() || null,
    design_file:      mImages.length ? JSON.stringify(mImages) : '',
  };

  try {
    const r = await fetch(JAPI + '/joborders', {
      method: 'POST',
      headers: { 'Content-Type':'application/json', 'Authorization':'Bearer ' + TOKEN },
      body: JSON.stringify(payload)
    });
    const d = await r.json();
    if (d.error) throw new Error(d.error);
    // Sukses
    document.getElementById('screenForm').style.display   = 'none';
    document.getElementById('screenSuccess').style.display = '';
    document.getElementById('successMsg').innerHTML =
      `Nota <strong>${esc(d.order_number)}</strong> untuk <strong>${esc(name)}</strong> telah masuk ke dashboard produksi.`;
  } catch(e) {
    if (e.message.includes('401') || e.message.toLowerCase().includes('token')) {
      doLogout();
    } else {
      showErr(errEl, 'Gagal menyimpan: ' + e.message);
    }
  } finally {
    btn.disabled = false; btn.textContent = '✅ Buat Nota';
  }
}

function resetForm() {
  ['f_name','f_phone','f_email','f_address','f_notes','f_dp'].forEach(id => {
    const el = document.getElementById(id); if(el) el.value='';
  });
  document.getElementById('f_material').value = '';
  document.getElementById('f_bahan').value    = '';
  document.getElementById('f_priority').value = 'normal';
  document.getElementById('f_paid').value     = '0';
  const today = new Date();
  document.getElementById('f_date_in').value = today.toISOString().split('T')[0];
  const dl = new Date(today); dl.setDate(dl.getDate()+3);
  document.getElementById('f_deadline').value = dl.toISOString().split('T')[0];
  document.querySelectorAll('.field.invalid').forEach(el => el.classList.remove('invalid'));
  mItems = [newItem()]; mImages = [];
  renderItems(); renderImgs();
  hide('formErr');
}

function buatLagi() {
  hide('screenSuccess');
  show('screenForm');
  resetForm();
}

function showErr(el, msg) { el.innerHTML = msg; el.style.display = 'block'; }
function esc(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
</script>
</body>
</html>
