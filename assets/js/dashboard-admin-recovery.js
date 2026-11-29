(function (root) {
  'use strict';

  /** Caption: kode dan password dikirim melalui POST dan hanya disimpan selama form terbuka. */
  async function send(body) {
    const response = await fetch('/forgot-password.php', {
      method: 'POST', cache: 'no-store', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Pemulihan gagal. Coba lagi.');
    return data;
  }

  function bindEye(input, button) {
    const icons = ['eyeIcon', 'eyeOffIcon'].map(id => {
      const icon = document.getElementById(id).cloneNode(true);
      icon.removeAttribute('id');
      icon.removeAttribute('style');
      icon.setAttribute('aria-hidden', 'true');
      return icon;
    });
    const label = input.labels[0].textContent.toLowerCase();
    const setVisible = visible => {
      input.type = visible ? 'text' : 'password';
      button.setAttribute('aria-label', `${visible ? 'Sembunyikan' : 'Tampilkan'} ${label}`);
      button.setAttribute('aria-pressed', String(visible));
      button.replaceChildren(icons[Number(visible)]);
    };
    setVisible(false);
    button.addEventListener('click', () => setVisible(input.type === 'password'));
    return () => setVisible(false);
  }

  /** Caption: buka pemulihan tanpa menghapus isian username login, lalu bersihkan kode saat ditutup. */
  function mount() {
    const toggle = document.getElementById('bcmRecoveryToggle');
    if (!toggle || toggle.dataset.bound) return;
    toggle.dataset.bound = 'true';
    const panel = document.getElementById('bcmRecoveryPanel');
    const request = document.getElementById('bcmRecoveryRequest');
    const form = document.getElementById('bcmRecoveryForm');
    const status = document.getElementById('bcmRecoveryStatus');
    const code = form.elements.namedItem('code');
    const password = form.elements.namedItem('password');
    const confirm = form.elements.namedItem('confirm');
    const mask = [...form.querySelectorAll('[data-recovery-eye]')].map(button => bindEye(
      document.getElementById(button.getAttribute('aria-controls')), button
    ));
    let requestId = '';
    let busy = false;

    function clear() {
      form.reset();
      mask.forEach(hide => hide());
      form.hidden = true;
      request.textContent = 'Kirim kode email';
      requestId = '';
    }

    function show(open) {
      if (busy) return;
      panel.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      status.textContent = '';
      if (open) request.focus();
      else { clear(); toggle.focus(); }
    }

    async function run(message, operation) {
      if (busy) return;
      busy = true;
      status.textContent = message;
      panel.querySelectorAll('button').forEach(button => { button.disabled = true; });
      toggle.disabled = true;
      try {
        return await operation();
      } catch (error) {
        status.textContent = error instanceof TypeError ? 'Koneksi terputus. Coba lagi.' : error.message;
      } finally {
        panel.querySelectorAll('button').forEach(button => { button.disabled = false; });
        toggle.disabled = false;
        busy = false;
      }
    }

    toggle.addEventListener('click', () => show(panel.hidden));
    panel.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !busy) {
        event.stopPropagation();
        show(false);
      }
    });
    request.addEventListener('click', async () => {
      const data = await run('Mengirim kode ke email pemulihan…', () => send({ action: 'request' }));
      if (!data?.requestId) return;
      clear();
      requestId = data.requestId;
      request.textContent = 'Kirim ulang kode';
      status.textContent = 'Kode dikirim. Cek email pemulihan, termasuk folder Spam.';
      form.hidden = false;
      code.focus();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      mask.forEach(hide => hide());
      if (password.value !== confirm.value) {
        status.textContent = 'Kedua password harus sama.';
        confirm.focus();
        return;
      }
      if (new TextEncoder().encode(password.value).length > 72) {
        status.textContent = 'Password terlalu panjang. Gunakan password yang lebih pendek.';
        password.focus();
        return;
      }
      const data = await run('Memeriksa kode dan menyimpan password…', () => send({
        action: 'reset', requestId, code: code.value, password: password.value, confirm: confirm.value,
      }));
      if (!data?.ok) return;
      clear();
      const login = document.getElementById('loginForm');
      if (login.hidden) document.getElementById('bcmPasswordToggle').click();
      status.textContent = 'Password tersimpan. Masuk kembali dengan password baru.';
      document.getElementById('loginUser').focus();
    });
  }

  root.BcmAdminRecovery = { mount };
})(window);
