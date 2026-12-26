<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

// Consume the NUL-separated tracked paths from just lint, including extensionless hooks.
$scripts = [];
while (($file = stream_get_line(STDIN, 0, "\0")) !== false) {
    if (str_ends_with($file, '.json')) {
        if (!json_validate(file_get_contents($file))) {
            throw new RuntimeException("$file: " . json_last_error_msg());
        }
    } elseif (str_ends_with($file, '.xml')) {
        if (simplexml_load_file($file, options: LIBXML_NONET) === false) {
            throw new RuntimeException("$file: invalid XML");
        }
    } elseif (str_ends_with($file, '.sh') || str_starts_with($file, 'src/etc/rc.')
        || preg_match('~^packaging/[^/]+/\+~', $file)
        || preg_match('~^#!\s*(?:/usr/bin/env\s+|/(?:usr/)?bin/)sh(?:\s|$)~', file_get_contents($file, length: 128))) {
        $scripts[] = $file;
    }
}
foreach ($scripts as $script) {
    $process = proc_open(['sh', '-n', "./$script"], [STDIN, STDOUT, STDERR], $pipes);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("$script: shell syntax check failed");
    }
}
if ($scripts) {
    $process = proc_open(['shellcheck', '-s', 'sh', '--', ...$scripts], [STDIN, STDOUT, STDERR], $pipes);
    exit(proc_close($process));
}
