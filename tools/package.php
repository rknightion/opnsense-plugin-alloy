<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/repository.php';

// Run on a disposable FreeBSD builder. The archive can also be checked offline.
const ROOT = __DIR__ . '/..';

function readManifest(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function command(array $argv, mixed $stdout = STDOUT): void
{
    $process = proc_open($argv, [STDIN, $stdout, STDERR], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException("Command failed: {$argv[0]}");
    }
}

function verifyFile(string $file, string $sha256): void
{
    if (!is_file($file) || hash_file('sha256', $file) !== $sha256) {
        throw new RuntimeException('SHA-256 mismatch for ' . basename($file));
    }
}

function fetchRuntime(string $archive, array $release): void
{
    if ($archive === '' || file_exists($archive) || is_link($archive)) {
        throw new InvalidArgumentException('Supply an unused download path');
    }
    $url = "https://github.com/grafana/alloy/releases/download/v{$release['version']}/alloy-freebsd-amd64.zip";
    command(['/usr/bin/fetch', '-T', '120', '-o', $archive, $url]);
}

function stageRuntime(string $stage, string $archive, array $release): void
{
    if ($archive === '') {
        $archive = "$stage/alloy.zip";
        fetchRuntime($archive, $release);
    }
    verifyFile($archive, $release['archive_sha256']);
    $licence = ROOT . '/packaging/alloy-runtime/LICENSE';
    verifyFile($licence, $release['license_sha256']);
    $bin = "$stage/usr/local/bin/alloy";
    mkdir(dirname($bin), 0755, true);
    command(['/usr/bin/tar', '-xOf', $archive, 'alloy-freebsd-amd64'], ['file', $bin, 'w']);
    verifyFile($bin, $release['binary_sha256']);
    chmod($bin, 0755);
    $target = "$stage/usr/local/share/licenses/alloy-runtime/LICENSE";
    mkdir(dirname($target), 0755, true);
    copy($licence, $target);
    printf("Verified Alloy %s (%d bytes)\n", $release['version'], filesize($bin));
}

function stagePlugin(string $stage, array $versions, array $release): void
{
    $manifest = readManifest(ROOT . '/packaging/os-alloy/manifest.json');
    $manifest['deps']['alloy-runtime'] = [
        'version' => $versions['alloy-runtime'],
        'origin' => readManifest(ROOT . '/packaging/alloy-runtime/manifest.json')['origin'],
    ];
    $release['runtime_version'] = $versions['alloy-runtime'];
    $release['version'] = $versions['os-alloy'];
    $source = ROOT . '/src';
    $prefix = "$stage/usr/local";
    $files = [
        'opnsense/scripts/OPNsense/Alloy/recover.php' => ROOT . '/tools/recover.php',
        'share/licenses/os-alloy/LICENSE' => ROOT . '/LICENSE',
    ];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr($file->getPathname(), strlen($source) + 1);
        if (!$file->isFile() || $file->isLink() || !preg_match('~^(etc|opnsense)/[a-zA-Z0-9_./-]+$~D', $relative)
            || str_contains($relative, '/.') || isset($files[$relative])) {
            throw new RuntimeException("Unexpected plugin source: $relative");
        }
        $files[$relative] = $file->getPathname();
    }
    foreach (['etc/rc.d/alloy', 'opnsense/scripts/OPNsense/Alloy/control.php',
        'opnsense/mvc/app/models/OPNsense/Alloy/Alloy.xml'] as $required) {
        if (!isset($files[$required])) {
            throw new RuntimeException("Missing plugin source: $required");
        }
    }
    ksort($files);
    $digest = hash_init('sha256');
    foreach ($files as $relative => $sourceFile) {
        $dest = "$prefix/$relative";
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0755, true);
        }
        copy($sourceFile, $dest);
        $executable = preg_match('~^(etc/rc\.|opnsense/scripts/)~', $relative);
        chmod($dest, $executable ? 0755 : 0644);
        hash_update($digest, $relative . "\0" . hash_file('sha256', $dest));
    }
    $hash = hash_final($digest);
    $info = [
        'product_abi' => '26.7',
        'product_arch' => 'amd64',
        'product_conflicts' => 'os-alloy-devel',
        'product_email' => $manifest['maintainer'],
        'product_fingerprint' => "$hash:source",
        'product_hash' => $hash,
        'product_id' => $manifest['name'],
        'product_name' => 'alloy',
        'product_tier' => '4',
        'product_tree' => 'source',
        'product_version' => $release['version'],
        'product_website' => $manifest['www'],
    ];
    $manifest['annotations'] = $info;
    mkdir("$prefix/opnsense/version", 0755, true);
    file_put_contents("$prefix/opnsense/version/alloy", json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    buildPackage($stage, $manifest, $release, [
        'PRE_INSTALL' => '+PRE_INSTALL.pre',
        'POST_INSTALL' => '+POST_INSTALL.post',
        'PRE_DEINSTALL' => '+PRE_DEINSTALL.pre',
        'POST_DEINSTALL' => '+POST_DEINSTALL.post',
    ]);
}

function buildPackage(string $stage, array $manifest, array $release, array $hooks): void
{
    $name = $manifest['name'];
    $meta = ROOT . "/packaging/$name";
    $version = $release['version'];
    $manifest['version'] = $version;
    $manifest['desc'] = trim(file_get_contents("$meta/pkg-descr"));
    $manifest['abi'] = $release['abi'];
    $manifest['annotations']['alloy_source_commit'] = sourceRevision();
    foreach (['schema_min', 'schema_max', 'abi', 'binary_sha256'] as $key) {
        $manifest['annotations']["alloy_$key"] = $release[$key];
    }
    $share = "$stage/usr/local/share/$name";
    mkdir($share, 0755, true);
    file_put_contents("$share/upstream.json", json_encode($release, JSON_THROW_ON_ERROR) . "\n");
    file_put_contents("$stage/+MANIFEST", json_encode($manifest, JSON_THROW_ON_ERROR));
    foreach ($hooks as $script => $source) {
        $body = strtr(file_get_contents("$meta/$source"), [
            '%%BINARY_SHA256%%' => $release['binary_sha256'],
            '%%RUNTIME_VERSION%%' => $release['runtime_version'] ?? $version,
        ]);
        file_put_contents("$stage/+$script", "export PKG_NAME='$name' ALLOY_PACKAGE_VERSION='$version'\n"
            . "export ALLOY_SCHEMA_MIN='{$release['schema_min']}' ALLOY_SCHEMA_MAX='{$release['schema_max']}'\n" . $body);
        command(['/bin/sh', '-n', "$stage/+$script"]);
    }
    $plist = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$stage/usr", FilesystemIterator::SKIP_DOTS)) as $file) {
        $plist[] = substr($file->getPathname(), strlen($stage));
    }
    sort($plist);
    file_put_contents("$stage/plist", implode("\n", $plist) . "\n");
    $dist = ROOT . '/dist';
    if (!is_dir($dist)) {
        mkdir($dist);
    }
    command(['/usr/local/sbin/pkg', 'create', '-l', '3', '-m', $stage, '-r', $stage, '-p', "$stage/plist", '-o', $dist]);
    $artifact = "$dist/$name-$version.pkg";
    printf("%s %d bytes SHA256 %s\n", basename($artifact), filesize($artifact), hash_file('sha256', $artifact));
}

function main(array $args): void
{
    $release = readManifest(ROOT . '/packaging/upstream.json');
    $mode = $args[1] ?? '';
    if (!in_array($mode, ['runtime', 'plugin', 'verify', 'fetch'], true)) {
        throw new InvalidArgumentException('Use runtime [archive], plugin, fetch destination or verify archive');
    }
    if ($mode !== 'verify' && (PHP_OS !== 'FreeBSD' || !str_starts_with(php_uname('r'), '15.1-') || php_uname('m') !== 'amd64')) {
        throw new RuntimeException('Build on FreeBSD 15.1 amd64');
    }
    if ($mode === 'fetch') {
        fetchRuntime($args[2] ?? '', $release);
        return;
    }
    $override = getenv('PKG_REVISION');
    $versions = $mode === 'verify' ? [] : packageVersions($override === false || $override === '' ? null : $override);
    umask(0022);
    $stage = sys_get_temp_dir() . '/alloy-stage-' . bin2hex(random_bytes(12));
    mkdir($stage, 0700);
    try {
        if ($mode === 'plugin') {
            stagePlugin($stage, $versions, $release);
            return;
        }
        stageRuntime($stage, $args[2] ?? '', $release);
        if ($mode === 'verify') {
            return;
        }
        $release['version'] = $versions['alloy-runtime'];
        buildPackage($stage, readManifest(ROOT . '/packaging/alloy-runtime/manifest.json'), $release, [
            'PRE_INSTALL' => '+PRE_UPGRADE',
            'POST_INSTALL' => '+POST_UPGRADE',
        ]);
    } finally {
        command(['/bin/rm', '-rf', $stage]);
    }
}

set_error_handler(static function (int $level, string $message): never {
    throw new RuntimeException($message);
});
main($argv);
