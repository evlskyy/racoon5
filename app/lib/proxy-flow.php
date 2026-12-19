<?php
declare(strict_types=1);

require_once __DIR__ . '/proxy.php';

/**
 * Client for the lab proxy's /__sky/flows API.
 *
 * The lab proxy requires Basic auth and keeps the flow SQLite store outside
 * the docroot. The public instance has no auth/flow store, so the UI shows a
 * read-only notice instead of calling the API.
 */

function proxy_flow_api_enabled(array $config): bool
{
    $auth = proxy_auth($config);
    return (string) ($auth['username'] ?? '') !== ''
        && (string) ($auth['password'] ?? '') !== '';
}

/**
 * @return array{ok:bool,status:int,data:?array,error:string}
 */
function proxy_flow_call(
    array $config,
    string $method,
    string $path,
    ?array $payload = null,
    int $timeout = 8
): array {
    $port = proxy_listen_port($config);
    if ($port <= 0) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'proxy port invalid'];
    }

    $headers = ['Accept: application/json'];
    $body = null;
    if ($payload !== null) {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'tidak bisa mengencode JSON'];
        }
        $headers[] = 'Content-Type: application/json';
    }

    $result = proxy_curl(
        'http://127.0.0.1:' . $port . $path,
        $method,
        $headers,
        $body,
        proxy_auth($config),
        $port,
        $timeout
    );

    if ($result['http_code'] === 0) {
        return ['ok' => false, 'status' => 0, 'data' => null,
                'error' => $result['error'] !== '' ? $result['error'] : 'proxy tidak merespons'];
    }
    if ($result['http_code'] === 401) {
        return ['ok' => false, 'status' => 401, 'data' => null, 'error' => 'autentikasi proxy diperlukan'];
    }
    if ($result['http_code'] === 404) {
        return ['ok' => false, 'status' => 404, 'data' => null, 'error' => 'flow API tidak aktif'];
    }
    if ($result['http_code'] >= 400) {
        $message = trim((string) $result['body']);
        if ($message !== '' && strlen($message) <= 500) {
            return ['ok' => false, 'status' => $result['http_code'], 'data' => null, 'error' => $message];
        }
        return ['ok' => false, 'status' => $result['http_code'], 'data' => null,
                'error' => 'HTTP ' . $result['http_code']];
    }

    $data = json_decode((string) $result['body'], true);
    if (!is_array($data)) {
        return ['ok' => false, 'status' => $result['http_code'], 'data' => null,
                'error' => 'respons flow API bukan JSON'];
    }

    return ['ok' => true, 'status' => $result['http_code'], 'data' => $data, 'error' => ''];
}

/** @return array{ok:bool,flows:array,error:string} */
function proxy_flow_list(
    array $config,
    int $limit = 50,
    string $method = '',
    int $status = 0,
    string $query = ''
): array {
    $params = ['limit' => $limit];
    if ($method !== '') {
        $params['method'] = $method;
    }
    if ($status > 0) {
        $params['status'] = $status;
    }
    if ($query !== '') {
        $params['q'] = $query;
    }
    $path = '/__sky/flows?' . http_build_query($params);
    $result = proxy_flow_call($config, 'GET', $path);
    if (!$result['ok']) {
        return ['ok' => false, 'flows' => [], 'error' => $result['error']];
    }
    $flows = $result['data']['flows'] ?? [];
    return ['ok' => true, 'flows' => is_array($flows) ? $flows : [], 'error' => ''];
}

/** @return array{ok:bool,flow:?array,error:string} */
function proxy_flow_get(array $config, string $id): array
{
    $result = proxy_flow_call($config, 'GET', '/__sky/flows/' . rawurlencode($id));
    if (!$result['ok']) {
        return ['ok' => false, 'flow' => null, 'error' => $result['error']];
    }
    $flow = $result['data']['flow'] ?? null;
    return ['ok' => true, 'flow' => is_array($flow) ? $flow : null, 'error' => ''];
}

/** @return array{ok:bool,data:?array,error:string} */
function proxy_flow_action(
    array $config,
    string $id,
    string $action,
    array $payload
): array {
    if (!in_array($action, ['replay', 'mock', 'block'], true)) {
        return ['ok' => false, 'data' => null, 'error' => 'aksi tidak valid'];
    }
    $path = '/__sky/flows/' . rawurlencode($id) . '/' . rawurlencode($action);
    return proxy_flow_call($config, 'POST', $path, $payload);
}

/** @return array{ok:bool,data:?array,error:string} */
function proxy_flow_delete(array $config, string $id): array
{
    if ($id === '') {
        return ['ok' => false, 'data' => null, 'error' => 'id alur kosong'];
    }
    return proxy_flow_call($config, 'DELETE', '/__sky/flows/' . rawurlencode($id));
}

/** @return array{ok:bool,data:?array,error:string} */
function proxy_flow_bulk_delete(array $config, array $ids, bool $all = false): array
{
    if ($all) {
        return proxy_flow_call($config, 'POST', '/__sky/flows/bulk-delete', ['all' => true]);
    }
    $ids = array_values(array_filter($ids, fn($v) => (string) $v !== ''));
    if ($ids === []) {
        return ['ok' => false, 'data' => null, 'error' => 'idak ada pilihan'];
    }
    return proxy_flow_call($config, 'POST', '/__sky/flows/bulk-delete', ['ids' => $ids]);
}

/** @return array{ok:bool,rules:array,error:string} */
function proxy_rules_list(array $config): array
{
    $result = proxy_flow_call($config, 'GET', '/__sky/rules');
    if (!$result['ok']) {
        return ['ok' => false, 'rules' => [], 'error' => $result['error']];
    }
    $rules = $result['data']['rules'] ?? [];
    return ['ok' => true, 'rules' => is_array($rules) ? $rules : [], 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function proxy_rule_delete(array $config, string $ruleId): array
{
    $result = proxy_flow_call($config, 'DELETE', '/__sky/rules/' . rawurlencode($ruleId));
    if (!$result['ok']) {
        return ['ok' => false, 'error' => $result['error']];
    }
    return ['ok' => true, 'error' => ''];
}