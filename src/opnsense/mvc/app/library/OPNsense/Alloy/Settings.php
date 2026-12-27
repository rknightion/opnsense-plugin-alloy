<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use InvalidArgumentException;

final class Settings
{
    private const HTTP_FIELD = 'httpPassword';
    public const SECRETS = [
        'general.http_password' => self::HTTP_FIELD,
        'fleet.token' => 'fleetToken',
        'fleet.write_token' => 'writeToken',
        'metrics.token' => 'metricsToken',
        'logs.token' => 'logsToken',
    ];
    private const ROWS = ['metrics.targets', 'logs.files', 'arguments', 'environment', 'customisations'];

    /** Separate all update-only values from the sections rendered to a client. */
    public static function split(array $model): array
    {
        $private = [];
        foreach (self::SECRETS as $key => $field) {
            [$section, $name] = explode('.', $key);
            $private[$key] = $model[$section][$name];
            $model[$section][$name] = '';
        }
        foreach ($model['environment'] as $id => $row) {
            $private["environment.$id.value"] = $row['value'] ?? '';
            $model['environment'][$id]['value'] = '';
        }
        return [$model, $private];
    }

    /** Replace names and lists as units. Patch row collections by immutable UUID. */
    private static function rows(array $old, array $patch): array
    {
        foreach ($patch as $id => $row) {
            Catalogue::check(
                is_string($id) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id),
                'row'
            );
            if ($row === null) {
                unset($old[$id]);
            } else {
                Catalogue::check(is_array($row), 'row');
                $old[$id] = $row + ($old[$id] ?? []);
            }
        }
        return $old;
    }

    private static function merge(array $old, array $patch, array $clear): array
    {
        Catalogue::check(!array_diff_key($patch, $old) && array_is_list($clear), 'request');
        $model = $old;
        foreach ($patch as $section => $values) {
            Catalogue::check(is_array($values), 'section');
            if (in_array($section, self::ROWS, true)) {
                $model[$section] = self::rows($old[$section], $values);
                continue;
            }
            foreach ($values as $name => $value) {
                $key = "$section.$name";
                Catalogue::check($key !== 'fleet.trust' && array_key_exists($name, $old[$section]), 'field');
                if (in_array($key, self::ROWS, true)) {
                    Catalogue::check(is_array($value), 'row');
                    $value = self::rows($old[$section][$name], $value);
                }
                $model[$section][$name] = $value;
            }
        }
        [, $prior] = self::split($old);
        [, $current] = self::split($model);
        foreach ($clear as $key) {
            Catalogue::check(is_string($key) && array_key_exists($key, $current), 'clear');
        }
        foreach ($current as $key => $value) {
            $parts = explode('.', $key);
            $submitted = count($parts) === 2 ? ($patch[$parts[0]][$parts[1]] ?? '')
                : ($patch['environment'][$parts[1]]['value'] ?? '');
            $remove = in_array($key, $clear, true);
            Catalogue::check(is_string($value) && is_string($submitted) && (!$remove || $submitted === ''), 'secret');
            $value = $remove ? '' : ($value === '' ? ($prior[$key] ?? '') : $value);
            if (count($parts) === 2) {
                $model[$parts[0]][$parts[1]] = $value;
            } else {
                $model['environment'][$parts[1]]['value'] = $value;
            }
        }
        foreach ($model['customisations'] as $row) {
            Catalogue::check(is_string($row['text'] ?? null) && strlen($row['text']) <= 65536, 'customisations.text');
        }
        Catalogue::check(strlen(json_encode($model, JSON_THROW_ON_ERROR)) <= 1048576, 'model.size');
        return $model;
    }

    public static function trust(array $model, array $names): string
    {
        $fleet = $model['fleet'];
        sort($names);
        return hash('sha256', json_encode([
            $fleet['url'], $fleet['username'], $fleet['id'], $fleet['ca_ref'], $model['general']['user'], $names,
        ], JSON_THROW_ON_ERROR));
    }

    public static function edit(array $snapshot, array $request, bool $review): array
    {
        $keys = [
            'expected_revision', 'alloy', 'clear', 'acknowledge_fleet',
            'state_plan', 'state_action', 'plan_if_required',
        ];
        Catalogue::check(!array_diff_key($request, array_flip($keys))
            && is_string($request['expected_revision'] ?? null)
            && is_array($request['alloy'] ?? null) && is_array($request['clear'] ?? [])
            && is_bool($request['acknowledge_fleet'] ?? false) && is_string($request['state_plan'] ?? '')
            && is_string($request['state_action'] ?? ''), 'request');
        if (array_key_exists('plan_if_required', $request)) {
            Catalogue::check(is_bool($request['plan_if_required']) && !array_key_exists('state_plan', $request)
                && !array_key_exists('state_action', $request), 'request');
        }
        if ($snapshot['revision'] !== $request['expected_revision']) {
            throw new DomainException('stale_revision');
        }
        $model = self::merge($snapshot['alloy'], $request['alloy'], $request['clear'] ?? []);
        $enabled = $model['general']['enabled'];
        $render = Renderer::render($model, !$review && $enabled);
        $names = array_keys($render['environment']);
        if ($model['general']['mode'] === 'fleet') {
            $trust = self::trust($model, $names);
            if ($request['acknowledge_fleet'] ?? false) {
                $model['fleet']['trust'] = $trust;
            } elseif ($trust !== $model['fleet']['trust']) {
                $model['fleet']['trust'] = '';
                if ($enabled && !$review) {
                    throw new InvalidArgumentException('fleet.acknowledgement_required');
                }
            }
        } else {
            $model['fleet']['trust'] = '';
        }
        $snapshot['alloy'] = $model;
        return [$snapshot, [
            'result' => 'ok', 'revision' => $snapshot['revision'], 'exposed' => $names,
            'blocks' => $render['blocks'], 'preview' => $render['preview'],
        ]];
    }
}
