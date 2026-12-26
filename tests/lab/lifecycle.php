<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Config;
use OPNsense\Alloy\Runtime;

// Run on an isolated disposable guest with a ready synthetic local collector.
// Recreate each durable interruption point, including a live old supervisor.
// The committed case deliberately finishes applying the saved logging change.
if (PHP_OS !== 'FreeBSD' || ($argv[1] ?? '') !== '--disposable-guest') {
    throw new RuntimeException('Requires --disposable-guest on FreeBSD');
}
require_once '/usr/local/etc/inc/config.inc';

function expect(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function boot(string $expected): void
{
    $worker = proc_open([Candidates::SCRIPTS . '/control.php', 'boot'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $result = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    $exit = proc_close($worker);
    expect($result === $expected && $exit === (int)($expected !== 'succeeded'), "Boot expected $expected, got $result");
}

// Inspect a fresh CLI process. The fixture itself has already loaded the legacy configuration.
$inspect = <<<'PHP'
register_shutdown_function(static function () {
    if (!in_array('/usr/local/etc/inc/config.inc', get_included_files(), true)
        && class_exists(OPNsense\Alloy\Runtime::class, false) && class_exists(OPNsense\Alloy\Candidates::class, false)) {
        echo "mvc\n";
    }
});
require '/usr/local/opnsense/scripts/OPNsense/Alloy/control.php';
PHP;
$probe = proc_open([PHP_BINARY, '-r', $inspect, 'status'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
expect(proc_close($probe) === 0 && trim($output) === "running\nmvc", 'CLI status required legacy configuration');
echo "Fresh CLI loaded the runtime and candidates without legacy configuration\n";

$dir = Candidates::PRIVATE_DIR;
$old = Candidates::read("$dir/active.json");
$before = Config::snapshot();
$status = Runtime::status();
expect($status['ready'] && !$status['recovery'] && !$status['maintenance'] && !$status['restore_required']
    && !$status['rejected_revision'] && $before['revision'] === $old['revision']
    && $before['alloy']['general']['mode'] === 'local', 'Requires a settled, ready local fixture');
$level = $before['alloy']['general']['log_level'] === 'warn' ? 'info' : 'warn';
Config::submit('set', ['expected_revision' => $before['revision'], 'alloy' => ['general' => ['log_level' => $level]]]);
$saved = Config::snapshot();
expect($saved['revision'] !== $old['revision'] && $saved['state'] === $before['state'], 'Expected pending logging edit');
foreach (['prepared', 'stopping', 'stopped', 'promoted', 'starting'] as $phase) {
    $initialPid = trim(file_get_contents("$dir/child.pid"));
    $new = Candidates::prepare($saved, Candidates::nonce(), $old['storage']);
    if (in_array($phase, ['stopped', 'promoted', 'starting'], true)) {
        expect(Runtime::control('stop', '') === 'succeeded', 'Unable to model a completed stop');
    }
    if (in_array($phase, ['promoted', 'starting'], true)) {
        Candidates::write("$dir/active.json", $new);
    }
    if ($phase === 'starting') {
        expect(Runtime::control('start', '') === 'succeeded' && Runtime::status()['ready'],
            'Unable to leave a live candidate for recovery');
        $initialPid = trim(file_get_contents("$dir/child.pid"));
    }
    Candidates::write("$dir/journal.json", compact('phase', 'old', 'new') + ['running' => true]);
    if ($phase === 'starting') {
        expect(Runtime::status()['recoverable'], 'Idle journal should offer guided recovery');
        $id = '30000000-0000-4000-8000-' . bin2hex(random_bytes(6));
        Runtime::enqueue('recover', ['request_id' => $id, 'expected_revision' => $saved['revision']]);
        $until = microtime(true) + 100;
        do {
            usleep(250000);
            $result = Runtime::status($id)['operation']['result'] ?? '';
        } while ($result === 'pending' && microtime(true) < $until);
        expect($result === 'succeeded', 'Guided recovery did not complete');
    } else {
        boot('failed-restored');
    }
    $status = Runtime::status();
    expect(!$status['recovery'] && $status['ready'] && $status['process'] === 'running'
        && $status['rejected_revision'] === $saved['revision'] && $status['saved_revision'] === $saved['revision']
        && $status['active_revision'] === $old['revision'] && Candidates::read("$dir/active.json") === $old
        && trim(file_get_contents("$dir/child.pid")) !== $initialPid, "Incorrect recovery from $phase");
    Candidates::discard($new['generation']);
    echo "$phase restored prior generation and preserved pending revision\n";
}
boot('failed-restored');
expect(Candidates::read("$dir/active.json") === $old, 'Rejected settings revived on boot');

// A distinct revision is eligible on the next normal boot.
Config::submit('set', ['expected_revision' => $saved['revision'], 'alloy' => ['general' => ['log_level' => 'debug']]]);
$latest = Config::snapshot();
expect($latest['revision'] !== $saved['revision'], 'Expected newer saved settings');
boot('succeeded');
$new = Candidates::read("$dir/active.json");
expect($new['revision'] === $latest['revision'] && Runtime::status()['ready'], 'Newer settings failed to start');
$pid = trim(file_get_contents("$dir/child.pid"));
Candidates::write("$dir/journal.json", compact('old', 'new') + ['phase' => 'committed', 'running' => true]);
boot('succeeded');
$status = Runtime::status();
expect(!$status['recovery'] && !$status['rejected_revision'] && $status['ready']
    && $status['active_revision'] === $latest['revision'] && trim(file_get_contents("$dir/child.pid")) === $pid,
    'Committed cleanup restarted the ready collector or revived an old revision');
echo "committed cleanup preserved ready child\n";

// The running fixture and both recorded PIDs belong to this disposable guest.
$supervisor = (int)trim(file_get_contents("$dir/supervisor.pid"));
expect($supervisor > 1 && $status['process'] === 'running' && $status['ready'], 'Missing supervisor');
exec('/bin/kill -KILL ' . $supervisor, $output, $exit);
expect($exit === 0, 'Failed to simulate loss of the supervisor');
$until = microtime(true) + 5;
do {
    usleep(100000);
    $state = Runtime::status()['process'];
} while ($state !== 'orphaned' && microtime(true) < $until);
expect($state === 'orphaned' && Runtime::control('status', '') === 'orphaned', 'Orphan status mismatch');
exec('/usr/local/etc/rc.d/alloy faststop', $output, $exit);
expect($exit === 0 && Runtime::control('status', '') === 'stopped', 'Graceful orphan stop failed');
expect(Runtime::control('start', '') === 'succeeded' && Runtime::status()['ready'], 'Start after orphan failed');
exec('/usr/local/etc/rc.syshook.d/stop/50-alloy', $output, $exit);
expect($exit === 0 && Runtime::control('status', '') === 'stopped', 'Shutdown hook failed');
expect(Runtime::control('start', '') === 'succeeded' && Runtime::status()['ready'], 'Start after shutdown failed');
echo "Recovered a verified orphan and stopped via both shutdown paths\n";
