<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/proxy.php';
require_once __DIR__ . '/lib/proxy-flow.php';

boot();
$user = require_login();

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$instance = (string) ($_POST['instance'] ?? $_GET['instance'] ?? 'lab');
if (!in_array($instance, ['lab', 'public'], true)) {
    $instance = 'lab';
}

$tab = (string) ($_GET['tab'] ?? 'flows');
if (!in_array($tab, ['flows', 'flow', 'rules'], true)) {
    $tab = 'flows';
}

$methodFilter = strtoupper((string) ($_GET['method'] ?? ''));
if (!in_array($methodFilter, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $methodFilter = '';
}
$statusFilter = (int) ($_GET['status'] ?? 0);
if ($statusFilter < 200 || $statusFilter > 599) {
    $statusFilter = 0;
}
$queryFilter = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($queryFilter) > 120) {
    $queryFilter = mb_substr($queryFilter, 0, 120);
}
$limit = (int) ($_GET['limit'] ?? 50);
if ($limit < 10 || $limit > 200) {
    $limit = 50;
}

function flows_time(string $value): string
{
    $ts = strtotime((string) $value);
    return $ts === false ? '-' : date('d M Y H:i:s', $ts);
}

function flows_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function flows_status_class(int $status): string
{
    if ($status >= 200 && $status < 300) {
        return 'ok';
    }
    if ($status >= 300 && $status < 400) {
        return 'warn';
    }
    return 'err';
}

function flows_method_class(string $method): string
{
    return match ($method) {
        'GET', 'HEAD' => 'get',
        'POST' => 'post',
        'PUT' => 'put',
        'PATCH' => 'patch',
        'DELETE' => 'delete',
        default => 'get',
    };
}

function flows_body(array $flow, string $prefix): string
{
    $text = $flow[$prefix . '_body'] ?? null;
    if (is_string($text) && $text !== '') {
        return $text;
    }
    $b64 = $flow[$prefix . '_body_base64'] ?? null;
    if (is_string($b64) && $b64 !== '') {
        return "[base64]\n" . $b64;
    }
    return '';
}

function flows_headers(array $headers): string
{
    if (!is_array($headers) || $headers === []) {
        return '<p class="flows-empty-pane">—</p>';
    }
    $rows = '';
    foreach ($headers as $header) {
        if (!is_array($header)) {
            continue;
        }
        $name = (string) ($header['name'] ?? '');
        $value = (string) ($header['value'] ?? '');
        $rows .= '<tr><td class="flows-hname">' . e($name) . '</td>'
            . '<td class="flows-hvalue">' . e($value) . '</td></tr>';
    }
    return '<table class="flows-table flows-table-compact">'
        . '<thead><tr><th>' . e(t('flows.headers')) . '</th><th>' . e(t('flows.headers')) . '</th></tr>'
        . '<tbody>' . $rows . '</tbody></table>';
}

function flows_flow_body(array $flow, string $prefix): string
{
    $body = flows_body($flow, $prefix);
    if ($body === '') {
        return '<p class="flows-empty-pane">—</p>';
    }
    return '<pre class="flows-code" id="flows-body-' . e($prefix) . '">' . e($body) . '</pre>'
        . '<div class="flows-code-tools">'
        . '<button type="button" class="flows-btn tiny" data-copy-target="flows-body-' . e($prefix) . '">'
        . e(t('flows.copy')) . '</button>'
        . '<button type="button" class="flows-btn tiny" data-pretty-target="flows-body-' . e($prefix) . '">'
        . e(t('flows.pretty')) . '</button>'
        . '<span class="flows-copy-note" data-copy-note hidden>' . e(t('flows.copied')) . '</span>'
        . '</div>';
}

$config = proxy_config($instance);
$health = $config !== null ? proxy_health($config) : ['ok' => false, 'error' => 'config_missing'];
$flowApi = $config !== null && proxy_flow_api_enabled($config);
$flow = null;
$flows = [];
$rules = [];
$error = '';
$apiError = '';

if ($config === null) {
    $error = t('proxy.config_missing');
} elseif (!$flowApi) {
    $apiError = t('flows.flow_api_disabled');
} else {
    if ($tab === 'rules') {
        $rulesResult = proxy_rules_list($config);
        if ($rulesResult['ok']) {
            $rules = $rulesResult['rules'];
        } else {
            $apiError = $rulesResult['error'];
        }
    } else {
        $listResult = proxy_flow_list($config, $limit, $methodFilter, $statusFilter, $queryFilter);
        if ($listResult['ok']) {
            $flows = $listResult['flows'];
        } else {
            $apiError = $listResult['error'];
        }
        if ($tab === 'flow') {
            $id = (string) ($_GET['id'] ?? '');
            if ($id !== '') {
                $detailResult = proxy_flow_get($config, $id);
                if ($detailResult['ok']) {
                    $flow = $detailResult['flow'];
                } else {
                    $apiError = $detailResult['error'];
                }
            } else {
                $flow = null;
            }
        }
    }
}

$flash = take_flash();
$flashMsg = (string) ($flash['msg'] ?? '');
$flashType = (string) ($flash['type'] ?? 'ok');

function flows_redirect(array $query): void
{
    $query['instance'] = (string) ($query['instance'] ?? 'lab');
    header('Location: flows.php?' . http_build_query($query), true, 303);
    exit;
}

function flows_handle_post(array $config, string $instance, string $tab): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'flow_action') {
        $flowId = (string) ($_POST['id'] ?? '');
        $do = strtolower((string) ($_POST['do'] ?? ''));
        if ($flowId === '' || !in_array($do, ['replay', 'mock', 'block'], true)) {
            flash(t('flows.action_error') . ': ' . (string) ($_POST['error'] ?? 'invalid'), 'error');
            flows_redirect(['tab' => 'flows', 'instance' => $instance]);
        }
        $payload = [
            'confirm' => ($_POST['confirm'] ?? '') === '1',
        ];
        if ($do === 'mock') {
            $payload['status'] = (int) ($_POST['status'] ?? 200);
            $payload['headers'] = proxy_parse_headers((string) ($_POST['headers'] ?? '')) ?? [];
            $payload['body'] = (string) ($_POST['body'] ?? '');
            if ($payload['status'] < 100 || $payload['status'] > 599) {
                $payload['status'] = 200;
            }
            if (!is_array($payload['headers'])) {
                $payload['headers'] = [];
            }
        } elseif ($do === 'block') {
            $payload['status'] = 403;
        }
        $payload['method'] = strtoupper((string) ($_POST['method'] ?? ''));
        $payload['host'] = (string) ($_POST['host'] ?? '');
        $payload['path'] = (string) ($_POST['path'] ?? '');
        $result = proxy_flow_action($config, $flowId, $do, $payload);
        if (!$result['ok']) {
            flash(t('flows.action_error') . ': ' . $result['error'], 'error');
            flows_redirect(['tab' => $do === 'mock' || $do === 'block' ? 'rules' : 'flows', 'instance' => $instance]);
        }
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        if ($do === 'replay') {
            $replayId = (string) ($data['flow_id'] ?? '');
            if ($replayId !== '') {
                flows_redirect(['tab' => 'flow', 'id' => $replayId, 'instance' => $instance]);
            }
            flows_redirect(['tab' => 'flows', 'instance' => $instance]);
        }
        flash($do === 'mock' ? t('flows.msg_mock') : t('flows.msg_block'), 'ok');
        flows_redirect(['tab' => 'rules', 'instance' => $instance]);
    }

    if ($action === 'rule_delete') {
        $ruleId = (string) ($_POST['id'] ?? '');
        $result = proxy_rule_delete($config, $ruleId);
        if (!$result['ok']) {
            flash(t('flows.msg_error') . ': ' . $result['error'], 'error');
        } else {
            flash(t('flows.msg_deleted'), 'ok');
        }
        flows_redirect(['tab' => 'rules', 'instance' => $instance]);
    }

    if ($action === 'flow_delete') {
        $flowId = (string) ($_POST['id'] ?? '');
        $result = proxy_flow_delete($config, $flowId);
        if (!$result['ok']) {
            flash(t('flows.msg_error') . ': ' . $result['error'], 'error');
        } else {
            flash(t('flows.msg_flow_deleted'), 'ok');
        }
        flows_redirect(['tab' => 'flows', 'instance' => $instance]);
    }

    if ($action === 'flow_bulk_delete') {
        $all = ($_POST['all'] ?? '') === '1';
        $ids = $_POST['ids'] ?? [];
        $ids = is_array($ids) ? $ids : [];
        $result = proxy_flow_bulk_delete($config, $ids, $all);
        if (!$result['ok']) {
            flash(t('flows.msg_error') . ': ' . $result['error'], 'error');
        } else {
            flash(t('flows.msg_flow_deleted'), 'ok');
        }
        flows_redirect(['tab' => 'flows', 'instance' => $instance]);
    }
}

if ($config !== null) {
    flows_handle_post($config, $instance, $tab);
}

$csrf = e(csrf_token());
$instanceLabel = $instance === 'public' ? t('proxy.instance_public') : t('proxy.instance_lab');
$hasFilters = $methodFilter !== '' || $statusFilter !== 0 || $queryFilter !== '' || $limit !== 50;
$flowFilters = [
    'instance' => $instance,
    'tab' => 'flows',
    'method' => $methodFilter,
    'status' => $statusFilter > 0 ? $statusFilter : '',
    'q' => $queryFilter,
    'limit' => $limit,
];
$ruleUrl = 'flows.php?' . http_build_query(['instance' => $instance, 'tab' => 'rules']);
$flowsUrl = 'flows.php?' . http_build_query(['instance' => $instance, 'tab' => 'flows']);

layout_header(t('flows.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/proxy-flow.css?v=5']);
?>
<style>
.flows-logo{display:block;height:76px;width:auto;max-width:min(340px,80vw);object-fit:contain;filter:hue-rotate(-27deg);transition:filter .35s ease}
html[data-theme="dracula"] .flows-logo{filter:hue-rotate(21deg)}
html[data-theme="ares"] .flows-logo{filter:hue-rotate(147deg)}
html[data-theme="ezXSS.ui"] .flows-logo{filter:hue-rotate(-5deg)}
.flows-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
</style>
<div class="flows-shell">
  <div class="flows-tabbar">
  <nav class="flows-tabs" aria-label="<?= e(t('flows.flows')) ?>">
    <a class="flows-tab <?= $tab === 'flows' || $tab === 'flow' ? 'active' : '' ?>" href="<?= e($flowsUrl) ?>"><?= e(t('flows.flows')) ?></a>
    <a class="flows-tab <?= $tab === 'rules' ? 'active' : '' ?>" href="<?= e($ruleUrl) ?>"><?= e(t('flows.rules')) ?></a>
  </nav>
    <div class="flows-top-actions">
      <span class="flows-pill <?= !empty($health['ok']) ? 'ok' : 'err' ?>">
        <?= !empty($health['ok']) ? e(t('proxy.online')) : e(t('proxy.offline')) ?>
      </span>
      <form method="get" action="flows.php" class="flows-instance-form">
        <label for="flows-instance"><?= e(t('flows.instance')) ?></label>
        <select id="flows-instance" name="instance" onchange="this.form.submit()">
          <option value="lab" <?= $instance === 'lab' ? 'selected' : '' ?>><?= e(t('proxy.instance_lab')) ?></option>
          <option value="public" <?= $instance === 'public' ? 'selected' : '' ?>><?= e(t('proxy.instance_public')) ?></option>
        </select>
      </form>
      <a class="flows-btn ghost" href="proxy.php?instance=<?= e($instance) ?>"><?= e(t('flows.back_proxy')) ?></a>
      <a class="flows-btn ghost" href="<?= e($flowsUrl) ?>"><?= e(t('flows.refresh')) ?></a>
    </div>
  </div>

  <?php if ($flashMsg !== ''): ?>
    <div class="flows-flash <?= e($flashType) ?>"><?= e($flashMsg) ?></div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="flows-notice error"><?= e($error) ?></div>
  <?php endif; ?>
  <?php if ($apiError !== ''): ?>
    <div class="flows-notice error"><?= e($apiError) ?></div>
  <?php endif; ?>

  <?php if ($tab === 'rules'): ?>
    <section class="flows-card">
      <div class="flows-card-head">
        <div>
          <h2><?= e(t('flows.rules')) ?></h2>
          <p class="muted small"><?= e(t('flows.rules_count')) ?>: <?= count($rules) ?> · <?= e(t('flows.mock_hint')) ?></p>
        </div>
        <a class="flows-btn ghost" href="<?= e($flowsUrl) ?>"><?= e(t('flows.back_flows')) ?></a>
      </div>

      <?php if ($rules === []): ?>
        <div class="flows-empty"><?= e(t('flows.no_rules')) ?></div>
      <?php else: ?>
        <div class="flows-table-wrap">
          <table class="flows-table">
            <thead>
              <tr>
                <th><?= e(t('flows.kind')) ?? e(t('flows.mock')) ?></th>
                <th><?= e(t('flows.method')) ?></th>
                <th><?= e(t('flows.target')) ?></th>
                <th><?= e(t('flows.status')) ?></th>
                <th><?= e(t('flows.time')) ?></th>
                <th><?= e(t('flows.actions')) ?></th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($rules as $rule): ?>
              <?php $kind = (string) ($rule['kind'] ?? 'mock'); ?>
              <tr>
                <td>
                  <span class="flows-rule-kind <?= $kind === 'block' ? 'block' : 'mock' ?>">
                    <?= $kind === 'block' ? e(t('flows.rule_kind_block')) : e(t('flows.rule_kind_mock')) ?>
                  </span>
                </td>
                <td><span class="flows-method <?= flows_method_class((string) ($rule['method'] ?? 'GET')) ?>"><?= e((string) ($rule['method'] ?? 'GET')) ?></span></td>
                <td>
                  <span class="flows-target-text">
                    <strong><?= e((string) ($rule['host'] ?? '')) ?></strong>
                    <code><?= e((string) ($rule['path'] ?? '/')) ?></code>
                  </span>
                </td>
                <td><span class="flows-status <?= flows_status_class((int) ($rule['status'] ?? 200)) ?>"><?= (int) ($rule['status'] ?? 200) ?></span></td>
                <td class="flows-tiny"><?= e(flows_time((string) ($rule['created_at'] ?? ''))) ?></td>
                <td class="flows-row-actions">
                  <?php if (!empty($rule['source_flow_id'])): ?>
                    <a class="flows-btn tiny ghost" href="flows.php?<?= e(http_build_query([
                        'instance' => $instance, 'tab' => 'flow', 'id' => (string) $rule['source_flow_id'],
                    ])) ?>"><?= e(t('flows.rule_source')) ?></a>
                  <?php endif; ?>
                  <form method="post" action="flows.php" class="flows-inline"
                        data-confirm="<?= e(t('flows.delete_confirm')) ?>">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="rule_delete">
                    <input type="hidden" name="id" value="<?= e((string) ($rule['id'] ?? '')) ?>">
                    <input type="hidden" name="instance" value="<?= e($instance) ?>">
                    <button type="submit" class="flows-btn tiny danger"><?= e(t('flows.delete_rule')) ?></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="flows-rule-detail">
          <?php foreach (array_slice($rules, 0, 20) as $rule): ?>
            <details class="flows-rule-card">
              <summary><?= e((string) ($rule['method'] ?? 'GET')) ?> <?= e((string) ($rule['host'] ?? '')) ?><code><?= e((string) ($rule['path'] ?? '/')) ?></code></summary>
              <div class="flows-rule-grid">
                <div><span class="muted tiny"><?= e(t('flows.mock_status')) ?></span><div><?= (int) ($rule['status'] ?? 200) ?></div></div>
                <div><span class="muted tiny"><?= e(t('flows.kind')) ?? e(t('flows.mock')) ?></span><div><?= e((string) ($rule['kind'] ?? 'mock')) ?></div></div>
                <div><span class="muted tiny"><?= e(t('flows.size')) ?></span><div><?= (($rule['body'] ?? '') !== '') ? e((string) $rule['body']) : e(t('flows.rule_none')) ?></div></div>
              </div>
              <details class="flows-inner-details">
                <summary><?= e(t('flows.headers')) ?></summary>
                <?= flows_headers(is_array($rule['headers'] ?? null) ? $rule['headers'] : []) ?>
              </details>
            </details>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  <?php elseif ($tab === 'flow' && $flow !== null): ?>
    <?php
    $flowId = (string) ($flow['id'] ?? '');
    $flowMethod = strtoupper((string) ($flow['method'] ?? 'GET'));
    $flowHost = (string) ($flow['host'] ?? '');
    $flowPath = (string) ($flow['path'] ?? '/');
    $flowUrl = (string) ($flow['url'] ?? ($flowHost . $flowPath));
    $flowStatus = (int) ($flow['status'] ?? 0);
    $replayFrom = (string) ($flow['replayed_from'] ?? '');
    ?>
    <section class="flows-card flows-detail">
      <div class="flows-detail-head">
        <div>
          <a class="flows-btn tiny ghost" href="<?= e($flowsUrl) ?>">← <?= e(t('flows.back_flows')) ?></a>
          <h1><span class="flows-method <?= flows_method_class($flowMethod) ?>"><?= e($flowMethod) ?></span> <code><?= e($flowPath) ?></code></h1>
          <div class="flows-meta-line">
            <span class="flows-pill <?= flows_status_class($flowStatus) ?>"><?= $flowStatus ?></span>
            <span class="flows-tiny"><?= e(flows_time((string) ($flow['started_at'] ?? ''))) ?></span>
            <span class="flows-tiny"><?= e(t('flows.detail_id')) ?>: <code><?= e($flowId) ?></code></span>
            <?php if ($replayFrom !== ''): ?>
              <span class="flows-tiny"><?= e(t('flows.replayed_from')) ?>: <a href="flows.php?<?= e(http_build_query(['instance' => $instance, 'tab' => 'flow', 'id' => $replayFrom])) ?>"><code><?= e($replayFrom) ?></code></a></span>
            <?php endif; ?>
          </div>
        </div>
        <div class="flows-row-actions">
          <button type="button" class="flows-btn"
                  data-action="replay" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.replay')) ?></button>
          <button type="button" class="flows-btn"
                  data-action="mock" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.mock')) ?></button>
          <button type="button" class="flows-btn danger"
                  data-action="block" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.block')) ?></button>
        </div>
      </div>

      <div class="flows-meta-grid">
        <div><span class="muted tiny"><?= e(t('flows.target')) ?></span><div><code title="<?= e($flowUrl) ?>"><?= e($flowUrl) ?></code></div></div>
        <div><span class="muted tiny"><?= e(t('flows.client')) ?></span><div><?= e((string) ($flow['client'] ?? '—')) ?></div></div>
        <div><span class="muted tiny"><?= e(t('flows.route')) ?></span><div><?= e((string) ($flow['route_id'] ?? '—')) ?></div></div>
        <div><span class="muted tiny"><?= e(t('flows.cache')) ?></span><div><?= !empty($flow['cache_hit']) ? e(t('flows.cache_hit')) : e(t('flows.cache_miss')) ?></div></div>
        <div><span class="muted tiny"><?= e(t('flows.latency')) ?></span><div><?= (int) ($flow['latency_ms'] ?? 0) ?> ms</div></div>
        <div><span class="muted tiny"><?= e(t('flows.size')) ?></span><div><?= flows_bytes((int) ($flow['bytes'] ?? 0)) ?></div></div>
        <div><span class="muted tiny"><?= e(t('flows.time')) ?></span><div><?= e(flows_time((string) ($flow['started_at'] ?? ''))) ?></div></div>
        <div><span class="muted tiny"><?= e(t('flows.route')) ?></span><div><?= e((string) ($flow['host'] ?? '—')) ?></div></div>
      </div>

      <?php if (!empty($flow['error'])): ?>
        <div class="flows-notice error"><?= e((string) $flow['error']) ?></div>
      <?php endif; ?>

      <div class="flows-detail-grid">
        <section class="flows-pane">
          <div class="flows-pane-head">
            <h2><?= e(t('flows.request')) ?></h2>
            <div class="flows-pane-tools">
              <button type="button" class="flows-btn tiny" data-copy-target="flows-body-request"><?= e(t('flows.copy')) ?></button>
              <button type="button" class="flows-btn tiny" data-pretty-target="flows-body-request"><?= e(t('flows.pretty')) ?></button>
            </div>
          </div>
          <h3><?= e(t('flows.request_headers')) ?></h3>
          <?= flows_headers(is_array($flow['request_headers'] ?? null) ? $flow['request_headers'] : []) ?>
          <h3><?= e(t('flows.request_body')) ?></h3>
          <?= flows_flow_body($flow, 'request') ?>
        </section>

        <section class="flows-pane">
          <div class="flows-pane-head">
            <h2><?= e(t('flows.response')) ?></h2>
            <div class="flows-pane-tools">
              <button type="button" class="flows-btn tiny" data-copy-target="flows-body-response"><?= e(t('flows.copy')) ?></button>
              <button type="button" class="flows-btn tiny" data-pretty-target="flows-body-response"><?= e(t('flows.pretty')) ?></button>
            </div>
          </div>
          <h3><?= e(t('flows.response_headers')) ?></h3>
          <?= flows_headers(is_array($flow['response_headers'] ?? null) ? $flow['response_headers'] : []) ?>
          <h3><?= e(t('flows.response_body')) ?></h3>
          <?= flows_flow_body($flow, 'response') ?>
          <?php if (!empty($flow['request_body_truncated']) || !empty($flow['response_body_truncated'])): ?>
            <p class="muted tiny"><?= e(t('flows.truncated_note')) ?></p>
          <?php endif; ?>
        </section>
      </div>

      <div class="flows-actions-card">
        <div>
          <h2><?= e(t('flows.actions')) ?></h2>
          <p class="muted small"><?= e(t('flows.action_replay')) ?> <?= e(t('flows.action_mock')) ?> <?= e(t('flows.action_block')) ?></p>
          <p class="muted tiny"><?= e(t('flows.mock_hint')) ?></p>
        </div>
        <div class="flows-row-actions">
          <button type="button" class="flows-btn"
                  data-action="replay" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.replay')) ?></button>
          <button type="button" class="flows-btn"
                  data-action="mock" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.mock')) ?></button>
          <button type="button" class="flows-btn danger"
                  data-action="block" data-id="<?= e($flowId) ?>"
                  data-method="<?= e($flowMethod) ?>" data-host="<?= e($flowHost) ?>"
                  data-path="<?= e($flowPath) ?>" data-url="<?= e($flowUrl) ?>"><?= e(t('flows.block')) ?></button>
          <form method="post" action="flows.php" class="flows-inline"
                data-confirm="<?= e(t('flows.delete_flow_confirm')) ?>">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="flow_delete">
            <input type="hidden" name="id" value="<?= e($flowId) ?>">
            <button type="submit" class="flows-btn danger"><?= e(t('flows.delete_flow')) ?></button>
          </form>
        </div>
      </div>
    </section>
  <?php else: ?>
    <section class="flows-card">
      <div class="flows-card-head">
        <div>
          <h2><?= e(t('flows.flows')) ?></h2>
          <p class="muted small"><?= e(t('flows.refresh_hint')) ?> · <?= e(t('flows.flows_count')) ?>: <?= count($flows) ?></p>
        </div>
        <form method="get" action="flows.php" class="flows-filters">
          <input type="hidden" name="instance" value="<?= e($instance) ?>">
          <input type="hidden" name="tab" value="flows">
          <div class="flows-filter-row">
            <label><?= e(t('flows.method')) ?>
              <select name="method">
                <option value=""><?= e(t('flows.all')) ?></option>
                <?php foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method): ?>
                  <option value="<?= e($method) ?>" <?= $methodFilter === $method ? 'selected' : '' ?>><?= e($method) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><?= e(t('flows.status')) ?>
              <select name="status">
                <option value="0"><?= e(t('flows.all_status')) ?></option>
                <?php foreach ([200, 201, 301, 302, 400, 401, 403, 404, 422, 500, 502, 503] as $status): ?>
                  <option value="<?= (int) $status ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= (int) $status ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><?= e(t('flows.query')) ?>
              <input type="search" name="q" value="<?= e($queryFilter) ?>" placeholder="<?= e(t('flows.query')) ?>">
            </label>
            <label><?= e(t('flows.limit')) ?>
              <select name="limit">
                <?php foreach ([10, 25, 50, 100] as $candidate): ?>
                  <option value="<?= (int) $candidate ?>" <?= $limit === $candidate ? 'selected' : '' ?>><?= (int) $candidate ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <button type="submit" class="flows-btn tiny"><?= e(t('flows.apply')) ?></button>
            <?php if ($hasFilters): ?>
              <a class="flows-btn tiny ghost" href="<?= e($flowsUrl) ?>"><?= e(t('flows.clear_filters')) ?></a>
            <?php endif; ?>
          </div>
        </form>
        <form method="post" action="flows.php" class="flows-inline"
              data-confirm="<?= e(t('flows.delete_all_confirm')) ?>">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="action" value="flow_bulk_delete">
          <input type="hidden" name="all" value="1">
          <button type="submit" class="flows-btn tiny danger"><?= e(t('flows.delete_all')) ?></button>
        </form>
      </div>

      <?php if ($flows === []): ?>
        <div class="flows-empty">
          <?= e(t('flows.no_flows')) ?>
          <?php if ($apiError === ''): ?>
            <br><a class="flows-btn tiny ghost" href="proxy.php?instance=<?= e($instance) ?>"><?= e(t('proxy.test')) ?></a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="flows-table-wrap">
          <table class="flows-table flows-table-main">
            <thead>
              <tr>
                <th><?= e(t('flows.time')) ?></th>
                <th><?= e(t('flows.method')) ?></th>
                <th><?= e(t('flows.target')) ?></th>
                <th><?= e(t('flows.status')) ?></th>
                <th><?= e(t('flows.bytes')) ?></th>
                <th><?= e(t('flows.latency')) ?></th>
                <th><?= e(t('flows.cache')) ?></th>
                <th><?= e(t('flows.actions')) ?></th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($flows as $flowItem): ?>
              <?php
              $itemMethod = strtoupper((string) ($flowItem['method'] ?? 'GET'));
              $itemHost = (string) ($flowItem['host'] ?? '');
              $itemPath = (string) ($flowItem['path'] ?? '/');
              $itemUrl = (string) ($flowItem['url'] ?? ($itemHost . $itemPath));
              $itemStatus = (int) ($flowItem['status'] ?? 0);
              $itemId = (string) ($flowItem['id'] ?? '');
              ?>
              <tr data-flow-id="<?= e($itemId) ?>"
                  data-method="<?= e($itemMethod) ?>"
                  data-host="<?= e($itemHost) ?>"
                  data-path="<?= e($itemPath) ?>"
                  data-url="<?= e($itemUrl) ?>"
                  data-status="<?= $itemStatus ?>">
                <td class="flows-tiny">
                  <?= e(flows_time((string) ($flowItem['started_at'] ?? ''))) ?>
                  <?php if (!empty($flowItem['replayed_from'])): ?>
                    <div class="flows-badge"><?= e(t('flows.replay')) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="flows-method <?= flows_method_class($itemMethod) ?>"><?= e($itemMethod) ?></span></td>
                <td>
                  <span class="flows-target-text">
                    <strong><?= e($itemHost) ?></strong>
                    <code><?= e($itemPath) ?></code>
                  </span>
                </td>
                <td><span class="flows-status <?= flows_status_class($itemStatus) ?>"><?= $itemStatus ?></span></td>
                <td><?= e(flows_bytes((int) ($flowItem['bytes'] ?? 0))) ?></td>
                <td><?= (int) ($flowItem['latency_ms'] ?? 0) ?> ms</td>
                <td><span class="flows-cache <?= !empty($flowItem['cache_hit']) ? 'hit' : 'miss' ?>"><?= !empty($flowItem['cache_hit']) ? e(t('flows.cache_hit')) : e(t('flows.cache_miss')) ?></span></td>
                <td class="flows-row-actions">
                  <a class="flows-btn tiny" href="flows.php?<?= e(http_build_query(['instance' => $instance, 'tab' => 'flow', 'id' => $itemId])) ?>"><?= e(t('flows.detail')) ?></a>
                  <button type="button" class="flows-btn tiny"
                          data-action="replay" data-id="<?= e($itemId) ?>"
                          data-method="<?= e($itemMethod) ?>" data-host="<?= e($itemHost) ?>"
                          data-path="<?= e($itemPath) ?>" data-url="<?= e($itemUrl) ?>"><?= e(t('flows.replay')) ?></button>
                  <button type="button" class="flows-btn tiny"
                          data-action="mock" data-id="<?= e($itemId) ?>"
                          data-method="<?= e($itemMethod) ?>" data-host="<?= e($itemHost) ?>"
                          data-path="<?= e($itemPath) ?>" data-url="<?= e($itemUrl) ?>"><?= e(t('flows.mock')) ?></button>
                  <button type="button" class="flows-btn tiny danger"
                          data-action="block" data-id="<?= e($itemId) ?>"
                          data-method="<?= e($itemMethod) ?>" data-host="<?= e($itemHost) ?>"
                          data-path="<?= e($itemPath) ?>" data-url="<?= e($itemUrl) ?>"><?= e(t('flows.block')) ?></button>
                  <form method="post" action="flows.php" class="flows-inline"
                        data-confirm="<?= e(t('flows.delete_flow_confirm')) ?>">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="flow_delete">
                    <input type="hidden" name="id" value="<?= e($itemId) ?>">
                    <button type="submit" class="flows-btn tiny danger"><?= e(t('flows.delete_flow')) ?></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>

<dialog id="flows-dialog" class="flows-dialog">
  <form method="post" action="flows.php" class="flows-dialog-form">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <input type="hidden" name="action" value="flow_action">
    <input type="hidden" name="instance" value="<?= e($instance) ?>">
    <input type="hidden" name="id" id="flows-dialog-id" value="">
    <input type="hidden" name="do" id="flows-dialog-do" value="replay">
    <input type="hidden" name="method" id="flows-dialog-method" value="GET">
    <input type="hidden" name="host" id="flows-dialog-host" value="">
    <input type="hidden" name="path" id="flows-dialog-path" value="/">
    <input type="hidden" name="url" id="flows-dialog-url" value="">
    <div class="flows-dialog-head">
      <div>
        <h2 id="flows-dialog-title"><?= e(t('flows.replay')) ?></h2>
        <p class="muted tiny" id="flows-dialog-subtitle"></p>
      </div>
      <button type="button" class="flows-icon-btn" data-dialog-close aria-label="Close">×</button>
    </div>
    <div id="flows-dialog-body" class="flows-dialog-body"></div>
    <div class="flows-dialog-actions">
      <button type="button" class="flows-btn ghost" data-dialog-close><?= e(t('flows.cancel')) ?></button>
      <button type="submit" class="flows-btn" id="flows-dialog-submit"><?= e(t('flows.replay')) ?></button>
    </div>
  </form>
</dialog>

<script>
(function () {
  var dialog = document.getElementById('flows-dialog');
  if (!dialog) return;
  var title = document.getElementById('flows-dialog-title');
  var subtitle = document.getElementById('flows-dialog-subtitle');
  var body = document.getElementById('flows-dialog-body');
  var submit = document.getElementById('flows-dialog-submit');
  var doInput = document.getElementById('flows-dialog-do');
  var confirmBox = null;

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function confirmMarkup(required) {
    return '<label class="flows-check"><input type="checkbox" id="flows-dialog-confirm" name="confirm" value="1"' + (required ? ' required' : '') + '>'
      + '<span>' + esc(required ? "<?= e(t('flows.confirm_replay')) ?> (wajib)" : "<?= e(t('flows.confirm_replay')) ?>") + '</span></label>'
      + '<p class="muted tiny">' + esc("<?= e(t('flows.confirm_replay_body')) ?>") + '</p>';
  }

  function open(action, id, method, host, path, url) {
    doInput.value = action;
    document.getElementById('flows-dialog-id').value = id;
    document.getElementById('flows-dialog-method').value = method;
    document.getElementById('flows-dialog-host').value = host;
    document.getElementById('flows-dialog-path').value = path;
    document.getElementById('flows-dialog-url').value = url;
    submit.disabled = false;
    submit.textContent = action === 'mock' ? "<?= e(t('flows.mock')) ?>" : action === 'block' ? "<?= e(t('flows.block')) ?>" : "<?= e(t('flows.replay')) ?>";
    if (action === 'replay') {
      title.textContent = "<?= e(t('flows.replay')) ?>";
      subtitle.textContent = method + ' ' + (host || '') + (path || '/');
      body.innerHTML = '<div class="flows-dialog-note">' + esc("<?= e(t('flows.action_replay')) ?>") + '</div>'
        + '<code class="flows-code-inline">' + esc((host || '') + (path || '/')) + '</code>'
        + confirmMarkup(method !== 'GET' && method !== 'HEAD');
    } else if (action === 'mock') {
      title.textContent = "<?= e(t('flows.mock')) ?>";
      subtitle.textContent = method + ' ' + (host || '') + (path || '/');
      body.innerHTML = '<div class="flows-dialog-note">' + esc("<?= e(t('flows.action_mock')) ?>") + '</div>'
        + '<label class="flows-field"><span>' + esc("<?= e(t('flows.mock_status')) ?>") + '</span>'
        + '<input type="number" name="status" value="201" min="100" max="599"></label>'
        + '<label class="flows-field"><span>' + esc("<?= e(t('flows.mock_headers')) ?>") + '</span>'
        + '<textarea name="headers" rows="4" placeholder="Content-Type: text/plain"></textarea></label>'
        + '<label class="flows-field"><span>' + esc("<?= e(t('flows.mock_body')) ?>") + '</span>'
        + '<textarea name="body" rows="6"></textarea></label>'
        + '<p class="muted tiny">' + esc("<?= e(t('flows.mock_hint')) ?>") + '</p>'
        + confirmMarkup(true);
    } else {
      title.textContent = "<?= e(t('flows.block')) ?>";
      subtitle.textContent = method + ' ' + (host || '') + (path || '/');
      body.innerHTML = '<div class="flows-dialog-warning">' + esc("<?= e(t('flows.action_block')) ?>") + '</div>'
        + '<p class="muted tiny">' + esc("<?= e(t('flows.block_hint')) ?>") + '</p>'
        + confirmMarkup(true);
    }
    dialog.showModal();
  }

  document.addEventListener('click', function (event) {
    var trigger = event.target.closest('[data-action]');
    if (!trigger) return;
    open(
      trigger.getAttribute('data-action'),
      trigger.getAttribute('data-id') || '',
      trigger.getAttribute('data-method') || 'GET',
      trigger.getAttribute('data-host') || '',
      trigger.getAttribute('data-path') || '/',
      trigger.getAttribute('data-url') || ''
    );
  });

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-dialog-close]')) {
      dialog.close();
      return;
    }
    if (event.target === dialog) {
      dialog.close();
    }
  });

  dialog.addEventListener('submit', function () {
    var box = document.getElementById('flows-dialog-confirm');
    if (box) {
      doInput.form.querySelector('[name="confirm"]').value = box.checked ? '1' : '0';
    }
  });

  var copyButton = null;
  document.addEventListener('click', function (event) {
    var copy = event.target.closest('[data-copy-target]');
    if (!copy) return;
    var source = document.getElementById(copy.getAttribute('data-copy-target'));
    if (!source) return;
    navigator.clipboard.writeText(source.textContent || '').then(function () {
      var note = copy.parentElement.querySelector('[data-copy-note]');
      if (note) { note.hidden = false; }
      var old = copy.textContent;
      copy.textContent = "<?= e(t('flows.copied')) ?>";
      setTimeout(function () { copy.textContent = old; if (note) note.hidden = true; }, 1800);
    }).catch(function () {
      copy.textContent = "<?= e(t('flows.copy_failed')) ?>";
    });
  });

  document.addEventListener('click', function (event) {
    var pretty = event.target.closest('[data-pretty-target]');
    if (!pretty) return;
    var source = document.getElementById(pretty.getAttribute('data-pretty-target'));
    if (!source) return;
    try {
      var parsed = JSON.parse(source.textContent);
      source.textContent = JSON.stringify(parsed, null, 2);
      pretty.textContent = "<?= e(t('flows.raw')) ?>";
      pretty.onclick = function () {
        source.textContent = JSON.stringify(parsed);
        pretty.textContent = "<?= e(t('flows.pretty')) ?>";
        pretty.onclick = null;
      };
    } catch (err) {
      pretty.textContent = "<?= e(t('flows.raw')) ?>";
    }
  });
})();
</script>
<?php layout_footer(); ?>