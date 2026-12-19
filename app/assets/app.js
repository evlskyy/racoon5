// kecil: auto-tutup flash setelah 6 detik
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.alert').forEach(function (el) {
    setTimeout(function () {
      el.style.transition = 'opacity .4s';
      el.style.opacity = '0';
      setTimeout(function () { el.remove(); }, 400);
    }, 6000);
  });
});

// dropdown profil + bahasa
document.addEventListener('DOMContentLoaded', function () {
  var triggers = document.querySelectorAll('[data-toggle]');
  if (!triggers.length) return;

  var menus = document.querySelectorAll('.profile-dropdown, .lang-dropdown, .nav-group-menu');

  function closeAll(except) {
    menus.forEach(function (menu) {
      if (menu === except) return;
      menu.hidden = true;
      var trigger = document.querySelector('[aria-controls="' + menu.id + '"]');
      if (trigger) trigger.setAttribute('aria-expanded', 'false');
    });
  }

  triggers.forEach(function (trigger) {
    trigger.addEventListener('click', function (event) {
      event.stopPropagation();
      var menu = document.getElementById(trigger.getAttribute('aria-controls'));
      if (!menu) return;
      var willOpen = menu.hidden;
      closeAll();
      if (willOpen) {
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
      }
    });
  });

  document.addEventListener('click', function () { closeAll(null); });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') closeAll(null);
  });
});

// preview ASCII art saat menulis catatan
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-note-preview]').forEach(function (pre) {
    var source = document.getElementById(pre.getAttribute('data-note-preview'));
    if (!source) return;
    var update = function () { pre.textContent = source.value; };
    source.addEventListener('input', update);
    update();
  });
});