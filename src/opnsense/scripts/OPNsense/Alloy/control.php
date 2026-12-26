#!/usr/local/bin/php
<?php

// SPDX-License-Identifier: BSD-2-Clause

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Runtime;

ini_set('display_errors', '0');

try {
    $action = $argv[1] ?? '';
    $id = $argv[2] ?? '';
    // These paths only need the MVC autoloader. Certificate-backed validation
    // reads Core\Config on demand. Keep legacy bindings for model writes and hooks.
    if (in_array($action, ['status', 'enqueue', 'validate', 'stop', 'wait-retain', 'wait-reconcile'], true)) {
        require_once '/usr/local/opnsense/mvc/script/load_phalcon.php';
    } else {
        require_once '/usr/local/etc/inc/config.inc';
    }
    if ($action === 'validate') {
        echo Candidates::consume($id), "\n";
        exit(0);
    }
    $result = Runtime::control($action, $id);
    echo $result, "\n";
    exit(in_array($result, ['queued', 'succeeded', 'running'], true) ? 0 : 1);
} catch (Throwable) {
    // No raw exception text or validator diagnostics on the configd channel.
    echo "unavailable\n";
    exit(1);
}
