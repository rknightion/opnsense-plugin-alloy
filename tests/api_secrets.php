<?php

// SPDX-License-Identifier: BSD-2-Clause
// Invoke only through tests/lab/api_secrets.php on an isolated synthetic installation.

declare(strict_types=1);

use OPNsense\Alloy\Config;
use OPNsense\Alloy\Settings;

final class FixtureError extends RuntimeException
{
}

function verifyApi(bool $ok, string $message): void
{
    if (!$ok) {
        throw new FixtureError($message);
    }
}

/** The only HTTP destination is loopback. Verify the configured DNS identity and disable redirects. */
function fixtureTransport(string $host, int $port, string $ca, array $admin, array $reader, array $hidden): Closure
{
    return function (string $action, ?array $body = null, int $status = 200, bool $readonly = false)
        use ($host, $port, $ca, $admin, $reader, $hidden): array {
        $auth = $readonly ? $reader : $admin;
        $headers = [
            "Host: $host:$port", 'Accept: application/json',
            'Authorization: Basic ' . base64_encode($auth['key'] . ':' . $auth['secret']),
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $context = stream_context_create([
            'http' => [
                'method' => $body === null ? 'GET' : 'POST', 'header' => $headers, 'timeout' => 35,
                'follow_location' => 0, 'ignore_errors' => true,
                'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'cafile' => $ca],
        ]);
        $route = $action === 'status' ? 'service/status' : "settings/$action";
        $reply = @file_get_contents("https://127.0.0.1:$port/api/alloy/$route", false, $context);
        $line = http_get_last_response_headers()[0] ?? '';
        verifyApi(is_string($reply) && preg_match('/^HTTP\/[\d.]+ (\d{3})/', $line, $matches), "$action transport failed");
        verifyApi((int)$matches[1] === $status, "$action expected HTTP $status, received " . (int)$matches[1]);
        $data = json_decode($reply, true, 64, JSON_THROW_ON_ERROR);
        verifyApi(is_array($data), "$action response format");
        $decoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ($hidden as $secret) {
            verifyApi(!str_contains($decoded, $secret), "$action exposed a secret");
        }
        return $data;
    };
}

function exerciseSecrets(string $host, int $port, string $ca, array $admin, array $reader): void
{
    $before = Config::locked(fn() => Config::snapshot());
    $model = $before['alloy'];
    $revision = $before['revision'];
    verifyApi($model['general']['mode'] === 'local' || $revision === '0', 'Use a synthetic local or fresh model');
    verifyApi($model['fleet']['token'] === '' && $model['fleet']['write_token'] === '', 'Fleet slots already in use');
    $row = '87792251-4d84-41fe-b321-627673198432';
    verifyApi(!isset($model['environment'][$row]), 'Fixture row already in use');
    $keys = ['fleet.token', 'fleet.write_token', "environment.$row.value"];
    $values = array_map(fn() => 'fixture_' . bin2hex(random_bytes(16)), $keys);
    [, $original] = Settings::split($model);
    $hidden = array_merge($values, [$admin['key'], $admin['secret'], $reader['key'], $reader['secret']]);
    $call = fixtureTransport($host, $port, $ca, $admin, $reader, $hidden);
    $read = function (bool $present) use ($call, &$revision, $keys, $values, $row, $original): void {
        $response = $call('get');
        verifyApi($response['revision'] === $revision && $response['version'] === 1, 'Unexpected read revision');
        verifyApi(!isset($response['alloy']['fleet']['trust']), 'Trust digest exposed');
        foreach (['general.http_password', 'fleet.token', 'fleet.write_token', 'metrics.token', 'logs.token'] as $key) {
            [$section, $name] = explode('.', $key);
            verifyApi(($response['alloy'][$section][$name] ?? '') === '', 'Unmasked fixed field');
        }
        foreach ($response['alloy']['environment'] as $entry) {
            verifyApi(($entry['value'] ?? '') === '', 'Unmasked row');
        }
        verifyApi(isset($response['alloy']['environment'][$row]), 'Fixture row missing');
        $snapshot = Config::locked(fn() => Config::snapshot());
        [, $actual] = Settings::split($snapshot['alloy']);
        $expected = array_replace($original, array_combine($keys, $present ? $values : ['', '', '']));
        ksort($expected);
        ksort($actual);
        verifyApi($actual === $expected, 'Private values did not round-trip');
        foreach ($expected as $path => $value) {
            verifyApi(($response['is_set'][$path] ?? null) === ($value !== ''), 'Incorrect secret presence indicator');
        }
    };
    $save = function (array $patch, array $clear = []) use ($call, &$revision): void {
        $response = $call('set', ['expected_revision' => $revision, 'alloy' => $patch, 'clear' => $clear]);
        verifyApi($response['result'] === 'saved' && is_string($response['revision'])
            && $response['revision'] !== $revision, 'Missing committed revision');
        $revision = $response['revision'];
    };

    $start = $call('get');
    verifyApi($start['revision'] === $revision && $start['version'] === 1, 'Wrong API revision');
    $patch = [
        'general' => ['enabled' => false],
        'fleet' => ['token' => $values[0], 'write_token' => $values[1]],
        'environment' => [$row => ['name' => 'ALLOY_LAB_' . bin2hex(random_bytes(5)), 'scope' => 'fleet', 'value' => $values[2]]],
    ];
    $draft = ['expected_revision' => $revision, 'alloy' => $patch];
    // A stale request cannot commit a write even if the read-only gate regresses.
    foreach (['get' => null, 'set' => ['expected_revision' => 'stale', 'alloy' => []]] as $action => $body) {
        $denied = $call($action, $body, 403, true);
        verifyApi(($denied['message'] ?? '') === 'denied' && !isset($denied['alloy']), 'Read-only guard failed');
    }
    foreach (['blocks', 'preview', 'validate'] as $action) {
        $reply = $call($action, $draft);
        verifyApi($reply['result'] === 'ok' && $reply['revision'] === $revision
            && is_string($reply['preview']) && is_array($reply['blocks']), "$action contract");
    }
    $conflict = $call('set', $draft + ['clear' => [$keys[0]]], 422);
    verifyApi($conflict['message'] === 'secret', 'Replacement plus clear not rejected');
    try {
        $save($patch);
        $read(true);
        $stale = $call('set', ['expected_revision' => $before['revision'], 'alloy' => [], 'clear' => $keys], 409);
        verifyApi($stale['message'] === 'stale_revision', 'Wrong conflict category');
        $read(true);
        $save(['fleet' => ['token' => ''], 'environment' => [$row => ['value' => '']]]);
        $read(true);
        $save([], $keys);
        $read(false);
    } finally {
        if ($revision !== $before['revision']) {
            $save(['general' => ['enabled' => $model['general']['enabled']], 'environment' => [$row => null]],
                ['fleet.token', 'fleet.write_token']);
            $after = Config::locked(fn() => Config::snapshot());
            verifyApi($after['alloy'] === $model, 'Fixture cleanup did not restore settings');
        }
    }
}
