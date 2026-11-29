(function (root) {
  'use strict';

  const endpoint = '/japi/passkeys.php';
  let statusRequest;

  /** Caption: halaman HTTP dan browser lama langsung memakai jalur password. */
  function supported() {
    return root.isSecureContext && !!root.PublicKeyCredential
      && typeof navigator.credentials?.get === 'function' && typeof navigator.credentials?.create === 'function';
  }

  function decode(value) {
    return Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), char => char.charCodeAt(0));
  }

  function encode(buffer) {
    return btoa(Array.from(new Uint8Array(buffer), value => String.fromCharCode(value)).join(''))
      .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  /** Caption: browser lama juga bisa membaca opsi karena format biner dipulihkan sebelum WebAuthn dipanggil. */
  function publicKey(options) {
    options.challenge = decode(options.challenge);
    if (options.user) options.user.id = decode(options.user.id);
    for (const item of [...(options.allowCredentials || []), ...(options.excludeCredentials || [])]) {
      item.id = decode(item.id);
    }
    return options;
  }

  function result(credential, fields) {
    if (!credential) throw new Error('Perangkat tidak memberikan passkey. Coba lagi.');
    const response = { id: encode(credential.rawId) };
    for (const field of fields) {
      if (credential.response[field]) response[field] = encode(credential.response[field]);
    }
    return response;
  }

  async function request(action, body, token, signal) {
    const headers = { 'Content-Type': 'application/json' };
    if (token) headers.Authorization = `Bearer ${token}`;
    const response = await fetch(`${endpoint}?action=${action}`, {
      method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
      headers, body: body ? JSON.stringify(body) : undefined, signal,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Layanan passkey tidak tersedia. Coba lagi.');
    return data;
  }

  /** Caption: login dan Profil berbagi pemeriksaan kesiapan yang sedang berjalan. */
  function availability() {
    if (!statusRequest) statusRequest = request('status').finally(() => { statusRequest = undefined; });
    return statusRequest;
  }

  function message(error, fallback) {
    if (error.name === 'NotAllowedError') return fallback;
    if (error.name === 'InvalidStateError') return 'Passkey ini sudah terdaftar di pengelola akun perangkat.';
    if (error.name === 'SecurityError' || error.name === 'NotSupportedError') return fallback;
    return error.name === 'TypeError' ? 'Koneksi ke layanan passkey gagal. Coba lagi.' : error.message || fallback;
  }

  /** Caption: pemilih passkey dipanggil lewat klik. Jalur password bisa membatalkannya kapan saja. */
  function mountLogin(onLogin) {
    const area = document.getElementById('bcmLoginActions');
    const button = document.getElementById('bcmPasskeyLoginButton');
    const openPassword = document.getElementById('bcmPasswordToggle');
    const submitPassword = document.getElementById('loginBtn');
    const form = document.getElementById('loginForm');
    const status = document.getElementById('bcmPasskeyLoginStatus');
    if (area.dataset.bound || !supported()) return;
    area.dataset.bound = 'true';
    let pending;

    /** Caption: tombol lebar berganti dari pembuka form ke submit di posisi yang sama. */
    function showPassword(open) {
      form.hidden = !open;
      submitPassword.hidden = !open;
      openPassword.hidden = open;
      openPassword.setAttribute('aria-expanded', String(open));
    }

    openPassword.addEventListener('click', () => {
      pending?.abort();
      status.textContent = '';
      showPassword(true);
      document.getElementById('loginUser').focus();
    });
    button.addEventListener('click', async () => {
      if (pending || submitPassword.disabled) return;
      const attempt = new AbortController();
      pending = attempt;
      button.disabled = true;
      status.textContent = 'Menyiapkan verifikasi perangkat…';
      document.getElementById('loginError').style.display = 'none';
      try {
        const { publicKey: options } = await request('login-begin', {}, null, attempt.signal);
        status.textContent = 'Ikuti petunjuk di perangkat untuk masuk.';
        const credential = await navigator.credentials.get({ publicKey: publicKey(options), signal: attempt.signal });
        const data = await request('login-finish', result(credential, [
          'clientDataJSON', 'authenticatorData', 'signature', 'userHandle',
        ]), null, attempt.signal);
        if (!attempt.signal.aborted) {
          status.textContent = '';
          onLogin(data);
        }
      } catch (error) {
        if (!attempt.signal.aborted) {
          // Browser memakai NotAllowedError untuk pembatalan dan saat tidak ada passkey yang bisa dipilih.
          status.textContent = message(error, 'Verifikasi belum selesai. Jika perangkat ini belum punya passkey, tekan Masuk dan gunakan kata sandi. Setelah masuk, buka Pengaturan → Profil Saya → Passkey.');
        }
      } finally {
        pending = undefined;
        button.disabled = false;
      }
    });
    form.addEventListener('submit', () => { pending?.abort(); status.textContent = ''; });

    availability().then(data => {
      if (!data.enabled) return;
      button.hidden = false;
      // Jangan sembunyikan form saat operator sudah mulai mengetik atau mengirim password.
      if (!form.contains(document.activeElement) && document.activeElement !== submitPassword
          && !document.getElementById('loginUser').value && !document.getElementById('loginPass').value
          && !submitPassword.disabled) {
        showPassword(false);
      }
    }).catch(() => { status.textContent = 'Passkey sementara tidak tersedia. Masuk dengan password.'; });
  }

  /** Caption: pengelolaan di Profil Saya hanya memuat kredensial akun aktif dan memakai password untuk perubahan. */
  function mountProfile(section, token) {
    const status = section.querySelector('[role="status"]');
    const list = section.querySelector('ul');
    const form = section.querySelector('form');
    const password = form.elements.namedItem('passkeyPassword');
    const label = form.elements.namedItem('passkeyLabel');
    const create = form.querySelector('button');
    const canCreate = supported();

    function render(rows) {
      list.replaceChildren();
      for (const row of rows) {
        const item = document.createElement('li');
        const identity = document.createElement('span');
        const detail = document.createElement('small');
        const revoke = document.createElement('button');
        identity.textContent = row.label;
        detail.className = 'bcm-login-note';
        detail.textContent = row.last_used_at ? `Terakhir dipakai ${row.last_used_at.slice(0, 10)}` : 'Belum pernah dipakai';
        identity.append(detail);
        revoke.type = 'button';
        revoke.className = 'btn btn-ghost';
        revoke.textContent = 'Cabut';
        revoke.setAttribute('aria-label', `Cabut passkey ${row.label}`);
        revoke.addEventListener('click', () => {
          if (!password.reportValidity() || !root.confirm(`Cabut passkey ${row.label}?`)) return;
          run('Mencabut passkey…', 'Passkey dicabut.', () => request('revoke', { id: row.id, password: password.value }, token));
        });
        item.append(identity, revoke);
        list.append(item);
      }
      section.querySelector('[data-passkey-empty]').hidden = rows.length > 0;
    }

    let busy = false;
    async function run(progress, success, action) {
      if (busy) return;
      busy = true;
      status.textContent = progress;
      section.querySelectorAll('button').forEach(button => { button.disabled = true; });
      try {
        const data = await action();
        if (section.isConnected) {
          render(data.passkeys);
          status.textContent = success;
          if (success) password.focus();
        }
        return true;
      } catch (error) {
        if (section.isConnected) status.textContent = message(error, 'Verifikasi dibatalkan atau perangkat tidak mendukung passkey. Coba lagi.');
      } finally {
        password.value = '';
        section.querySelectorAll('button').forEach(button => { button.disabled = button === create && !canCreate; });
        busy = false;
      }
    }

    form.addEventListener('submit', event => {
      event.preventDefault();
      if (!canCreate) return;
      run('Menyiapkan pendaftaran…', 'Passkey siap dipakai saat masuk berikutnya.', async () => {
        const { publicKey: options } = await request('register-begin', { label: label.value, password: password.value }, token);
        password.value = '';
        if (!section.isConnected) throw new Error('Profil sudah ditutup.');
        status.textContent = 'Ikuti petunjuk di perangkat untuk menyimpan passkey.';
        const credential = await navigator.credentials.create({ publicKey: publicKey(options) });
        if (!section.isConnected) throw new Error('Profil sudah ditutup.');
        const data = await request('register-finish', result(credential, ['clientDataJSON', 'attestationObject']), token);
        label.value = '';
        return data;
      });
    });

    if (!root.isSecureContext) return;
    status.textContent = 'Memuat passkey…';
    section.hidden = false;
    availability().then(async data => {
      if (!data.enabled) { section.hidden = true; return; }
      label.parentElement.hidden = !canCreate;
      create.hidden = !canCreate;
      const loaded = await run('Memuat passkey…', canCreate ? '' : 'Browser ini hanya dapat mencabut passkey.', () => request('list', {}, token));
      if (loaded) form.hidden = false;
    }).catch(error => { status.textContent = message(error); });
  }

  root.BcmDashboardPasskeys = { mountLogin, mountProfile };
})(window);
