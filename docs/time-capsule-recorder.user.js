// ==UserScript==
// @name         Time-Capsule Recorder (authorized lab only)
// @namespace    racoon.time-capsule
// @version      0.1.0
// @description  Record a real browser session as an anchor/delta/keyframe time capsule. No cookies, no network exfiltration. Use only on sites you own/manage or that are explicitly in scope with permission.
// @match        *://*/*
// @run-at       document-idle
// @grant        none
// ==/UserScript==

(function () {
  'use strict';

  if (window.__timeCapsuleRecorder) return;
  window.__timeCapsuleRecorder = true;

  const MAX_EVENTS = 3000;
  const CAPTURE_TEXT = false;       // true = include sanitized text snippets; keep false for sensitive apps
  const CAPTURE_NETWORK = false;    // true = fetch/XHR metadata only, no headers/body
  const REDACT_URL_PARAMS = ['token', 'key', 'secret', 'password', 'passwd', 'session', 'auth', 'code'];

  let recording = false;
  let events = [];
  let prevHash = 'genesis';
  let startTs = 0;
  let anchor = null;
  let capsuleId = '';
  let observer = null;
  let obsTimer = null;
  let chainTail = Promise.resolve();
  let panel = null;
  let statusEl = null;
  let exportBtn = null;
  let stopBtn = null;

  function uid(prefix) {
    return `${prefix}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`;
  }

  function redactUrl(value) {
    try {
      const u = new URL(value, location.href);
      REDACT_URL_PARAMS.forEach((k) => {
        if (u.searchParams.has(k)) u.searchParams.set(k, '[REDACTED]');
      });
      return u.toString();
    } catch (e) {
      return String(value).slice(0, 500);
    }
  }

  function redactText(value) {
    let s = String(value ?? '');
    s = s.replace(/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/g, '[EMAIL]');
    s = s.replace(/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/g, '[JWT]');
    s = s.replace(/\b(?:Bearer\s+)?[A-Za-z0-9_-]{32,}\b/g, '[TOKEN]');
    s = s.replace(/\b(?:[A-Fa-f0-9]{32,})\b/g, '[HEX]');
    if (s.length > 240) s = s.slice(0, 240) + '…';
    return s;
  }

  function sha256(text) {
    if (window.crypto && crypto.subtle && window.isSecureContext) {
      return crypto.subtle.digest('SHA-256', new TextEncoder().encode(text)).then((buf) => {
        return Array.from(new Uint8Array(buf)).map((b) => b.toString(16).padStart(2, '0')).join('');
      });
    }
    // Non-cryptographic fallback for non-secure contexts. Not for compliance/integrity claims.
    let h1 = 0xdeadbeef;
    let h2 = 0x41c6ce57;
    const s = String(text);
    for (let i = 0; i < s.length; i++) {
      const ch = s.charCodeAt(i);
      h1 = Math.imul(h1 ^ ch, 2654435761);
      h2 = Math.imul(h2 ^ ch, 1597334677);
    }
    h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507);
    h1 = Math.imul(h1 ^ (h1 >>> 13), 3266489909);
    h1 ^= h1 >>> 16;
    h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507);
    h2 = Math.imul(h2 ^ (h2 >>> 13), 3266489909);
    h2 ^= h2 >>> 16;
    return `fnv-${h1 >>> 0}-${h2 >>> 0}`;
  }

  function updateUI() {
    if (!panel) return;
    const label = recording ? '● REC' : '○ REC';
    const startBtn = panel.querySelector('#tc-start');
    if (startBtn) startBtn.textContent = recording ? '● STOP' : '● REC';
    if (statusEl) {
      statusEl.textContent = recording
        ? `REC · ${events.length} events · ${new Date().toLocaleTimeString('id-ID')}`
        : 'standby · tekan REC untuk mulai';
    }
    if (exportBtn) exportBtn.disabled = events.length === 0;
  }

  async function appendEvent(kind, data) {
    if (!recording) return;
    const ev = {
      v: 1,
      id: uid('ev'),
      ts: Date.now(),
      tRelMs: Date.now() - startTs,
      kind,
      data: data || {},
      redactions: []
    };
    chainTail = chainTail
      .then(async () => {
        ev.prev = prevHash;
        ev.hash = await sha256(JSON.stringify(ev));
        events.push(ev);
        if (events.length > MAX_EVENTS) events = events.slice(-MAX_EVENTS);
        prevHash = ev.hash;
        updateUI();
      })
      .catch((err) => console.error('[time-capsule] chain error', err));
    return chainTail;
  }

  function start() {
    if (recording) return;
    recording = true;
    events = [];
    prevHash = 'genesis';
    startTs = Date.now();
    capsuleId = uid('capsule');
    anchor = {
      url: redactUrl(location.href),
      origin: location.origin,
      title: document.title,
      viewport: { w: window.innerWidth, h: window.innerHeight },
      dpr: window.devicePixelRatio,
      startedAt: new Date(startTs).toISOString()
    };

    observer = new MutationObserver((mutations) => {
      if (!recording) return;
      if (obsTimer) clearTimeout(obsTimer);
      obsTimer = setTimeout(() => {
        let added = 0;
        let removed = 0;
        let attrChanges = 0;
        let textChanges = 0;
        const tags = new Set();
        mutations.forEach((m) => {
          if (m.type === 'childList') {
            added += m.addedNodes.length;
            removed += m.removedNodes.length;
            m.addedNodes.forEach((n) => {
              if (n.nodeType === 1 && n.tagName) tags.add(n.tagName.toLowerCase());
            });
          } else if (m.type === 'attributes') {
            attrChanges++;
          } else if (m.type === 'characterData') {
            textChanges++;
          }
        });
        appendEvent('dom.mutation', {
          mutations: mutations.length,
          added,
          removed,
          attrChanges,
          textChanges,
          tags: Array.from(tags).slice(0, 40),
          textCaptured: CAPTURE_TEXT
        });
      }, 250);
    });

    observer.observe(document.documentElement, {
      childList: true,
      subtree: true,
      attributes: true,
      characterData: true
    });

    patchStorage();
    patchHistory();
    if (CAPTURE_NETWORK) patchNetwork();

    appendEvent('session.start', { anchor });
    updateUI();
  }

  function stop() {
    if (!recording) return;
    recording = false;
    if (observer) observer.disconnect();
    if (obsTimer) clearTimeout(obsTimer);
    appendEvent('session.stop', {
      eventCount: events.length,
      durationMs: Date.now() - startTs,
      anchor
    }).then(() => {
      updateUI();
    });
  }

  function patchStorage() {
    try {
      const proto = Storage.prototype;
      const origSet = proto.setItem;
      const origRemove = proto.removeItem;
      proto.setItem = function (key, value) {
        if (recording) {
          let len = 0;
          try { len = String(value).length; } catch (e) {}
          appendEvent('storage.set', {
            storage: this === window.localStorage ? 'local' : 'session',
            key: String(key).slice(0, 200),
            valueLength: len,
            valueRedacted: true
          });
        }
        return origSet.apply(this, arguments);
      };
      proto.removeItem = function (key) {
        if (recording) {
          appendEvent('storage.remove', {
            storage: this === window.localStorage ? 'local' : 'session',
            key: String(key).slice(0, 200)
          });
        }
        return origRemove.apply(this, arguments);
      };
    } catch (e) {
      console.warn('[time-capsule] storage patch unavailable', e);
    }
  }

  function patchHistory() {
    try {
      const origPush = history.pushState;
      const origReplace = history.replaceState;
      history.pushState = function (state, title, url) {
        const r = origPush.apply(this, arguments);
        if (recording) appendEvent('nav.push', { url: redactUrl(String(url || location.href)), kind: 'push' });
        return r;
      };
      history.replaceState = function (state, title, url) {
        const r = origReplace.apply(this, arguments);
        if (recording) appendEvent('nav.replace', { url: redactUrl(String(url || location.href)), kind: 'replace' });
        return r;
      };
    } catch (e) {
      console.warn('[time-capsule] history patch unavailable', e);
    }
  }

  function patchNetwork() {
    try {
      const origFetch = window.fetch;
      if (origFetch) {
        window.fetch = function (input, init) {
          const url = typeof input === 'string' ? input : (input && input.url) || '';
          const method = (init && init.method) || (input && input.method) || 'GET';
          const started = Date.now();
          return origFetch.apply(this, arguments).then((res) => {
            if (recording) {
              appendEvent('network.fetch', {
                method: String(method).toUpperCase(),
                url: redactUrl(url),
                status: res.status,
                durationMs: Date.now() - started
              });
            }
            return res;
          });
        };
      }

      const origOpen = XMLHttpRequest.prototype.open;
      const origSend = XMLHttpRequest.prototype.send;
      XMLHttpRequest.prototype.open = function (method, url) {
        this.__tcMethod = method;
        this.__tcUrl = url;
        return origOpen.apply(this, arguments);
      };
      XMLHttpRequest.prototype.send = function () {
        if (recording) {
          const started = Date.now();
          this.addEventListener('loadend', () => {
            appendEvent('network.xhr', {
              method: String(this.__tcMethod || 'GET').toUpperCase(),
              url: redactUrl(String(this.__tcUrl || '')),
              status: this.status,
              durationMs: Date.now() - started
            });
          });
        }
        return origSend.apply(this, arguments);
      };
    } catch (e) {
      console.warn('[time-capsule] network patch unavailable', e);
    }
  }

  function exportJson() {
    if (!events.length) return;
    const payload = {
      schema: 'time-capsule/0.1',
      capsuleId,
      mode: 'authorized-local-session',
      realTargetUsed: true,
      note: 'Hanya untuk situs yang Anda miliki/kelola atau ada di scope bounty/izin. Tidak ada cookie, header, atau body network disimpan.',
      anchor,
      startedAt: new Date(startTs).toISOString(),
      endedAt: new Date().toISOString(),
      integrity: {
        algorithm: 'SHA-256' + (window.isSecureContext ? '' : ' (fallback non-cryptographic)'),
        eventCount: events.length,
        prevHash: events.length ? events[0].prev : 'genesis',
        lastHash: prevHash
      },
      events
    };
    const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `time-capsule-${capsuleId}.json`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function buildUI() {
    if (document.getElementById('tc-panel')) return;
    panel = document.createElement('div');
    panel.id = 'tc-panel';
    panel.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:2147483647;display:flex;gap:8px;align-items:center;padding:8px;border-radius:12px;background:rgba(9,14,25,.92);border:1px solid rgba(94,234,212,.35);box-shadow:0 10px 30px rgba(0,0,0,.45);font:12px/1.3 system-ui,sans-serif;color:#e5e7eb;';
    panel.innerHTML = '<button id="tc-start" style="cursor:pointer;border:1px solid #5eead4;background:#111827;color:#ccfbf1;padding:7px 10px;border-radius:8px;font-weight:700">● REC</button><span id="tc-status" style="color:#94a3b8;max-width:240px">standby · tekan REC untuk mulai</span><button id="tc-export" disabled style="cursor:pointer;border:1px solid #64748b;background:#111827;color:#e2e8f0;padding:7px 10px;border-radius:8px">Export JSON</button>';
    const startBtn = panel.querySelector('#tc-start');
    exportBtn = panel.querySelector('#tc-export');
    statusEl = panel.querySelector('#tc-status');
    startBtn.addEventListener('click', () => {
      if (recording) stop();
      else start();
    });
    exportBtn.addEventListener('click', exportJson);
    document.body.appendChild(panel);
    updateUI();
  }

  buildUI();
})();