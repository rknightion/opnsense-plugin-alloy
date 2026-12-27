<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use InvalidArgumentException;
use OPNsense\Core\Config as Core;
use RuntimeException;

final class Config
{
    public static function locked(callable $operation): mixed
    {
        $config = Core::getInstance();
        $config->lock();
        try {
            return $operation();
        } finally {
            $config->unlock();
        }
    }

    public static function snapshot(): array
    {
        $model = new Alloy();
        $values = Renderer::defaults();
        foreach ($values as $section => $defaults) {
            $field = $model->$section;
            if (!$field->isEmpty()) {
                $json = base64_decode($field->getValue(), true);
                if ($json === false || !is_array($data = json_decode($json, true, 64, JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('invalid_configuration');
                }
                $values[$section] = $data + $defaults;
            }
        }
        foreach (Settings::SECRETS as $path => $field) {
            [$section, $name] = explode('.', $path);
            $encoded = $model->$field->getValue();
            $values[$section][$name] = $encoded === '' ? '' : json_decode($encoded, true, 2, JSON_THROW_ON_ERROR);
        }
        $encoded = $model->environmentValues->getValue();
        $secrets = $encoded === '' ? [] : json_decode($encoded, true, 4, JSON_THROW_ON_ERROR);
        foreach ($values['environment'] as $id => $row) {
            $values['environment'][$id]['value'] = $secrets[$id] ?? '';
        }
        return ['revision' => (string)$model->revision ?: '0', 'state' => (string)$model->state, 'alloy' => $values];
    }

    /** Caller owns the global lock. Empty update-only fields must be removed explicitly. */
    public static function restore(array $snapshot): void
    {
        $model = new Alloy();
        $model->revision->setValue($snapshot['revision']);
        $model->state->setValue($snapshot['state']);
        [$public, $private] = Settings::split($snapshot['alloy']);
        foreach ($public as $section => $values) {
            Catalogue::check($model->$section->serialize($values), 'model.size');
        }
        $clear = [];
        foreach (Settings::SECRETS as $key => $field) {
            if ($private[$key] === '') {
                $clear[] = $field;
            } else {
                $model->$field->setValue(json_encode($private[$key], JSON_THROW_ON_ERROR));
            }
        }
        $environment = [];
        foreach ($public['environment'] as $id => $row) {
            $value = $private["environment.$id.value"];
            if ($value !== '') {
                $environment[$id] = $value;
            }
        }
        if ($environment) {
            $model->environmentValues->setValue(json_encode($environment, JSON_THROW_ON_ERROR));
        } else {
            $clear[] = 'environmentValues';
        }

        $config = Core::getInstance();
        if (!$model->serializeToConfig()) {
            throw new RuntimeException('persistence');
        }
        $node = $config->object()->OPNsense->Alloy;
        foreach ($clear as $name) {
            unset($node->$name);
        }
        if (self::snapshot() !== $snapshot) {
            throw new RuntimeException('serialization_mismatch');
        }
        $config->save('Grafana Alloy settings');
    }

    public static function remove(string $expected): void
    {
        Runtime::writer(fn() => self::locked(function () use ($expected) {
            if (self::snapshot()['revision'] !== $expected || $expected === '0') {
                throw new DomainException('stale_revision');
            }
            $config = Core::getInstance();
            unset($config->object()->OPNsense->Alloy);
            $config->save('Roll back Grafana Alloy import');
            Runtime::receipt(self::snapshot());
        }));
    }

    private static function revision(): string
    {
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }

    public static function move(string $target, string $revision): array
    {
        $snapshot = self::snapshot();
        Catalogue::check(Catalogue::path($target), 'general.storage');
        $snapshot['alloy']['general']['storage'] = $target;
        $snapshot['revision'] = $revision;
        self::restore($snapshot);
        return self::snapshot();
    }

    public static function certificate(string $ref): array
    {
        $config = Core::getInstance()->object();
        foreach (['cert', 'ca'] as $kind) {
            foreach ($config->$kind as $entry) {
                if ($ref === '' || (string)$entry->refid !== $ref) {
                    continue;
                }
                $pem = base64_decode((string)$entry->crt, true);
                Catalogue::check($pem && @openssl_x509_read($pem), 'certificate');
                if ($kind === 'ca') {
                    return ['cert' => $pem];
                }
                $key = base64_decode((string)$entry->prv, true);
                Catalogue::check($key && @openssl_x509_check_private_key($pem, $key), 'certificate');
                return ['cert' => $pem, 'key' => $key];
            }
        }
        throw new InvalidArgumentException('certificate');
    }

    public static function checkTrust(array $model, array $names): void
    {
        if ($model['general']['mode'] === 'fleet') {
            Catalogue::check(
                Settings::trust($model, $names) === $model['fleet']['trust'],
                'fleet.acknowledgement_required'
            );
        }
    }

    public static function read(): array
    {
        $snapshot = self::snapshot();
        [$model, $private] = Settings::split($snapshot['alloy']);
        $render = Renderer::render($snapshot['alloy'], false);
        $names = array_keys($render['environment']);
        $trusted = $model['general']['mode'] === 'fleet'
            && Settings::trust($model, $names) === $model['fleet']['trust'];
        unset($model['fleet']['trust']);
        $response = [
            'version' => 1, 'revision' => $snapshot['revision'], 'alloy' => $model,
            'is_set' => array_map(fn($value) => $value !== '', $private),
            'flags' => Catalogue::flags(), 'trusted' => $trusted, 'exposed' => $names,
            'blocks' => $render['blocks'],
        ];
        $config = Core::getInstance()->object();
        foreach (['cert' => 'certificates', 'ca' => 'authorities'] as $kind => $field) {
            $response[$field] = [];
            foreach ($config->$kind as $entry) {
                if ($kind === 'ca' || (string)$entry->prv !== '') {
                    $response[$field][(string)$entry->refid] = (string)$entry->descr;
                }
            }
        }
        return $response;
    }

    public static function submit(string $action, array $request): array
    {
        Catalogue::check(in_array($action, ['set', 'validate', 'preview', 'blocks'], true), 'request');
        Catalogue::check($action === 'set' || !array_key_exists('plan_if_required', $request), 'request');
        $prior = self::locked(fn() => self::snapshot());
        $review = in_array($action, ['preview', 'blocks'], true);
        [$draft, $result] = Settings::edit($prior, $request, $review);
        if ($review) {
            return $result;
        }
        $enabled = $draft['alloy']['general']['enabled'];
        // Only a write needs to pin the binary and certificate inputs across
        // validation. Always read them again under the writer and config locks.
        $dependencies = $enabled && $action === 'set' ? Candidates::dependencies($draft) : null;
        if ($enabled) {
            Candidates::validate($draft);
        }
        if ($action === 'validate') {
            return $result + ['validated' => $enabled] + Runtime::plan($prior, $draft);
        }
        return Runtime::writer(function () use ($prior, $draft, $dependencies, $request) {
            $saved = self::locked(function () use ($prior, $draft, $dependencies, $request) {
                if (
                    self::snapshot() !== $prior
                    || ($dependencies !== null && Candidates::dependencies($draft) !== $dependencies)
                ) {
                    throw new DomainException('stale_revision');
                }
                if ($request['plan_if_required'] ?? false) {
                    $plan = Runtime::plan($prior, $draft);
                    if ($plan) {
                        return $plan;
                    }
                }
                $draft['state'] = Runtime::select(
                    $prior,
                    $draft,
                    $request['state_plan'] ?? null,
                    $request['state_action'] ?? null
                );
                $draft['revision'] = self::revision();
                self::restore($draft);
                return $draft;
            });
            if (isset($saved['state_plan'])) {
                return ['result' => 'state_required', 'revision' => $prior['revision'],
                    'validated' => $draft['alloy']['general']['enabled']] + $saved;
            }
            $actual = self::locked(fn() => self::snapshot());
            if ($actual !== $saved) {
                throw new RuntimeException('save_mismatch');
            }
            Runtime::receipt($actual);
            return ['result' => 'saved', 'revision' => $actual['revision']];
        });
    }
}
