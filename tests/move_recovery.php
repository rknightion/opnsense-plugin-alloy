<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use LogicException;
use RuntimeException;

define('MOVE_DIR', realpath(sys_get_temp_dir()) . '/alloy-move-' . bin2hex(random_bytes(8)));
require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Runtime.php';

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
    public const PRIVATE_DIR = MOVE_DIR;
    public const BINARY = MOVE_DIR . '/alloy';

    public static function init(): void {}
    public static function sync(string $dir): void {}
    public static function discard(string $id): void {}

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

// No collector exists here. The recovery of a stopped generation must never launch one.
function proc_open(array $args, array $descriptors, &$pipes)
{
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
