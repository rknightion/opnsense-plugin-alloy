<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

// Deliberately standalone. Keep a copy outside package paths before replacing
// either package. Only the coordinator may call backup, with its locks held.
const PRIVATE_DIR = '/var/db/alloy-plugin/private';
const MAINTENANCE = PRIVATE_DIR . '/maintenance.json';
const PACKAGES = ['alloy-runtime', 'os-alloy'];
const PKG = '/usr/local/sbin/pkg';
const PGREP = '/bin/pgrep';
const CONTROL = '/usr/local/opnsense/scripts/OPNsense/Alloy/control.php';
const MODEL = '/usr/local/opnsense/mvc/app/models/OPNsense/Alloy/Alloy.xml';
const PENDING = PRIVATE_DIR . '/upgrade-plan.json';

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

function requireProcessStopped(string $pattern, string $name, string $match = '-x'): void
{
    $process = proc_open([PGREP, $match, $pattern], [STDIN, ['file', '/dev/null', 'w'], STDERR], $pipes);
    $status = proc_close($process);
    requireRecovery($status !== 0, "$name is running");
    requireRecovery($status === 1, "Cannot check whether $name is running (pgrep exit $status)");
}

function exclusive(string $file, int $wait = 0)
{
    $fd = fopen(PRIVATE_DIR . "/$file.lock", 'ce');
    $deadline = time() + $wait;
    while (!flock($fd, LOCK_EX | LOCK_NB)) {
        requireRecovery(time() < $deadline, 'Another operation is active');
        usleep(100000);
    }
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

// The release builder checks the declared bounds without an installed model.
// On the appliance both staged packages must accept the existing model.
function installedSchema(): string
{
    $model = simplexml_load_file(MODEL, options: LIBXML_NONET);
    requireRecovery($model !== false && count($model->version) === 1, 'Cannot read installed model schema');
    return (string)$model->version;
}

function checkSchema(string $min, string $max, ?string $model): void
{
    $model ??= $min;
    foreach ([$min, $max, $model] as $version) {
        requireRecovery(preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1, 'Invalid model schema version');
    }
    requireRecovery(version_compare($min, $model, '<=') && version_compare($model, $max, '<='),
        'Incompatible model schema');
}

// Only run outside a package transaction. Retain both archives before
// publishing a single new receipt. Recovery snapshots have their own hard links.
function retainPair(array $installed, ?string $source = null, ?array $expected = null, bool $standalone = false): void
{
    if ($standalone) {
        // Serialize background workers. A coordinator holding maintenance
        // must never wait for a worker that will itself need that lock.
        $retention = exclusive('retention');
    }
    $dir = PRIVATE_DIR . '/packages';
    if (!is_dir($dir)) {
        mkdir($dir, 0700);
    }
    privatePath($dir);
    $previous = file_exists("$dir/receipt.json") ? readRecord("$dir/receipt.json") : [];
    $stage = "$dir/.retain-" . bin2hex(random_bytes(8));
    mkdir($stage, 0700);
    try {
        $receipt = [];
        foreach ($installed as $name => $version) {
            $base = "$name-$version.pkg";
            $saved = "$dir/$base";
            if (($source === null || $expected !== null) && isset($previous[$base]) && is_file($saved)) {
                privatePath($saved);
                if (hash_file('sha256', $saved) === $previous[$base]) {
                    verifyPackage($name, $version, $saved);
                    $receipt[$base] = $previous[$base];
                    continue;
                }
            }
            $tmp = "$stage/$base";
            if ($source === null) {
                // Fresh install or direct Firmware update. Never archive a modified installation.
                execute([PKG, 'check', '-s', $name]);
                execute([PKG, 'create', '-l', '3', '-o', $stage, $name]);
            } else {
                $file = "$source/$base";
                requireRecovery(is_file($file) && !is_link($file) && fileowner($file) === 0 && !(fileperms($file) & 0022),
                    'Use a root-controlled package archive');
                if ($expected !== null) {
                    // The planned pair and the restore snapshot are already private and on this filesystem.
                    privatePath($file);
                    link($file, $tmp);
                } else {
                    copy($file, $tmp);
                }
            }
            if ($expected === null) {
                chmod($tmp, 0600);
            }
            verifyPackage($name, $version, $tmp);
            $receipt[$base] = hash_file('sha256', $tmp);
            requireRecovery($expected === null || $receipt[$base] === ($expected[$base] ?? null), 'Recovery archive changed');
        }
        if ($standalone) {
            // Repacking the runtime takes time. Do not block Apply or a live
            // migration while building it. Recheck ownership of the transaction
            // and the installed pair once the coordinator locks are available.
            $maintenance = exclusive('maintenance', 60);
            $service = exclusive('service');
            requireRecovery(!file_exists(MAINTENANCE), 'Maintenance is already active');
            requireProcessStopped('pkg|pkg-static', 'pkg or pkg-static');
            requireRecovery(installedPair() === $installed, 'Installed pair changed during retention');
        }
        foreach (array_keys($receipt) as $base) {
            if (is_file("$stage/$base")) {
                rename("$stage/$base", "$dir/$base");
            }
        }
        record("$dir/receipt.json", $receipt);
        if ($standalone) {
            cleanupPlans();
        }
    } finally {
        foreach (glob("$stage/*") as $file) {
            unlink($file);
        }
        rmdir($stage);
    }
}

function retain(?string $source, string $id = ''): void
{
    $expected = null;
    if ($id === '') {
        requireRecovery(!file_exists(MAINTENANCE), 'Maintenance is already active');
        if ($source !== null) {
            $source = realpath($source);
            requireRecovery($source !== false && is_dir($source) && fileowner($source) === 0 && !(fileperms($source) & 0022),
                'Use a root-controlled package directory');
        }
    } else {
        // The deferred coordinator already owns the maintenance and service locks.
        $marker = readRecord(MAINTENANCE);
        requireRecovery($marker['id'] === $id && in_array($marker['phase'], ['upgrading', 'restoring'], true),
            'Wrong maintenance operation');
        if ($marker['phase'] === 'restoring') {
            $source = PRIVATE_DIR . "/recovery/$id";
            $expected = readRecord("$source/snapshot.json")['hashes'];
        } elseif (!empty($marker['plan'])) {
            requireRecovery($marker['plan']['id'] === $id, 'Wrong plan ID');
            $source = PRIVATE_DIR . "/plan-$id";
            $expected = [];
            foreach ($marker['plan']['packages'] as $name => $package) {
                $expected[$name . '-' . $package['version'] . '.pkg'] = $package['sha256'];
            }
        }
    }
    requireProcessStopped('pkg|pkg-static', 'pkg or pkg-static');
    retainPair(installedPair(), $source, $expected, standalone: $id === '');
    echo "Retained verified package pair\n";
}

// Plans describe an already authenticated release. The adapter passes these
// private copies to pkg so a later change to DIST cannot redirect the update.
function validateTargets(array $manifests, ?string $model = null): array
{
    $versions = [];
    foreach (PACKAGES as $name) {
        $manifest = $manifests[$name];
        checkSchema($manifest['annotations']['alloy_schema_min'] ?? '', $manifest['annotations']['alloy_schema_max'] ?? '', $model);
        $version = $manifest['version'];
        requireRecovery($manifest['name'] === $name && preg_match('/^\d+\.\d+\.\d+(?:_\d+)?$/D', $version) === 1
            && $manifest['abi'] === 'FreeBSD:15:amd64' && $manifest['prefix'] === '/usr/local'
            && $manifest['origin'] === ($name === 'os-alloy' ? 'opnsense/os-alloy' : 'sysutils/alloy-runtime')
            && !empty($manifest['scripts']['pre-install']) && !empty($manifest['scripts']['post-install'])
            && isset($manifest['files']["/usr/local/share/$name/upstream.json"]), 'Unexpected target package metadata');
        $versions[$name] = $version;
    }
    $runtime = $manifests['alloy-runtime'];
    $plugin = $manifests['os-alloy'];
    $sha = $runtime['annotations']['alloy_binary_sha256'];
    requireRecovery(preg_match('/^[a-f0-9]{64}$/D', $sha) === 1
        && $plugin['annotations']['alloy_binary_sha256'] === $sha
        && $plugin['annotations']['product_abi'] === '26.7'
        && $plugin['deps']['alloy-runtime']['version'] === $versions['alloy-runtime']
        && isset($plugin['files']['/usr/local/etc/rc.d/alloy'], $runtime['files']['/usr/local/bin/alloy'])
        && !array_intersect_key($plugin['files'], $runtime['files']), 'Incompatible target pair');
    return $versions;
}

function checkTargets(array $plan, array $installed): void
{
    foreach (PACKAGES as $name) {
        $package = $plan['packages'][$name];
        $file = $package['path'];
        requireRecovery($installed[$name] === $package['version']
            && is_file($file) && !is_link($file) && hash_file('sha256', $file) === $package['sha256'],
            'Installed pair or target archive differs from plan');
    }
}

// A terminal operation can be interrupted after any unlink. Only recognised
// files in this plan's private directory may be removed, including on retry.
function removePlanFiles(string $id): void
{
    requireRecovery(preg_match('/^[a-f0-9]{32}$/D', $id) === 1, 'Invalid plan ID');
    $dir = PRIVATE_DIR . "/plan-$id";
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    privatePath($dir);
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        requireRecovery(preg_match('/^(alloy-runtime|os-alloy)-\d+\.\d+\.\d+(?:_\d+)?\.pkg$/D', $file) === 1
            && is_file("$dir/$file"), 'Unexpected staged plan contents');
        privatePath("$dir/$file");
    }
    foreach ($files as $file) {
        unlink("$dir/$file");
    }
    rmdir($dir);
}

function cleanupPlans(?string $finished = null): void
{
    requireRecovery(!file_exists(MAINTENANCE), 'Maintenance is already active');
    $pending = file_exists(PENDING) ? readRecord(PENDING)['id'] : null;
    if ($finished !== null) {
        requireRecovery($pending !== $finished, 'Plan is still pending');
        removePlanFiles($finished);
        return;
    }
    // A later plan or retention call holds both locks. Retry interrupted
    // cleanups, including old plan directories left by earlier releases.
    foreach (glob(PRIVATE_DIR . '/plan-*', GLOB_ONLYDIR) as $dir) {
        $id = substr(basename($dir), 5);
        if ($id !== $pending && preg_match('/^[a-f0-9]{32}$/D', $id)) {
            try {
                removePlanFiles($id);
            } catch (Throwable) {
                error_log('Alloy could not clean a previous package plan');
            }
        }
    }
}

function planUpdate(string $action, string $argument): void
{
    $maintenance = exclusive('maintenance');
    $service = exclusive('service');
    requireRecovery(!file_exists(MAINTENANCE), 'Maintenance is already active');
    requireProcessStopped('pkg|pkg-static', 'pkg or pkg-static');
    if (file_exists(PENDING)) {
        $pending = readRecord(PENDING);
        if ($action === 'cancel-plan') {
            requireRecovery(hash_equals($pending['id'], $argument), 'Wrong pending plan ID');
            removePlanFiles($pending['id']);
            unlink(PENDING);
            return;
        }
        requireRecovery($pending['expires'] < time(), 'Another package plan is pending');
        removePlanFiles($pending['id']);
        unlink(PENDING);
    }
    requireRecovery($action === 'plan', 'No pending plan');
    cleanupPlans();
    $owner = PRIVATE_DIR . '/ownership.json';
    requireRecovery(!file_exists($owner) || readRecord($owner)['owner'] === 'plugin', 'Plugin does not own this installation');
    $installed = installedPair();
    retainPair($installed);
    requireRecovery($argument !== '', 'Supply a directory containing the target pair');
    $source = realpath($argument);
    requireRecovery($source !== false && is_dir($source) && fileowner($source) === 0 && !(fileperms($source) & 0022),
        'Use a root-controlled target directory');
    $archives = glob("$source/*.pkg");
    requireRecovery(count($archives) === 2, 'Expected exactly two package archives');
    $release = null;
    if (file_exists("$source/manifest.json")) {
        requireRecovery(is_file("$source/manifest.json") && !is_link("$source/manifest.json"), 'Invalid release manifest');
        $release = json_decode(file_get_contents("$source/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        requireRecovery(is_array($release['sha256'] ?? null), 'Missing release digests');
    }
    $id = bin2hex(random_bytes(16));
    $dir = PRIVATE_DIR . "/plan-$id";
    mkdir($dir, 0700);
    $plan = ['id' => $id, 'previous' => $installed, 'packages' => []];
    try {
        foreach ($archives as $archive) {
            $base = basename($archive);
            requireRecovery(is_file($archive) && !is_link($archive) && fileowner($archive) === 0 && !(fileperms($archive) & 0022)
                && preg_match('/^(alloy-runtime|os-alloy)-(\d+\.\d+\.\d+(?:_\d+)?)\.pkg$/D', $base, $match)
                && !isset($plan['packages'][$match[1]]), 'Unexpected archive filename or owner');
            [, $name, $version] = $match;
            $path = "$dir/$base";
            copy($archive, $path);
            chmod($path, 0600);
            $sha256 = hash_file('sha256', $path);
            requireRecovery($release === null || ($release['sha256'][$base] ?? '') === $sha256, 'Release checksum mismatch');
            requireRecovery(execute([PKG, 'query', '-F', $path, '%n %v %q']) === "$name $version FreeBSD:15:amd64",
                'Archive does not match target filename');
            $manifests[$name] = json_decode(execute(['/usr/bin/tar', '-xOf', $path, '+MANIFEST']), true, flags: JSON_THROW_ON_ERROR);
            $plan['packages'][$name] = compact('path', 'version', 'sha256');
        }
        $versions = validateTargets($manifests, installedSchema());
        requireRecovery($versions !== $installed, 'The requested pair is already installed');
        foreach ($versions as $name => $version) {
            requireRecovery($plan['packages'][$name]['version'] === $version
                && in_array(execute([PKG, 'version', '-t', $installed[$name], $version]), ['<', '='], true), 'Refusing an unplanned downgrade');
        }
        $plan['expires'] = time() + 900;
        record(PENDING, $plan);
        echo json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
    } finally {
        if (!file_exists(PENDING)) {
            foreach (glob("$dir/*.pkg") as $path) {
                unlink($path);
            }
            rmdir($dir);
        }
    }
}

function verifyPlan(array $marker): void
{
    $plan = $marker['plan'];
    requireRecovery($marker['phase'] === 'upgrading' && $marker['id'] === $plan['id'], 'Wrong reconciliation plan');
    $installed = installedPair();
    checkTargets($plan, $installed);
    foreach ($installed as $name => $version) {
        $archive = $plan['packages'][$name]['path'];
        privatePath($archive);
        verifyPackage($name, $version, $archive);
    }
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

/** An interrupted first pre-hook never gave pkg permission to replace a file. */
function abortBackup(array $marker): void
{
    $maintenance = exclusive('maintenance');
    $service = exclusive('service');
    requireRecovery(readRecord(MAINTENANCE) === $marker, 'Maintenance ownership changed');
    requireRecovery($marker['phase'] === 'upgrading'
        && !array_intersect(['started', 'finished', 'scheduled'], array_keys($marker)),
        'Package replacement may have started');
    requireProcessStopped('pkg|pkg-static', 'pkg or pkg-static');
    requireProcessStopped('^daemon: os-alloy-', 'The Alloy daemon supervisor', '-f');
    requireProcessStopped('alloy', 'Alloy');
    $versions = installedPair();
    $id = $marker['id'];
    $plan = $marker['plan'];
    requireRecovery(!$plan || ($plan['id'] === $id && $plan['previous'] === $versions), 'Installed versions changed');
    foreach ($versions as $name => $version) {
        requireRecovery(execute([PKG, 'query', '%n %v %q', $name]) === "$name $version FreeBSD:15:amd64",
            'Installed package mismatch');
        execute([PKG, 'check', '-s', $name]);
    }
    // A crash can also precede consumption of this specific plan. Never
    // remove unrelated staging, a recovery directory or the current queue.
    if ($plan && file_exists(PENDING)) {
        requireRecovery(readRecord(PENDING) === $plan, 'Pending plan changed');
        unlink(PENDING);
    }
    if ($plan) {
        removePlanFiles($id);
    }
    unlink(MAINTENANCE);
    echo "Released unstarted upgrade. Collector remains stopped. Create a new plan before retrying.\n";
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
    requireProcessStopped('alloy', 'Alloy');
    if ($snapshot['storage'] !== null) {
        restoreState($dir, $snapshot['storage'], $id);
    }
    execute(['/usr/local/bin/php', CONTROL, 'rollback', $id]);
    echo "Restored package pair, state and configuration\n";
}

if (realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

$action = $argv[1] ?? '';
$argument = $argv[2] ?? '';
if (in_array($action, ['-h', '--help'], true) && $argc === 2) {
    echo <<<'USAGE'
Usage
  php recover.php retain-current    Retain the installed package pair.
  php recover.php retain DIR        Retain the installed pair from verified archives.
  php recover.php plan DIR          Stage the target pair and print the plan as JSON.
  php recover.php cancel-plan ID    Discard the pending plan.
  php recover.php abort-backup ID   Release an upgrade whose package replacement never started.
  php recover.php restore ID        Restore from the copy of recover.php in the matching backup.

Run these commands as root on OPNsense. Wait for pkg to finish before
continuing. Stop Alloy before aborting an unstarted upgrade or restoring.
USAGE;
    echo "\n";
    exit(0);
}

umask(0077);
set_error_handler(static function (): never {
    throw new RuntimeException('Recovery I/O failed');
});
try {
    requireRecovery(PHP_OS === 'FreeBSD', 'Requires FreeBSD');
    privatePath(PRIVATE_DIR);
    if ($action === 'check-schema') {
        checkSchema($argument, $argv[3] ?? '', installedSchema());
        exit(0);
    }
    if (in_array($action, ['plan', 'cancel-plan'], true)) {
        planUpdate($action, $argument);
        exit(0);
    }
    if ($action === 'retain') {
        requireRecovery(is_dir($argument), 'Retain needs an existing package directory. Use retain DIR.');
        retain($argument);
        exit(0);
    }
    if ($action === 'retain-current' && $argument === '') {
        retain(null);
        exit(0);
    }
    requireRecovery(preg_match('/^[a-f0-9]{32}$/D', $argument) === 1, 'Use retain-current, retain DIR, plan DIR, cancel-plan ID, abort-backup ID, backup ID or restore ID');
    if ($action === 'retain-current') {
        retain(null, $argument);
        exit(0);
    }
    if ($action === 'cleanup-plans') {
        cleanupPlans($argument);
        exit(0);
    }
    if ($action === 'verify-plan') {
        // Called only by the deferred worker, which holds the recovery lock.
        $marker = readRecord(MAINTENANCE);
        requireRecovery($marker['id'] === $argument, 'Wrong plan ID');
        verifyPlan($marker);
        exit(0);
    }
    $recovery = exclusive('recovery');
    if ($action === 'restore') {
        requireProcessStopped('pkg|pkg-static', 'pkg or pkg-static');
    }
    $marker = readRecord(MAINTENANCE);
    $dir = PRIVATE_DIR . "/recovery/$argument";
    privatePath($dir);
    requireRecovery($marker['id'] === $argument && $marker['backup'] === $dir, 'Wrong maintenance operation');
    requireProcessStopped('alloy', 'Alloy');
    match ($action) {
        'backup' => backup($dir, $marker),
        'abort-backup' => abortBackup($marker),
        'restore' => restore($dir, $marker),
        default => throw new RuntimeException('Unsupported operation'),
    };
} catch (Throwable $error) {
    fwrite(STDERR, 'Alloy recovery stopped. ' . ($error instanceof RuntimeException ? $error->getMessage() : 'Invalid recovery material') . "\n");
    exit(1);
}
