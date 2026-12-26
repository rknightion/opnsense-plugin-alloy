#!/usr/local/bin/php
<?php

// SPDX-License-Identifier: BSD-2-Clause

use OPNsense\Alloy\Candidates;

ini_set('display_errors', '0');
require_once '/usr/local/etc/inc/config.inc';

try {
    if (($argv[1] ?? '') === 'validate') {
        echo Candidates::consume($argv[2] ?? ''), "\n";
        exit(0);
    }
} catch (Throwable) {
    // No raw exception text or validator diagnostics on the configd channel.
}
echo "unavailable\n";
exit(1);
