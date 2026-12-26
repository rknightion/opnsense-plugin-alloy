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
if (($argv[1] ?? '') === 'run') {
    $base = Candidates::PRIVATE_DIR;
    $active = Candidates::read("$base/active.json");
    $id = $active['generation'];
    Candidates::verify($id);
    $runtime = Candidates::read("$base/$id/runtime.json");
    $environment = Candidates::read("$base/$id/environment.json");
    Candidates::check(in_array($runtime['user'], ['root', 'alloy'], true));
    $dir = Candidates::PUBLIC_DIR . "/$id";
    Candidates::check(chdir($dir));
    pcntl_exec('/usr/sbin/daemon', [
        '-f', '-S', '-T', 'alloy', '-t', "os-alloy-$id",
        '-P', "$base/supervisor.pid", '-p', "$base/child.pid",
        '-u', $runtime['user'], '-R', (string)$runtime['delay'],
        Candidates::BINARY, 'run', ...$runtime['arguments'], "$dir/config.alloy",
    ], $environment);
}
if (($argv[1] ?? '') === 'state') {
    $dir = getenv('ALLOY_STATE');
    Candidates::check(is_dir($dir) && is_readable($dir) && is_writable($dir) && is_executable($dir));
    $entries = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        if ($entry->isLink() || !$entry->isReadable() || !$entry->isWritable()
            || ($entry->isDir() ? !$entry->isExecutable() : !$entry->isFile())) {
            exit(65);
        }
    }
    exit(0);
}
exit(70);
