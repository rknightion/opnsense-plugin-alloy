#!/usr/local/bin/php
<?php

// SPDX-License-Identifier: BSD-2-Clause

use OPNsense\Alloy\Candidates;

require_once '/usr/local/opnsense/mvc/app/library/OPNsense/Alloy/Candidates.php';

if (($argv[1] ?? '') === 'validate') {
    $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    Candidates::verify($input['id']);
    Candidates::check(chdir(Candidates::PUBLIC_DIR . '/' . $input['id']));
    foreach ($input['sources'] as $pattern) {
        $matches = glob($pattern);
        if (!$matches || array_filter($matches, fn($file) => !is_file($file) || !is_readable($file))) {
            exit(65);
        }
    }
    pcntl_exec(Candidates::BINARY, ['validate', ...$input['validate'], 'config.alloy'], $input['environment']);
}
exit(70);
