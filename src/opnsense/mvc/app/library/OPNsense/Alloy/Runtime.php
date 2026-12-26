<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use OPNsense\Core\Backend;
use Throwable;

final class Runtime
{
    private const DIR = Candidates::PRIVATE_DIR;
    private const UUID = '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D';

    private static function lock(string $name, callable $fn): mixed
    {
        $stream = fopen(self::DIR . "/$name.lock", 'ce');
        Candidates::check($stream !== false);
        try {
            if (!flock($stream, LOCK_EX | LOCK_NB)) {
                throw new DomainException('busy');
            }
            return $fn();
        } finally {
            fclose($stream);
        }
    }

    private static function get(string $name): array
    {
        $file = self::DIR . "/$name.json";
        clearstatcache(true, $file);
        return file_exists($file) ? Candidates::read($file) : [];
    }

    private static function put(string $name, array $data): void
    {
        Candidates::write(self::DIR . "/$name.json", $data);
    }

    private static function remove(string $name): void
    {
        $file = self::DIR . "/$name.json";
        if (file_exists($file)) {
            Candidates::check(unlink($file));
            Candidates::sync(dirname($file));
        }
    }

    private static function digest(array $values): string
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = [self::digest($value)];
            }
        }
        ksort($values);
        return hash('sha256', serialize($values));
    }

    private static function checkReceipt(array $snapshot): bool
    {
        $receipt = self::get('receipt');
        if (($receipt || $snapshot['revision'] !== '0' || self::get('active'))
            && ($receipt['digest'] ?? '') !== self::digest($snapshot)) {
            self::put('restore', ['revision' => $snapshot['revision']]);
        }
        if (self::get('restore')) {
            self::remove('active');
            self::remove('journal');
            self::remove('rejected');
            return false;
        }
        return true;
    }

    public static function writer(callable $fn): mixed
    {
        Candidates::init();
        return self::lock('writer', function () use ($fn) {
            if (self::get('maintenance')) {
                throw new DomainException('maintenance');
            }
            self::checkReceipt(Config::snapshot());
            return $fn();
        });
    }

    /** Called by the settings writer only after a successful save and reread. */
    public static function receipt(array $snapshot): void
    {
        self::put('receipt', ['digest' => self::digest($snapshot)]);
    }

    private static function uuid(): string
    {
        $hex = Candidates::nonce();
        $hex[12] = '4';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }

    private static function identity(array $model): string
    {
        $mode = $model['general']['mode'];
        $keys = $mode === 'fleet' ? ['fleet'] : ['metrics', 'logs'];
        $identity = [$mode];
        foreach ($keys as $key) {
            $section = $model[$key];
            $identity[] = [$section['url'], $section['username'], $section['id'] ?? ''];
        }
        return self::digest($identity);
    }

    private static function opaque(array $model): string
    {
        $mode = $model['general']['mode'];
        return self::digest([
            $mode === 'local' ? $model['customisations'] : [],
            Catalogue::environment($mode, $model['environment']),
        ]);
    }

    private static function actions(array $old, array $candidate): array
    {
        $before = $old['alloy'];
        $after = $candidate['alloy'];
        if (empty($old['state'])) {
            return [];
        }
        if ($before['general']['storage'] !== $after['general']['storage']) {
            throw new DomainException('move_required');
        }
        if (self::identity($before) !== self::identity($after)) {
            return ['fresh'];
        }
        return self::opaque($before) === self::opaque($after) ? [] : ['fresh', 'retain'];
    }

    public static function plan(array $existing, array $candidate): array
    {
        $actions = self::actions($existing, $candidate);
        if (!$actions) {
            return [];
        }
        Candidates::init();
        $id = Candidates::nonce();
        self::put("plan-$id", [
            'digest' => self::digest([$existing, $candidate]), 'expires' => time() + 300, 'state' => self::uuid(),
        ]);
        return ['state_plan' => $id, 'state_actions' => $actions];
    }

    /** Under the writer lock, consume a plan once, even if persistence later fails. */
    public static function select(array $existing, array $candidate, ?string $plan, ?string $action): string
    {
        $actions = self::actions($existing, $candidate);
        if (!$actions) {
            return ($existing['state'] ?? '') ?: self::uuid();
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $plan ?? '') && in_array($action, $actions, true)) {
            $saved = self::get("plan-$plan");
            if ($saved && $saved['expires'] >= time() && $saved['digest'] === self::digest([$existing, $candidate])) {
                self::remove("plan-$plan");
                return $action === 'retain' ? $existing['state'] : $saved['state'];
            }
        }
        throw new DomainException('state_conflict');
    }
}
