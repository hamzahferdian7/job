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
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Buat Nota – Barokah CNC</title>
<link rel="stylesheet" href="/assets/css/perspective-corrector.css?v=1.3.0">
<!-- Caption: editor crop memakai komponen yang sama dengan Dashboard agar hasil referensi seragam. -->
<link rel="stylesheet" href="/assets/css/image-cropper.css?v=1.1.0">
<script src="/assets/js/vector-design.js?v=2.34.5"></script>
<script src="/assets/js/perspective-corrector.js?v=2.34.14"></script>
<script src="/assets/js/image-cropper.js?v=1.1.0"></script>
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
.item-add-actions{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}
.item-add-actions .btn-add-item{min-height:44px;padding:9px 4px;font-size:.73rem}
.item-card.is-stair{background:rgba(6,182,212,.055);border-color:rgba(6,182,212,.42);box-shadow:inset 3px 0 0 #06b6d4}
.item-card.is-polygon{background:rgba(168,85,247,.06);border-color:rgba(168,85,247,.42);box-shadow:inset 3px 0 0 #a855f7}
.mobile-stair-preview{color:#22d3ee;background:#0f0e17;border:1px solid rgba(6,182,212,.3);border-radius:7px;overflow:hidden}
.mobile-stair-preview .stair-design-svg{display:block;width:100%;height:auto}
.mobile-stair-preview .stair-design-svg text{fill:#b8b5ca;font:11px 'Segoe UI',sans-serif}
.mobile-stair-preview .stair-value-manual{fill:#ef4444!important;font-weight:700}
.mobile-stair-preview .stair-value-auto{fill:#94a3b8!important;font-weight:600}
.mobile-stair-preview .stair-point-label{fill:#ef4444!important;font-weight:700}
.mobile-stair-preview .stair-profile-partial{stroke-dasharray:7 3}
.mobile-stair-preview .stair-diagonal-guide{stroke:#f59e0b;stroke-width:1.1;stroke-dasharray:5 3;opacity:.86;vector-effect:non-scaling-stroke}
/* Caption: ukuran Tangga, sisi Polygon, dan diagonal diketik langsung di garis pada kanvas mobile. */
.stair-inline-editor,.polygon-side-editor,.polygon-distance-editor{box-sizing:border-box;display:flex;align-items:center;gap:2px;width:100%;height:100%;padding:2px 3px;border:1px solid rgba(239,68,68,.72);border-radius:5px;color:#f87171;background:rgba(15,14,23,.96);font:700 8px 'Segoe UI',sans-serif}
.stair-inline-editor span,.polygon-side-editor span,.polygon-distance-editor span{flex:0 0 auto;color:#22d3ee}.stair-inline-editor input,.polygon-side-editor input,.polygon-distance-editor input{box-sizing:border-box;min-width:0;width:100%;height:22px;padding:1px;border:0;outline:0;color:#f87171;background:transparent;font:700 10px 'Segoe UI',sans-serif;text-align:center}.polygon-side-editor em,.polygon-distance-editor em{color:#94a3b8;font-size:7px;font-style:normal}.polygon-distance-control.is-locked .polygon-distance-editor{border-color:#f59e0b}.stair-inline-control.is-auto .stair-inline-editor{border-color:rgba(148,163,184,.58)}.stair-inline-control.is-auto input{color:#94a3b8}
.polygon-side-editor:focus-within,.polygon-distance-editor:focus-within{border-color:#facc15;box-shadow:0 0 0 2px rgba(250,204,21,.32)}
.polygon-side-editor input,.polygon-distance-editor input{height:100%;min-height:44px}
/* Caption: outline input Tangga mobile dipadatkan menjadi satu baris tanpa mengurangi area sentuh diagram. */
.stair-inline-editor{padding:1px 3px;border-radius:4px}.stair-inline-editor input{height:16px;padding:0 1px;line-height:16px}
.mobile-stair-controls{display:grid;gap:7px;margin-top:10px}
.mobile-stair-method{display:grid;grid-template-columns:1fr 1fr;gap:4px;padding:4px;background:#0f0e17;border:1px solid #2a2540;border-radius:9px;margin-bottom:9px}
.mobile-stair-method button{padding:8px 5px;border:0;border-radius:6px;background:transparent;color:#9994b3;font-size:.68rem;font-weight:700}
.mobile-stair-method button.is-active{color:#fff;background:linear-gradient(135deg,#7c3aed,#06b6d4)}
.mobile-stair-direction{grid-column:1/-1}
.mobile-stair-custom{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}
.mobile-stair-custom label{display:flex!important;align-items:center;justify-content:center;gap:4px;padding:8px 4px;background:#151827;border:1px solid #2a2540;border-radius:7px;color:#b8b5ca!important;font-size:.65rem!important}
.mobile-stair-custom input{width:auto!important;margin:0}
.mobile-stair-status{grid-column:1/-1;padding:8px;border-radius:6px;background:#151827;color:#9994b3;font-size:.7rem}
.mobile-stair-status.is-valid{color:#22c55e}.mobile-stair-status.is-error{color:#f87171}.mobile-stair-status.is-info{color:#fbbf24}
.mobile-stair-open{margin-top:9px;width:100%;padding:9px;border:1px solid rgba(6,182,212,.45);border-radius:7px;background:#151827;color:#22d3ee;font-weight:700;font-size:.78rem}
.mobile-stair-open.is-ready{color:#22c55e;border-color:rgba(34,197,94,.45)}
.mobile-polygon-open{margin-top:9px;width:100%;padding:9px;border:1px solid rgba(168,85,247,.48);border-radius:7px;background:#151827;color:#c084fc;font-weight:700;font-size:.78rem}.mobile-polygon-open.is-ready{color:#22c55e;border-color:rgba(34,197,94,.45)}
.mobile-stair-overlay{position:fixed;inset:0;z-index:100;background:rgba(0,0,0,.72);display:flex;align-items:flex-end}
.mobile-stair-modal{width:100%;max-height:96vh;display:flex;flex-direction:column;background:#1a1625;border:1px solid #2a2540;border-radius:16px 16px 0 0;overflow:hidden}
.mobile-stair-head{display:flex;align-items:center;gap:8px;padding:13px 14px;border-bottom:1px solid #2a2540}.mobile-stair-head h2{font-size:.95rem;flex:1}.mobile-stair-close{background:none;border:none;color:#9994b3;font-size:1.5rem;padding:2px 6px}
.mobile-stair-body{padding:10px;overflow-y:auto}.mobile-stair-foot{display:grid;grid-template-columns:1fr 1.5fr;gap:8px;padding:10px;border-top:1px solid #2a2540}.mobile-stair-foot .btn{padding:11px;font-size:.82rem}
.item-field input[readonly]{color:#22d3ee;background:#121a24}
/* Caption: Polygon mobile memakai titik sentuh besar dan toolbar minimum tiga titik. */
.mobile-polygon-preview{position:relative;color:#22d3ee;background:#0f0e17;border:1px solid rgba(168,85,247,.38);border-radius:7px;overflow:hidden;user-select:none}.mobile-polygon-preview .polygon-design-svg{display:block;width:100%;height:auto;min-height:235px;touch-action:none}.mobile-polygon-preview .polygon-design-svg.is-zoomed{cursor:grab}.mobile-polygon-preview .polygon-design-svg.is-panning{cursor:grabbing}.mobile-polygon-preview .polygon-reference-label,.mobile-polygon-preview .polygon-reference-title{pointer-events:none;user-select:none}.mobile-polygon-preview .polygon-reference-title{fill:#b8b5ca;font:600 12px 'Segoe UI',sans-serif}.mobile-polygon-preview .polygon-reference-label-backdrop{fill:#0f0e17;opacity:.86}.mobile-polygon-preview .polygon-reference-title.is-photo-reference{fill:#f1f5f9;opacity:.58}.mobile-polygon-preview .polygon-photo-reference{opacity:.78;pointer-events:none}.mobile-polygon-preview .polygon-cut-path{fill:rgba(56,189,248,.1);stroke:#22d3ee;stroke-width:2.2;vector-effect:non-scaling-stroke}.mobile-polygon-preview .polygon-billing-box{fill:none;stroke:#ef4444;stroke-width:1.2;stroke-dasharray:6 6;vector-effect:non-scaling-stroke}.mobile-polygon-preview .polygon-point-handle{fill:#ef4444;stroke:#fff;stroke-width:1.5;vector-effect:non-scaling-stroke}.mobile-polygon-preview .polygon-point-handle.is-selected{fill:#facc15;stroke:#ef4444;stroke-width:2.2}.mobile-polygon-preview .polygon-point-label{fill:#f87171;font:700 11px 'Segoe UI',sans-serif}.mobile-polygon-preview .polygon-side-label{fill:#ef4444;font:700 9px 'Segoe UI',sans-serif}.mobile-polygon-preview .polygon-side-hit{stroke:transparent;stroke-width:20;vector-effect:non-scaling-stroke;pointer-events:stroke}.mobile-polygon-preview .polygon-side-hit.is-selected{stroke:rgba(250,204,21,.45);stroke-width:6}.mobile-polygon-toolbar{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-top:8px}.mobile-polygon-count{grid-column:1/-1;color:#9994b3;font-size:.68rem}.mobile-polygon-status{margin-top:7px;padding:8px;border-radius:6px;background:#151827;color:#f87171;font-size:.7rem}.mobile-polygon-status.is-valid{color:#22c55e}
.mobile-polygon-preview .polygon-point-hit{fill:transparent;stroke:transparent;pointer-events:all}.mobile-polygon-preview .polygon-point-hit:focus-visible{stroke:#facc15;stroke-width:2;outline:none}
.mobile-polygon-preview .polygon-photo-projective{overflow:visible}.mobile-polygon-preview .polygon-photo-projective-frame{position:relative;overflow:hidden}.mobile-polygon-preview .polygon-photo-projective-image{position:absolute;left:0;top:0;max-width:none;transform-origin:0 0;backface-visibility:hidden}
/* Caption: ungu memilih pasangan titik, sedangkan kuning menunjukkan ukuran Polygon yang sudah dikunci. */
.mobile-polygon-preview .polygon-point-handle.is-pair-selected{fill:#a855f7;stroke:#facc15;stroke-width:2.6}
.mobile-polygon-preview .polygon-side-label.is-locked{fill:#facc15;font-weight:700}.mobile-polygon-preview .polygon-locked-side-guide{stroke:#f59e0b;stroke-width:3;vector-effect:non-scaling-stroke;pointer-events:none}
.mobile-polygon-preview .polygon-axis-lock-guide{stroke:#22d3ee;stroke-width:4;stroke-dasharray:5 4;vector-effect:non-scaling-stroke;pointer-events:none}.mobile-polygon-preview .polygon-axis-lock-label{fill:#22d3ee;stroke:#0f0e17;stroke-width:3px;paint-order:stroke fill;font:800 13px 'Segoe UI',sans-serif;pointer-events:none}
.mobile-polygon-preview .polygon-distance-guide{stroke:#a855f7;stroke-width:1.5;stroke-dasharray:6 5;vector-effect:non-scaling-stroke}
.mobile-polygon-preview .polygon-distance-constraint.is-locked .polygon-distance-guide{stroke:#f59e0b}.mobile-polygon-preview .polygon-distance-constraint.is-selected:not(.is-locked) .polygon-distance-guide{stroke:#ef4444;stroke-width:2.5;stroke-dasharray:none}.mobile-polygon-preview .polygon-distance-constraint.is-selected.is-locked .polygon-distance-guide{stroke-width:2.5}
.mobile-polygon-preview .polygon-distance-label{fill:#d8b4fe;stroke:#0f0e17;stroke-width:3px;paint-order:stroke fill;font:700 9px 'Segoe UI',sans-serif}.mobile-polygon-preview .polygon-distance-constraint.is-locked .polygon-distance-label{fill:#facc15}
.mobile-polygon-distance-mode.is-active{color:#facc15!important;border:1px solid rgba(250,204,21,.6)!important}.mobile-polygon-unlock{color:#f59e0b!important;border:1px solid rgba(245,158,11,.45)!important}
.mobile-polygon-distance-panel{display:grid;grid-template-columns:auto minmax(64px,1fr) auto;align-items:center;gap:6px;margin-top:7px;padding:8px;border:1px dashed rgba(168,85,247,.5);border-radius:7px;background:rgba(168,85,247,.07);color:#9994b3;font-size:.7rem}.mobile-polygon-distance-panel.is-ready{border-style:solid}.mobile-polygon-distance-panel strong{color:#d8b4fe}.mobile-polygon-distance-panel input{min-width:0;padding:8px;color:#fff;background:#0f0e17;border:1px solid rgba(168,85,247,.55);border-radius:6px}.mobile-polygon-distance-panel .btn{grid-column:auto;padding:8px;font-size:.7rem}.mobile-polygon-distance-panel>span:first-child{grid-column:1/-1}
/* Caption: orientasi mobile membagi tombol manual dan navigator kandidat dalam baris sentuh yang ringkas. */
.mobile-polygon-orientation{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));align-items:center;gap:6px;margin-top:7px;padding:7px;border:1px solid rgba(34,211,238,.25);border-radius:7px;background:rgba(34,211,238,.045)}.mobile-polygon-orientation>strong{grid-column:1/-1;color:#22d3ee;font-size:.7rem}.mobile-polygon-orientation>.btn{padding:8px 4px;border:1px solid #2a2540;font-size:.66rem}.mobile-polygon-orientation>.btn:disabled{opacity:.42}.mobile-polygon-auto.is-active{color:#facc15;border-color:rgba(250,204,21,.55)!important}.mobile-polygon-orientation-hint{grid-column:1/-1;color:#6b7280;font-size:.66rem}.mobile-polygon-orientation-nav{grid-column:1/-1;display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;gap:6px;padding-top:5px;border-top:1px solid rgba(148,163,184,.18)}.mobile-polygon-orientation-nav .btn{width:auto;padding:8px 11px}.mobile-polygon-orientation-nav span{color:#22c55e;font-size:.7rem;font-weight:700;text-align:center}.mobile-polygon-orientation-nav span b{display:block;color:#facc15;font-size:.62rem}
.mobile-polygon-orientation>.polygon-axis-toggle.is-locked{color:#facc15;border-color:rgba(250,204,21,.6)!important;background:rgba(250,204,21,.08)}

/* Images */
.img-grid{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.img-thumb{position:relative;width:72px;height:72px;border-radius:8px;overflow:hidden;border:1px solid #2a2540}
.img-thumb img{width:100%;height:100%;object-fit:cover}
.img-thumb .img-rm{position:absolute;top:2px;right:2px;background:rgba(0,0,0,.7);color:#fff;border:none;border-radius:50%;width:20px;height:20px;font-size:.65rem;cursor:pointer;display:flex;align-items:center;justify-content:center}
.img-upload-btn{width:72px;height:72px;border:1px dashed #3d3560;background:#0f0e17;border-radius:8px;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#9994b3;font-size:.6rem;cursor:pointer;gap:3px}
.img-upload-btn span:first-child{font-size:.75rem;font-weight:700}
.img-upload-btn:focus-visible{outline:3px solid #67e8f9;outline-offset:2px}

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
      <button class="btn-add-item" onclick="addPolygonItem()" style="color:#c084fc">＋ Polygon</button>
      <button class="btn-add-item" onclick="openMobilePerspectiveReference()" style="color:#22d3ee" title="Buat mal persegi atau bentuk bebas dari foto">＋ Mal</button>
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
    <input type="file" id="imgInput" accept="image/*,application/pdf" multiple onchange="handleImgs(this)" style="display:none">
    <div class="img-grid" id="imgGrid">
      <button type="button" class="img-upload-btn" onclick="document.getElementById('imgInput').click()">
        <span>Tambah</span><span>gambar</span>
      </button>
    </div>
    <div id="mobilePerspectiveResult" style="display:none;margin-top:8px;color:#22c55e;font-size:.72rem;line-height:1.4"></div>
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
let mImages = [];  // [URL server atau blob preview lokal, ...]
// Caption upload: Nota tidak boleh dikirim sebelum seluruh URL foto siap disimpan.
const mobileImageUploadTasks = new Set();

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
    jenis:'tangga', arah_tangga:'kanan', stair_measurement_method:'dt',
    stair_ab:'', stair_bc:'', stair_cd:'', stair_at:'', stair_dt:'', stair_da:'', stair_dh:'', stair_ch:'', stair_ac:'', stair_bd:'', stair_manual_fields:[], stair_custom_fields:[],
    stair_link_ab_cd:true, stair_link_bc_da:true,
  });
  if (type === 'polygon') Object.assign(item, {
    // Caption: mobile memakai segitiga awal yang sama persis dengan editor desktop.
    jenis:'polygon', polygon_points:window.VectorDesign ? VectorDesign.defaultPolygonPoints() : [[0,0],[120,0],[60,90]], polygon_side_lengths:[], polygon_distance_constraints:[], polygon_axis_constraints:[],
  });
  return item;
}

let _mobileStairDraft = null;
let _mobilePolygonDraft = null;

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
/** Caption: baris ukuran mobile yang masih kosong dipakai ulang agar Tangga pertama tetap menjadi Baris 1. */
function addStairItem() {
  const stairItem = newItem('tangga');
  const targetIndex = window.VectorDesign
    ? VectorDesign.placeSizeItemAtFirstBlank(mItems, stairItem)
    : (mItems.push(stairItem) - 1);
  renderItems();
  requestAnimationFrame(() => openMobileStairDetail(targetIndex));
}
/** Caption: tombol Polygon mobile memakai ulang baris kosong dan langsung membuka kanvas. */
function addPolygonItem() {
  const polygonItem = newItem('polygon');
  const targetIndex = window.VectorDesign
    ? VectorDesign.placeSizeItemAtFirstBlank(mItems, polygonItem)
    : (mItems.push(polygonItem) - 1);
  syncMobilePolygonTotals(polygonItem);
  renderItems();
  requestAnimationFrame(() => openMobilePolygonDetail(targetIndex));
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

/** Caption: mobile menghitung harga Polygon dari bounding box plat seperti dashboard desktop. */
function syncMobilePolygonTotals(item) {
  if (item?.jenis !== 'polygon' || !window.VectorDesign) return null;
  const profile = VectorDesign.polygonMetrics(item);
  const measurement = VectorDesign.polygonMeasurementProgress(item);
  if (measurement.required && !measurement.complete) {
    item.panjang = '';
    item.lebar = '';
    item.harga_pcs = 0;
    item.total = 0;
    return { ...profile, measurement };
  }
  if (profile.valid) {
    // Caption: ukuran tagihan Polygon mobile disimpan satu desimal; titik pembentuknya tetap presisi untuk produksi.
    item.panjang = Math.round(profile.widthCm * 10) / 10;
    item.lebar = Math.round(profile.heightCm * 10) / 10;
    item.polygon_area_cm2 = Number(profile.areaCm2.toFixed(4));
    item.polygon_perimeter_cm = Number(profile.perimeterCm.toFixed(4));
    const price = parseFloat(item.harga_m2) || 0;
    item.harga_pcs = Math.round((profile.widthCm * profile.heightCm / 10000) * price);
    item.total = Math.round(item.harga_pcs * (parseFloat(item.qty) || 1));
  } else {
    item.panjang = '';
    item.lebar = '';
    item.harga_pcs = 0;
    item.total = 0;
  }
  return { ...profile, measurement };
}

/** Caption: satu pintu sinkronisasi menjaga kartu kotak, Tangga, dan Polygon tidak saling tertukar. */
function syncMobileShapeTotals(item, materialSource = mobileStairMaterialSource()) {
  if (item?.jenis === 'tangga') return syncMobileStairTotals(item, materialSource);
  if (item?.jenis === 'polygon') return syncMobilePolygonTotals(item);
  return null;
}

/** Caption: pemilih ringkas menjaga kedua metode pengukuran mudah dipakai dengan satu tangan. */
function mobileStairMethodSelectorHtml(item) {
  const method = VectorDesign.stairMeasurementMethod(item);
  const button = (value, label) => `<button type="button" class="${method === value ? 'is-active' : ''}" onclick="changeMobileStairMeasurementMethod('${value}')" aria-pressed="${method === value}">${label}</button>`;
  return `<div class="mobile-stair-method" role="group" aria-label="Metode pengukuran tangga">${button('dt', 'Siku / DT')}${button('diagonal', 'Diagonal Silang')}</div>`;
}

/** Caption: modal mobile menukar daftar input sesuai metode supaya layar tidak sesak. */
function mobileStairDetailHtml(item) {
  const profile = VectorDesign.stairProfileMetrics(item);
  const materialSource = mobileStairMaterialSource();
  const billing = VectorDesign.stairBillingMetrics(item, materialSource, profile);
  const custom = new Set(profile.customFields || VectorDesign.stairCustomFields(item));
  const customEditFields = VectorDesign.STAIR_CUSTOM_EDIT_FIELDS;
  const diagonalMethod = profile.measurementMethod === 'diagonal';
  const toggle = code => `<label><input type="checkbox" ${custom.has(code) ? 'checked' : ''} onchange="toggleMobileStairCustom('${code}',this.checked)">${VectorDesign.stairFieldLabel(code)}</label>`;
  return `${mobileStairMethodSelectorHtml(item)}<div class="mobile-stair-preview" id="mobileStairPreview">${VectorDesign.stairPreviewSvg(item, { materialSource, editable: true, inputHandler: 'editMobileStairDraft' })}</div><div class="mobile-stair-controls">${diagonalMethod ? '' : `<div class="mobile-stair-custom">${customEditFields.map(toggle).join('')}</div>`}<div class="item-field mobile-stair-direction"><label>ARAH</label><select id="mobileStairDirection" onchange="changeMobileStairDirection(this.value)"><option value="kanan" ${item.arah_tangga !== 'kiri' ? 'selected' : ''}>Naik ke Kanan</option><option value="kiri" ${item.arah_tangga === 'kiri' ? 'selected' : ''}>Naik ke Kiri</option></select></div><div id="mobileStairStatus" class="mobile-stair-status ${billing.valid ? 'is-valid' : 'is-error'}">${billing.valid ? `${billing.label}: ${VectorDesign.stairDisplayValue(billing.widthCm)} × ${VectorDesign.stairDisplayValue(billing.heightCm)} cm` : (profile.errors?.[0] || (diagonalMethod ? 'Isi AB, BC, CD, DA, AC, dan BD.' : 'Isi AB, AT, dan BC atau DT.'))}</div></div>`;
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
  if (preview) preview.innerHTML = VectorDesign.stairPreviewSvg(item, { materialSource, editable: true, inputHandler: 'editMobileStairDraft' });
  VectorDesign.STAIR_STORED_FIELDS.forEach(code => {
    const input = overlay.querySelector(`[data-mobile-stair-field="${code}"]`);
    const holder = input?.closest('[data-stair-inline-holder]');
    if (input && input !== document.activeElement) input.value = VectorDesign.stairDisplayValue(item[`stair_${code}`]);
    holder?.classList.toggle('is-manual', manual.has(code));
    holder?.classList.toggle('is-auto', !manual.has(code) && VectorDesign.numberValue(item[`stair_${code}`]) > 0);
  });
  const status = overlay.querySelector('#mobileStairStatus');
  if (status) {
    const released = result?.releasedLinks?.map(pair => pair === 'ab_cd' ? 'AB–CD' : 'BC–DA') || [];
    status.textContent = released.length ? `Kunci ${released.join(' dan ')} dilepas otomatis.` : (billing.valid ? `${billing.label}: ${VectorDesign.stairDisplayValue(billing.widthCm)} × ${VectorDesign.stairDisplayValue(billing.heightCm)} cm` : (profile.errors?.[0] || (profile.measurementMethod === 'diagonal' ? 'Lengkapi empat sisi dan dua diagonal.' : 'Lengkapi ukuran tangga.')));
    status.className = `mobile-stair-status ${released.length ? 'is-info' : (profile.valid ? 'is-valid' : 'is-error')}`;
  }
}

function editMobileStairDraft(code, value) {
  if (!_mobileStairDraft?.item) return;
  refreshMobileStairDetail(VectorDesign.applyStairProfileEdit(_mobileStairDraft.item, code, value));
}
/** Caption: perubahan metode mobile merender ulang diagram dan input tanpa menutup keyboard secara paksa. */
function changeMobileStairMeasurementMethod(method) {
  if (!_mobileStairDraft?.item) return;
  const result = VectorDesign.applyStairMeasurementMethod(_mobileStairDraft.item, method);
  const body = document.querySelector('#mobileStairOverlay .mobile-stair-body');
  if (body) body.innerHTML = mobileStairDetailHtml(_mobileStairDraft.item);
  refreshMobileStairDetail(result);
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

/** Caption: editor mobile menampilkan input sisi di kanvas dan tombol titik minimum yang mudah disentuh. */
function mobilePolygonDetailHtml(item) {
  const profile = VectorDesign.polygonMetrics(item);
  const measurement = VectorDesign.polygonMeasurementProgress(item);
  const selectedPoint = Math.max(0, Math.min(profile.rawPointsCm.length - 1, Number(_mobilePolygonDraft?.selectedPoint) || 0));
  const selectedSide = Number.isInteger(_mobilePolygonDraft?.selectedSide) ? _mobilePolygonDraft.selectedSide : -1;
  const distanceMode = Boolean(_mobilePolygonDraft?.distanceMode);
  const canUndo = Boolean(_mobilePolygonDraft?.history?.undo?.length);
  const canRedo = Boolean(_mobilePolygonDraft?.history?.redo?.length);
  const selectedPoints = (Array.isArray(_mobilePolygonDraft?.selectedPoints) ? _mobilePolygonDraft.selectedPoints : [])
    .filter((point,index,points)=>Number.isInteger(point)&&point>=0&&point<profile.rawPointsCm.length&&points.indexOf(point)===index).slice(0,2);
  const pairConstraint = selectedPoints.length===2 ? VectorDesign.polygonConstraintBetween(item,selectedPoints[0],selectedPoints[1]) : null;
  const pairLabel = selectedPoints.map(VectorDesign.polygonPointLabel).join('–');
  const selectedSideLocked = selectedSide>=0 && profile.sideConstraintsCm[selectedSide]>VectorDesign.POLYGON_TOLERANCE_CM;
  const orientationPair=selectedPoints.length===2?selectedPoints:(selectedSide>=0?[selectedSide,(selectedSide+1)%profile.rawPointsCm.length]:[]);
  const orientationLabel=orientationPair.map(VectorDesign.polygonPointLabel).join('–');
  const selectedAxisConstraint=orientationPair.length===2?VectorDesign.polygonAxisConstraintBetween(item,orientationPair[0],orientationPair[1]):null;
  const horizontalLocked=selectedAxisConstraint?.orientation==='horizontal';
  const verticalLocked=selectedAxisConstraint?.orientation==='vertical';
  const orientationSuggestions=Array.isArray(_mobilePolygonDraft?.orientationSuggestions)?_mobilePolygonDraft.orientationSuggestions:[];
  const orientationIndex=Math.max(0,Math.min(orientationSuggestions.length-1,Number(_mobilePolygonDraft?.orientationIndex)||0));
  const orientationSuggestion=orientationSuggestions[orientationIndex]||null;
  const status = measurement.required&&!measurement.complete
    ? `${measurement.calibrated?'Setiap ukuran berikutnya menggeser garis dan foto sambil mempertahankan ukuran yang sudah terkunci.':'Ukuran pertama mengatur skala seluruh garis dan foto secara proporsional satu kali.'} Terukur ${measurement.lockedSideCount}/${measurement.pointCount} rusuk dan ${measurement.lockedDiagonalCount}/${measurement.requiredDiagonalCount} diagonal.`
    : measurement.required
    ? `Sketsa foto siap produksi. Garis dan foto mengikuti seluruh ${measurement.pointCount} rusuk serta ${measurement.requiredDiagonalCount} diagonal terukur.`
    : profile.valid
    ? `Kebutuhan bahan ${VectorDesign.stairDisplayValue(profile.widthCm)} × ${VectorDesign.stairDisplayValue(profile.heightCm)} cm · ${profile.lockedConstraints.length} jarak · ${profile.axisConstraints.length} arah terkunci${profile.distanceConstraintsCm.length||profile.axisConstraints.length>=2?'':' · ukur diagonal atau kunci dua sisi untuk menetapkan sudut'}`
    : (profile.errors[0] || 'Atur minimal tiga titik sampai membentuk bidang.');
  return `<div class="mobile-polygon-preview" id="mobilePolygonPreview">${VectorDesign.polygonPreviewSvg(item, { editable:true, inputHandler:'editMobilePolygonSideLength', distanceInputHandler:'editMobilePolygonDistanceLength', pointHandler:'beginMobilePolygonPointDrag', pointKeyboardHandler:'moveMobilePolygonPointWithKeyboard', sideHandler:'selectMobilePolygonSide', selectedPoint, selectedSide, selectedPoints })}</div>
    <div class="mobile-polygon-toolbar">
      <button type="button" class="btn btn-ghost mobile-polygon-history" onclick="undoMobilePolygonEdit()" aria-label="Undo perubahan Polygon" aria-keyshortcuts="Control+Z Meta+Z" ${canUndo?'':'disabled'}>↶ Undo</button>
      <button type="button" class="btn btn-ghost mobile-polygon-history" onclick="redoMobilePolygonEdit()" aria-label="Redo perubahan Polygon" aria-keyshortcuts="Control+Shift+Z Meta+Shift+Z Control+Y" ${canRedo?'':'disabled'}>↷ Redo</button>
      <button class="btn btn-ghost" onclick="addMobilePolygonVertex()">+ Titik</button>
      <button class="btn btn-ghost" onclick="removeMobilePolygonVertex()" ${profile.rawPointsCm.length <= VectorDesign.POLYGON_MIN_POINTS ? 'disabled' : ''}>− Titik</button>
      <button class="btn btn-ghost mobile-polygon-distance-mode ${distanceMode?'is-active':''}" onclick="toggleMobilePolygonDistanceMode()">${distanceMode?'Selesai Pilih':'Ukur Diagonal'}</button>
      ${selectedSideLocked&&!distanceMode?`<button class="btn btn-ghost mobile-polygon-unlock" onclick="releaseMobilePolygonSelectedSide()">Lepas Sisi</button>`:''}
      <span class="mobile-polygon-count">${distanceMode?(selectedPoints.length<2?`Pilih ${selectedPoints.length?'titik kedua':'dua titik'} pada gambar`:`Isi ukuran pada garis ${pairLabel}`):'Ketuk garis untuk isi panjang · seret titik mengikuti sketsa'} · Tekan Enter untuk menerapkan ukuran · ${profile.rawPointsCm.length}/${VectorDesign.POLYGON_MAX_POINTS}</span>
    </div>
    <div class="mobile-polygon-orientation"><strong>Orientasi${orientationLabel?` ${orientationLabel}`:''}</strong><button class="btn btn-ghost polygon-axis-toggle ${horizontalLocked?'is-locked':''}" onclick="${horizontalLocked?'releaseMobileSelectedPolygonAxis()':"alignMobileSelectedPolygon('horizontal')"}" ${orientationPair.length===2&&!verticalLocked?'':'disabled'}>${horizontalLocked?'🔓 Lepas Horizontal':'↔ Kunci Horizontal'}</button><button class="btn btn-ghost polygon-axis-toggle ${verticalLocked?'is-locked':''}" onclick="${verticalLocked?'releaseMobileSelectedPolygonAxis()':"alignMobileSelectedPolygon('vertical')"}" ${orientationPair.length===2&&!horizontalLocked?'':'disabled'}>${verticalLocked?'🔓 Lepas Vertikal':'↕ Kunci Vertikal'}</button><button class="btn btn-ghost mobile-polygon-auto ${orientationSuggestion?'is-active':''}" onclick="startMobilePolygonAutoRotate()" ${profile.axisConstraints.length?'disabled title="Lepas semua kunci arah sebelum Auto Rotate"':''}>⟳ Auto Rotate</button>${orientationSuggestion?`<div class="mobile-polygon-orientation-nav"><button class="btn btn-ghost" onclick="stepMobilePolygonOrientation(-1)" aria-label="Kandidat sebelumnya">←</button><span><b>${orientationSuggestion.best?'MINIMUM':'SARAN'} ${orientationIndex+1}/${orientationSuggestions.length}</b>${esc(VectorDesign.stairDisplayValue(orientationSuggestion.widthCm))} × ${esc(VectorDesign.stairDisplayValue(orientationSuggestion.heightCm))} cm</span><button class="btn btn-ghost" onclick="stepMobilePolygonOrientation(1)" aria-label="Kandidat berikutnya">→</button></div>`:`<span class="mobile-polygon-orientation-hint">${selectedAxisConstraint?`${orientationLabel} terkunci ${horizontalLocked?'horizontal':'vertikal'}; tekan Lepas untuk mengubahnya.`:(profile.axisConstraints.length?'Kunci lama tetap aktif. Pilih garis berikutnya untuk membentuk siku.':(orientationLabel?'Kunci arah garis atau cari ukuran bahan minimum.':'Pilih garis untuk dikunci, atau gunakan Auto Rotate.'))}</span>`}</div>
    ${distanceMode?`<div class="mobile-polygon-distance-panel ${selectedPoints.length===2?'is-ready':''}">${selectedPoints.length===2?`<strong>${pairConstraint?'TERKUNCI':'GARIS MERAH'} ${pairLabel}</strong><span>${pairConstraint?`${esc(VectorDesign.stairDisplayValue(pairConstraint.length))} cm menentukan sudut bentuk.`:'Ketik ukuran pada kotak di garis, lalu tekan Enter.'}</span>${pairConstraint?`<button class="btn btn-ghost mobile-polygon-unlock" onclick="releaseMobilePolygonSelectedDistance()">Lepas</button>`:''}`:'<span>Ketuk titik pertama lalu titik kedua.</span>'}</div>`:''}
    <div id="mobilePolygonDetailStatus" class="mobile-polygon-status ${profile.valid&&measurement.complete ? 'is-valid' : ''}">${status}</div>`;
}

/** Caption: controller viewport dipasang lagi setelah render tanpa membuang posisi zoom/pan milik draft. */
function installMobilePolygonViewportInteractions() {
  const svg=document.querySelector('#mobilePolygonPreview .polygon-design-svg');
  if(!svg||!_mobilePolygonDraft||!window.VectorDesign?.attachPolygonViewport)return;
  _mobilePolygonDraft.viewport||={zoom:1};
  _mobilePolygonDraft.viewportController=VectorDesign.attachPolygonViewport(svg,_mobilePolygonDraft.viewport,{
    maxZoom:10,
    cancelActiveEdit:()=>_mobilePolygonDraft?.cancelPointDrag?.(),
  });
}

/** Caption: modal mobile menyalin item ke draft sehingga tombol Batal tidak mengubah pesanan. */
function openMobilePolygonDetail(index) {
  const source = mItems[index];
  if (!source || source.jenis !== 'polygon' || !window.VectorDesign) return;
  const item = JSON.parse(JSON.stringify(source));
  if (VectorDesign.polygonRawPoints(item).length < VectorDesign.POLYGON_MIN_POINTS) VectorDesign.persistPolygonPoints(item, VectorDesign.defaultPolygonPoints());
  _mobilePolygonDraft = { index, item, selectedPoint:0, selectedSide:-1, distanceMode:false, selectedPoints:[], orientationSuggestions:[], orientationIndex:-1, orientationBasePoints:null, history:VectorDesign.createPolygonHistory(), viewport:{zoom:1}, viewportController:null, cancelPointDrag:null };
  document.getElementById('mobilePolygonOverlay')?.remove();
  const overlay = document.createElement('div');
  overlay.id = 'mobilePolygonOverlay';
  overlay.className = 'mobile-stair-overlay';
  overlay.innerHTML = `<div class="mobile-stair-modal" role="dialog" aria-modal="true" aria-labelledby="mobilePolygonTitle"><div class="mobile-stair-head"><h2 id="mobilePolygonTitle">⬡ Polygon: Baris ${index + 1}</h2><button class="mobile-stair-close" onclick="closeMobilePolygonDetail()" aria-label="Tutup editor Polygon">×</button></div><div class="mobile-stair-body">${mobilePolygonDetailHtml(item)}</div><div class="mobile-stair-foot"><button class="btn btn-ghost" onclick="closeMobilePolygonDetail()">Batal</button><button class="btn btn-primary" onclick="saveMobilePolygonDetail()">Simpan Polygon</button></div></div>`;
  document.body.appendChild(overlay);
  requestAnimationFrame(()=>{
    installMobilePolygonViewportInteractions();
    overlay.querySelector('.mobile-stair-close')?.focus();
  });
}

/** Caption: penutupan modal membuang draft Polygon yang belum disimpan. */
function closeMobilePolygonDetail() {
  _mobilePolygonDraft?.cancelPointDrag?.();
  document.getElementById('mobilePolygonOverlay')?.remove();
  _mobilePolygonDraft = null;
}

/** Caption: keyboard fisik dapat menutup editor bentuk mobile tanpa membuang data Nota yang sudah tersimpan. */
document.addEventListener('keydown',event=>{
  if(handleMobilePolygonHistoryShortcut(event))return;
  if(event.key==='Escape'&&document.getElementById('mobilePolygonOverlay'))closeMobilePolygonDetail();
});

/** Caption: render ulang dilakukan setelah gestur selesai agar input sisi mengikuti posisi terbaru. */
function refreshMobilePolygonDetail() {
  const body = document.querySelector('#mobilePolygonOverlay .mobile-stair-body');
  if (body && _mobilePolygonDraft?.item) {
    body.innerHTML = mobilePolygonDetailHtml(_mobilePolygonDraft.item);
    requestAnimationFrame(installMobilePolygonViewportInteractions);
  }
}

/** Caption: perubahan geometri menghapus kandidat orientasi lama agar tombol panah tidak memakai sketsa kedaluwarsa. */
function clearMobilePolygonOrientationSuggestions() {
  if(!_mobilePolygonDraft)return;
  _mobilePolygonDraft.orientationSuggestions=[];
  _mobilePolygonDraft.orientationIndex=-1;
  _mobilePolygonDraft.orientationBasePoints=null;
}

/** Caption: mutasi mobile dicatat utuh agar Undo mengembalikan titik, rusuk, diagonal, dan kunci arah bersama-sama. */
function mutateMobilePolygonDraft(mutator) {
  if(!_mobilePolygonDraft?.item||typeof mutator!=='function')return undefined;
  const before=VectorDesign.polygonHistorySnapshot(_mobilePolygonDraft.item);
  const result=mutator();
  VectorDesign.recordPolygonHistory(_mobilePolygonDraft.history,before,_mobilePolygonDraft.item);
  return result;
}

/** Caption: pemulihan riwayat mobile membersihkan pilihan lama agar tombol tidak menunjuk indeks yang sudah berubah. */
function restoreMobilePolygonHistory(direction) {
  if(!_mobilePolygonDraft?.item)return false;
  _mobilePolygonDraft.cancelPointDrag?.();
  const result=VectorDesign.stepPolygonHistory(_mobilePolygonDraft.history,_mobilePolygonDraft.item,direction);
  if(!result.changed)return false;
  _mobilePolygonDraft.item=result.item;
  _mobilePolygonDraft.selectedPoint=Math.max(0,Math.min(_mobilePolygonDraft.selectedPoint||0,VectorDesign.polygonRawPoints(result.item).length-1));
  _mobilePolygonDraft.selectedSide=-1;
  _mobilePolygonDraft.selectedPoints=[];
  clearMobilePolygonOrientationSuggestions();
  refreshMobilePolygonDetail();
  return true;
}

function undoMobilePolygonEdit(){restoreMobilePolygonHistory('undo');}
function redoMobilePolygonEdit(){restoreMobilePolygonHistory('redo');}

/** Caption: shortcut keyboard eksternal tidak menimpa Undo teks yang sedang diketik pada input ukuran. */
function handleMobilePolygonHistoryShortcut(event) {
  if(!document.getElementById('mobilePolygonOverlay')||!(event.ctrlKey||event.metaKey)||event.altKey)return false;
  if(event.target?.matches?.('input, textarea, [contenteditable="true"]'))return false;
  const key=String(event.key||'').toLowerCase();
  const direction=key==='y'||(key==='z'&&event.shiftKey)?'redo':(key==='z'?'undo':'');
  if(!direction)return false;
  event.preventDefault();
  restoreMobilePolygonHistory(direction);
  return true;
}

/** Caption: pasangan orientasi mobile dibaca dari sisi aktif atau dua titik diagonal yang sedang dipilih. */
function selectedMobilePolygonOrientationPair() {
  if(!_mobilePolygonDraft?.item)return[];
  const points=VectorDesign.polygonRawPoints(_mobilePolygonDraft.item);
  const selected=Array.isArray(_mobilePolygonDraft.selectedPoints)?_mobilePolygonDraft.selectedPoints:[];
  if(selected.length===2&&points[selected[0]]&&points[selected[1]])return[...selected];
  const side=Number(_mobilePolygonDraft.selectedSide);
  return Number.isInteger(side)&&side>=0&&points[side]?[side,(side+1)%points.length]:[];
}

/** Caption: kunci arah mobile mempertahankan garis lama saat sisi berikutnya dibuat tegak lurus. */
function alignMobileSelectedPolygon(orientation) {
  const pair=selectedMobilePolygonOrientationPair();
  if(!_mobilePolygonDraft?.item||pair.length!==2){showMobilePolygonConstraintError('Pilih satu garis terlebih dahulu.');return;}
  clearMobilePolygonOrientationSuggestions();
  const result=mutateMobilePolygonDraft(()=>VectorDesign.alignPolygonPair(_mobilePolygonDraft.item,pair[0],pair[1],orientation));
  refreshMobilePolygonDetail();
  showMobilePolygonConstraintError(result.constraintError);
}

/** Caption: pelepasan arah mobile berlaku hanya pada garis aktif agar kunci lain tidak hilang. */
function releaseMobileSelectedPolygonAxis() {
  const pair=selectedMobilePolygonOrientationPair();
  if(!_mobilePolygonDraft?.item||pair.length!==2)return;
  clearMobilePolygonOrientationSuggestions();
  mutateMobilePolygonDraft(()=>VectorDesign.removePolygonAxisConstraint(_mobilePolygonDraft.item,pair[0],pair[1]));
  refreshMobilePolygonDetail();
}

/** Caption: pencarian mobile menyimpan titik awal lalu langsung menampilkan kandidat bahan paling hemat. */
function startMobilePolygonAutoRotate() {
  if(!_mobilePolygonDraft?.item)return;
  if(VectorDesign.polygonAxisConstraints(_mobilePolygonDraft.item).length){showMobilePolygonConstraintError('Lepas semua kunci horizontal/vertikal sebelum Auto Rotate.');return;}
  const suggestions=VectorDesign.polygonOrientationSuggestions(_mobilePolygonDraft.item);
  if(!suggestions.length){showMobilePolygonConstraintError('Belum ada bentuk yang dapat dicari orientasinya.');return;}
  _mobilePolygonDraft.orientationBasePoints=VectorDesign.polygonRawPoints(_mobilePolygonDraft.item);
  _mobilePolygonDraft.orientationSuggestions=suggestions;
  _mobilePolygonDraft.orientationIndex=0;
  mutateMobilePolygonDraft(()=>VectorDesign.applyPolygonRotation(_mobilePolygonDraft.item,suggestions[0].rotationDeg,_mobilePolygonDraft.orientationBasePoints));
  refreshMobilePolygonDetail();
}

/** Caption: navigator mobile berputar dari kandidat terakhir ke pertama tanpa menumpuk rotasi. */
function stepMobilePolygonOrientation(direction) {
  const suggestions=_mobilePolygonDraft?.orientationSuggestions||[];
  const basePoints=_mobilePolygonDraft?.orientationBasePoints;
  if(!_mobilePolygonDraft?.item||!suggestions.length||!Array.isArray(basePoints))return;
  const current=Number(_mobilePolygonDraft.orientationIndex)||0;
  const index=(current+(Number(direction)<0?-1:1)+suggestions.length)%suggestions.length;
  _mobilePolygonDraft.orientationIndex=index;
  mutateMobilePolygonDraft(()=>VectorDesign.applyPolygonRotation(_mobilePolygonDraft.item,suggestions[index].rotationDeg,basePoints));
  refreshMobilePolygonDetail();
}

/** Caption: kegagalan constraint ditampilkan di area status agar bentuk lama yang aman tetap terlihat. */
function showMobilePolygonConstraintError(message) {
  if (!message) return;
  const status=document.getElementById('mobilePolygonDetailStatus');
  if(status){status.textContent=message;status.classList.remove('is-valid');}
}

/** Caption: Enter menerapkan angka sisi mobile sekali setelah operator selesai mengetik. */
function editMobilePolygonSideLength(sideIndex, value) {
  if (!_mobilePolygonDraft?.item) return;
  clearMobilePolygonOrientationSuggestions();
  const result=mutateMobilePolygonDraft(()=>VectorDesign.applyPolygonSideLength(_mobilePolygonDraft.item, sideIndex, value));
  _mobilePolygonDraft.selectedPoint = (Number(sideIndex) + 1) % VectorDesign.polygonRawPoints(_mobilePolygonDraft.item).length;
  _mobilePolygonDraft.selectedSide = Number(sideIndex) || 0;
  refreshMobilePolygonDetail();
  showMobilePolygonConstraintError(result.constraintError);
}

/** Caption: sentuhan garis mobile menampilkan hanya satu input supaya angka tidak menutupi bidang. */
function selectMobilePolygonSide(event, sideIndex) {
  if (!_mobilePolygonDraft?.item || (event?.button ?? 0) > 0) return;
  event?.preventDefault();
  if (_mobilePolygonDraft.distanceMode) return;
  const points = VectorDesign.polygonRawPoints(_mobilePolygonDraft.item);
  const nextSide = Math.max(0, Math.min(points.length - 1, Number(sideIndex) || 0));
  _mobilePolygonDraft.selectedSide = nextSide;
  _mobilePolygonDraft.selectedPoint = (nextSide + 1) % points.length;
  refreshMobilePolygonDetail();
  requestAnimationFrame(() => {
    const input = document.querySelector(`#mobilePolygonOverlay [data-polygon-side-input="${nextSide}"]`);
    input?.focus();
    input?.select();
  });
}

/** Caption: mode jarak mobile mencegah sentuhan pemilihan dua titik dianggap sebagai drag bentuk. */
function toggleMobilePolygonDistanceMode() {
  if (!_mobilePolygonDraft?.item) return;
  _mobilePolygonDraft.distanceMode=!_mobilePolygonDraft.distanceMode;
  _mobilePolygonDraft.selectedPoints=[];
  _mobilePolygonDraft.selectedSide=-1;
  refreshMobilePolygonDetail();
}

/** Caption: sentuhan ketiga memulai pasangan baru sehingga alur ukur tetap cepat di layar kecil. */
function selectMobilePolygonDistancePoint(pointIndex) {
  if (!_mobilePolygonDraft?.item) return;
  const index=Number(pointIndex)||0;
  const selected=Array.isArray(_mobilePolygonDraft.selectedPoints)?[..._mobilePolygonDraft.selectedPoints]:[];
  if(selected.length>=2) selected.splice(0,selected.length,index); else if(!selected.includes(index)) selected.push(index);
  _mobilePolygonDraft.selectedPoints=selected;
  _mobilePolygonDraft.selectedPoint=index;
  _mobilePolygonDraft.selectedSide=-1;
  refreshMobilePolygonDetail();
  if(selected.length===2) requestAnimationFrame(()=>document.querySelector('#mobilePolygonOverlay [data-polygon-distance-input]')?.select());
}

/** Caption: Enter pada diagonal mobile mengunci jarak ujung-ke-ujung untuk mempertahankan sudut lapangan. */
function editMobilePolygonDistanceLength(firstIndex,secondIndex,rawValue) {
  if(!_mobilePolygonDraft?.item)return;
  const value=Number(String(rawValue).replace(',','.'));
  if(!(value>VectorDesign.POLYGON_TOLERANCE_CM)){showMobilePolygonConstraintError('Masukkan jarak lebih dari 0 cm.');return;}
  clearMobilePolygonOrientationSuggestions();
  const result=mutateMobilePolygonDraft(()=>VectorDesign.applyPolygonDistanceConstraint(_mobilePolygonDraft.item,firstIndex,secondIndex,value));
  refreshMobilePolygonDetail();
  showMobilePolygonConstraintError(result.constraintError);
}

/** Caption: kunci pasangan mobile dilepas hanya melalui tombol eksplisit. */
function releaseMobilePolygonSelectedDistance() {
  const points=_mobilePolygonDraft?.selectedPoints||[];
  if(!_mobilePolygonDraft?.item||points.length!==2)return;
  mutateMobilePolygonDraft(()=>VectorDesign.removePolygonDistanceConstraint(_mobilePolygonDraft.item,points[0],points[1]));
  refreshMobilePolygonDetail();
}

/** Caption: sisi mobile yang sudah dikunci dapat dibebaskan tanpa menghapus titik. */
function releaseMobilePolygonSelectedSide() {
  if(!_mobilePolygonDraft?.item||!Number.isInteger(_mobilePolygonDraft.selectedSide)||_mobilePolygonDraft.selectedSide<0)return;
  const points=VectorDesign.polygonRawPoints(_mobilePolygonDraft.item);
  const side=_mobilePolygonDraft.selectedSide;
  mutateMobilePolygonDraft(()=>VectorDesign.removePolygonDistanceConstraint(_mobilePolygonDraft.item,side,(side+1)%points.length));
  refreshMobilePolygonDetail();
}

/** Caption: tombol tambah memilih titik baru agar dapat langsung digeser atau dihapus lagi. */
function addMobilePolygonVertex() {
  if (!_mobilePolygonDraft?.item) return;
  clearMobilePolygonOrientationSuggestions();
  const result = mutateMobilePolygonDraft(()=>VectorDesign.addPolygonPoint(_mobilePolygonDraft.item));
  if(result.blockedReason){const status=document.getElementById('mobilePolygonDetailStatus');if(status){status.textContent=result.blockedReason;status.classList.remove('is-valid');}return;}
  if (Number.isInteger(result.insertedIndex)) _mobilePolygonDraft.selectedPoint = result.insertedIndex;
  _mobilePolygonDraft.selectedSide = -1;
  _mobilePolygonDraft.selectedPoints = [];
  refreshMobilePolygonDetail();
}

/** Caption: penghapusan mobile tetap berhenti pada batas minimum tiga titik. */
function removeMobilePolygonVertex() {
  if (!_mobilePolygonDraft?.item) return;
  clearMobilePolygonOrientationSuggestions();
  const selected = Number(_mobilePolygonDraft.selectedPoint) || 0;
  const result = mutateMobilePolygonDraft(()=>VectorDesign.removePolygonPoint(_mobilePolygonDraft.item, selected));
  _mobilePolygonDraft.selectedPoint = Math.max(0, Math.min(selected, result.rawPointsCm.length - 1));
  _mobilePolygonDraft.selectedSide = -1;
  _mobilePolygonDraft.selectedPoints = [];
  refreshMobilePolygonDetail();
}

/** Caption: drag sentuh memakai koordinat SVG tetap agar jari tidak membuat titik meloncat saat preview diskalakan ulang. */
function beginMobilePolygonPointDrag(event, pointIndex) {
  if (!_mobilePolygonDraft?.item || event.button > 0) return;
  event.preventDefault();
  if (_mobilePolygonDraft.distanceMode) {
    selectMobilePolygonDistancePoint(Number(pointIndex)||0);
    return;
  }
  clearMobilePolygonOrientationSuggestions();
  const svg = event.currentTarget?.ownerSVGElement;
  if (!svg) return;
  const pointerId=event.pointerId;
  const originalSnapshot=VectorDesign.polygonHistorySnapshot(_mobilePolygonDraft.item);
  let active=true;
  _mobilePolygonDraft.selectedPoint = Number(pointIndex) || 0;
  _mobilePolygonDraft.selectedSide = -1;
  const mapping = {
    minX:Number(svg.dataset.polygonMinX)||0, minY:Number(svg.dataset.polygonMinY)||0,
    originX:Number(svg.dataset.polygonOriginX)||0, originY:Number(svg.dataset.polygonOriginY)||0,
    scale:Number(svg.dataset.polygonScale)||1,
  };
  const toSvgPoint = pointerEvent => {
    const point = svg.createSVGPoint();
    point.x = pointerEvent.clientX; point.y = pointerEvent.clientY;
    return point.matrixTransform(svg.getScreenCTM().inverse());
  };
  const redraw = () => {
    const points = VectorDesign.polygonRawPoints(_mobilePolygonDraft.item).map(([x,y]) => [mapping.originX+((x-mapping.minX)*mapping.scale),mapping.originY+((y-mapping.minY)*mapping.scale)]);
    const path = svg.querySelector('[data-polygon-cut-path]');
    if (path) path.setAttribute('d', points.map(([x,y],index)=>`${index?'L':'M'} ${x} ${y}`).join(' ')+' Z');
    points.forEach(([x,y],index)=>{const handle=svg.querySelector(`[data-polygon-point-index="${index}"]`);if(handle){handle.setAttribute('cx',x);handle.setAttribute('cy',y);}});
  };
  const move = moveEvent => {
    if(!active||moveEvent.pointerId!==pointerId)return;
    const point = toSvgPoint(moveEvent);
    VectorDesign.applyPolygonPoint(_mobilePolygonDraft.item,pointIndex,mapping.minX+((point.x-mapping.originX)/mapping.scale),mapping.minY+((point.y-mapping.originY)/mapping.scale));
    redraw();
  };
  const cleanup=()=>{
    active=false;
    window.removeEventListener('pointermove',move); window.removeEventListener('pointerup',stop); window.removeEventListener('pointercancel',stop);
    if(_mobilePolygonDraft?.cancelPointDrag===cancelPointDrag)_mobilePolygonDraft.cancelPointDrag=null;
  };
  const cancelPointDrag=()=>{
    if(!active||!_mobilePolygonDraft?.item)return;
    cleanup();
    _mobilePolygonDraft.item=JSON.parse(originalSnapshot);
    redraw();
  };
  const stop = stopEvent => {
    if(!active||stopEvent.pointerId!==pointerId)return;
    cleanup();
    VectorDesign.recordPolygonHistory(_mobilePolygonDraft.history,originalSnapshot,_mobilePolygonDraft.item);
    refreshMobilePolygonDetail();
  };
  _mobilePolygonDraft.cancelPointDrag=cancelPointDrag;
  window.addEventListener('pointermove',move); window.addEventListener('pointerup',stop); window.addEventListener('pointercancel',stop);
}

/** Caption: keyboard eksternal di HP atau tablet dapat menggeser titik tanpa bergantung pada drag sentuh. */
function moveMobilePolygonPointWithKeyboard(event,pointIndex) {
  if(!_mobilePolygonDraft?.item)return;
  const index=Number(pointIndex)||0;
  if(_mobilePolygonDraft.distanceMode&&(event.key==='Enter'||event.key===' ')){
    event.preventDefault();
    selectMobilePolygonDistancePoint(index);
    return;
  }
  const movement={ArrowLeft:[-1,0],ArrowRight:[1,0],ArrowUp:[0,-1],ArrowDown:[0,1]}[event.key];
  if(!movement)return;
  event.preventDefault();
  clearMobilePolygonOrientationSuggestions();
  const points=VectorDesign.polygonRawPoints(_mobilePolygonDraft.item);
  const point=points[index];
  if(!point)return;
  const step=event.shiftKey?1:.1;
  mutateMobilePolygonDraft(()=>VectorDesign.applyPolygonPoint(_mobilePolygonDraft.item,index,point[0]+(movement[0]*step),point[1]+(movement[1]*step)));
  _mobilePolygonDraft.selectedPoint=index;
  _mobilePolygonDraft.selectedSide=-1;
  refreshMobilePolygonDetail();
  requestAnimationFrame(()=>document.querySelectorAll('#mobilePolygonOverlay .polygon-point-hit')[index]?.focus());
}

/** Caption: koordinat draft dan hasil harga baru masuk mItems setelah Polygon lolos validasi. */
function saveMobilePolygonDetail() {
  if (!_mobilePolygonDraft?.item) return;
  const { index, item } = _mobilePolygonDraft;
  const measurement=VectorDesign.polygonMeasurementProgress(item);
  if(!measurement.complete){
    refreshMobilePolygonDetail();
    showMobilePolygonConstraintError(`Lengkapi ${measurement.missingSideCount} rusuk dan ${measurement.missingDiagonalCount} diagonal lagi.`);
    return;
  }
  item.polygon_measurement_pending=false;
  const profile = syncMobilePolygonTotals(item);
  if (!profile?.valid) return refreshMobilePolygonDetail();
  mItems[index] = item;
  calcItemTotal(index);
  closeMobilePolygonDetail();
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
  mItems.forEach(item => syncMobileShapeTotals(item, materialSource));
  const gt = calcGrandTotal();
  document.getElementById('grandTotalDisp').textContent = dispRp(gt);

  const list = document.getElementById('itemsList');
  list.innerHTML = mItems.map((it, i) => {
    const stair = it.jenis === 'tangga';
    const polygon = it.jenis === 'polygon';
    const shape = stair || polygon;
    const profile = stair && window.VectorDesign ? VectorDesign.stairProfileMetrics(it) : null;
    const billing = stair && profile ? VectorDesign.stairBillingMetrics(it, materialSource, profile) : null;
    const polygonProfile = polygon && window.VectorDesign ? VectorDesign.polygonMetrics(it) : null;
    const polygonReady = polygonProfile?.valid && VectorDesign.polygonMeasurementProgress(it).complete;
    const sizeReadonly = shape ? 'readonly aria-readonly="true"' : '';
    const lengthEvents = shape ? '' : `onchange="updateItem(${i},'panjang',this.value)" oninput="liveItem(${i},'panjang',this.value)"`;
    const heightEvents = shape ? '' : `onchange="updateItem(${i},'lebar',this.value)" oninput="liveItem(${i},'lebar',this.value)"`;
    return `
    <div class="item-card ${polygon ? 'is-polygon' : (stair ? 'is-stair' : '')}">
      <div class="item-no">Baris ${i+1}</div>
      ${mItems.length > 1 ? `<button class="item-del" onclick="removeItem(${i})" title="Hapus baris">✕</button>` : ''}
      <div class="item-grid">
        <div class="item-field">
          <label>${polygon ? 'Panjang Kebutuhan' : (stair ? (billing?.customerMaterial ? 'AB Penagihan' : 'Panjang Kebutuhan') : 'Panjang')} (cm)</label>
          <input type="text" inputmode="decimal" value="${shape ? VectorDesign.stairDisplayValue(it.panjang) : it.panjang}" placeholder="${shape ? 'otomatis' : '0'}" ${sizeReadonly} ${lengthEvents}>
        </div>
        <div class="item-field">
          <label>${polygon ? 'Tinggi Kebutuhan' : (stair ? (billing?.customerMaterial ? 'AT Penagihan' : 'Tinggi Kebutuhan') : 'Tinggi')} (cm)</label>
          <input type="text" inputmode="decimal" value="${shape ? VectorDesign.stairDisplayValue(it.lebar) : it.lebar}" placeholder="${shape ? 'otomatis' : '0'}" ${sizeReadonly} ${heightEvents}>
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
      ${polygon ? `<button type="button" class="mobile-polygon-open ${polygonReady ? 'is-ready' : ''}" onclick="openMobilePolygonDetail(${i})">⬡ ${polygonReady ? 'Edit' : 'Lengkapi'} Polygon</button>` : ''}
      ${it.perspective_reference_url ? `<button type="button" class="mobile-stair-open is-ready" onclick="openMobilePerspectiveItemReference(${i})">▱ ${String(it.reference_transform||'').startsWith('photo-polygon-') ? 'Buka Foto Acuan Mal' : 'Buka Referensi Top View'}</button>` : ''}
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
async function handleImgs(input) {
  const selectedFiles = Array.from(input.files);
  const remaining = 5 - mImages.length;
  // Caption picker: format dan jumlah ditolak terbuka sebelum thumbnail lokal dibuat.
  const allowedTypes = new Set(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
  const invalid = selectedFiles.find(file => !allowedTypes.has(String(file.type || '').toLowerCase()) && !/\.(?:jpe?g|png|webp|gif)$/i.test(String(file.name || '')));
  if (invalid) {
    input.value = '';
    showErr(document.getElementById('formErr'), 'Gambar referensi harus berupa JPG, PNG, WebP, atau GIF.');
    return;
  }
  const oversized = selectedFiles.find(file => Number(file.size || 0) <= 0 || Number(file.size) > 12 * 1024 * 1024);
  if (oversized) {
    input.value = '';
    showErr(document.getElementById('formErr'), 'Setiap gambar referensi maksimal 12 MB.');
    return;
  }
  if (selectedFiles.length > remaining) {
    input.value = '';
    showErr(document.getElementById('formErr'), `Maksimal 5 gambar. Ruang tersisa ${remaining}.`);
    return;
  }
  if (!selectedFiles.length) return;
  input.value = '';
  if (!window.ImageCropper?.cropFiles) {
    showErr(document.getElementById('formErr'), 'Editor crop belum termuat. Muat ulang halaman lalu coba lagi.');
    return;
  }
  const files = await ImageCropper.cropFiles(selectedFiles, { title: 'Crop gambar referensi' });
  if (!files) return;
  const pendingFiles = files.map(file => ({
    file,
    previewUrl: URL.createObjectURL(file),
  }));
  if (!pendingFiles.length) return;

  // Caption respons visual: blob lokal langsung terlihat, lalu diganti URL server
  // tanpa menaruh data base64 besar di kolom desain_referensi.
  mImages.push(...pendingFiles.map(entry => entry.previewUrl));
  renderImgs();
  const uploadTask = (async () => {
    for (const entry of pendingFiles) {
      if (!mImages.includes(entry.previewUrl)) {
        URL.revokeObjectURL(entry.previewUrl);
        continue;
      }
      const payload = new FormData();
      payload.append('file', entry.file);
      try {
        const response = await fetch('/upload-design-ref.php', {
          method: 'POST',
          headers: { 'Authorization': 'Bearer ' + TOKEN },
          body: payload,
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success || !data.url) throw new Error(data.error || 'Upload gagal');
        const previewIndex = mImages.indexOf(entry.previewUrl);
        if (previewIndex >= 0) mImages[previewIndex] = data.url;
      } catch (error) {
        mImages = mImages.filter(url => url !== entry.previewUrl);
        showErr(document.getElementById('formErr'), 'Gagal upload gambar: ' + error.message);
      } finally {
        URL.revokeObjectURL(entry.previewUrl);
        renderImgs();
      }
    }
  })();
  mobileImageUploadTasks.add(uploadTask);
  uploadTask.then(
    () => mobileImageUploadTasks.delete(uploadTask),
    () => mobileImageUploadTasks.delete(uploadTask),
  );
}

/** Caption sinkronisasi: tombol simpan menunggu URL foto tanpa membekukan preview. */
async function waitForMobileImageUploads() {
  while (mobileImageUploadTasks.size) {
    await Promise.allSettled([...mobileImageUploadTasks]);
  }
}
/** Caption: galeri desain terpisah, sehingga penghapusan tidak menyentuh foto kerja +Mal. */
function removeImg(i) {
  const [removedUrl] = mImages.splice(i, 1);
  if (String(removedUrl || '').startsWith('blob:')) URL.revokeObjectURL(removedUrl);
  renderImgs();
}

function openMobilePerspectiveItemReference(index) {
  const url = mItems?.[index]?.perspective_reference_url;
  if (url) window.open(url, '_blank', 'noopener');
}
function renderImgs() {
  const grid = document.getElementById('imgGrid');
  const thumbs = mImages.map((src,i) => `
    <div class="img-thumb">
      <img src="${src}" loading="lazy">
      <button class="img-rm" onclick="removeImg(${i})">✕</button>
    </div>`).join('');
  const addBtn = mImages.length < 5 ? `<button type="button" class="img-upload-btn" onclick="document.getElementById('imgInput').click()"><span>Tambah</span><span>gambar</span></button>` : '';
  grid.innerHTML = thumbs + addBtn;
}

/** Caption: Nota mobile menandai hasil + Mal sebagai draft agar server tidak membakar label ke foto. */
async function saveMobilePerspectiveReference(blob, widthCm, heightCm, geometry = {}) {
  const malCount = new Set(mItems.map(item => String(item?.perspective_reference_url || '').trim()).filter(Boolean)).size;
  if (malCount >= 5) throw new Error('Maksimal 5 foto +Mal.');
  const width = PerspectiveCorrector.referenceDimension(widthCm);
  const height = PerspectiveCorrector.referenceDimension(heightCm);
  const payload = new FormData();
  const customShape = geometry.shapeMode === 'polygon' && Array.isArray(geometry.polygonPointsCm);
  payload.append('file', blob, customShape ? 'mal-bentuk-bebas.jpg' : `mal-top-view-${width}x${height}.jpg`);
  payload.append('purpose', 'mal-draft');
  const response = await fetch('/upload-design-ref.php', {
    method: 'POST',
    headers: { 'Authorization': 'Bearer ' + TOKEN },
    body: payload,
  });
  let data = {};
  try { data = await response.json(); } catch (_) {}
  if (!response.ok || !data.success || !data.url) throw new Error(data.error || 'Upload gambar mal gagal.');
  let index = mItems.findIndex(item => item?.jenis !== 'tangga' && item?.jenis !== 'polygon' && !(parseFloat(item.panjang) > 0) && !(parseFloat(item.lebar) > 0));
  if (index < 0) {
    mItems.push(newItem());
    index = mItems.length - 1;
  }
  const item = mItems[index];
  if (customShape) {
    Object.assign(item, {
      jenis: 'polygon',
      polygon_points: geometry.polygonPointsCm,
      polygon_side_lengths: geometry.polygonPointsCm.map(() => null),
      polygon_distance_constraints: [],
      polygon_axis_constraints: [],
      polygon_photo_reference_points: Array.isArray(geometry.referencePointsNormalized)
        ? geometry.referencePointsNormalized.map(point=>[Number(point?.[0])||0,Number(point?.[1])||0])
        : [],
      polygon_measurement_mode: 'photo-diagonal',
      polygon_measurement_pending: true,
      panjang: '',
      lebar: '',
      harga_pcs: 0,
      total: 0,
    });
  } else {
    item.panjang = width;
    item.lebar = height;
  }
  item.perspective_reference_url=data.url;
  item.reference_transform=customShape?'photo-polygon-v5-clean-full-frame':'perspective-v1';
  if(customShape){
    delete item.perspective_reference_width_cm;
    delete item.perspective_reference_height_cm;
  }else{
    item.perspective_reference_width_cm=width;
    item.perspective_reference_height_cm=height;
  }
  calcItemTotal(index);
  renderItems();
  renderImgs();
  const result = document.getElementById('mobilePerspectiveResult');
  if (result) {
    result.style.display = 'block';
    result.textContent = customShape
      ? `Sketsa ${geometry.polygonPointsCm.length} titik masuk Baris ${index + 1}. Ukur seluruh rusuk dan diagonal pengunci.`
      : `Top view tersimpan. Ukuran ${width} × ${height} cm masuk Baris ${index + 1}.`;
  }
  if (customShape) setTimeout(() => openMobilePolygonDetail(index), 0);
}

/** Caption: editor yang sama dapat langsung memakai kamera HP tanpa memindahkan foto ke desktop. */
function openMobilePerspectiveReference() {
  if (!window.PerspectiveCorrector) return window.alert('Modul koreksi perspektif belum termuat.');
  const malCount = new Set(mItems.map(item => String(item?.perspective_reference_url || '').trim()).filter(Boolean)).size;
  if (malCount >= 5) return window.alert('Maksimal 5 foto +Mal. Hapus baris +Mal yang tidak dipakai terlebih dahulu.');
  PerspectiveCorrector.openEditor({
    title: 'Mal dari Foto',
    onComplete: ({ blob, widthCm, heightCm, ...geometry }) => saveMobilePerspectiveReference(blob, widthCm, heightCm, geometry),
  });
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
    const usesProfile = ['stair_ab','stair_bc','stair_cd','stair_at','stair_dt','stair_da','stair_dh','stair_ch','stair_ac','stair_bd'].some(field => Object.prototype.hasOwnProperty.call(item, field));
    return usesProfile && !VectorDesign.stairProfileMetrics(item).valid;
  });
  if (invalidStairIndex >= 0) {
    const profile = VectorDesign.stairProfileMetrics(mItems[invalidStairIndex]);
    showErr(errEl, `Tangga baris ${invalidStairIndex + 1}: ${profile.errors[0] || 'isi ukuran profil sampai satu ukuran lain dapat dihitung otomatis.'}`);
    document.getElementById('itemsList')?.scrollIntoView({behavior:'smooth'});
    return;
  }
  // Caption: Polygon yang menyilang atau kehilangan bidang dihentikan sebelum menjadi instruksi potong.
  const invalidPolygonIndex = mItems.findIndex(item => item?.jenis === 'polygon' && (
    !VectorDesign.polygonMetrics(item).valid
    || !VectorDesign.polygonMeasurementProgress(item).complete
  ));
  if (invalidPolygonIndex >= 0) {
    const profile = VectorDesign.polygonMetrics(mItems[invalidPolygonIndex]);
    const measurement = VectorDesign.polygonMeasurementProgress(mItems[invalidPolygonIndex]);
    const detail = !measurement.complete
      ? `ukur ${measurement.missingSideCount} rusuk dan ${measurement.missingDiagonalCount} diagonal lagi.`
      : (profile.errors[0] || 'atur minimal tiga titik sampai membentuk bidang.');
    showErr(errEl, `Polygon baris ${invalidPolygonIndex + 1}: ${detail}`);
    document.getElementById('itemsList')?.scrollIntoView({behavior:'smooth'});
    return;
  }

  btn.disabled = true;
  btn.innerHTML = mobileImageUploadTasks.size
    ? '<span class="spinner"></span> Menunggu foto...'
    : '<span class="spinner"></span> Menyimpan...';
  await waitForMobileImageUploads();
  btn.innerHTML = '<span class="spinner"></span> Menyimpan...';

  // Compute items / totals
  // Caption: pilihan bahan terakhir wajib diterapkan sebelum payload harga dibuat.
  mItems.forEach(item => syncMobileShapeTotals(item, bahan || 'perusahaan'));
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
