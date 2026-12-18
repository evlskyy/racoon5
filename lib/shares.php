<?php
declare(strict_types=1);

// Read-only public report shares.

function shares_store(): Store
{
    return new Store('shares');
}

function share_columns_allowed(): array
{
    // ezXSS v5 column names. Legacy clone names are mapped below.
    return [
        'uri', 'origin', 'ip', 'referer', 'payload', 'useragent',
        'cookies', 'dom', 'localstorage', 'sessionstorage',
        'csp', 'screenshot', 'created_at', 'extra',
    ];
}

function share_normalize_columns(array $columns): array
{
    $allowed = share_columns_allowed();
    $legacy = [
        'url' => 'uri',
        'ua'  => 'useragent',
        'ls'  => 'localstorage',
        'ss'  => 'sessionstorage',
    ];
    $out = [];
    foreach ($columns as $column) {
        $column = (string) $column;
        $column = $legacy[$column] ?? $column;
        if (in_array($column, $allowed, true) && !in_array($column, $out, true)) {
            $out[] = $column;
        }
    }
    return $out;
}

function share_create(string $reportId, array $columns, string $expiresAt, string $userId): ?array
{
    $columns = share_normalize_columns($columns);
    if ($reportId === '' || $columns === []) {
        return null;
    }
    if ($expiresAt !== '' && strtotime($expiresAt) === false) {
        return null;
    }

    $store = shares_store();
    for ($i = 0; $i < 10; $i++) {
        $slug = bin2hex(random_bytes(12));
        if ($store->find($slug) !== null) {
            continue;
        }
        $row = [
            'id' => $slug,
            'report_id' => $reportId,
            'columns' => $columns,
            'expires_at' => $expiresAt,
            'created_by' => $userId,
            'created_at' => date('c'),
        ];
        $store->add($row);
        return $row;
    }
    return null;
}

function share_find_active(string $slug): ?array
{
    $slug = preg_replace('/[^a-f0-9]/', '', $slug);
    if ($slug === '') {
        return null;
    }
    $share = shares_store()->find($slug);
    if ($share === null) {
        return null;
    }
    if (($share['expires_at'] ?? '') !== '' && strtotime((string) $share['expires_at']) !== false && strtotime((string) $share['expires_at']) < time()) {
        return null;
    }
    if ((new Store('reports'))->find((string) ($share['report_id'] ?? '')) === null) {
        return null;
    }
    return $share;
}

function shares_for_report(string $reportId): array
{
    $out = [];
    foreach (shares_store()->all() as $row) {
        if (($row['report_id'] ?? '') === $reportId) {
            $out[] = $row;
        }
    }
    usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    return $out;
}

function share_delete(string $shareId): bool
{
    return shares_store()->delete($shareId);
}