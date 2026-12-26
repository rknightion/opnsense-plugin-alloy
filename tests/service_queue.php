<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use LogicException;
use OPNsense\Core\Backend;
use RuntimeException;

// Use real files and Runtime's queue lock without requiring the appliance's root-owned spool.
define('QUEUE_FIXTURE', sys_get_temp_dir() . '/alloy-queue-' . bin2hex(random_bytes(12)));

final class Candidates
{
    public const PRIVATE_DIR = QUEUE_FIXTURE;

    public static function init(): void
    {
        self::check(is_dir(self::PRIVATE_DIR));
    }

    public static function check(bool $ok): void
    {
        if (!$ok) {
            throw new LogicException('Queue invariant failed');
        }
    }

    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function write(string $file, array $data): void
    {
        self::check(file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR)) !== false);
    }

    public static function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }
}

final class Config
{
    public static string $revision = 'saved';

    public static function snapshot(): array
    {
        return ['revision' => self::$revision];
    }
}

function expectConflict(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (DomainException $error) {
        Candidates::check($error->getMessage() === $reason);
        return;
    }
    throw new LogicException("Missing conflict $reason");
}

require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Runtime.php';

Candidates::check(mkdir(QUEUE_FIXTURE, 0700));
try {
    $id = '30000000-0000-4000-8000-000000000001';
    $request = ['request_id' => $id, 'expected_revision' => 'saved'];
    $retry = fn() => Runtime::enqueue('apply', $request);
    expectConflict(fn() => Runtime::enqueue('apply', ['expected_revision' => 'old'] + $request), 'stale');
    Candidates::check(!Backend::$calls);
    try {
        $retry();
        throw new LogicException('Accepted a failed dispatch');
    } catch (RuntimeException $e) {
        Candidates::check($e->getMessage() === 'backend_unavailable');
    }
    expectConflict(fn() => Runtime::enqueue('stop', $request), 'request_conflict');
    Candidates::check(count(Backend::$calls) === 1);
    Backend::$claim = true;
    $pending = $retry();
    if (count(Backend::$calls) !== 2) {
        throw new LogicException('Retry left the unclaimed operation pending without dispatch');
    }
    Candidates::check(Backend::$calls[0] === Backend::$calls[1]);
    Candidates::check($pending === ['operation_id' => $id, 'result' => 'pending']);
    Candidates::check($retry() === $pending && count(Backend::$calls) === 2);
    $file = QUEUE_FIXTURE . "/job-$id.json";
    Candidates::write($file, ['result' => 'succeeded'] + Candidates::read($file));
    Config::$revision = 'newer';
    Candidates::check($retry() === ['operation_id' => $id, 'result' => 'succeeded'] && count(Backend::$calls) === 2);
    echo "Unclaimed retry dispatched once, claimed and completed retries preserved identity\n";
    $recovery = ['request_id' => '30000000-0000-4000-8000-000000000002', 'expected_revision' => 'newer'];
    $submit = fn() => Runtime::enqueue('recover', $recovery);
    expectConflict($submit, 'no_recovery');
    Candidates::write(QUEUE_FIXTURE . '/journal.json', ['phase' => 'prepared']);
    Candidates::write(QUEUE_FIXTURE . '/maintenance.json', ['phase' => 'upgrading']);
    expectConflict($submit, 'busy');
    unlink(QUEUE_FIXTURE . '/maintenance.json');
    $lock = fopen(QUEUE_FIXTURE . '/service.lock', 'ce');
    Candidates::check(flock($lock, LOCK_EX));
    expectConflict($submit, 'busy');
    fclose($lock);
    expectConflict(fn() => Runtime::enqueue('apply', $recovery), 'busy');
    Candidates::check($submit()['result'] === 'pending');
    $claim = Candidates::read(QUEUE_FIXTURE . '/job-' . $recovery['request_id'] . '.json');
    Candidates::check(isset($claim['journal']) && strlen($claim['journal']) === 64);
    echo "Recovery bound to an idle interrupted journal and excluded during maintenance\n";
} finally {
    foreach (glob(QUEUE_FIXTURE . '/*') as $file) {
        unlink($file);
    }
    rmdir(QUEUE_FIXTURE);
}

namespace OPNsense\Core;

use OPNsense\Alloy\Candidates;

final class Backend
{
    public static array $calls = [];
    public static bool $claim = false;

    public function configdpRun(string $action, array $args): string
    {
        Candidates::check($action === 'alloy enqueue' && count($args) === 1);
        self::$calls[] = $args[0];
        $queue = QUEUE_FIXTURE . "/queue-$args[0].json";
        Candidates::check(is_file($queue));
        if (self::$claim) {
            // The worker has atomically taken the nonce before the acknowledgement is lost.
            Candidates::check(rename($queue, "$queue.claim"));
        }
        return '';
    }
}
