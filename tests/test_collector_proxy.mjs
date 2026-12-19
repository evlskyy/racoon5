// Tes rac_soc / rac_stop pada collector racoon.
// WebSocket dipalsukan; fetch sungguhan ke server HTTP lokal.
// Run: node tests/test_collector_proxy.mjs
import vm from 'node:vm';
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.dirname(here);
let failures = 0;
function check(cond, label) {
  if (cond) {
    console.log('ok: ' + label);
  } else {
    console.log('FAIL: ' + label);
    failures++;
  }
}

// --- server target: menggemakan method, path, dan body ---
const target = http.createServer((req, res) => {
  let body = '';
  req.on('data', (c) => { body += c; });
  req.on('end', () => {
    res.setHeader('Content-Type', 'text/plain; charset=utf-8');
    res.end(req.method + ' ' + req.url + ' ' + body);
  });
});
await new Promise((r) => target.listen(0, '127.0.0.1', r));
const targetPort = target.address().port;

// --- WebSocket palsu ---
class FakeWebSocket {
  static instances = [];
  static CONNECTING = 0;
  static OPEN = 1;
  static CLOSED = 3;
  constructor(url) {
    this.url = url;
    this.readyState = FakeWebSocket.CONNECTING;
    this.sent = [];
    this.closed = false;
    FakeWebSocket.instances.push(this);
  }
  send(m) { this.sent.push(m); }
  close() { this.closed = true; this.readyState = FakeWebSocket.CLOSED; }
  open() { this.readyState = FakeWebSocket.OPEN; if (this.onopen) this.onopen(); }
  message(obj) { if (this.onmessage) this.onmessage({ data: JSON.stringify(obj) }); }
  fireClose() { this.readyState = FakeWebSocket.CLOSED; if (this.onclose) this.onclose(); }
}

// --- sandbox DOM minimal ---
const timers = [];
const storage = new Map();
const localStorage = {
  getItem: (k) => (storage.has(k) ? storage.get(k) : null),
  setItem: (k, v) => storage.set(k, String(v)),
  removeItem: (k) => storage.delete(k),
};
const location = {
  href: `http://127.0.0.1:${targetPort}/page`,
  origin: `http://127.0.0.1:${targetPort}`,
  host: `127.0.0.1:${targetPort}`,
  hostname: '127.0.0.1',
  protocol: 'http:',
  pathname: '/page',
  search: '',
  hash: '',
};
const sandbox = {
  console,
  document: { currentScript: null, readyState: 'loading', cookie: '', title: 'test',
    addEventListener() {}, querySelectorAll() { return []; }, getElementsByTagName() { return []; },
    createElement() { return { style: {} }; } },
  location,
  navigator: { userAgent: 'node-test' },
  screen: { width: 1280, height: 720 },
  history: { pushState() {}, replaceState() {} },
  localStorage,
  sessionStorage: localStorage,
  fetch,
  WebSocket: FakeWebSocket,
  URL,
  btoa,
  atob,
  Blob,
  crypto: globalThis.crypto,
  setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
  clearTimeout: () => {},
  addEventListener() {},
  XMLHttpRequest: class {},
};
sandbox.window = sandbox;
vm.createContext(sandbox);

let src = fs.readFileSync(path.join(root, 'collector/rac-collector.src.js'), 'utf8');
const replacements = {
  __RAC_BEACON_JSON__: JSON.stringify('http://127.0.0.1:9/beacon.php'),
  __RAC_CONFIG_JSON__: JSON.stringify({ persistent: false, pages: [], spider: false }),
  __RAC_CUSTOM_JS_JSON__: JSON.stringify(''),
  __RAC_CUSTOM_JS_AFTER_JSON__: JSON.stringify(''),
  __RAC_TEST_JSON__: JSON.stringify(false),
  __RAC_PID_JSON__: JSON.stringify('test'),
};
for (const [token, value] of Object.entries(replacements)) src = src.split(token).join(value);
vm.runInContext(src, sandbox, { filename: 'collector.js' });

async function waitFor(fn, label, timeout = 3000) {
  const t0 = Date.now();
  while (!fn()) {
    if (Date.now() - t0 > timeout) throw new Error('timeout: ' + label);
    await new Promise((r) => setTimeout(r, 10));
  }
}

// --- 1. koneksi ---
check(typeof sandbox.window.rac_soc === 'function', 'rac_soc terekspos di window');
check(typeof sandbox.window.rac_stop === 'function', 'rac_stop terekspos di window');
check(sandbox.window.rac_soc('proxy.test:8443', '1') === 'connecting', 'rac_soc memulai koneksi');
const ws = FakeWebSocket.instances.at(-1);
check(ws.url === 'wss://proxy.test:8443', 'default memakai wss://');
ws.open();
const hello = JSON.parse(ws.sent[0]);
check(hello.clientid === sandbox.window.rac.bid, 'hello berisi client id browser');
check(hello.pass === '1', 'hello berisi flag pass');
check(hello.origin === location.origin, 'hello berisi origin');
check(hello.secret === undefined, 'hello tanpa secret bila tidak diminta');

// --- 2. GET diteruskan dan hasilnya dikirim balik ---
ws.message({ request_id: 'r1', method: 'GET', request_uri: '/hello?x=1', postData: '' });
await waitFor(() => ws.sent.length >= 2, 'respons GET');
let resp = JSON.parse(ws.sent[1]);
check(resp.request_id === 'r1', 'respons membawa request_id');
check(resp.statusCode === 200, 'status 200');
check(Buffer.from(resp.body, 'base64').toString() === 'GET /hello?x=1 ', 'body base64 = hasil fetch target');
check(String(resp.content_type).startsWith('text/plain'), 'content-type diteruskan');

// --- 3. POST dengan body latin-1 ---
ws.message({ request_id: 'r2', method: 'POST', request_uri: '/echo', postData: 'a=1&b=2' });
await waitFor(() => ws.sent.length >= 3, 'respons POST');
resp = JSON.parse(ws.sent[2]);
check(Buffer.from(resp.body, 'base64').toString() === 'POST /echo a=1&b=2', 'body POST terkirim utuh');

// --- 4. reconnect terjadwal saat koneksi putus ---
timers.length = 0;
ws.fireClose();
check(timers.some((t) => t.ms === 5000), 'reconnect dijadwalkan 5 detik');

// --- 5. rac_stop menutup koneksi dan menghapus kunci auto-reconnect ---
sandbox.window.rac_soc('proxy.test:8443', '1');
const ws2 = FakeWebSocket.instances.at(-1);
localStorage.setItem('racProxy', 'proxy.test:8443');
sandbox.window.rac_stop();
check(ws2.closed === true, 'rac_stop menutup WebSocket');
check(localStorage.getItem('racProxy') === null, 'rac_stop menghapus kunci racProxy');

// --- 6. secret WS ikut dikirim saat handshake ---
sandbox.window.rac_soc('proxy.test:8443', '1', 's3cret');
const ws3 = FakeWebSocket.instances.at(-1);
ws3.open();
check(JSON.parse(ws3.sent[0]).secret === 's3cret', 'hello membawa secret bila diisi');

// --- 7. secret ikut dikirim saat reconnect setelah close ---
timers.length = 0;
ws3.fireClose();
const reconnectTimer = timers.find((t) => t.ms === 5000);
check(!!reconnectTimer, 'reconnect dijadwalkan setelah close');
if (reconnectTimer) {
  reconnectTimer.fn();
  const ws4 = FakeWebSocket.instances.at(-1);
  ws4.open();
  check(JSON.parse(ws4.sent[0]).secret === 's3cret', 'secret ikut saat reconnect');
}
sandbox.window.rac_stop();

target.close();
console.log(failures === 0 ? 'ALL COLLECTOR PROXY TESTS PASSED' : failures + ' COLLECTOR PROXY TESTS FAILED');
process.exit(failures === 0 ? 0 : 1);
