<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';

boot();
$user = require_login();
$lang = lang_current();
layout_header('skyX · ' . t('tools.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/tools-eco.css?v=2']);

$proxyOpen = false;
$socket = @fsockopen('127.0.0.1', 18083, $errno, $errstr, 0.5);
if (is_resource($socket)) {
    $proxyOpen = true;
    fclose($socket);
}

function tool_cmd(array|string $command): string
{
    if (is_array($command)) {
        $command = implode("\n", $command);
    }
    return '<pre>' . e($command) . '</pre>';
}

function eco_port_open(int $port): bool
{
    $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.4);
    if (is_resource($s)) {
        fclose($s);
        return true;
    }
    return false;
}

function unit_status(string $unit): string
{
    $fallback = '';
    foreach (['--user ', ''] as $scope) {
        $st = trim((string) shell_exec('systemctl ' . $scope . 'is-active ' . escapeshellarg($unit) . ' 2>/dev/null'));
        if ($st === 'active') {
            return 'active';
        }
        if ($fallback === '' && $st !== '') {
            $fallback = $st;
        }
    }
    return $fallback !== '' ? $fallback : 'tidak ada';
}

$ecoNodes = [
    'target' => ['x' => 8, 'y' => 20, 'sub' => 'snippet'],
    'skyproxy' => ['x' => 36, 'y' => 20, 'sub' => ':18081'],
    'origin' => ['x' => 64, 'y' => 20, 'sub' => ':8099'],
    'reports' => ['x' => 90, 'y' => 20, 'sub' => 'data'],
    'admin' => ['x' => 8, 'y' => 82, 'sub' => 'browser'],
    'tunnel' => ['x' => 36, 'y' => 82, 'sub' => 'Cloudflare'],
    'lab' => ['x' => 64, 'y' => 51, 'sub' => 'skyX · Nexus'],
    'skills' => ['x' => 40, 'y' => 35, 'sub' => 'Superpowers'],
    'tray' => ['x' => 90, 'y' => 51, 'sub' => 'tray'],
    'waf' => ['x' => 64, 'y' => 82, 'sub' => ':18082'],
    'console' => ['x' => 90, 'y' => 82, 'sub' => 'waf.php'],
];
$ecoEdges = [
    ['target', 'skyproxy'],
    ['skyproxy', 'origin'],
    ['origin', 'reports'],
    ['admin', 'tunnel'],
    ['tunnel', 'waf'],
    ['waf', 'console'],
    ['tunnel', 'skyproxy'],
    ['waf', 'lab'],
    ['lab', 'origin'],
    ['lab', 'reports'],
    ['skills', 'lab'],
    ['tray', 'waf'],
];

$ecoText = [
    'id' => [
        'target' => [
            'title' => 'Halaman target',
            'badges' => ['publik', 'snippet terpasang'],
            'body' => 'Halaman web di luar racoon yang memasang snippet. Payload berjalan di browser pengunjung halaman ini, lalu mengirim laporan pulang ke collector.',
            'access' => [
                'Snippet dibuat di menu Payloads, lalu dipasang sekali di halaman target.',
                'Satu payload bisa dipakai banyak halaman. Paket collect tiap payload diatur dari form payload.',
            ],
            'connects' => ['skyproxy'],
        ],
        'skyproxy' => [
            'title' => 'racoon_skyProxy',
            'badges' => ['127.0.0.1:18081', 'plugin inspeksi OFF'],
            'body' => 'Proxy khusus jalur callback di port 18081. Instance ini meneruskan /p.php, /beacon.php, root collector, dan html2canvas ke origin; tidak ada path lain yang diteruskan. Plugin inspeksi di instance ini sengaja mati. Yang mati hanya mesin inspeksinya, fungsi proxy tetap berjalan, dan laporan tidak pernah tertahan pemeriksaan.',
            'access' => [
                'Snippet publik memakai host dashboard milik instalasimu, misalnya racoon.domainkamu.com. Tunnel meneruskan request callback ke port ini.',
                'Unit systemd: racoon_skyProxy. Launcher: skyProxy_racoon.py.',
            ],
            'connects' => ['target', 'tunnel', 'origin'],
        ],
        'origin' => [
            'title' => 'Origin racoon',
            'badges' => ['Apache 127.0.0.1:8099'],
            'body' => 'Aplikasi PHP racoon di Apache lokal port 8099. p.php menyajikan collector, beacon.php menerima laporan, dan semua halaman dashboard membaca data dari proses yang sama. Jalur blind dan jalur dashboard bertemu di sini.',
            'access' => [
                'Root host publik hanya melayani collector. Dashboard lokal selalu http://127.0.0.1:8099 dan tidak dipublikasikan.',
                'Unit systemd: racoon-app.',
            ],
            'connects' => ['skyproxy', 'waf', 'reports', 'lab'],
        ],
        'reports' => [
            'title' => 'Report dan sesi',
            'badges' => ['data lokal'],
            'body' => 'Report tersimpan setiap beacon diterima. Sesi mengelompokkan kunjungan dari payload yang sama. Screenshot, isi DOM, dan data formulir ikut tersimpan sesuai paket collect pada payload.',
            'access' => [
                'Dasbor menampilkan ringkasan, menu Sesi menampilkan kunjungan yang berkelompok.',
                'Daftar report per payload dibuka dari halaman Payloads.',
            ],
            'connects' => ['origin', 'lab'],
        ],
        'admin' => [
            'title' => 'Browser admin',
            'badges' => ['lokal'],
            'body' => 'Browser kamu saat membuka dashboard racoon langsung dari origin lokal (127.0.0.1:8099). Dashboard sengaja tidak lewat tunnel: host publik hanya melayani jalur collector, dan semua path dashboard dibalas 404 di tepi tunnel. Bila dibuka lewat port WAF lokal, request tetap diperiksa racoonwanWAF sebelum tiba di origin.',
            'access' => [
                'Dashboard lokal selalu http://127.0.0.1:8099; gerbang login ada di /racoon.',
                'Menu racoonWAF di header membuka konsol WAF di tab baru.',
            ],
            'connects' => ['tunnel'],
        ],
        'tunnel' => [
            'title' => 'Tunnel Cloudflare',
            'badges' => ['racoon.domainkamu.com', 'waf.domainkamu.com'],
            'body' => 'Pintu masuk publik khusus jalur collector di host racoon. Tunnel meneruskan /p.php, /beacon.php, root collector, dan html2canvas ke racoon_skyProxy (jalur blind tanpa inspeksi). Semua path lain di host racoon, termasuk dashboard dan login, dikunci 404 di tepi tunnel; host waf juga dikunci 404, jadi konsol WAF hanya bisa dibuka dari localhost.',
            'access' => [
                'Konfigurasi tunnel ada di mesinmu sendiri, satu file untuk tiap tunnel.',
                'Unit systemd: cloudflared-racoon.',
            ],
            'connects' => ['admin', 'skyproxy', 'waf'],
        ],
        'waf' => [
            'title' => 'racoonwanWAF',
            'badges' => ['127.0.0.1:18082', 'plugin aktif'],
            'body' => 'Proxy jalur dashboard di port 18082 dengan plugin racoonwan-waf. Plugin memeriksa path, query, header, dan body terbatas untuk pola SQLi, XSS, traversal, user agent scanner, dan rate limit per IP. Trafik publik tidak melewati instance ini sama sekali; pemeriksaan hanya berlaku untuk request yang masuk lewat port 18082 di localhost. Keputusan allow dan block tercatat di sqlite milik plugin.',
            'access' => [
                'Konsol hanya dari localhost: http://127.0.0.1:18082/waf.php (host publik waf dikunci 404 di tunnel).',
                'Unit systemd: racoon-waf. Launcher: skyProxy_WAF.py.',
            ],
            'connects' => ['tunnel', 'origin', 'console', 'lab', 'tray'],
        ],
        'console' => [
            'title' => 'Konsol racoonwanWAF',
            'badges' => ['127.0.0.1:18082/waf.php'],
            'body' => 'Halaman admin khusus WAF. Isinya ringkasan keputusan, daftar events yang bisa difilter, host yang dilindungi beserta hitungannya, kebijakan rule, daftar instance skyProxy, dan status layanan. Halaman ini berdiri sendiri memakai sidebarnya sendiri. Ia tidak memakai nav dashboard blind.',
            'access' => [
                'Dari menu racoonWAF di header dashboard, atau dari tray di bilah atas.',
                'Unit racoon-waf melayani jalur localhost-nya di port 18082.',
            ],
            'connects' => ['waf'],
        ],
        'lab' => [
            'title' => 'Lab, skyX, dan Nexus',
            'badges' => ['127.0.0.1:18080', '*.lab.local'],
            'body' => 'Sisi kerja lokal ekosistem. skyProxy lab di port 18080 melayani route internal .lab.local dan flows lab. skyX menjalankan perintah terminal sebagai job antrian. Nexus membaca hasil kerja skyX untuk mengumpulkan subdomain, port, dan temuan pada target akhir.',
            'access' => [
                'Menu Lab di header: Nexus, Plugins, skyX, dan Tools ini.',
                'Unit terkait: racoon-dashboard untuk skyProxy lab, racoon-skyx untuk antrian skyX.',
            ],
            'connects' => ['origin', 'reports', 'waf'],
        ],
        'skills' => [
            'title' => 'Skill agent Superpowers',
            'badges' => ['Superpowers', 'SDD'],
            'body' => 'Skill engine agent racoon: `using-superpowers` untuk aturan pakai skill, dan `subagent-driven-development` untuk eksekusi rencana bertahap dengan review tiap task. Ini bukan modul job skyX; dipakai engine kerja.',
            'access' => [
                'Dipakai saat menjalankan rencana implementasi bertahap.',
                'Tersedia di `.agents/skills`, symlink `.claude/skills`, dan `~/.hermes/skills`.',
            ],
            'connects' => ['lab'],
        ],
        'tray' => [
            'title' => 'Tray racoonwanWAF',
            'badges' => ['desktop Linux'],
            'body' => 'Ikon kecil di bilah atas desktop untuk membuka konsol dan menyalakan atau mematikan unit racoon-waf. Menutup tray tidak mematikan layanan. Unit WAF hidup dari systemd, dan tray ikut menyala lewat autostart saat kamu login ke desktop.',
            'access' => [
                'Klik ikon racoon di bilah atas desktop.',
                'Autostart diatur dari menu tray lewat Enable Auto-start.',
            ],
            'connects' => ['waf', 'console'],
        ],
    ],
    'en' => [
        'target' => [
            'title' => 'Target page',
            'badges' => ['public', 'snippet installed'],
            'body' => 'A web page outside racoon that carries the snippet. The payload runs in the browser of anyone visiting this page, then sends its report back to the collector.',
            'access' => [
                'Create the snippet under Payloads and install it once on the target page.',
                'One payload can serve many pages. Each payload collect package is set in its form.',
            ],
            'connects' => ['skyproxy'],
        ],
        'skyproxy' => [
            'title' => 'racoon_skyProxy',
            'badges' => ['127.0.0.1:18081', 'inspection plugin OFF'],
            'body' => 'The proxy dedicated to the callback lane on port 18081. This instance forwards /p.php, /beacon.php, the root collector, and html2canvas to the origin; no other path is forwarded. Its inspection plugin stays off on purpose. Only the inspection engine is disabled, the proxy itself keeps running, and reports are never held back by inspection.',
            'access' => [
                'The public snippet uses your own installation dashboard host, for example racoon.domainkamu.com. The tunnel forwards callback requests to this port.',
                'Systemd unit: racoon_skyProxy. Launcher: skyProxy_racoon.py.',
            ],
            'connects' => ['target', 'tunnel', 'origin'],
        ],
        'origin' => [
            'title' => 'racoon origin',
            'badges' => ['Apache 127.0.0.1:8099'],
            'body' => 'The racoon PHP application on local Apache port 8099. p.php serves the collector, beacon.php receives reports, and every dashboard page reads from the same process. The blind lane and the dashboard lane meet here.',
            'access' => [
                'The public host root serves only the collector. The local dashboard is always http://127.0.0.1:8099 and is never published.',
                'Systemd unit: racoon-app.',
            ],
            'connects' => ['skyproxy', 'waf', 'reports', 'lab'],
        ],
        'reports' => [
            'title' => 'Reports and sessions',
            'badges' => ['local data'],
            'body' => 'A report is stored every time a beacon arrives. Sessions group visits that came from the same payload. Screenshots, DOM contents, and form data are stored following the collect package set on the payload.',
            'access' => [
                'The Dashboard shows summaries, the Sessions menu shows grouped visits.',
                'Per payload report lists open from the Payloads page.',
            ],
            'connects' => ['origin', 'lab'],
        ],
        'admin' => [
            'title' => 'Admin browser',
            'badges' => ['local'],
            'body' => 'Your browser while you open the racoon dashboard directly on the local origin (127.0.0.1:8099). The dashboard intentionally bypasses the tunnel: the public host serves only the collector lane and answers 404 for every dashboard path at the tunnel edge. When opened through the local WAF port, requests are still inspected by racoonwanWAF before reaching the origin.',
            'access' => [
                'The local dashboard is always http://127.0.0.1:8099; the login gate lives at /racoon.',
                'The racoonWAF menu in the header opens the WAF console in a new tab.',
            ],
            'connects' => ['tunnel'],
        ],
        'tunnel' => [
            'title' => 'Cloudflare tunnel',
            'badges' => ['racoon.domainkamu.com', 'waf.domainkamu.com'],
            'body' => 'The public entry point for the collector lane on the racoon host. The tunnel forwards /p.php, /beacon.php, the root collector, and html2canvas to racoon_skyProxy (the uninspected blind lane). Everything else on the racoon host, dashboard and login included, is locked to 404 at the tunnel edge, and the waf host is locked too, so the WAF console is reachable from localhost only.',
            'access' => [
                'The tunnel config lives on your own machine, one file per tunnel.',
                'Systemd unit: cloudflared-racoon.',
            ],
            'connects' => ['admin', 'skyproxy', 'waf'],
        ],
        'waf' => [
            'title' => 'racoonwanWAF',
            'badges' => ['127.0.0.1:18082', 'plugin active'],
            'body' => 'The dashboard lane proxy on port 18082 running the racoonwan-waf plugin. The plugin inspects path, query, headers, and a bounded request body for SQLi, XSS, traversal, and scanner user agent patterns, plus a per IP rate limit. Public traffic never reaches this instance; inspection applies only to requests entering through port 18082 on localhost. Allow and block decisions are recorded in the plugin sqlite log.',
            'access' => [
                'Console on localhost only: http://127.0.0.1:18082/waf.php (the public waf host is locked to 404 at the tunnel).',
                'Systemd unit: racoon-waf. Launcher: skyProxy_WAF.py.',
            ],
            'connects' => ['tunnel', 'origin', 'console', 'lab', 'tray'],
        ],
        'console' => [
            'title' => 'racoonwanWAF console',
            'badges' => ['127.0.0.1:18082/waf.php'],
            'body' => 'The WAF admin page on its own. It holds decision summaries, a filterable events list, protected hosts with their counts, rule policies, the skyProxy instance list, and service status. This page stands alone with its own sidebar and does not use the blind dashboard nav.',
            'access' => [
                'From the racoonWAF menu in the dashboard header, or from the desktop tray.',
                'The racoon-waf unit serves its localhost lane on port 18082.',
            ],
            'connects' => ['waf'],
        ],
        'lab' => [
            'title' => 'Lab, skyX, and Nexus',
            'badges' => ['127.0.0.1:18080', '*.lab.local'],
            'body' => 'The local working side of the ecosystem. The lab skyProxy on port 18080 serves internal .lab.local routes and lab flows. skyX runs terminal commands as queued jobs. Nexus reads that work to collect subdomains, ports, and findings on the final target.',
            'access' => [
                'Lab menu in the header: Nexus, Plugins, skyX, and this Tools page.',
                'Related units: racoon-dashboard for the lab skyProxy, racoon-skyx for the skyX queue.',
            ],
            'connects' => ['origin', 'reports', 'waf'],
        ],
        'skills' => [
            'title' => 'Superpowers agent skills',
            'badges' => ['Superpowers', 'SDD'],
            'body' => 'racoon agent engine skills: `using-superpowers` for skill-use rules, and `subagent-driven-development` for phased plan execution with per-task review. This is not a skyX job module; it is used by the work engine.',
            'access' => [
                'Used when running a phased implementation plan.',
                'Available in `.agents/skills`, the `.claude/skills` symlink, and `~/.hermes/skills`.',
            ],
            'connects' => ['lab'],
        ],
        'tray' => [
            'title' => 'racoonwanWAF tray',
            'badges' => ['Linux desktop'],
            'body' => 'The small icon in the desktop top bar for opening the console and starting or stopping the racoon-waf unit. Closing the tray does not stop the service. The WAF unit lives under systemd, and the tray starts at login through autostart.',
            'access' => [
                'Click the racoon icon in the top bar.',
                'Autostart is controlled from the tray menu with Enable Auto-start.',
            ],
            'connects' => ['waf', 'console'],
        ],
    ],
];
$eco = $ecoText[$lang] ?? $ecoText['id'];

$ecoUp = [
    'target' => null,
    'admin' => null,
    'skyproxy' => eco_port_open(18081),
    'origin' => eco_port_open(8099),
    'reports' => is_file(__DIR__ . '/../racoon-data/reports.json'),
    'tunnel' => unit_status('cloudflared-racoon') === 'active',
    'waf' => eco_port_open(18082),
    'console' => is_file(__DIR__ . '/waf.php'),
    'lab' => eco_port_open(18080),
    'skills' => null,
    'tray' => trim((string) shell_exec("pgrep -f 'racoonwan_tray.py' 2>/dev/null | head -1")) !== '',
];

$changelog = require __DIR__ . '/lib/tools-changelog.php';
?>
<div class="page-head">
  <span style="margin-left:auto" class="chip <?= $proxyOpen ? 'ok' : 'warn' ?>">
    <?= $proxyOpen ? e(t('tools.injector_on')) : e(t('tools.injector_off')) ?>
  </span>
</div>
</div>

<section class="panel">
  <h2><?= e(t('tools.ecosystem_title')) ?></h2>
  <p><?= e(t('tools.ecosystem_intro')) ?></p>
  <p class="muted small"><?= e(t('tools.eco_hint')) ?></p>

  <div class="eco-scroll">
    <div class="eco-map" id="eco-map">
      <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
        <?php foreach ($ecoEdges as [$a, $b]): ?>
        <line x1="<?= (int) $ecoNodes[$a]['x'] ?>" y1="<?= (int) $ecoNodes[$a]['y'] ?>" x2="<?= (int) $ecoNodes[$b]['x'] ?>" y2="<?= (int) $ecoNodes[$b]['y'] ?>" vector-effect="non-scaling-stroke"></line>
        <?php endforeach; ?>
      </svg>
      <?php foreach ($ecoNodes as $id => $node): ?>
        <?php $up = $ecoUp[$id] ?? null; ?>
        <button type="button" class="eco-node<?= $id === 'skyproxy' ? ' active' : '' ?>" data-node="<?= e($id) ?>" style="left:<?= (int) $node['x'] ?>%;top:<?= (int) $node['y'] ?>%">
          <span class="eco-node-title"><span class="eco-dot<?= $up === true ? ' on' : ($up === false ? ' off' : '') ?>"></span><?= e((string) ($eco[$id]['title'] ?? $id)) ?></span>
          <span class="eco-node-sub"><?= e((string) $node['sub']) ?></span>
        </button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="eco-detail" id="eco-detail">
    <div class="eco-detail-head">
      <h3 id="eco-detail-title"><?= e((string) ($eco['skyproxy']['title'] ?? '')) ?></h3>
      <div class="eco-badges" id="eco-detail-badges">
        <?php foreach ((array) ($eco['skyproxy']['badges'] ?? []) as $badge): ?>
          <span class="eco-badge"><?= e((string) $badge) ?></span>
        <?php endforeach; ?>
      </div>
    </div>
    <p class="eco-detail-body" id="eco-detail-body"><?= e((string) ($eco['skyproxy']['body'] ?? '')) ?></p>
    <div class="eco-detail-cols">
      <div>
        <h4><?= e(t('tools.detail_connects')) ?></h4>
        <div class="eco-connect" id="eco-detail-connect"></div>
      </div>
      <div>
        <h4><?= e(t('tools.detail_access')) ?></h4>
        <ul id="eco-detail-access"></ul>
      </div>
    </div>
  </div>
</section>

<section class="panel">
  <h2><?= e(t('tools.changelog_title')) ?></h2>
  <p><?= e(t('tools.changelog_note')) ?></p>
  <?php foreach ($changelog as $entry): ?>
    <div class="eco-log-item">
      <span class="eco-log-date"><?= e((string) ($entry['date'] ?? '')) ?></span>
      <span class="eco-log-tag"><?= e((string) ($entry['tag'] ?? '')) ?></span>
      <div>
        <h3><?= e((string) ($entry['title'][$lang] ?? $entry['title']['id'] ?? '')) ?></h3>
        <p><?= e((string) ($entry['body'][$lang] ?? $entry['body']['id'] ?? '')) ?></p>
      </div>
    </div>
  <?php endforeach; ?>
</section>

<section class="panel">
  <h2><?= e(t('tools.persistent_title')) ?></h2>
  <p><?= e(t('tools.persistent_body')) ?></p>
  <?= tool_cmd([
    'RACOON_SLUG=racoon RACOON_COLLECTOR=http://127.0.0.1:8099',
    '  mitmdump -s tools/inject_addon.py --listen-port 18083',
  ]) ?>
  <p>
    <?= e(t('tools.browser_proxy')) ?>
  </p>
</section>

<section class="panel">
  <h2><?= e(t('tools.spider_title')) ?></h2>
  <p>
    <?= e(t('tools.spider_body')) ?>
  </p>
  <?= tool_cmd([
    'python3 tools/spider.py --start http://127.0.0.1:8100/',
    '  --max-pages 50 --delay 0.75 --reports-json /path/to/reports.json',
  ]) ?>
  <p>
    <?= e(t('tools.spider_note')) ?>
  </p>
</section>

<section class="panel">
  <h2><?= e(t('tools.results_title')) ?></h2>
  <p>
    <?= e(t('tools.results_body')) ?>
  </p>
  <p class="skyx-hint">
    <?= e(t('tools.results_note')) ?>
  </p>
</section>

<script>
(function () {
  var details = <?= json_encode($eco, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var map = document.getElementById('eco-map');
  var titleEl = document.getElementById('eco-detail-title');
  var badgesEl = document.getElementById('eco-detail-badges');
  var bodyEl = document.getElementById('eco-detail-body');
  var connectEl = document.getElementById('eco-detail-connect');
  var accessEl = document.getElementById('eco-detail-access');
  if (!map || !titleEl) return;
  function show(id) {
    var d = details[id];
    if (!d) return;
    map.querySelectorAll('.eco-node').forEach(function (n) {
      n.classList.toggle('active', n.getAttribute('data-node') === id);
    });
    titleEl.textContent = d.title;
    badgesEl.innerHTML = '';
    (d.badges || []).forEach(function (b) {
      var s = document.createElement('span');
      s.className = 'eco-badge';
      s.textContent = b;
      badgesEl.appendChild(s);
    });
    bodyEl.textContent = d.body;
    connectEl.innerHTML = '';
    (d.connects || []).forEach(function (cid) {
      var target = details[cid];
      if (!target) return;
      var b = document.createElement('button');
      b.type = 'button';
      b.textContent = target.title;
      b.addEventListener('click', function () { show(cid); });
      connectEl.appendChild(b);
    });
    accessEl.innerHTML = '';
    (d.access || []).forEach(function (line) {
      var li = document.createElement('li');
      li.textContent = line;
      accessEl.appendChild(li);
    });
  }
  map.querySelectorAll('.eco-node').forEach(function (n) {
    n.addEventListener('click', function () { show(n.getAttribute('data-node')); });
  });
  show('skyproxy');
})();
</script>

<?php
layout_footer();
