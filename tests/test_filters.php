<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/lib/filters.php';

$cases = [
    ['example.com', true],
    ['*.example.com', true],
    ['a.b-c.de', true],
    ['SUB.EXAMPLE.COM', true],
    ['exa*mple.com', false],
    ['-bad.com', false],
    ['bad-.com', false],
    ['*.bad-.com', false],
    ['*.*.com', false],
    ['../evil.com', false],
    ['', false],
];

$failed = 0;
foreach ($cases as [$domain, $expected]) {
    $got = racoon_valid_filter_domain($domain);
    if ($got !== $expected) {
        echo "FAIL ", var_export($domain, true),
            " expected ", var_export($expected, true),
            " got ", var_export($got, true), "\n";
        $failed++;
    }
}

echo $failed === 0 ? "ALL FILTER TESTS PASSED\n" : $failed . " FAILED\n";
exit($failed === 0 ? 0 : 1);