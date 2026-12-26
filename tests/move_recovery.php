<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use LogicException;
use RuntimeException;

define('MOVE_DIR', realpath(sys_get_temp_dir()) . '/alloy-move-' . bin2hex(random_bytes(8)));
require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Runtime.php';
require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Telemetry.php';

final class Interrupted extends RuntimeException {}

final class Config
{
    public static array $model;
    public static bool $interruptUndo = false;

    public static function snapshot(): array
    {
        return self::$model;
    }

    public static function locked(callable $operation): mixed
    {
        return $operation();
    }

    public static function move(string $target, string $revision = 'unplanned'): never
    {
        self::$model['alloy']['general']['storage'] = $target;
        self::$model['revision'] = $revision;
        throw new Interrupted();
    }

    public static function restore(array $before): void
    {
        self::$model = $before;
        if (self::$interruptUndo) {
            throw new Interrupted();
        }
    }
}

final class Candidates
{
    public const BASE = MOVE_DIR . '/plugin';
    public const PRIVATE_DIR = MOVE_DIR;
    public const BINARY = MOVE_DIR . '/alloy';
    public static ?\Throwable $error = null;

    public static function init(): void {}
    public static function sync(string $dir): void {}
    public static function discard(string $id): void {}
    public static function nonce(): string { return bin2hex(random_bytes(16)); }
    public static function verify(string $nonce): void { self::check(strlen($nonce) === 32); }

    public static function prepare(array $snapshot, string $id, string $path): array
    {
        if (self::$error) {
            throw self::$error;
        }
        return ['revision' => $snapshot['revision'], 'storage' => $path, 'generation' => $id, 'user' => 'alloy'];
    }

    public static function check(bool $ok): void
    {
        if (!$ok) {
            throw new LogicException('Unexpected move recovery state');
        }
    }

    public static function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function write(string $file, array $value): void
    {
        self::check(file_put_contents($file, json_encode($value, JSON_THROW_ON_ERROR)) !== false);
    }
}

final class Catalogue
{
    public static function path(string $name): bool { return str_starts_with($name, MOVE_DIR . '/'); }
}

function fileowner(string $path): int { return 0; }
function disk_free_space(string $path): float|false
{
    return isset($GLOBALS['space']) ? array_shift($GLOBALS['space']) : \disk_free_space($path);
}

function openlog(string $tag, int $flags, int $facility): bool
{
    $GLOBALS['tag'] = $tag;
    return true;
}

function syslog(int $level, string $message): bool
{
    $GLOBALS['messages'][] = [$GLOBALS['tag'], $level, $message];
    return true;
}

function closelog(): bool { return true; }

// No collector exists here. The recovery of a stopped generation must never launch one.
function proc_open(array $args, array $descriptors, &$pipes)
{
    $GLOBALS['commands'][] = $args[0];
    if ($args[0] === '/bin/cp' && !empty($GLOBALS['failCopy'])) {
        mkdir($args[3]);
        file_put_contents($args[3] . '/wal', 'partial copy');
        $GLOBALS['nextPgrep'] = $GLOBALS['rollbackFailure'];
        if ($GLOBALS['nextPgrep'] === 'timeout') {
            Candidates::write(MOVE_DIR . '/process.json', ['timeout' => 0]);
        }
        throw new RuntimeException('private path and validator output');
    }
    if ($args[0] === '/bin/pgrep' && isset($GLOBALS['nextPgrep'])) {
        $pending = Candidates::read(MOVE_DIR . '/job-' . $GLOBALS['id'] . '.json');
        $GLOBALS['savedCause'] = [$pending['result'], $pending['phase'] ?? null, $pending['reason'] ?? null];
        $failure = $GLOBALS['nextPgrep'];
        unset($GLOBALS['nextPgrep']);
        if ($failure === 'exception') {
            throw new RuntimeException('private rollback output');
        }
        return \proc_open(['/usr/bin/true'], $descriptors, $pipes);
    }
    $command = match ($args[0]) {
        '/bin/pgrep' => ['/usr/bin/false'],
        '/usr/sbin/chown' => ['/usr/bin/true'],
        '/bin/cp' => $args,
        default => throw new LogicException('Unexpected launch during stopped recovery'),
    };
    return \proc_open($command, $descriptors, $pipes);
}

$dir = MOVE_DIR;
$state = '20000000-0000-4000-8000-000000000002';
$original = "$dir/old";
$target = "$dir/new";
$before = ['state' => $state, 'revision' => 'old', 'alloy' => [
    'general' => ['storage' => $original], 'fleet' => ['token' => 'synthetic'],
]];
$prior = ['storage' => "$original/$state", 'identity' => 'tenant', 'user' => 'alloy'];
$old = ['generation' => 'previous', 'revision' => 'old', 'storage' => $prior['storage']];
$new = ['generation' => 'candidate', 'revision' => '30000000-0000-4000-8000-000000000003',
    'storage' => "$target/$state", 'user' => 'alloy'];
$transaction = compact('old', 'new') + ['running' => false, 'move' => compact('before', 'target', 'prior')];
$marker = "$dir/state-$state.json";
Candidates::check(mkdir($dir, 0700));
try {
    mkdir("$original/$state", 0700, true);
    mkdir($target, 0700);
    file_put_contents("$original/$state/wal", 'old samples');
    foreach (['move', 'undo', 'before_marker', 'external_revision', 'external_edit'] as $case) {
        Config::$model = $before;
        Runtime::receipt($before);
        Candidates::write("$dir/active.json", $old);
        Candidates::write($marker, $prior);
        Candidates::write("$dir/journal.json", ['phase' => 'stopped'] + $transaction);
        if ($case !== 'before_marker') {
            try {
                (new \ReflectionMethod(Runtime::class, 'copyStorage'))->invoke(null, $transaction);
                throw new LogicException('Did not interrupt the move');
            } catch (Interrupted) {
                Candidates::check(Config::$model['alloy']['general']['storage'] === $target);
            }
        }
        if ($case === 'undo') {
            Runtime::receipt(Config::$model);
            Config::$interruptUndo = true;
            try {
                Runtime::control('recover', '');
                throw new LogicException('Did not interrupt rollback');
            } catch (Interrupted) {
                Config::$interruptUndo = false;
            }
        }
        if (str_starts_with($case, 'external')) {
            if ($case === 'external_revision') {
                Config::$model['revision'] = 'external';
            } else {
                Config::$model['alloy']['fleet']['token'] = 'changed';
            }
            $external = Config::$model;
            try {
                Runtime::control('recover', '');
                throw new LogicException('External restore mistaken for internal move');
            } catch (DomainException) {
                Candidates::check(Config::$model === $external && is_file("$dir/restore.json") && !is_file("$dir/active.json"));
            }
            unlink("$dir/restore.json");
        } else {
            try {
                Candidates::check(Runtime::control('recover', '') === 'failed-stopped');
            } catch (DomainException $e) {
                throw new LogicException("Lost uncommitted $case journal during receipt check", 0, $e);
            }
            Candidates::check(Config::$model === $before && Candidates::read($marker) === $prior
                && Candidates::read("$dir/active.json") === $old && !file_exists("$dir/journal.json")
                && !file_exists("$dir/restore.json") && file_get_contents("$original/$state/wal") === 'old samples');
            Candidates::check(!(new \ReflectionMethod(Runtime::class, 'restored'))->invoke(null, $before));
        }
        if (is_dir("$target/$state")) {
            unlink("$target/$state/wal");
            rmdir("$target/$state");
        }
    }
    echo "Move and undo interruptions restored stopped state. External revisions and edits rejected\n";
    $before['alloy']['general'] += ['enabled' => true, 'mode' => 'fleet', 'user' => 'alloy'];
    $before['alloy']['fleet'] += ['url' => 'https://fleet.invalid', 'username' => 'test'];
    $prior['identity'] = (new \ReflectionMethod(Runtime::class, 'identity'))->invoke(null, $before['alloy']);
    Config::$model = $before;
    Runtime::receipt($before);
    Candidates::write("$dir/active.json", $old);
    Candidates::write($marker, $prior);
    // Journals written without a request ID must not give the recovery job the
    // failed operation's result. A CLI operation can also have an explicit null ID.
    foreach ([[], ['request' => null]] as $owner) {
        $messages = [];
        $journal = $owner + ['phase' => 'starting', 'running' => false] + compact('old', 'new');
        Candidates::write("$dir/journal.json", $journal);
        $id = (new \ReflectionMethod(Runtime::class, 'uuid'))->invoke(null);
        $nonce = Candidates::nonce();
        Candidates::write("$dir/queue-$nonce.json", compact('id'));
        Candidates::write("$dir/job-$id.json", compact('nonce') + [
            'action' => 'recover', 'revision' => 'old', 'result' => 'pending', 'target' => null,
            'journal' => (new \ReflectionMethod(Runtime::class, 'digest'))->invoke(null, $journal),
        ]);
        $actual = Runtime::control('work', $nonce);
        $operation = Runtime::status($id)['operation'];
        if ($actual !== 'succeeded' || $operation !== [
            'id' => $id, 'result' => 'succeeded', 'phase' => null, 'reason' => null,
        ] || $messages || is_file("$dir/journal.json") || Candidates::read("$dir/active.json") !== $old) {
            throw new LogicException("Guided recovery inherited an unrelated outcome ($actual)");
        }
    }
    echo "Guided recovery of an unowned journal completed without a false failure\n";
    $ample = 1024 ** 3;
    $diagnosticMismatches = [];
    foreach ([
        ['insufficient_space', 'checking_space', [16 * 1024 ** 2], 'conflict', null],
        ['space_unavailable', 'checking_space', [false], 'conflict', null],
        ['insufficient_space', 'checking_space', [$ample, 0], 'failed-stopped', null],
        ['validation_failed', 'validating', [$ample], 'failed', null],
        ['copy_failed', 'copying', [$ample, $ample], 'failed-stopped', null],
        ['copy_failed', 'copying', [$ample, $ample], 'failed-stopping', 'timeout'],
        ['copy_failed', 'copying', [$ample, $ample], 'failed', 'exception'],
    ] as [$reason, $phase, $space, $result, $rollbackFailure]) {
        $commands = $messages = [];
        $failCopy = $reason === 'copy_failed';
        Candidates::$error = $reason === 'validation_failed' ? new RuntimeException('sensitive validator text') : null;
        $id = (new \ReflectionMethod(Runtime::class, 'uuid'))->invoke(null);
        $nonce = Candidates::nonce();
        Candidates::write("$dir/queue-$nonce.json", compact('id'));
        Candidates::write("$dir/job-$id.json", compact('nonce', 'target') + [
            'action' => 'moveStorage', 'revision' => 'old', 'result' => 'pending',
        ]);
        $actual = Runtime::control('work', $nonce);
        $expectsStop = $result === 'failed-stopped' || $rollbackFailure !== null;
        if ($actual !== $result || !empty($space) || ($expectsStop !== in_array('/bin/pgrep', $commands))) {
            throw new LogicException("Wrong ordering or outcome for $reason ($actual)");
        }
        $initialLog = [['alloy', LOG_ERR, "operation=moveStorage result=$result phase=$phase reason=$reason"]];
        if ($rollbackFailure === null) {
            Candidates::check(Runtime::status($id)['operation'] == compact('id', 'result', 'reason', 'phase'));
            Candidates::check($messages === $initialLog);
        } else {
            Candidates::check($savedCause === ['pending', 'copying', 'copy_failed']);
            $initialStatus = Runtime::status($id);
            Candidates::check($initialStatus['recoverable'] && is_file("$dir/journal.json"));
            $jobPath = "$dir/job-$id.json";
            $jobFields = compact('result', 'reason', 'phase');
            $initialJob = array_intersect_key(Candidates::read($jobPath), $jobFields);
            $initialLogsMatch = $messages === $initialLog;
            Candidates::check(Runtime::control('recover', '') === 'failed-stopped');
            $recoveredStatus = Runtime::status($id);
            Candidates::check(!$recoveredStatus['recoverable']);
            $recoveredJob = array_intersect_key(Candidates::read($jobPath), $jobFields);
            $recoveredFields = ['result' => 'failed-stopped'] + $jobFields;
            $recoveredLog = ['alloy', LOG_ERR, "operation=moveStorage result=failed-stopped phase=$phase reason=$reason"];
            if ($initialStatus['operation'] != ['id' => $id] + $jobFields || $initialJob != $jobFields
                || $recoveredStatus['operation'] != ['id' => $id] + $recoveredFields || $recoveredJob != $recoveredFields
                || !$initialLogsMatch || !in_array($messages, [$initialLog, [...$initialLog, $recoveredLog]], true)) {
                $diagnosticMismatches[] = "Rollback $rollbackFailure masked copying/copy_failed: "
                    . "worker={$initialJob['phase']}/{$initialJob['reason']}, "
                    . "recovered={$recoveredJob['phase']}/{$recoveredJob['reason']} or incorrect API/syslog";
            }
        }
        Candidates::check(Config::$model === $before && Candidates::read("$dir/active.json") === $old
            && Candidates::read($marker) === $prior && !file_exists("$dir/journal.json")
            && file_get_contents("$original/$state/wal") === 'old samples');
        if ($failCopy) {
            Candidates::check(file_get_contents("$target/$state/wal") === 'partial copy');
            unlink("$target/$state/wal");
            rmdir("$target/$state");
        } else {
            Candidates::check(scandir($target) === ['.', '..']);
        }
    }
    if ($diagnosticMismatches) {
        throw new LogicException(implode("\n", $diagnosticMismatches));
    }
    echo "Move checked capacity before stop and again offline. Copy diagnostics survived rollback retries\n";
    // A worker and the status-only API must not project arbitrary exceptions or stale diagnostics.
    $messages = [];
    Candidates::$error = new DomainException('private validator message');
    $id = (new \ReflectionMethod(Runtime::class, 'uuid'))->invoke(null);
    $nonce = Candidates::nonce();
    Candidates::write("$dir/queue-$nonce.json", compact('id'));
    Candidates::write("$dir/job-$id.json", compact('nonce') + [
        'action' => 'apply', 'revision' => 'old', 'target' => null, 'result' => 'pending',
    ]);
    Candidates::check(Runtime::control('work', $nonce) === 'conflict');
    Candidates::check($messages === [['alloy', LOG_ERR, 'operation=apply result=conflict phase=validating reason=validation_failed']]);
    $job = Candidates::read("$dir/job-$id.json");
    Candidates::check($job['phase'] === 'validating' && $job['reason'] === 'validation_failed');
    Candidates::write("$dir/job-$id.json", ['reason' => 'private-reason', 'phase' => 'private-phase'] + $job);
    $operation = Runtime::status($id)['operation'];
    Candidates::check($operation['reason'] === null && $operation['phase'] === null);
    echo "Apply diagnostics used fixed codes in the job, API and log\n";
} finally {
    foreach ([$original, $target] as $root) {
        if (is_dir("$root/$state")) {
            unlink("$root/$state/wal");
            rmdir("$root/$state");
        }
        rmdir($root);
    }
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
