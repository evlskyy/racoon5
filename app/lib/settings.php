<?php
declare(strict_types=1);

// Tiny global settings store (currently one row: "global").

function settings_store(): Store
{
    return new Store('settings');
}

function racoon_setting(string $key, string $default = ''): string
{
    $row = settings_store()->find('global');
    if (!is_array($row)) {
        return $default;
    }
    $value = $row[$key] ?? $default;
    return is_scalar($value) ? (string) $value : $default;
}

function racoon_set_setting(string $key, string $value): void
{
    $store = settings_store();
    $data = [$key => $value, 'updated_at' => date('c')];
    if ($store->find('global') !== null) {
        $store->update('global', $data);
    } else {
        $store->add(['id' => 'global'] + $data);
    }
}

function racoon_killswitch_enabled(): bool
{
    return racoon_setting('killswitch', '0') === '1';
}

function racoon_set_killswitch(bool $enabled): void
{
    racoon_set_setting('killswitch', $enabled ? '1' : '0');
}