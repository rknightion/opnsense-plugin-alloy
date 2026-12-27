<?php

// SPDX-License-Identifier: BSD-2-Clause
// Only via browser.cjs on the stopped, isolated acceptance guest. No concurrent writers.
// php -d allow_url_fopen=1 tests/lab/browser.php --disposable-guest <transport argument>

declare(strict_types=1);

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Config;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Runtime;
use OPNsense\Alloy\Settings;

require_once __DIR__ . '/api_secrets.php';
require_once __DIR__ . '/acceptance.php';

/** Field order varies when an upgrade appends a new default to a saved model. */
function orderedModel(array $model): array
{
    foreach ($model as $key => $value) {
        if (is_array($value)) {
            $model[$key] = orderedModel($value);
        }
    }
    if (!array_is_list($model)) {
        ksort($model);
    }
    return $model;
}

function browserFixture(): array
{
    $base = Config::locked(fn() => Config::snapshot());
    $model = $base['alloy'];
    $run = $model['metrics']['labels']['lab_run'] ?? '';
    $address = $model['metrics']['targets']['10000000-0000-4000-8000-000000000001']['address'] ?? '';
    verifyApi(preg_match('/^[a-f0-9]{24}$/D', $run) && preg_match('/^127\.0\.0\.1:\d{1,5}$/D', $address),
        'Requires synthetic acceptance receiver');
    $expected = acceptanceSettings($run, $address, Candidates::PUBLIC_DIR . "/acceptance-$run.log");
    // The optional lifecycle rehearsal leaves the log level at debug.
    if ($model['general']['log_level'] === 'debug') {
        $expected['general']['log_level'] = 'debug';
    }
    verifyApi(orderedModel($model) === orderedModel(array_replace_recursive(Renderer::defaults(), $expected)), 'Requires unchanged acceptance settings');
    $status = Runtime::status();
    verifyApi($status['process'] === 'stopped' && !$status['maintenance'] && !$status['restore_required']
        && !$status['recovery'], 'Requires stopped, settled acceptance guest');
    return $base;
}

/** Capture the page responses and an independent block list for comparison before restoring settings. */
function browserPage(Closure $call, array $snapshot): array
{
    $get = $call('get');
    [$model] = Settings::split($snapshot['alloy']);
    unset($model['fleet']['trust']);
    verifyApi(orderedModel($get['alloy']) === orderedModel($model) && $get['revision'] === $snapshot['revision'], 'Unexpected settings readback');
    // The certificate pickers might otherwise disclose the names of the donor VM's certificates.
    $get['certificates'] = $get['authorities'] = [];
    $status = $call('status');
    verifyApi($status['saved_revision'] === $get['revision'] && $status['process'] === 'stopped', 'Save affected service');
    $blocks = $call('blocks', ['expected_revision' => $get['revision'], 'alloy' => []]);
    verifyApi($blocks['result'] === 'ok', 'Unable to load saved blocks');
    return compact('get', 'status', 'blocks');
}

function browserRequest(array $before, string $argument, Closure $call): array
{
    if ($argument === 'get') {
        return browserPage($call, $before);
    }
    $request = json_decode(base64_decode($argument, true), true, 32, JSON_THROW_ON_ERROR);
    $action = $request['action'] ?? '';
    $body = $request['body'] ?? [];
    $keys = ['expected_revision', 'alloy', 'clear'];
    if ($action === 'set') {
        $keys[] = 'plan_if_required';
        verifyApi(($body['plan_if_required'] ?? null) === true, 'Expected conditional state planning on Save');
    }
    verifyApi(in_array($action, ['validate', 'set'], true) && array_keys($body) === $keys
        && $body['clear'] === [], 'Unexpected browser action');
    $expected = $before['alloy'];
    $expected['general']['stability'] = 'public-preview';
    $expected['general']['live_debugging'] = true;
    [$candidate] = Settings::edit($before, $body, false);
    verifyApi(orderedModel($candidate['alloy']) === orderedModel($expected), 'Browser sent unexpected settings');
    if ($action === 'validate') {
        $validate = $call('validate', $body);
        verifyApi($validate['result'] === 'ok' && $validate['validated'] === true && !isset($validate['state_plan']),
            'Unexpected validation result');
        return compact('validate');
    }
    try {
        $set = $call('set', $body);
        $saved = Config::locked(fn() => Config::snapshot());
        verifyApi($set['result'] === 'saved' && $set['revision'] !== $before['revision']
            && $saved['revision'] === $set['revision'] && orderedModel($saved['alloy']) === orderedModel($expected)
            && $saved['state'] === $before['state'], 'Wrong saved browser edit');
        return compact('set') + browserPage($call, $saved);
    } finally {
        // Restore the entire original plugin snapshot, including revision and queue identity.
        Runtime::writer(fn() => Config::locked(function () use ($before, $expected) {
            $current = Config::snapshot();
            if ($current === $before) {
                return;
            }
            verifyApi(orderedModel($current['alloy']) === orderedModel($expected) && $current['state'] === $before['state'],
                'Refusing to overwrite an unrelated edit');
            Config::restore($before);
            Runtime::receipt($before);
        }));
        verifyApi(Config::locked(fn() => Config::snapshot()) === $before, 'Browser fixture cleanup failed');
    }
}

try {
    verifyApi($argc === 3 && strlen($argv[2]) <= 32768, 'Expected one bounded transport argument');
    $before = browserFixture(); // Reject other installations before creating any principals.
    $response = withFixtureAccounts(array_slice($argv, 0, 2), function ($host, $port, $ca, $admin, $reader) use ($before, $argv) {
        $hidden = [$admin['key'], $admin['secret'], $reader['key'], $reader['secret'], $before['alloy']['metrics']['token']];
        return browserRequest($before, $argv[2], fixtureTransport($host, $port, $ca, $admin, $reader, $hidden));
    });
    echo json_encode($response, JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof FixtureError ? $error->getMessage() : 'Browser fixture failed') . "\n");
    exit(1);
}
