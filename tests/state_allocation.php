<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use LogicException;
use RuntimeException;

define('ALLOCATION_DIR', realpath(sys_get_temp_dir()) . '/alloy-state-' . bin2hex(random_bytes(8)));
$lib = __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy';
require_once "$lib/Renderer.php";
require_once "$lib/Runtime.php";

final class Interrupted extends RuntimeException {}
final class Refused extends RuntimeException {}

// Keep the real directory operations, substituting only the appliance privileges,
// service-account accessibility command and private persistence boundary.
function fileowner(string $path): int
{
    return 0;
}

function chown(string $path, string $user): bool
{
    return is_dir($path) && $user === 'alloy';
}

function proc_open(array $args, array $descriptors, &$pipes)
{
    return \proc_open(['/usr/bin/true'], $descriptors, $pipes);
}

final class Candidates
{
    public const BASE = ALLOCATION_DIR . '/management';
    public const PRIVATE_DIR = ALLOCATION_DIR;
    public const SCRIPTS = ALLOCATION_DIR;
    public static string $interrupt = '';
    public static string $target;

    public static function check(bool $condition): void
    {
        if (!$condition) {
            throw new Refused('Allocation refused');
        }
    }

    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function write(string $file, array $record): void
    {
        self::check(file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR)) !== false);
        if (self::$interrupt === 'before_publish' && !file_exists(self::$target)) {
            throw new Interrupted();
        }
    }

    public static function sync(string $directory): void
    {
        $dir = fopen($directory, 'r');
        self::check(fsync($dir) && fclose($dir));
        if (self::$interrupt === 'after_publish' && $directory === dirname(self::$target) && is_dir(self::$target)) {
            throw new Interrupted();
        }
    }
}

function refuse(callable $operation): void
{
    try {
        $operation();
    } catch (Refused) {
        return;
    }
    throw new LogicException('Accepted unrelated storage');
}

function cleanup(string $path): void
{
    foreach (array_diff(scandir($path), ['.', '..']) as $item) {
        $child = "$path/$item";
        if (is_dir($child) && !is_link($child)) {
            cleanup($child);
        } else {
            unlink($child);
        }
    }
    rmdir($path);
}

Candidates::check(mkdir(ALLOCATION_DIR, 0700));
try {
    $method = new \ReflectionMethod(Runtime::class, 'state');
    $model = Renderer::defaults();
    $root = $model['general']['storage'] = ALLOCATION_DIR . '/storage';
    Candidates::check(mkdir($root, 0700));
    foreach (['after_publish', 'before_publish', 'collision', 'replaced', 'populated', 'preexisting'] as $case) {
        $uuid = '10000000-0000-4000-8000-' . bin2hex(random_bytes(6));
        $target = Candidates::$target = "$root/$uuid";
        $snapshot = ['alloy' => $model, 'state' => $uuid];
        $allocate = fn() => $method->invoke(null, $snapshot, true);
        if ($case === 'preexisting') {
            mkdir($target, 0700);
            refuse($allocate);
            continue;
        }
        Candidates::$interrupt = in_array($case, ['before_publish', 'collision'], true) ? 'before_publish' : 'after_publish';
        try {
            $allocate();
            throw new LogicException('Did not reach allocation interruption');
        } catch (Interrupted) {
            Candidates::$interrupt = '';
        }
        if ($case === 'collision') {
            file_put_contents($target, 'unrelated');
            refuse($allocate);
            Candidates::check(file_get_contents($target) === 'unrelated');
        } elseif ($case === 'replaced') {
            rename($target, "$target.original");
            mkdir($target, 0700);
            refuse($allocate);
        } elseif ($case === 'populated') {
            file_put_contents("$target/queue", 'unrelated');
            refuse($allocate);
            Candidates::check(file_get_contents("$target/queue") === 'unrelated');
        } else {
            try {
                $allocate();
            } catch (Refused $e) {
                throw new LogicException("Retry refused the saved UUID after $case", 0, $e);
            }
            $method->invoke(null, $snapshot, false);
            Candidates::check(is_dir($target) && scandir($target) === ['.', '..']);
        }
    }
    echo "Interrupted allocations resumed. Unrelated paths, replacements and populated queues refused\n";
} finally {
    cleanup(ALLOCATION_DIR);
}
