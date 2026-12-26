<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

// Deliberately standalone. Keep a copy outside package paths before replacing
// either package. Only the coordinator may call backup, with its locks held.
const PRIVATE_DIR = '/var/db/alloy-plugin/private';
const MAINTENANCE = PRIVATE_DIR . '/maintenance.json';
const PACKAGES = ['alloy-runtime', 'os-alloy'];
const PKG = '/usr/local/sbin/pkg';
const CONTROL = '/usr/local/opnsense/scripts/OPNsense/Alloy/control.php';

function requireRecovery(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function execute(array $args, int $expected = 0): string
{
    $process = proc_open($args, [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    requireRecovery(proc_close($process) === $expected, basename($args[0]) . ' failed');
    return trim($output);
}

function exclusive(string $file)
{
    $fd = fopen(PRIVATE_DIR . "/$file.lock", 'ce');
    requireRecovery(flock($fd, LOCK_EX | LOCK_NB), 'Another operation is active');
    return $fd;
}

function privatePath(string $path): void
{
    requireRecovery(realpath($path) === $path && fileowner($path) === 0 && !(fileperms($path) & 0077), 'Unsafe private path');
}

function readRecord(string $path): array
{
    privatePath($path);
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function record(string $path, array $data): void
{
    $tmp = $path . '.' . bin2hex(random_bytes(8));
    $stream = fopen($tmp, 'xb');
    $body = json_encode($data, JSON_THROW_ON_ERROR);
    requireRecovery(fwrite($stream, $body) === strlen($body) && fsync($stream), 'Cannot save recovery record');
    fclose($stream);
    rename($tmp, $path);
    $dir = fopen(dirname($path), 'r');
    fsync($dir);
    fclose($dir);
}

function release(string $name): array
{
    return json_decode(file_get_contents("/usr/local/share/$name/upstream.json"), true, flags: JSON_THROW_ON_ERROR);
}

function installedPair(): array
{
    $versions = [];
    foreach (PACKAGES as $name) {
        $version = release($name)['version'];
        requireRecovery(preg_match('/^\d+\.\d+\.\d+(?:_\d+)?$/D', $version) === 1, 'Unexpected installed release');
        $versions[$name] = $version;
    }
    $plugin = release('os-alloy');
    requireRecovery($plugin['runtime_version'] === $versions['alloy-runtime']
        && $plugin['binary_sha256'] === hash_file('sha256', '/usr/local/bin/alloy'), 'Installed pair mismatch');
    return $versions;
}

function verifyPackage(string $name, string $version, string $file): void
{
    $installed = execute([PKG, 'query', '%n %v %q', $name]);
    requireRecovery($installed === "$name $version FreeBSD:15:amd64"
        && execute([PKG, 'query', '-F', $file, '%n %v %q']) === $installed, 'Wrong recovery package');
    $files = explode("\n", execute([PKG, 'query', '%Fp %Fs', $name]));
    $archive = explode("\n", execute([PKG, 'query', '-F', $file, '%Fp %Fs']));
    sort($files);
    sort($archive);
    requireRecovery($files === $archive && count($files) > 1, 'Recovery payload differs from installed package');
    execute([PKG, 'check', '-s', $name]);
}

// Run outside pkg against trusted, release-verified artifacts. The hooks
// subsequently use this private receipt without starting another pkg process.
function retain(string $source): void
{
    $maintenance = exclusive('maintenance');
    $service = exclusive('service');
    requireRecovery(!file_exists(MAINTENANCE), 'Maintenance is already active');
    $dir = PRIVATE_DIR . '/packages';
    if (!is_dir($dir)) {
        mkdir($dir, 0700);
    }
    privatePath($dir);
    $receipt = [];
    foreach (installedPair() as $name => $version) {
        $base = "$name-$version.pkg";
        $tmp = "$dir/" . bin2hex(random_bytes(8)) . ".pkg";
        copy("$source/$base", $tmp);
        chmod($tmp, 0600);
        verifyPackage($name, $version, $tmp);
        $receipt[$base] = hash_file('sha256', $tmp);
        rename($tmp, "$dir/$base");
    }
    record("$dir/receipt.json", $receipt);
    echo "Retained verified package pair\n";
}

function statePath(array $marker): ?string
{
    $path = $marker['active']['storage'] ?? null;
    if ($path === null || $path === '') {
        requireRecovery(empty($marker['active']), 'Missing active storage');
        return null;
    }
    requireRecovery(preg_match('~/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$~D', $path) === 1
        && realpath(dirname($path)) === dirname($path) && fileowner(dirname($path)) === 0
        && !(fileperms(dirname($path)) & 0022) && !is_link($path), 'Unsafe state path');
    return $path;
}

function backup(string $dir, array $marker): void
{
    requireRecovery($marker['phase'] === 'upgrading' && !file_exists("$dir/snapshot.json"), 'Wrong backup phase');
    $packages = PRIVATE_DIR . '/packages';
    $receipt = readRecord("$packages/receipt.json");
    $snapshot = ['versions' => installedPair(), 'storage' => statePath($marker)];
    foreach ($snapshot['versions'] as $name => $version) {
        $base = "$name-$version.pkg";
        privatePath("$packages/$base");
        requireRecovery(hash_file('sha256', "$packages/$base") === $receipt[$base], 'Retained package changed');
        link("$packages/$base", "$dir/$base");
        $snapshot['hashes'][$base] = $receipt[$base];
    }
    copy(__FILE__, "$dir/recover.php");
    chmod("$dir/recover.php", 0600);
    $snapshot['hashes']['recover.php'] = hash_file('sha256', __FILE__);
    requireRecovery(hash_file('sha256', "$dir/recover.php") === $snapshot['hashes']['recover.php'], 'Recovery tool copy failed');
    privatePath("$dir/model.json");
    $snapshot['hashes']['model.json'] = hash_file('sha256', "$dir/model.json");
    if (($state = $snapshot['storage']) !== null) {
        requireRecovery(realpath($state) === $state && is_dir($state), 'Missing active storage');
        execute(['/usr/bin/tar', '-cpf', "$dir/state.tar", '-C', dirname($state), basename($state)]);
        $snapshot['hashes']['state.tar'] = hash_file('sha256', "$dir/state.tar");
    }
    record("$dir/snapshot.json", $snapshot);
}

function restoreState(string $dir, string $state, string $id): void
{
    $parent = dirname($state);
    $stage = "$parent/.restore-$id-" . bin2hex(random_bytes(8));
    mkdir($stage, 0700);
    execute(['/usr/bin/tar', '-xpf', "$dir/state.tar", '-C', $stage]);
    $extracted = $stage . '/' . basename($state);
    requireRecovery(is_dir($extracted) && !is_link($extracted), 'Invalid state snapshot');
    if (is_dir($state)) {
        // Preserve the newer queue for manual inspection. Never merge WALs.
        rename($state, "$stage/intervening");
    }
    rename($extracted, $state);
}

function restore(string $dir, array $marker): void
{
    $maintenance = exclusive('maintenance');
    $service = exclusive('service');
    requireRecovery(readRecord(MAINTENANCE) === $marker, 'Maintenance ownership changed');
    $id = $marker['id'];
    requireRecovery(in_array($marker['phase'], ['upgrading', 'rollback-required', 'restoring'], true), 'Wrong recovery phase');
    $snapshot = readRecord("$dir/snapshot.json");
    requireRecovery($snapshot['storage'] === statePath($marker), 'Active state changed');
    requireRecovery(isset($snapshot['hashes']['recover.php'], $snapshot['hashes']['model.json'])
        && ($snapshot['storage'] === null || isset($snapshot['hashes']['state.tar'])), 'Incomplete snapshot');
    foreach ($snapshot['hashes'] as $file => $digest) {
        privatePath("$dir/$file");
        requireRecovery(hash_file('sha256', "$dir/$file") === $digest, 'Damaged recovery material');
    }
    $files = [];
    foreach (PACKAGES as $name) {
        $file = $name . '-' . $snapshot['versions'][$name] . '.pkg';
        requireRecovery(isset($snapshot['hashes'][$file]), 'Incomplete recovery pair');
        $files[$name] = "$dir/$file";
    }
    $marker['phase'] = 'restoring';
    record(MAINTENANCE, $marker);
    fclose($service);
    fclose($maintenance);
    putenv("ALLOY_RECOVERY_ID=$id");
    execute([PKG, 'install', '-U', '-f', '-y', ...array_values($files)]);
    requireRecovery(installedPair() === $snapshot['versions'], 'Unexpected restored pair');
    foreach ($files as $name => $file) {
        verifyPackage($name, $snapshot['versions'][$name], $file);
    }
    requireRecovery(readRecord(MAINTENANCE) === $marker, 'Maintenance ownership changed');
    execute(['/usr/bin/pgrep', '-x', 'alloy'], 1);
    if ($snapshot['storage'] !== null) {
        restoreState($dir, $snapshot['storage'], $id);
    }
    execute(['/usr/local/bin/php', CONTROL, 'rollback', $id]);
    echo "Restored package pair, state and configuration\n";
}

umask(0077);
set_error_handler(static function (): never {
    throw new RuntimeException('Recovery I/O failed');
});
try {
    requireRecovery(PHP_OS === 'FreeBSD', 'Requires FreeBSD');
    privatePath(PRIVATE_DIR);
    [$script, $action, $argument] = $argv + [1 => '', 2 => ''];
    if ($action === 'retain' && is_dir($argument)) {
        retain($argument);
        exit(0);
    }
    requireRecovery(preg_match('/^[a-f0-9]{32}$/D', $argument) === 1, 'Use retain DIR, backup ID or restore ID');
    $recovery = exclusive('recovery');
    if ($action === 'restore') {
        execute(['/usr/bin/pgrep', '-x', 'pkg|pkg-static'], 1);
    }
    $marker = readRecord(MAINTENANCE);
    $dir = PRIVATE_DIR . "/recovery/$argument";
    privatePath($dir);
    requireRecovery($marker['id'] === $argument && $marker['backup'] === $dir, 'Wrong maintenance operation');
    execute(['/usr/bin/pgrep', '-x', 'alloy'], 1);
    match ($action) {
        'backup' => backup($dir, $marker),
        'restore' => restore($dir, $marker),
        default => throw new RuntimeException('Unsupported operation'),
    };
} catch (Throwable $error) {
    fwrite(STDERR, 'Alloy recovery stopped. ' . ($error instanceof RuntimeException ? $error->getMessage() : 'Invalid recovery material') . "\n");
    exit(1);
}
