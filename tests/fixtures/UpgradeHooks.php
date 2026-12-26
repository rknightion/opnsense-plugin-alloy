<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

// Run the actual package coordinator against the recovery CLI's disposable tree.
define('HOOK_ROOT', getcwd());
require_once __DIR__ . '/../../src/opnsense/mvc/app/library/OPNsense/Alloy/Runtime.php';

final class Candidates
{
    public const PRIVATE_DIR = HOOK_ROOT . '/private';
    public const SCRIPTS = HOOK_ROOT;
    public const BINARY = HOOK_ROOT . '/alloy';

    public static function init(): void {}
    public static function sync(string $dir): void {}
    public static function check(bool $ok): void { requireRecovery($ok, 'Hook refused'); }
    public static function verify(string $id): void { self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id)); }
    public static function read(string $file): array
    {
        return json_decode(file_get_contents(str_replace('/usr/local/share/', HOOK_ROOT . '/share/', $file)), true, flags: JSON_THROW_ON_ERROR);
    }
    public static function write(string $file, array $data): void { record($file, $data); }
    public static function directory(string $dir): void
    {
        self::check(is_dir($dir) || mkdir($dir, 0700));
    }
}

final class Config
{
    public static function snapshot(): array { return ['revision' => 'original']; }
    public static function locked(callable $fn): mixed { return $fn(); }
}

function proc_open(array $args, array $descriptors, &$pipes)
{
    $command = match ($args[0]) {
        '/usr/bin/procstat' => ['/bin/echo', 'pid /usr/sbin/daemon'],
        '/bin/ps' => ['/bin/echo', 'daemon: os-alloy-original[123]'],
        '/bin/kill' => unlink('private/supervisor.pid') ? ['/usr/bin/true'] : ['/usr/bin/false'],
        '/bin/pgrep' => ['/usr/bin/false'],
        '/usr/local/bin/php' => [PHP_BINARY, ...array_slice($args, 1)],
        default => throw new \LogicException('Unexpected command during pre-upgrade'),
    };
    return \proc_open($command, $descriptors, $pipes);
}

function preHook(string $package, array $plan, bool $success): void
{
    putenv('PKG_NAME=' . $package);
    putenv('ALLOY_PLAN_ID=' . $plan['id']);
    putenv('ALLOY_PACKAGE_VERSION=' . $plan['packages'][$package]['version']);
    putenv('ALLOY_SCHEMA_MIN=1.0.0');
    putenv('ALLOY_SCHEMA_MAX=1.0.1');
    try {
        $result = Runtime::control('pre-upgrade', '');
    } catch (\RuntimeException|\JsonException $error) {
        if ($success) {
            throw $error;
        }
        return;
    }
    requireRecovery($success && $result === 'succeeded', 'Pre-hook accepted an incomplete backup');
}

function failedPreparation(array $plan): void
{
    $dir = 'private/recovery/' . $plan['id'];
    mkdir($dir, 0700, true);
    // The helper cannot link the old archive, and the saved generation cannot resume.
    touch("$dir/alloy-runtime-" . $plan['previous']['alloy-runtime'] . '.pkg');
    mkdir('private/original', 0700);
    file_put_contents('private/original/snapshot.json', '{');
    $storage = HOOK_ROOT . '/00000000-1111-4222-8333-444444444444';
    mkdir($storage, 0700);
    file_put_contents("$storage/sample", 'queued');
    file_put_contents('private/supervisor.pid', '123');
    record('private/process.json', ['generation' => 'original']);
    record('private/active.json', ['generation' => 'original', 'storage' => $storage]);
    Runtime::receipt(Config::snapshot());
    preHook('alloy-runtime', $plan, false);
    $marker = Candidates::read('private/maintenance.json');
    requireRecovery($marker['running'] && !isset($marker['started']) && !file_exists("$dir/snapshot.json")
        && !is_file('private/upgrade-plan.json') && !is_file('private/supervisor.pid'), 'Wrong failed backup state');
    preHook('alloy-runtime', $plan, false);
    requireRecovery(Candidates::read('private/maintenance.json') === $marker, 'Retry changed maintenance');
}
