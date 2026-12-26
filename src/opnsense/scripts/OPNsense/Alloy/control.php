#!/usr/local/bin/php
<?php

// SPDX-License-Identifier: BSD-2-Clause

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Runtime;

ini_set('display_errors', '0');
require_once '/usr/local/etc/inc/config.inc';

try {
    $action = $argv[1] ?? '';
    $id = $argv[2] ?? '';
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
