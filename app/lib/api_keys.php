<?php
declare(strict_types=1);

// API keys. Only the SHA-256 hash is stored; the plaintext token is returned once.

function api_keys_store(): Store
{
    return new Store('api_keys');
}

function api_key_create(string $userId, string $name): array
{
    $name = trim($name);
    if ($name === '') {
        $name = 'unnamed';
    }
    $token = bin2hex(random_bytes(32));
    $row = [
        'user_id' => $userId,
        'name' => mb_substr($name, 0, 100),
        'token_hash' => hash('sha256', $token),
        'created_at' => date('c'),
        'last_used_at' => '',
        'expires_at' => '',
    ];
    $store = api_keys_store();
    $row = $store->add($row);
    $row['token'] = $token;
    return $row;
}

function api_keys_for_user(string $userId): array
{
    $out = [];
    foreach (api_keys_store()->all() as $row) {
        if (($row['user_id'] ?? '') === $userId) {
            $out[] = $row;
        }
    }
    usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    return $out;
}

function api_key_find_by_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $hash = hash('sha256', $token);
    foreach (api_keys_store()->all() as $row) {
        if (!hash_equals((string) ($row['token_hash'] ?? ''), $hash)) {
            continue;
        }
        if (($row['expires_at'] ?? '') !== '' && strtotime((string) $row['expires_at']) !== false && strtotime((string) $row['expires_at']) < time()) {
            return null;
        }
        api_keys_store()->update((string) ($row['id'] ?? ''), ['last_used_at' => date('c')]);
        return $row;
    }
    return null;
}

function api_key_delete(string $keyId, string $userId): bool
{
    $row = api_keys_store()->find($keyId);
    if ($row === null || ($row['user_id'] ?? '') !== $userId) {
        return false;
    }
    return api_keys_store()->delete($keyId);
}