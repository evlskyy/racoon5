// Login: validasi client-side dan submit AJAX bila tersedia.
// Tanpa JS, form tetap berjalan via POST biasa.
(function () {
  const form = document.getElementById('login-form');
  if (!form) return;

  const username = document.getElementById('login-username');
  const password = document.getElementById('login-password');
  const message = document.getElementById('login-message');
  const submit = document.getElementById('login-submit');

  const S = function (key, fallback) {
    const dict = window.LOGIN_STRINGS || {};
    return dict[key] || fallback;
  };

  const codeForm = document.getElementById('login-form-2fa');
  if (codeForm) {
    const code = document.getElementById('login-code');
    const codeMessage = document.getElementById('login-message');
    const submit2 = document.getElementById('login-submit-2fa');

    codeForm.addEventListener('submit', async function (event) {
      event.preventDefault();

      if (!code.value.trim()) {
        codeMessage.textContent = S('required2fa', 'Kode 2FA wajib diisi.');
        codeMessage.classList.add('error');
        return;
      }

      codeMessage.classList.remove('error');
      submit2.disabled = true;
      submit2.textContent = S('checking2fa', 'MEMERIKSA...');

      try {
        const response = await fetch(codeForm.action || window.location.href, {
          method: 'POST',
          body: new FormData(codeForm),
          headers: {
            'X-Requested-With': 'fetch',
            'Accept': 'application/json'
          }
        });
        const data = await response.json().catch(function () { return {}; });

        if (response.ok && data.ok) {
          window.location.href = data.redirect || 'index.php';
          return;
        }

        codeMessage.textContent = data.error || S('invalid2fa', 'Kode 2FA tidak valid.');
        codeMessage.classList.add('error');
      } catch (err) {
        codeMessage.textContent = S('connection', 'Tidak bisa terhubung ke server.');
        codeMessage.classList.add('error');
      } finally {
        submit2.disabled = false;
        submit2.textContent = S('verify2fa', 'Verifikasi');
      }
    });

    return;
  }

  function setMessage(text, isError) {
    message.textContent = text || '';
    message.classList.toggle('error', Boolean(isError));
    message.classList.toggle('success', !isError && Boolean(text));
  }

  function validate() {
    const u = username.value.trim();
    const p = password.value;
    if (!u) return S('requiredUsername', 'Username wajib diisi.');
    if (u.length < 3 || u.length > 50) return S('usernameLength', 'Username harus 3–50 karakter.');
    if (!p) return S('requiredPassword', 'Sandi wajib diisi.');
    if (p.length < 8) return S('passwordLength', 'Sandi minimal 8 karakter.');
    return '';
  }

  [username, password].forEach(function (input) {
    input.addEventListener('input', function () {
      if (message.classList.contains('error')) setMessage('');
    });
  });

  form.addEventListener('submit', async function (event) {
    event.preventDefault();

    const error = validate();
    if (error) {
      event.preventDefault();
      setMessage(error, true);
      (username.value.trim() ? password : username).focus();
      return;
    }

    setMessage('');
    submit.disabled = true;
    submit.textContent = S('checking', 'MEMERIKSA...');
    form.setAttribute('aria-busy', 'true');

    try {
      const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        body: new FormData(form),
        headers: {
          'X-Requested-With': 'fetch',
          'Accept': 'application/json'
        }
      });
      const data = await response.json().catch(function () { return {}; });

      if (response.ok && data.ok) {
        if (data.requires_2fa) {
          window.location.reload();
          return;
        }
        window.location.href = data.redirect || 'index.php';
        return;
      }

      setMessage(data.error || S('failed', 'Login gagal.'), true);
    } catch (err) {
      setMessage(S('connection', 'Tidak bisa terhubung ke server.'), true);
    } finally {
      submit.disabled = false;
      submit.textContent = S('submit', 'Masuk');
      form.removeAttribute('aria-busy');
    }
  });
})();