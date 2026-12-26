<?php

// SPDX-License-Identifier: BSD-2-Clause
// Run alone after acceptance.php on a disconnected disposable OPNsense clone.

declare(strict_types=1);

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Config;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Runtime;

if (PHP_SAPI !== 'cli' || PHP_OS !== 'FreeBSD' || $argc !== 2 || $argv[1] !== '--disposable-guest') {
    fwrite(STDERR, "Requires --disposable-guest on a disconnected OPNsense clone\n");
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
require_once '/usr/local/etc/inc/config.inc';

final class RestoreCheck extends RuntimeException
{
}

function checkRestore(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RestoreCheck($reason);
    }
}

function checkFixture(array $model): void
{
    $run = $model['metrics']['labels']['lab_run'] ?? '';
    $targets = $model['metrics']['targets'];
    $address = $targets['10000000-0000-4000-8000-000000000001']['address'] ?? '';
    $files = $model['logs']['files'];
    $log = Candidates::PUBLIC_DIR . "/acceptance-$run.log";
    $general = array_replace(Renderer::defaults()['general'], [
        'enabled' => true, 'mode' => 'local', 'reporting' => false, 'log_level' => $model['general']['log_level'],
    ]);
    checkRestore($model['general'] === $general && !$model['arguments'] && !$model['environment']
        && !$model['customisations'] && preg_match('/^[0-9a-f]{24}$/D', $run)
        && ($model['logs']['labels']['lab_run'] ?? '') === $run
        && $model['metrics']['token'] === "synthetic-$run" && $model['logs']['token'] === "synthetic-$run"
        && count($targets) === 1 && preg_match('/^127\.0\.0\.1:[0-9]{1,5}$/D', $address)
        && $model['metrics']['url'] === "http://$address/api/v1/write"
        && $model['logs']['url'] === "http://$address/loki/api/v1/push"
        && count($files) === 1 && ($files['20000000-0000-4000-8000-000000000002']['path'] ?? '') === $log
        && realpath($log) === $log, 'Requires the synthetic loopback acceptance fixture');
}

/** A fresh PHP process must discover and validate the settings persisted by the test. */
function reconcileRestore(array $expected): array
{
    $worker = proc_open([Candidates::SCRIPTS . '/control.php', 'boot'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $result = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    checkRestore(proc_close($worker) === 0 && $result === 'succeeded', 'Boot reconciliation failed');
    $status = Runtime::status();
    checkRestore($status['ready'] && $status['process'] === 'running' && !$status['restore_required']
        && !$status['recovery'] && !$status['rejected_revision'] && $status['saved_revision'] === $expected['revision']
        && $status['active_revision'] === $expected['revision'], 'Boot did not select the saved revision');
    $active = Candidates::read(Candidates::PRIVATE_DIR . '/active.json');
    $id = $active['generation'];
    $rendered = Renderer::render($expected['alloy']);
    checkRestore(file_get_contents(Candidates::PUBLIC_DIR . "/$id/config.alloy") === $rendered['config']
        && Candidates::read(Candidates::PRIVATE_DIR . "/$id/environment.json") === $rendered['environment'],
        'Active configuration or credentials differ from the saved revision');
    return $active;
}

try {
    $before = Config::locked(fn() => Config::snapshot());
    checkFixture($before['alloy']);
    $initial = Runtime::status();
    $stopped = $initial['process'] === 'stopped';
    checkRestore(($stopped || $initial['ready']) && !$initial['restore_required'] && !$initial['maintenance']
        && !$initial['recovery'] && !$initial['rejected_revision'] && $initial['active_revision'] === $before['revision'],
        'Requires settled acceptance settings without a pending save');
    $original = Candidates::read(Candidates::PRIVATE_DIR . '/active.json');
    $level = $before['alloy']['general']['log_level'] === 'warn' ? 'info' : 'warn';
    $save = Config::submit('set', ['expected_revision' => $before['revision'], 'alloy' => [
        'general' => ['log_level' => $level], 'metrics' => ['token' => 'temporary-' . Candidates::nonce()],
    ]]);
    $changed = Config::locked(fn() => Config::snapshot());
    checkRestore($changed['revision'] !== $before['revision'] && $changed['revision'] === $save['revision']
        && $changed['state'] === $before['state'] && $changed['alloy']['general']['log_level'] === $level
        && $changed['alloy']['metrics']['token'] !== $before['alloy']['metrics']['token']
        && !Runtime::status()['restore_required'], 'A normal pending save was lost or mistaken for a restore');
    $new = reconcileRestore($changed);

    // Model an external restore of just OPNsense.Alloy, leaving the newer save receipt intact.
    Runtime::writer(fn() => Config::locked(function () use ($before, $changed) {
        checkRestore(Config::snapshot() === $changed, 'Concurrent settings change');
        Config::restore($before);
    }));
    $mismatch = Runtime::status();
    checkRestore($mismatch['restore_required'] && $mismatch['saved_revision'] === $before['revision']
        && $mismatch['active_revision'] === $changed['revision'], 'Restored revision went undetected');
    try {
        Runtime::control('restart', '');
        throw new RestoreCheck('Restart accepted the superseded generation');
    } catch (DomainException $error) {
        checkRestore($error->getMessage() === 'apply_required', 'Unexpected restart refusal');
    }
    $blocked = Runtime::status();
    checkRestore($blocked['restore_required'] && $blocked['active_revision'] === null,
        'Restore failed to revoke the previous launch authority');
    $restored = reconcileRestore($before);
    checkRestore(Config::locked(fn() => Config::snapshot()) === $before
        && $restored['generation'] !== $new['generation'] && $restored['storage'] === $original['storage']
        && $new['storage'] === $original['storage'], 'Restore changed state or retained the wrong generation');
    if ($stopped) {
        checkRestore(Runtime::control('stop', '') === 'succeeded' && Runtime::status()['process'] === 'stopped',
            'Could not reinstate the original stopped state');
    }
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof RestoreCheck ? $error->getMessage() : 'Restore exercise failed') . "\n");
    exit(1);
}
echo "Restored Alloy settings detected, stale restart blocked, previous settings and credentials active on original storage\n";
