<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/publish.php';

function checkArchiveMembers(string $directory, array $expected): void
{
    checkRepository(is_dir($directory) && !is_link($directory), "Expected a regular $directory directory");
    $actual = [];
    $entries = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        checkRepository(!$entry->isLink() && ($entry->isFile() || $entry->isDir()), "Unsupported file type in $directory");
        $actual[] = substr($entry->getPathname(), strlen($directory) + 1) . ($entry->isDir() ? '/' : '');
    }
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    checkRepository($actual === $expected, "Unexpected contents of $directory");
}

function archiveAssets(string $output, string $directory, array $members): void
{
    sort($members, SORT_STRING);
    // List every entry explicitly so a directory member cannot introduce other files.
    $tar = in_array(PHP_OS_FAMILY, ['Darwin', 'BSD'], true) ? 'gtar' : 'tar';
    repositoryRun(['/usr/bin/env', '-u', 'TAR_OPTIONS', '-u', 'GZIP', $tar, '--format=ustar',
        '--numeric-owner', '--owner=0', '--group=0', '--mode=u=rw,go=r,a+X', '--mtime=@0',
        '--hard-dereference', '--no-recursion', '--use-compress-program=gzip -n',
        '--create', '--file', $output, '--directory', $directory, '--', ...$members]);
}

function writeReleaseAssets(array $inputs): void
{
    $approved = getenv('MANIFEST_SHA256') ?: '';
    checkRepository(preg_match('/^[0-9a-f]{64}$/D', $approved) === 1, 'Supply the approved MANIFEST_SHA256');
    $report = candidate($inputs, $approved);
    $packages = [];
    $track = $report['track']['path'];
    [$family] = explode('/', $track);
    $repo = "www/$track";
    $www = ['www/', "www/$family/", "$repo/", "$repo/All/", "$repo/meta", "$repo/meta.conf"];
    foreach (INDEX_ARCHIVES as $archive) {
        $www[] = "$repo/$archive";
    }
    foreach ($report['packages'] as $name => $version) {
        $file = "$name-$version.pkg";
        $packages[] = $file;
        $www[] = "$repo/All/$file";
    }
    $trust = ['bootstrap/', 'bootstrap/trusted/', 'bootstrap/Alloy.conf', 'bootstrap/trusted/Alloy'];
    $revoked = 'bootstrap/revoked/';
    $revokedPath = 'signed/' . rtrim($revoked, '/');
    // Actions artifact transfer can omit empty directories.
    $recreateRevoked = !file_exists($revokedPath) && !is_link($revokedPath);
    checkArchiveMembers('signed', $recreateRevoked ? [...$trust, ...$www] : [...$trust, $revoked, ...$www]);
    if ($recreateRevoked) {
        checkRepository(mkdir($revokedPath, 0755), 'Cannot restore the empty revoked directory');
    }
    foreach ($packages as $file) {
        checkRepository(hash_file('sha256', "signed/$repo/All/$file") === $report['sha256'][$file],
            "Signed package differs from the approved bundle: $file");
    }
    $dir = newDirectory('assets');
    archiveAssets("$dir/alloy-bootstrap.tar.gz", 'signed', [...$trust, $revoked]);
    archiveAssets("$dir/alloy-repository.tar.gz", 'signed', $www);
    $migration = ['release/', 'release/manifest.json'];
    foreach (array_keys($report['sha256']) as $file) {
        $migration[] = "release/$file";
    }
    archiveAssets("$dir/alloy-migration.tar.gz", '.', $migration);
    $files = [...$packages, 'manifest.json', 'alloy-bootstrap.tar.gz', 'alloy-repository.tar.gz', 'alloy-migration.tar.gz'];
    foreach ([...$packages, 'manifest.json'] as $file) {
        checkRepository(copy("release/$file", "$dir/$file"), "Cannot copy release asset $file");
    }
    sort($files, SORT_STRING);
    $sums = '';
    foreach ($files as $file) {
        $sums .= hash_file('sha256', "$dir/$file") . "  $file\n";
    }
    writePublication("$dir/SHA256SUMS", $sums);
    echo "Prepared signed release assets in assets/\n";
}

if (realpath($argv[0] ?? '') === __FILE__) {
    set_error_handler(static function (): never {
        throw new RuntimeException('Release asset preparation failed');
    });
    try {
        checkRepository($argc === 1, 'Use php tools/archive.php without arguments');
        writeReleaseAssets(releaseInputs() + ['source_commit' => sourceRevision()]);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
}
