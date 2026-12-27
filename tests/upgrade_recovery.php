<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/upgrade_plan.php';

// Run the standalone recovery CLI in a disposable appliance tree. Substitute
// only host paths, platform identity and pkg/pgrep at the process boundary.
function fixtureHelper(string $root): void
{
    $source = file_get_contents(__DIR__ . '/../tools/recover.php');
    file_put_contents("$root/recover.php", strtr($source, [
        "PHP_OS === 'FreeBSD'" => 'PHP_OS === ' . var_export(PHP_OS, true),
        '/var/db/alloy-plugin/private' => "$root/private",
        '/usr/local/sbin/pkg' => "$root/pkg",
        '/bin/pgrep' => "$root/pgrep",
        '/usr/local/opnsense/mvc/app/models/OPNsense/Alloy/Alloy.xml' => "$root/Alloy.xml",
        'file_get_contents("/usr/local/share/' => 'file_get_contents("' . $root . '/share/',
        "hash_file('sha256', '/usr/local/bin/alloy')" => "hash_file('sha256', '$root/alloy')",
        'fileowner(' => 'fixtureOwner(',
    ]) . "\nfunction fixtureOwner(string \$file): int { return fileowner(\$file) - posix_geteuid(); }\n");
    file_put_contents("$root/pgrep", <<<'SH'
#!/bin/sh
if [ -f failed-pgrep ]; then exit 2; fi
case "$2" in
    'pkg|pkg-static') test -e busy-pkg ;;
    'alloy') test -e busy-alloy ;;
    '^daemon: os-alloy-') test -e busy-daemon ;;
    *) exit 2 ;;
esac
SH);
    chmod("$root/pgrep", 0700);
    file_put_contents("$root/pkg", <<<'SH'
#!/bin/sh
set -eu
cd "$(dirname "$0")"
case "$1" in
    check) test "$2" = '-s' && test ! -e "$3.bad" ;;
    create)
        test "$2 $3 $4" = '-l 3 -o'
        if [ -f probe-locks ]; then
            "$(cat probe-locks)" -r '
                foreach (["maintenance", "service", "retention"] as $name) {
                    $handle = fopen("private/$name.lock", "c");
                    if (flock($handle, LOCK_EX | LOCK_NB) !== ($name !== "retention")) exit(1);
                    fclose($handle);
                }'
        fi
        if [ -f start-upgrade ]; then echo '{}' > private/maintenance.json; fi
        base="$6-$(cat "$6.version")"
        echo "$base" >> created
        echo "$base" > "$5/$base.pkg"
        ;;
    query)
        if [ "$2" = '-F' ]; then
            test -s "$3"
            base=$(basename "$3" .pkg)
            format=$4
        else
            base="$3-$(cat "$3.version")"
            format=$2
        fi
        case "$format" in
            '%n %v %q') echo "${base%-*} ${base##*-} FreeBSD:15:amd64" ;;
            '%Fp %Fs') printf '/bin/%s 123\n/share/%s 456\n' "$base" "$base" ;;
            *) exit 2 ;;
        esac
        ;;
    version) test "$2" = '-t' && echo '<' ;;
    *) exit 2 ;;
esac
SH);
    chmod("$root/pkg", 0700);
}

function fixtureInstalled(array $versions): void
{
    foreach ($versions as $name => $version) {
        file_put_contents("$name.version", $version);
        file_put_contents("share/$name/upstream.json", json_encode([
            'version' => $version, 'runtime_version' => $versions['alloy-runtime'],
            'binary_sha256' => hash_file('sha256', 'alloy'),
        ], JSON_THROW_ON_ERROR));
    }
}

function runRecoveryCli(array $command): array
{
    $proc = proc_open($command, [STDIN, ['pipe', 'w'], ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return compact('stdout', 'stderr', 'exit');
}

function helper(array $args, ?string $error = null): string
{
    $result = runRecoveryCli([PHP_BINARY, 'recover.php', ...$args]);
    requireRecovery($error === null ? $result['exit'] === 0
        : $result['exit'] === 1 && str_contains($result['stderr'], $error),
        $args[0] . ' unexpected result: ' . $result['stderr']);
    return $result['stdout'];
}

function verifyReceipt(array $versions): array
{
    $receipt = json_decode(file_get_contents('private/packages/receipt.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($versions as $name => $version) {
        $file = "$name-$version.pkg";
        requireRecovery(hash_file('sha256', "private/packages/$file") === $receipt[$file], 'Missing retained archive');
    }
    return $receipt;
}

$original = getcwd();
$root = realpath(sys_get_temp_dir()) . '/alloy-recovery-' . bin2hex(random_bytes(8));
umask(0077);
mkdir($root, 0700);
chdir($root);
try {
    foreach (['private', 'share', 'share/os-alloy', 'share/alloy-runtime', 'target'] as $dir) {
        mkdir($dir, 0700);
    }
    fixtureHelper($root);
    file_put_contents('alloy', 'test binary');
    file_put_contents('Alloy.xml', '<model><version>1.0.1</version></model>');
    $old = ['alloy-runtime' => '1.23.0', 'os-alloy' => '1.0.0'];
    $next = ['alloy-runtime' => '1.23.0_1', 'os-alloy' => '1.0.0_1'];
    fixtureInstalled($old);
    $help = runRecoveryCli([PHP_BINARY, __DIR__ . '/../tools/recover.php', '--help']);
    requireRecovery($help['exit'] === 0 && $help['stderr'] === '' && str_contains($help['stdout'], 'retain DIR')
        && str_contains($help['stdout'], 'restore ID'), 'Recovery help unavailable');
    requireRecovery(helper(['retain'], 'Retain needs an existing package directory') === '', 'Missing retain argument wrote to stdout');
    requireRecovery(helper(['retain', 'missing'], 'Retain needs an existing package directory') === '', 'Missing retain directory wrote to stdout');
    touch('failed-pgrep');
    helper(['retain-current'], 'Cannot check whether pkg or pkg-static is running');
    unlink('failed-pgrep');
    file_put_contents('probe-locks', PHP_BINARY);
    touch('start-upgrade');
    helper(['retain-current'], 'Maintenance is already active');
    requireRecovery(!file_exists('private/packages/receipt.json'), 'Concurrent upgrade received a stale receipt');
    unlink('private/maintenance.json');
    unlink('start-upgrade');
    unlink('created');
    helper(['retain-current']);
    unlink('probe-locks');
    $prior = verifyReceipt($old);
    helper(['retain-current']);
    requireRecovery(count(file('created')) === 2, 'Recreated a verified archive');
    helper(['check-schema', '1.0.0', '1.0.0'], 'Incompatible model schema');
    helper(['check-schema', '1.0.0'], 'Invalid model schema');
    helper(['check-schema', '1.0.0', '1.0.1']);

    foreach (upgradeManifests($next) as $name => $manifest) {
        file_put_contents('+MANIFEST', json_encode($manifest, JSON_THROW_ON_ERROR));
        execute(['/usr/bin/tar', '-cf', "target/$name-{$next[$name]}.pkg", '+MANIFEST']);
    }
    $plan = json_decode(helper(['plan', 'target']), true, flags: JSON_THROW_ON_ERROR);
    requireRecovery($plan === json_decode(file_get_contents('private/upgrade-plan.json'), true, flags: JSON_THROW_ON_ERROR),
        'Plan stdout differs from the saved plan');
    $id = $plan['id'];
    helper(['cleanup-plans', $id], 'Plan is still pending');
    helper(['cancel-plan', $id]);
    requireRecovery(!is_dir("private/plan-$id") && !is_file('private/upgrade-plan.json'), 'Cancelled plan left behind');
    require __DIR__ . '/fixtures/UpgradeHooks.php';
    $failed = json_decode(helper(['plan', 'target']), true, flags: JSON_THROW_ON_ERROR);
    OPNsense\Alloy\failedPreparation($failed);
    $unstarted = json_decode(file_get_contents('private/maintenance.json'), true, flags: JSON_THROW_ON_ERROR);
    $wrong = str_repeat('b', 32);
    mkdir("private/recovery/$wrong", 0700);
    helper(['abort-backup', $wrong], 'Wrong maintenance operation');
    foreach ([
        'pkg' => 'pkg or pkg-static is running',
        'alloy' => 'Alloy is running',
        'daemon' => 'The Alloy daemon supervisor is running',
    ] as $process => $error) {
        touch("busy-$process");
        helper(['abort-backup', $failed['id']], $error);
        unlink("busy-$process");
    }
    $lock = fopen('private/service.lock', 'c');
    requireRecovery(flock($lock, LOCK_EX), 'Fixture lock');
    helper(['abort-backup', $failed['id']], 'Another operation is active');
    fclose($lock);
    touch('os-alloy.bad');
    helper(['abort-backup', $failed['id']], 'pkg failed');
    unlink('os-alloy.bad');
    fixtureInstalled($next);
    helper(['abort-backup', $failed['id']], 'Installed versions changed');
    fixtureInstalled($old);
    requireRecovery(is_dir('private/plan-' . $failed['id'])
        && json_decode(file_get_contents('private/maintenance.json'), true) === $unstarted, 'Refusal changed state');
    foreach ([['started' => ['os-alloy' => true]], ['phase' => 'rollback-required'], ['phase' => 'restoring']] as $change) {
        record('private/maintenance.json', $change + $unstarted);
        helper(['abort-backup', $failed['id']], 'Package replacement may have started');
    }
    record('private/maintenance.json', $unstarted);
    record('private/upgrade-plan.json', ['id' => $wrong]);
    helper(['abort-backup', $failed['id']], 'Pending plan changed');
    record('private/upgrade-plan.json', $failed);
    helper(['abort-backup', $failed['id']]);
    requireRecovery(!is_file('private/maintenance.json') && !is_file('private/upgrade-plan.json')
        && !is_dir('private/plan-' . $failed['id'])
        && file_get_contents($unstarted['active']['storage'] . '/sample') === 'queued'
        && is_file('private/recovery/' . $failed['id'] . '/model.json'), 'Failed backup not safely released');
    $plan = json_decode(helper(['plan', 'target']), true, flags: JSON_THROW_ON_ERROR);
    $id = $plan['id'];
    $backup = "$root/private/recovery/$id";
    mkdir($backup, 0700, true);
    file_put_contents("$backup/model.json", '{}');
    $marker = ['id' => $id, 'backup' => $backup, 'phase' => 'upgrading', 'plan' => $plan, 'active' => []];
    record('private/maintenance.json', $marker);
    unlink('private/upgrade-plan.json');
    helper(['backup', $id]);
    // A durable snapshot alone cannot authorise a retried first hook. Only
    // the coordinator that made it may record the first package as started.
    OPNsense\Alloy\preHook('alloy-runtime', $plan, false);
    $started = ['started' => ['alloy-runtime' => true]] + $marker;
    record('private/maintenance.json', $started);
    rename("$backup/snapshot.json", "$backup/saved.json");
    OPNsense\Alloy\preHook('os-alloy', $plan, false);
    rename("$backup/saved.json", "$backup/snapshot.json");
    OPNsense\Alloy\preHook('os-alloy', $plan, true);
    helper(['abort-backup', $id], 'Package replacement may have started');
    echo "Failed pre-hook blocked retries until verified abort. Only a complete paired backup permitted continuation\n";
    helper(['cleanup-plans', $id], 'Maintenance is already active');
    fixtureInstalled($next);
    helper(['verify-plan', $id]);
    helper(['retain-current', $id]);
    verifyReceipt($next);
    requireRecovery(count(file('created')) === 2, 'Repacked instead of retaining planned archives');
    unlink('private/maintenance.json');
    helper(['cleanup-plans', $id]);
    helper(['cleanup-plans', $id]);
    requireRecovery(!is_dir("private/plan-$id"), 'Completed plan left behind');
    verifyReceipt($next);
    foreach ($prior as $base => $digest) {
        requireRecovery(hash_file('sha256', "$backup/$base") === $digest, 'Recovery snapshot damaged');
    }

    // A rollback uses the matching old snapshot even when the failed target is unavailable.
    fixtureInstalled($old);
    $marker['phase'] = 'restoring';
    record('private/maintenance.json', $marker);
    helper(['retain-current', $id]);
    requireRecovery(verifyReceipt($old) === $prior && count(file('created')) === 2, 'Wrong rollback pair');

    // Direct Firmware has no target archives. Reject modified installed files,
    // leave the previous receipt intact and allow another attempt.
    $marker['plan'] = [];
    $marker['phase'] = 'upgrading';
    record('private/maintenance.json', $marker);
    fixtureInstalled($next);
    touch('os-alloy.bad');
    helper(['retain-current', $id], 'pkg failed');
    requireRecovery(verifyReceipt($old) === $prior, 'Partial receipt published');
    unlink('os-alloy.bad');
    helper(['retain-current', $id]);
    verifyReceipt($next);
    unlink('private/maintenance.json');

    chmod('target/os-alloy-1.0.0_1.pkg', 0666);
    helper(['retain', 'target'], 'Use a root-controlled package archive');
    verifyReceipt($next);
    chmod('target/os-alloy-1.0.0_1.pkg', 0600);
    helper(['retain', 'target']);
    foreach (verifyReceipt($next) as $base => $digest) {
        requireRecovery(hash_file('sha256', "target/$base") === $digest, 'Manual package retention failed');
    }

    // Interrupted cleanup leaves exactly one archive. Keep a concurrent pending plan.
    $pending = str_repeat('a', 32);
    record('private/upgrade-plan.json', ['id' => $pending]);
    foreach ([$pending, $id] as $candidate) {
        mkdir("private/plan-$candidate", 0700);
        touch("private/plan-$candidate/os-alloy-1.0.0.pkg");
    }
    helper(['retain-current']);
    requireRecovery(!is_dir("private/plan-$id") && is_file("private/plan-$pending/os-alloy-1.0.0.pkg"),
        'Did not isolate cleanup from a pending plan');
    echo "Checked install, planning, cancellation, retention, rollback and interrupted cleanup\n";
} finally {
    chdir($original);
    $items = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($items, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
