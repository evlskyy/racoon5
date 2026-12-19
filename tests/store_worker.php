<?php
declare(strict_types=1);

// Worker untuk tes konkurensi Store: menulis 5 baris ke satu file JSON.
$id = (string) ($argv[1] ?? 'worker');
define('DATA_DIR', getenv('DATA_DIR') ?: sys_get_temp_dir());
require_once dirname(__DIR__) . '/app/lib/store.php';

$store = new Store('concurrent');
for ($i = 0; $i < 5; $i++) {
    $store->add(['id' => $id . '-' . $i, 'worker' => $id, 'value' => $i]);
}
echo "ok\n";