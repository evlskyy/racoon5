<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function api_can_view_all(array $user): bool
{
    return is_admin($user);
}

function api_payloads_for_user(array $user, array $payloads): array
{
    if (api_can_view_all($user)) {
        return array_values($payloads);
    }
    $uid = (string) ($user['id'] ?? '');
    $out = [];
    foreach ($payloads as $payload) {
        if ((string) ($payload['owner_id'] ?? '') === $uid) {
            $out[] = $payload;
        }
    }
    return $out;
}

function api_reports_for_user(array $user, array $reports): array
{
    if (api_can_view_all($user)) {
        return array_values($reports);
    }
    $uid = (string) ($user['id'] ?? '');
    $out = [];
    foreach ($reports as $report) {
        if ((string) ($report['owner_id'] ?? '') === $uid) {
            $out[] = $report;
        }
    }
    return $out;
}