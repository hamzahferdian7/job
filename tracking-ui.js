// === TRACKING ORDER UI ===
// Loaded from index.html — requires: jobs, STATUSES, TOKEN, openModal, closeModal, toast

let _trackingTestMode = true;

function openTrackingModal(jid, onum, cname, cphone) {
  var cp = cphone.replace(/\D/g, '');
  var aj = jobs.filter(function(j) {
    return j.customer_phone && j.customer_phone.replace(/\D/g, '') === cp &&
           j.status !== 'SELESAI' && j.status !== 'DELETE';
  });

  var jsh = '';
  if (aj.length > 1) {
    jsh = '<div style="margin-bottom:12px">' +
      '<div style="font-size:12px;font-weight:600;color:var(--text2);margin-bottom:6px">' +
      '⚠️ ' + aj.length + ' job aktif untuk pelanggan ini:</div>';
    aj.forEach(function(j) {
      var lbl = STATUSES.find(function(s) { return s.id === j.status; });
      jsh += '<label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border:1px solid var(--bg3);border-radius:8px;margin-bottom:4px;cursor:pointer">' +
        '<input type="radio" name="trackJobSelect" value="' + j.id + '"' + (j.id === jid ? ' checked' : '') + '>' +
        '<div><b style="font-size:13px">' + j.order_number + '</b>' +
        '<div style="font-size:11px;color:var(--text3)">' + (j.job_name || j.customer_name) + ' — ' + (lbl ? lbl.label : j.status) + '</div></div></label>';
    });
    jsh += '</div>';
  }

  var toggleBg = _trackingTestMode ? '#22c55e' : '#d1d5db';
  var toggleLeft = _trackingTestMode ? '22px' : '2px';

  var html = '<div style="padding:20px">' +
    '<h3 style="margin:0 0 15px;font-size:16px">📦 Kirim Tracking</h3>' +
    '<div style="background:var(--bg2);border-radius:8px;padding:12px;margin-bottom:12px">' +
      '<div style="font-size:13px;font-weight:600">' + onum + '</div>' +
      '<div style="font-size:12px;color:var(--text3)">👤 ' + cname + ' — ' + cphone + '</div>' +
    '</div>' +
    jsh +
    '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#fef3c7;border-radius:8px;margin-bottom:15px">' +
      '<div><div style="font-size:12px;font-weight:600;color:#92400e">🔒 Mode Test</div>' +
      '<div style="font-size:10px;color:#a67c00">Kirim ke WA sendiri</div></div>' +
      '<div id="trackToggle" onclick="toggleTrackTest()" style="width:44px;height:24px;border-radius:12px;background:' + toggleBg + ';cursor:pointer;position:relative;transition:background .3s">' +
        '<div style="width:20px;height:20px;border-radius:50%;background:#fff;position:absolute;top:2px;left:' + toggleLeft + ';transition:left .3s;box-shadow:0 1px 3px rgba(0,0,0,.2)"></div>' +
      '</div>' +
    '</div>' +
    '<div style="display:flex;gap:8px">' +
      '<button class="btn btn-ghost" onclick="closeModal()" style="flex:1">Batal</button>' +
      '<button class="btn btn-sm" id="btnSendTracking" onclick="sendTracking(' + jid + ')" style="flex:2;background:#25D366;color:#fff;border:none;font-weight:700;padding:10px">📲 Kirim via WhatsApp</button>' +
    '</div></div>';

  openModal(html, { width: '420px' });
}

function toggleTrackTest() {
  _trackingTestMode = !_trackingTestMode;
  var el = document.getElementById('trackToggle');
  if (el) {
    el.style.background = _trackingTestMode ? '#22c55e' : '#d1d5db';
    el.firstElementChild.style.left = _trackingTestMode ? '22px' : '2px';
  }
}

async function sendTracking(defId) {
  var r2 = document.querySelector('input[name="trackJobSelect"]:checked');
  var jid = r2 ? parseInt(r2.value) : defId;
  var btn = document.getElementById('btnSendTracking');
  if (btn) { btn.disabled = true; btn.textContent = '⏳ Mengirim...'; }
  try {
    var r = await fetch('/kirim-tracking.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + TOKEN },
      body: JSON.stringify({ jobId: jid, testMode: _trackingTestMode })
    });
    var d = await r.json();
    if (!r.ok) throw new Error(d.error || 'Gagal');
    if (d.waUrl) {
      window.open(d.waUrl, '_blank');
      toast('⚠️ WA Bot offline — link manual dibuka', 'warning');
    } else if (d.manualForward) {
      toast('⚠️ ' + (d.message || 'WA sales offline. Tracking dititipkan ke sales untuk dikirim manual.'), 'warning');
    } else {
      toast('✅ Tracking terkirim!' + (d.testMode ? ' (TEST)' : ''), 'success');
    }
    closeModal();
  } catch (e) {
    toast('❌ ' + e.message, 'error');
    if (btn) { btn.disabled = false; btn.textContent = '📲 Kirim via WhatsApp'; }
  }
}
