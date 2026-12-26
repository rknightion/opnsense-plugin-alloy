<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/tools/migrate.php';

$dir = sys_get_temp_dir() . '/alloy-guard-' . bin2hex(random_bytes(10));
mkdir($dir, 0700);
$receipt = "$dir/release.json";
file_put_contents($receipt, '{}');
try {
    $migration = new Migration($dir, new MigrationHost());
    $guard = $migration->acquireGuard();
    // A real exec crosses the same descriptor boundary as launching the service.
    $child = proc_open([PHP_BINARY, '-r', 'echo "ready\n"; fgets(STDIN);'],
        [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    insist(is_resource($child), 'child_launch_failed');
    try {
        insist(fgets($pipes[1]) === "ready\n", 'child_not_ready');
        $probe = fopen($receipt, 'r+');
        insist(!flock($probe, LOCK_EX | LOCK_NB, $blocked) && $blocked, 'concurrent_handover_allowed');
        fclose($guard);
        insist(flock($probe, LOCK_EX | LOCK_NB), 'service_inherited_handover_lock');
        insist(proc_get_status($child)['running'], 'child_exited_before_commit');
        fclose($probe);
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($child);
    }
} finally {
    unlink($receipt);
    rmdir($dir);
}
echo "Receipt blocked concurrent handover and became available with the child still running\n";
