<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shares.php';

function report_owner_id(array $report): string
{
    return (string) ($report['owner_id'] ?? '');
}

function report_owner_for_payload(array $payload): array
{
    $ownerId = (string) ($payload['owner_id'] ?? '');
    $owner = $ownerId !== '' ? users_store()->find($ownerId) : null;
    if ($owner === null) {
        foreach (users_store()->all() as $candidate) {
            if (($candidate['username'] ?? '') === 'admin') {
                $owner = $candidate;
                break;
            }
        }
    }
    if ($owner !== null) {
        $ownerId = (string) ($owner['id'] ?? '');
    } else {
        $ownerId = '';
    }
    return ['owner_id' => $ownerId, 'owner' => $owner];
}

function report_can_manage(array $report, array $user): bool
{
    if (is_admin($user)) {
        return true;
    }
    $owner = report_owner_id($report);
    return $owner !== '' && hash_equals($owner, (string) ($user['id'] ?? ''));
}

function report_share_can_manage(string $shareId, array $user): bool
{
    $share = shares_store()->find($shareId);
    if ($share === null) {
        return false;
    }
    $report = reports_store()->find((string) ($share['report_id'] ?? ''));
    return $report !== null && report_can_manage($report, $user);
}