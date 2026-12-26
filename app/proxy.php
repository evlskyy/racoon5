<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/proxy.php';

boot();
$user = require_login();

/**
 * Mask credential-shaped query parameters before a tested URL is stored or shown.
 * Mirrors the redaction the skyProxy flow store applies to recorded flows.
 */
function proxy_redact_url(string $url): string
{
    $qpos = strpos($url, '?');
    if ($qpos === false) {
        return $url;
    }
    $query = substr($url, $qpos + 1);
    $fragment = '';
    $fpos = strpos($query, '#');
    if ($fpos !== false) {
        $fragment = substr($query, $fpos);
        $query = substr($query, 0, $fpos);
    }
    if ($query === '') {
        return $url;
    }

    $pairs = [];
    foreach (explode('&', $query) as $pair) {
        $eq = strpos($pair, '=');
        $name = $eq === false ? $pair : substr($pair, 0, $eq);
        if (preg_match('/(token|key|secret|password|passwd|session|sid|auth|code|signature|sig|credential)/i', urldecode($name))) {
            $pair = $name . '=' . rawurlencode('[REDACTED]');
        }
        $pairs[] = $pair;
    }

    return substr($url, 0, $qpos + 1) . implode('&', $pairs) . $fragment;
}

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$form = [
    'method' => 'GET',
    'url' => '',
    'headers' => '',
    'body' => '',
    'instance' => 'lab',
];
$result = null;

$instance = (string) ($_POST['instance'] ?? $_GET['instance'] ?? 'lab');
if (!in_array($instance, ['lab', 'public'], true)) {
    $instance = 'lab';
}
$form['instance'] = $instance;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();

    if ((string) ($_POST['action'] ?? '') === 'test') {
        $form = [
            'method' => strtoupper((string) ($_POST['method'] ?? 'GET')),
            'url' => trim((string) ($_POST['url'] ?? '')),
            'headers' => (string) ($_POST['headers'] ?? ''),
            'body' => (string) ($_POST['body'] ?? ''),
            'instance' => $instance,
        ];

        if (!in_array($form['method'], ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $form['method'] = 'GET';
        }

        $result = proxy_run_test(
            $form['method'],
            $form['url'],
            $form['headers'],
            $form['body'],
            $form['instance']
        );

        // Keep metadata only (no bodies or headers) for the history panel.
        if ($result['ok']) {
            $logEntry = $result;
            $logEntry['url'] = proxy_redact_url((string) ($logEntry['url'] ?? ''));
            proxy_log_test($logEntry);
        }
    }
}

$config = proxy_config($instance);
$health = $config !== null
    ? proxy_health($config)
    : ['ok' => false, 'service' => null, 'latency_ms' => null, 'error' => t('proxy.config_missing')];
$routes = $config !== null ? proxy_routes($config) : [];
$cache = $config !== null ? proxy_cache_stats($config) : ['error' => 'cache_unavailable'];
$webhooks = $config !== null ? proxy_webhooks($config) : [];
$history = proxy_recent_tests(20, $instance);

$configPath = proxy_config_path($instance) !== '' ? proxy_config_path($instance) : '—';
$listenHost = $config !== null ? proxy_listen_host($config) : '127.0.0.1';
$listenPort = $config !== null ? proxy_listen_port($config) : 0;
$auth = $config !== null ? proxy_auth($config) : ['username' => '', 'password' => ''];
$instanceLabel = $instance === 'public'
    ? t('proxy.instance_public')
    : t('proxy.instance_lab');

$testUrl = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['test']) && is_string($_GET['test'])) {
    $testUrl = $_GET['test'];
}
if ($testUrl !== '') {
    $form['url'] = $testUrl;
}

layout_header(t('proxy.title'), $user, false, 'assets/racoon-icon.png', '', [], false);
?>
<style>
.proxy-brandcard{display:flex;align-items:center;justify-content:center;padding:12px 18px;background:linear-gradient(180deg,var(--card-2),var(--card));border:1px solid var(--line);border-radius:12px}
.proxy-brandcard img{height:62px;width:auto;max-width:100%;object-fit:contain;filter:hue-rotate(-27deg);transition:filter .35s ease}
html[data-theme="dracula"] .proxy-brandcard img{filter:hue-rotate(21deg)}
html[data-theme="ares"] .proxy-brandcard img{filter:hue-rotate(147deg)}
html[data-theme="racoon"] .proxy-brandcard img{filter:hue-rotate(-5deg)}
@media (min-width:561px){.proxy-brandcard{grid-column:span 2}}
@media (max-width:560px){.proxy-brandcard img{height:40px}}
.proxy-head-logo{display:block;height:76px;width:auto;max-width:min(340px,80vw);object-fit:contain;filter:hue-rotate(-27deg);transition:filter .35s ease}
html[data-theme="dracula"] .proxy-head-logo{filter:hue-rotate(21deg)}
html[data-theme="ares"] .proxy-head-logo{filter:hue-rotate(147deg)}
html[data-theme="racoon"] .proxy-head-logo{filter:hue-rotate(-5deg)}
.proxy-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.proxy-page-logo{display:flex;align-items:center;height:56px}
.proxy-page-logo img{height:52px;width:auto;max-width:min(260px,55vw);object-fit:contain;filter:hue-rotate(-27deg)}
html[data-theme="dracula"] .proxy-page-logo img{filter:hue-rotate(21deg)}
html[data-theme="ares"] .proxy-page-logo img{filter:hue-rotate(147deg)}
html[data-theme="racoon"] .proxy-page-logo img{filter:hue-rotate(-5deg)}
</style>
<div class="page-head">
  <div>
    <h1 class="proxy-sr-only"><?= e(t('proxy.title')) ?></h1>
    <div class="proxy-page-logo" aria-label="SkyProxy⁵"><img src="/assets/skyproxy-logo.png" alt="SkyProxy⁵"></div>
  </div>
  <div class="actions">
    <span class="status-pill <?= $health['ok'] ? 'ok' : 'err' ?>">
      <?= $health['ok'] ? e(t('proxy.online')) : e(t('proxy.offline')) ?>
    </span>
    <form method="get" action="proxy.php" class="instance-form">
      <select name="instance" aria-label="<?= e(t('proxy.instance')) ?>">
        <option value="lab" <?= $instance === 'lab' ? 'selected' : '' ?>><?= e(t('proxy.instance_lab')) ?></option>
        <option value="public" <?= $instance === 'public' ? 'selected' : '' ?>><?= e(t('proxy.instance_public')) ?></option>
      </select>
    </form>
    <a class="btn ghost small" href="index.php">← <?= e(t('dashboard.title')) ?></a>
  </div>
</div>

<div class="proxy-grid">
  <section class="card span2">
    <div class="card-head">
      <h2><?= e(t('proxy.status')) ?></h2>
      <?php if ($health['ok']): ?>
        <span class="muted small"><?= e(t('proxy.online_detail', ['ms' => (int) ($health['latency_ms'] ?? 0)])) ?></span>
      <?php endif; ?>
    </div>

    <div class="proxy-kpis">
      <div class="proxy-kpi">
        <div class="kpi-label"><?= e(t('proxy.service')) ?></div>
        <div class="kpi-num" style="font-size:16px;line-height:1.25">
          <?= e((string) ($health['service'] ?? '—')) ?>
        </div>
        <div class="kpi-foot"><?= e(t('proxy.process')) ?></div>
      </div>
      <div class="proxy-kpi">
        <div class="kpi-label"><?= e(t('proxy.listen')) ?></div>
        <div class="kpi-num mono" style="font-size:18px"><?= e($listenHost) ?>:<?= $listenPort > 0 ? (int) $listenPort : '—' ?></div>
        <div class="kpi-foot"><?= e(t('proxy.local_only')) ?></div>
      </div>
      <div class="proxy-kpi">
        <div class="kpi-label"><?= e(t('proxy.routes')) ?></div>
        <div class="kpi-num"><?= count($routes) ?></div>
        <div class="kpi-foot"><?= e(t('proxy.routes_config')) ?></div>
      </div>
      <div class="proxy-kpi">
        <div class="kpi-label"><?= e(t('proxy.cache')) ?></div>
        <div class="kpi-num"><?= isset($cache['error']) ? '–' : (int) ($cache['entries'] ?? 0) ?></div>
        <div class="kpi-foot">
          <?= isset($cache['error']) ? '–' : number_format((int) ($cache['body_bytes'] ?? 0), 0, ',', '.') . ' B body' ?>
        </div>
      </div>
    </div>

    <div class="kv-grid">
      <div class="kv">
        <div class="k"><?= e(t('proxy.config')) ?></div>
        <div class="v mono small" title="<?= e($configPath) ?>"><?= e($configPath !== '—' ? basename($configPath) : $configPath) ?></div>
      </div>
      <div class="kv">
        <div class="k"><?= e(t('proxy.instance')) ?></div>
        <div class="v small"><?= e($instanceLabel) ?></div>
      </div>
      <div class="kv">
        <div class="k"><?= e(t('proxy.auth')) ?></div>
        <div class="v small"><?php if (trim((string) ($auth['username'] ?? '')) === '' && (string) ($auth['password'] ?? '') === ''): ?><?= e(t('proxy.auth_none')) ?><?php else: ?><?= e(trim((string) ($auth['username'] ?? '')) !== '' ? (string) $auth['username'] : '—') ?> · <?= e(proxy_mask_secret((string) ($auth['password'] ?? ''))) ?><?php endif; ?></div>
      </div>
      <div class="kv">
        <div class="k"><?= e(t('proxy.health')) ?></div>
        <div class="v small">
          <?php if ($health['ok']): ?>
            <?= e(t('proxy.health_ok')) ?> · <?= (int) ($health['latency_ms'] ?? 0) ?> ms
          <?php else: ?>
            <?= e((string) ($health['error'] ?? '—')) ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="kv">
        <div class="k"><?= e(t('proxy.cache_stats')) ?></div>
        <div class="v small">
          <?php if (isset($cache['error'])): ?>
            <?= e(t('proxy.cache_disabled')) ?>
          <?php else: ?>
            <?= (int) ($cache['entries'] ?? 0) ?> entries · <?= number_format((int) ($cache['body_bytes'] ?? 0), 0, ',', '.') ?> B
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if (!$health['ok']): ?>
      <div class="alert warn" style="margin-top:14px">
        <?= e(t('proxy.proxy_offline')) ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-head">
      <h2><?= e(t('proxy.routes')) ?></h2>
      <span class="muted small"><?= count($routes) ?></span>
    </div>
    <?php if (!$routes): ?>
      <p class="muted small"><?= e(t('proxy.no_routes')) ?></p>
    <?php else: ?>
      <div class="proxy-table-wrap">
      <table class="tbl compact">
        <thead>
          <tr>
            <th><?= e(t('proxy.id')) ?></th>
            <th><?= e(t('proxy.host')) ?></th>
            <th><?= e(t('proxy.path')) ?></th>
            <th><?= e(t('proxy.target')) ?></th>
            <th><?= e(t('proxy.methods')) ?></th>
            <th><?= e(t('proxy.cache_enabled')) ?></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($routes as $route): ?>
          <?php
            $host = (string) ($route['host_exact'] ?? '');
            if ($host === '' && isset($route['host_suffix'])) {
                $host = '*.' . (string) $route['host_suffix'];
            }
            if ($host === '') {
                $host = '—';
            }
            $path = (string) ($route['path_prefix'] ?? '');
            if ($path === '') {
                $path = '—';
            }
            $target = (string) ($route['target'] ?? '—');
            $isSelfTarget = str_contains($target, ':8099');
            $methods = $route['methods'] ?? null;
            $methodsLabel = is_array($methods) && $methods !== []
                ? implode(', ', array_map('strtoupper', array_map('strval', $methods)))
                : (string) ($methods ?? 'all');
            $cacheEnabled = !empty($route['cache']);
            $testHref = '';
            if (!$isSelfTarget && isset($route['host_exact']) && $route['host_exact'] !== '') {
                $testTarget = 'http://' . (string) $route['host_exact'];
                if ($path !== '' && $path !== '—') {
                    $testTarget .= rtrim($path, '/') . '/';
                }
                $testHref = 'proxy.php?test=' . rawurlencode($testTarget);
            }
          ?>
          <tr>
            <td class="mono small"><?= e((string) ($route['id'] ?? '—')) ?></td>
            <td class="small"><?= e($host) ?></td>
            <td class="mono small"><?= e($path) ?></td>
            <td class="small wrap" title="<?= e($target) ?>"><?= e(mb_strimwidth($target, 0, 52, '…')) ?></td>
            <td class="small muted"><?= e($methodsLabel) ?></td>
            <td class="small"><?= $cacheEnabled ? e(t('common.yes')) : e(t('common.no')) ?></td>
            <td class="right">
              <?php if ($testHref !== ''): ?>
                <a class="small" href="<?= e($testHref) ?>"><?= e(t('proxy.test')) ?></a>
              <?php elseif ($isSelfTarget): ?>
                <span class="muted small">self</span>
              <?php else: ?>
                <span class="muted small">—</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-head">
      <h2><?= e(t('proxy.cache')) ?></h2>
      <?php if (!isset($cache['error'])): ?>
        <span class="muted small"><?= number_format((int) ($cache['body_bytes'] ?? 0), 0, ',', '.') ?> B</span>
      <?php endif; ?>
    </div>
    <?php if (isset($cache['error'])): ?>
      <p class="muted small"><?= e(t('proxy.cache_disabled')) ?></p>
    <?php else: ?>
      <div class="proxy-kpis">
        <div class="proxy-kpi">
          <div class="kpi-label"><?= e(t('proxy.entries')) ?></div>
          <div class="kpi-num"><?= (int) ($cache['entries'] ?? 0) ?></div>
          <div class="kpi-foot"><?= e(t('proxy.cache_entries_foot')) ?></div>
        </div>
        <div class="proxy-kpi">
          <div class="kpi-label"><?= e(t('proxy.body_bytes')) ?></div>
          <div class="kpi-num" style="font-size:20px">
            <?= number_format((int) ($cache['body_bytes'] ?? 0), 0, ',', '.') ?>
          </div>
          <div class="kpi-foot"><?= e(t('proxy.cache_bytes_foot')) ?></div>
        </div>
      </div>
      <p class="muted small" style="margin:12px 0 0">
        <?= e(t('proxy.cache_note')) ?>
      </p>
    <?php endif; ?>
  </section>

  <section class="card span2">
    <div class="card-head">
      <h2><?= e(t('proxy.tester')) ?></h2>
      <span class="muted small"><?= e(t('proxy.tester_hint')) ?></span>
    </div>

    <form method="post" action="proxy.php" class="form proxy-form" id="proxy-form">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="instance" value="<?= e($instance) ?>">

      <label>
        <?= e(t('proxy.method')) ?>
        <select name="method">
          <?php foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method): ?>
            <option value="<?= e($method) ?>" <?= $form['method'] === $method ? 'selected' : '' ?>><?= e($method) ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>
        <?= e(t('proxy.url')) ?>
        <input name="url" type="url" value="<?= e($form['url']) ?>" placeholder="https://racoon.domainkamu.com/" required maxlength="2048">
      </label>

      <label class="wide">
        <?= e(t('proxy.headers')) ?>
        <textarea name="headers" rows="3" spellcheck="false"
                  placeholder="Accept: application/json&#10;Content-Type: application/json"><?= e($form['headers']) ?></textarea>
      </label>

      <label class="wide">
        <?= e(t('proxy.body')) ?>
        <textarea name="body" rows="4" spellcheck="false" placeholder='{"test": true}'><?= e($form['body']) ?></textarea>
      </label>

      <div class="proxy-form-actions">
        <button class="btn" type="submit"><?= e(t('proxy.send')) ?></button>
        <span class="muted small"><?= e(t('proxy.tester_footer')) ?></span>
      </div>
    </form>

    <?php if ($result !== null): ?>
      <div class="proxy-result">
        <div class="card-head" style="margin-top:18px">
          <h2><?= e(t('proxy.result')) ?></h2>
          <?php if ($result['ok']): ?>
            <span class="status-pill <?= $result['http_code'] >= 200 && $result['http_code'] < 300 ? 'ok' : ($result['http_code'] >= 400 ? 'err' : 'warn') ?>">
              <?= (int) $result['http_code'] ?> <?= e(proxy_reason((int) $result['http_code'])) ?>
            </span>
          <?php else: ?>
            <span class="status-pill err">ERR</span>
          <?php endif; ?>
          <span class="muted small">
            <?= e((string) ($result['method'] ?? '')) ?> ·
            <?= e((string) ($result['url'] ?? '')) ?>
          </span>
          <span class="spacer"></span>
          <span class="muted small">
            <?= (int) ($result['duration_ms'] ?? 0) ?> ms ·
            <?= e((string) ($result['cache'] ?? '—')) ?> ·
            <?= number_format((int) ($result['size_download'] ?? 0), 0, ',', '.') ?> B
          </span>
        </div>

        <?php if (!$result['ok']): ?>
          <div class="alert err"><?= e((string) ($result['error'] ?? 'Request gagal.')) ?></div>
        <?php endif; ?>

        <div class="kv-grid">
          <div class="kv">
            <div class="k"><?= e(t('proxy.request')) ?></div>
            <div class="v mono small"><?= e((string) ($result['method'] ?? '') . ' ' . ($result['url'] ?? '')) ?></div>
          </div>
          <div class="kv">
            <div class="k"><?= e(t('proxy.response')) ?></div>
            <div class="v mono small"><?= e((string) ($result['status_line'] ?? '—')) ?></div>
          </div>
          <div class="kv">
            <div class="k"><?= e(t('proxy.time')) ?></div>
            <div class="v"><?= (int) ($result['duration_ms'] ?? 0) ?> ms</div>
          </div>
          <div class="kv">
            <div class="k"><?= e(t('proxy.cache')) ?></div>
            <div class="v"><?= e((string) ($result['cache'] ?? '—')) ?></div>
          </div>
          <div class="kv">
            <div class="k"><?= e(t('proxy.bytes')) ?></div>
            <div class="v">
              <?= number_format((int) ($result['size_download'] ?? 0), 0, ',', '.') ?> B
              <?= !empty($result['body_truncated']) ? ' · ' . e(t('proxy.truncated')) : '' ?>
            </div>
          </div>
          <div class="kv">
            <div class="k"><?= e(t('proxy.content_type')) ?></div>
            <div class="v mono small"><?= e((string) ($result['content_type'] ?? '—')) ?></div>
          </div>
        </div>

        <h3 class="subsection"><?= e(t('proxy.response_headers')) ?></h3>
        <?php if (!empty($result['headers'])): ?>
          <table class="tbl compact">
            <thead>
              <tr><th style="width:240px"><?= e(t('proxy.header_name')) ?></th><th><?= e(t('proxy.header_value')) ?></th></tr>
            </thead>
            <tbody>
            <?php foreach ($result['headers'] as $name => $value): ?>
              <tr>
                <td class="mono small"><?= e((string) $name) ?></td>
                <td class="small wrap"><?= e(proxy_mask_header_value((string) $name, (string) $value)) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?>
          <p class="muted small">—</p>
        <?php endif; ?>

        <h3 class="subsection"><?= e(t('proxy.response_body')) ?></h3>
        <pre class="code-box" id="proxy-body"><?= e(proxy_format_body($result)) ?></pre>

        <div class="actions">
          <button class="btn ghost small" type="button" data-copy-body="proxy-body">
            <?= e(t('proxy.copy_body')) ?>
          </button>
          <span class="muted small" data-copy-note hidden><?= e(t('proxy.copied')) ?></span>
        </div>
      </div>
    <?php endif; ?>
  </section>

  <section class="card span2">
    <div class="card-head">
      <h2><?= e(t('proxy.test_history')) ?></h2>
      <span class="muted small"><?= count($history) ?></span>
    </div>
    <?php if (!$history): ?>
      <p class="muted small"><?= e(t('proxy.no_history')) ?></p>
    <?php else: ?>
      <table class="tbl compact">
        <thead>
          <tr>
            <th><?= e(t('report.time')) ?></th>
            <th><?= e(t('proxy.method')) ?></th>
            <th><?= e(t('proxy.url')) ?></th>
            <th>Status</th>
            <th><?= e(t('proxy.time')) ?></th>
            <th>Cache</th>
            <th><?= e(t('proxy.bytes')) ?></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($history as $item): ?>
          <?php
            $status = (int) ($item['status'] ?? 0);
            $ok = !empty($item['ok']);
            $error = (string) ($item['error'] ?? '');
            $historyUrl = proxy_redact_url((string) ($item['url'] ?? ''));
          ?>
          <tr>
            <td class="nowrap muted small"><?= e((string) ($item['at'] ?? '—')) ?></td>
            <td class="small"><?= e((string) ($item['method'] ?? '—')) ?></td>
            <td class="small wrap" title="<?= e($historyUrl) ?>">
              <?= e(mb_strimwidth($historyUrl !== '' ? $historyUrl : '—', 0, 90, '…')) ?>
            </td>
            <td class="small">
              <?php if ($ok && $status > 0): ?>
                <span class="status-pill <?= $status >= 200 && $status < 300 ? 'ok' : ($status >= 400 ? 'err' : 'warn') ?>">
                  <?= $status ?>
                </span>
              <?php else: ?>
                <span class="status-pill err">ERR</span>
              <?php endif; ?>
            </td>
            <td class="small muted"><?= (int) ($item['duration_ms'] ?? 0) ?> ms</td>
            <td class="small muted"><?= e((string) ($item['cache'] ?? '—')) ?></td>
            <td class="small muted"><?= number_format((int) ($item['bytes'] ?? 0), 0, ',', '.') ?> B</td>
          </tr>
          <?php if ($error !== ''): ?>
            <tr>
              <td colspan="7" class="tiny err"><?= e($error) ?></td>
            </tr>
          <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="card span2">
    <div class="card-head">
      <h2><?= e(t('proxy.webhooks')) ?></h2>
      <span class="muted small"><?= count($webhooks) ?></span>
    </div>
    <?php if (!$webhooks): ?>
      <p class="muted small"><?= e(t('proxy.no_webhooks')) ?></p>
    <?php else: ?>
      <?php foreach ($webhooks as $hook): ?>
        <div class="webhook-row">
          <div>
            <div class="strong">
              <?= e((string) ($hook['label'] ?? ($hook['id'] ?? 'webhook'))) ?>
              <span class="muted small">(<?= e((string) ($hook['kind'] ?? 'webhook')) ?> · <?= e((string) ($hook['type'] ?? 'generic')) ?>)</span>
            </div>
            <div class="muted small">
              <?php if (($hook['target'] ?? '') !== ''): ?>
                target: <span class="mono"><?= e((string) $hook['target']) ?></span>
              <?php endif; ?>
              <?php if (($hook['status_codes'] ?? '') !== ''): ?>
                · status: <span class="mono"><?= e((string) $hook['status_codes']) ?></span>
              <?php endif; ?>
              <?php if (($hook['path_regex'] ?? '') !== ''): ?>
                · path: <span class="mono"><?= e((string) $hook['path_regex']) ?></span>
              <?php endif; ?>
              <?php if (!empty($hook['has_secret'])): ?>
                · <?= e(t('proxy.secret_filled')) ?>
              <?php endif; ?>
            </div>
          </div>
          <span class="status-pill <?= !empty($hook['enabled']) ? 'ok' : 'err' ?>">
            <?= !empty($hook['enabled']) ? e(t('proxy.enabled')) : e(t('proxy.disabled')) ?>
          </span>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
</div>
<?php
layout_footer();
?>
<script>
document.querySelectorAll('[data-copy-body]').forEach(function (button) {
  button.addEventListener('click', async function () {
    var source = document.getElementById(button.getAttribute('data-copy-body'));
    var note = button.parentElement.querySelector('[data-copy-note]');
    if (!source) return;
    try {
      await navigator.clipboard.writeText(source.textContent || '');
      button.textContent = <?= json_encode(t('proxy.copied'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
      if (note) note.hidden = false;
      setTimeout(function () {
        button.textContent = <?= json_encode(t('proxy.copy_body'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        if (note) note.hidden = true;
      }, 1800);
    } catch (err) {
      button.textContent = <?= json_encode(t('proxy.copy_failed'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    }
  });
});
</script>