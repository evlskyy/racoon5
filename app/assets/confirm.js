(function () {
  'use strict';

  var I18N = window.RACOON_CONFIRM_I18N || {};
  var TITLE = I18N.title || 'Konfirmasi';
  var CANCEL = I18N.cancel || 'Batal';
  var CONFIRM = I18N.confirm || 'Ya, lanjutkan';

  var style = document.createElement('style');
  style.textContent = [
    '.spas-confirm-backdrop{position:fixed;inset:0;z-index:3000;display:grid;place-items:center;background:rgba(3,5,12,.66);backdrop-filter:blur(3px)}',
    '.spas-confirm-backdrop[hidden]{display:none}',
    '.spas-confirm{width:min(420px,calc(100vw - 32px));background:linear-gradient(180deg,var(--card-2,#1b1f27),var(--card,#161a21));border:1px solid var(--line,#26334d);border-radius:16px;padding:22px;text-align:center;box-shadow:0 24px 70px rgba(0,0,0,.55);color:var(--text,#e6e8ec);font-family:inherit}',
    '.spas-confirm-icon{height:52px;width:auto;max-width:220px;object-fit:contain;display:block;margin:0 auto 10px}',
    '.spas-confirm h2{margin:0 0 8px;font-size:17px}',
    '.spas-confirm p{margin:0;color:var(--muted,#8b93a1);line-height:1.5;word-break:break-word}',
    '.spas-confirm-actions{display:flex;gap:10px;justify-content:center;margin-top:18px;flex-wrap:wrap}',
    '.spas-confirm .btn{padding:9px 16px;border-radius:10px}',
    '.spas-confirm-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
  ].join('\n');
  document.head.appendChild(style);

  var backdrop = document.createElement('div');
  backdrop.className = 'spas-confirm-backdrop';
  backdrop.hidden = true;
  backdrop.innerHTML =
    '<div class="spas-confirm" role="alertdialog" aria-modal="true" aria-labelledby="spas-confirm-title" aria-describedby="spas-confirm-msg">' +
    '<img class="spas-confirm-icon" src="assets/racoon\u2075.svg" alt="">' +
    '<h2 id="spas-confirm-title" class="spas-confirm-sr"></h2>' +
    '<p id="spas-confirm-msg" class="spas-confirm-sr"></p>' +
    '<div class="spas-confirm-actions">' +
    '<button type="button" class="btn danger" data-spas-confirm-ok></button>' +
    '</div></div>';
  document.body.appendChild(backdrop);

  var titleEl = backdrop.querySelector('#spas-confirm-title');
  var msgEl = backdrop.querySelector('#spas-confirm-msg');
  var okBtn = backdrop.querySelector('[data-spas-confirm-ok]');
  titleEl.textContent = TITLE;
  okBtn.textContent = CONFIRM;

  var resolver = null;
  var lastFocus = null;

  function close(result) {
    backdrop.hidden = true;
    if (lastFocus && lastFocus.focus) lastFocus.focus();
    if (resolver) {
      var resolve = resolver;
      resolver = null;
      resolve(result);
    }
  }

  function open(message) {
    msgEl.textContent = String(message || '');
    lastFocus = document.activeElement;
    backdrop.hidden = false;
    okBtn.focus();
    return new Promise(function (resolve) {
      resolver = resolve;
    });
  }

  okBtn.addEventListener('click', function () { close(true); });
  backdrop.addEventListener('click', function (event) {
    if (event.target === backdrop) close(false);
  });
  document.addEventListener('keydown', function (event) {
    if (backdrop.hidden) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      close(false);
    } else if (event.key === 'Enter') {
      event.preventDefault();
      close(true);
    }
  });

  window.SpasConfirm = open;

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.dataset.confirmed === '1') return;
    var message = form.getAttribute('data-confirm');
    if (!message) return;
    event.preventDefault();
    open(message).then(function (ok) {
      if (!ok) return;
      form.dataset.confirmed = '1';
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit();
      } else {
        form.submit();
      }
    });
  }, true);
})();
