<?php

declare(strict_types=1);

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

function stageRuntime(string $stage, string $archive, array $release): void
{
    if ($archive === '') {
        $archive = "$stage/alloy.zip";
        $url = "https://github.com/grafana/alloy/releases/download/v{$release['version']}/alloy-freebsd-amd64.zip";
        command(['/usr/bin/fetch', '-T', '120', '-o', $archive, $url]);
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

function buildPackage(string $stage, array $manifest, array $release, array $hooks): void
{
    $name = $manifest['name'];
    $meta = ROOT . "/packaging/$name";
    $version = $release['version'];
    $manifest['version'] = $version;
    $manifest['desc'] = trim(file_get_contents("$meta/pkg-descr"));
    $manifest['abi'] = $release['abi'];
    foreach (['schema_min', 'schema_max', 'abi', 'binary_sha256'] as $key) {
        $manifest['annotations']["alloy_$key"] = $release[$key];
    }
    $share = "$stage/usr/local/share/$name";
    mkdir($share, 0755, true);
    file_put_contents("$share/upstream.json", json_encode($release, JSON_THROW_ON_ERROR) . "\n");
    file_put_contents("$stage/+MANIFEST", json_encode($manifest, JSON_THROW_ON_ERROR));
    foreach ($hooks as $script => $source) {
        file_put_contents("$stage/+$script", "export ALLOY_PACKAGE_VERSION='$version'\n" . file_get_contents("$meta/$source"));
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
    if (!in_array($mode, ['runtime', 'verify'], true)) {
        throw new InvalidArgumentException('Use runtime [archive] or verify archive');
    }
    if ($mode !== 'verify' && (PHP_OS !== 'FreeBSD' || !str_starts_with(php_uname('r'), '15.1-') || php_uname('m') !== 'amd64')) {
        throw new RuntimeException('Build on FreeBSD 15.1 amd64');
    }
    $revision = getenv('PKG_REVISION') ?: '0';
    if (!preg_match('/^(0|[1-9][0-9]*)$/D', $revision)) {
        throw new InvalidArgumentException('Invalid package revision');
    }
    umask(0022);
    $stage = sys_get_temp_dir() . '/alloy-stage-' . bin2hex(random_bytes(12));
    mkdir($stage, 0700);
    try {
        stageRuntime($stage, $args[2] ?? '', $release);
        if ($mode === 'verify') {
            return;
        }
        $release['version'] .= $revision === '0' ? '' : "_$revision";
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
