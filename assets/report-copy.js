(function () {
  "use strict";

  function fallbackCopy(text) {
    var area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.top = "-1000px";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    try { document.execCommand("copy"); } catch (e) {}
    document.body.removeChild(area);
  }

  document.addEventListener("click", function (event) {
    var btn = event.target.closest("[data-copy], [data-copy-value]");
    if (!btn) return;

    var text = btn.getAttribute("data-copy-value");
    if (text === null) text = btn.getAttribute("data-copy-json");
    if (text === null) {
      var selector = btn.getAttribute("data-target");
      var src = selector ? document.querySelector(selector) : null;
      if (src) text = (src.value !== undefined) ? src.value : src.textContent;
    }
    if (text === null || text === undefined) text = "";

    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).catch(function () { fallbackCopy(text); });
    } else {
      fallbackCopy(text);
    }

    btn.classList.add("is-copied");
    setTimeout(function () { btn.classList.remove("is-copied"); }, 1200);
  });
})();