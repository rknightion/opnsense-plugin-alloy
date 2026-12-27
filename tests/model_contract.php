<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Settings;

$app = __DIR__ . '/../src/opnsense/mvc/app';
require_once __DIR__ . '/../tools/renderer-bootstrap.php';
loadAlloyRenderer("$app/library/OPNsense/Alloy");
require_once "$app/library/OPNsense/Alloy/Settings.php";

function verifyModel(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Settings contract violated');
    }
}

function rejectEdit(array $old, array $request, string $expected): void
{
    try {
        Settings::edit($old, $request, false);
    } catch (InvalidArgumentException | DomainException $failure) {
        verifyModel($failure->getMessage() === $expected);
        return;
    }
    throw new RuntimeException("Expected $expected");
}

$acl = simplexml_load_file("$app/models/OPNsense/Alloy/ACL/ACL.xml");
$roles = [];
foreach ($acl as $key => $role) {
    $paths = array_map('strval', $role->xpath('patterns/pattern'));
    sort($paths);
    verifyModel(!isset($roles[$key]));
    $roles[$key] = [(string)$role->authority, $paths];
}
ksort($roles);
verifyModel($roles === [
    'page-services-alloy' => ['unrestricted', [
        'api/alloy/service/*', 'api/alloy/settings/*', 'ui/alloy', 'ui/alloy/status',
    ]],
    'page-status-alloy' => ['limited', ['api/alloy/service/status', 'ui/alloy/status']],
]);

$schema = simplexml_load_file("$app/models/OPNsense/Alloy/Alloy.xml")->items;
foreach (array_merge(array_values(Settings::SECRETS), ['environmentValues']) as $name) {
    verifyModel((string)$schema->$name['type'] === 'UpdateOnlyTextField');
}
$initial = ['revision' => '0', 'state' => '', 'alloy' => Renderer::defaults()];
$general = $initial['alloy']['general'];
verifyModel($general['enabled'] === false && $general['mode'] === 'fleet' && $general['user'] === 'alloy'
    && $general['address'] === '127.0.0.1' && $general['port'] === 12345
    && $general['stability'] === 'generally-available' && $general['live_debugging'] === false
    && $general['pprof'] === false && $general['support_bundle'] === false);
verifyModel($initial['alloy']['fleet']['share_token'] === false
    && $initial['alloy']['metrics']['enabled'] === false && $initial['alloy']['logs']['enabled'] === false);
$fleet = json_decode(file_get_contents(__DIR__ . '/fixtures/fleet.json'), true, flags: JSON_THROW_ON_ERROR);
$request = ['expected_revision' => '0', 'alloy' => $fleet];
rejectEdit($initial, $request, 'fleet.acknowledgement_required');
[$first, $preview] = Settings::edit($initial, $request + ['acknowledge_fleet' => true], false);
[$blank, $private] = Settings::split($first['alloy']);
verifyModel(!str_contains(json_encode([$blank['environment'], $preview]), 'CANARY'));
verifyModel($blank['fleet']['token'] === '' && $private['fleet.token'] === 'ENROL_CANARY');
$id = array_key_first($fleet['environment']);
$partial = ['expected_revision' => '0', 'alloy' => [
    'fleet' => ['token' => '', 'attributes' => ['new' => 'replacement']],
    'environment' => [$id => ['value' => '']],
]];
[$after] = Settings::edit($first, $partial + ['clear' => ['fleet.write_token'], 'acknowledge_fleet' => true], false);
verifyModel($after['alloy']['fleet']['write_token'] === '' && $after['alloy']['fleet']['token'] === 'ENROL_CANARY');
verifyModel($after['alloy']['fleet']['attributes'] === ['new' => 'replacement']);
verifyModel($after['alloy']['environment'][$id]['value'] === 'LOCAL_CANARY');
$base = ['expected_revision' => '0'];
rejectEdit($after, $request + ['clear' => ['fleet.token']], 'secret');
rejectEdit($after, $partial + ['clear' => ['fleet.token']], 'fleet.token');
rejectEdit($after, $base + ['alloy' => ['fleet' => ['trust' => 'client']]], 'field');
rejectEdit($after, $base + ['alloy' => ['general' => ['user' => 'root']]], 'fleet.acknowledgement_required');
rejectEdit($after, $base + ['alloy' => ['environment' => [$id => ['scope' => 'fleet']]]], 'fleet.acknowledgement_required');
rejectEdit($after, ['expected_revision' => 'changed'] + $request, 'stale_revision');
[$removed] = Settings::edit($after, $base + ['alloy' => ['environment' => [$id => null]]], false);
verifyModel($removed['alloy']['environment'] === []);
$local = json_decode(file_get_contents(__DIR__ . '/fixtures/local.json'), true, flags: JSON_THROW_ON_ERROR);
$local['general']['http_user'] = 'reader';
$local['general']['http_password'] = 'HTTP_CANARY';
[$active] = Settings::edit($initial, $base + ['alloy' => $local], false);
foreach (['general.http_password', 'metrics.token', 'logs.token'] as $key) {
    [$section, $field] = explode('.', $key);
    $empty = [$section => [$field => '']];
    [$retained, $result] = Settings::edit($active, $base + ['alloy' => $empty], false);
    [$public, $private] = Settings::split($retained['alloy']);
    verifyModel($public[$section][$field] === '' && $private[$key] === $local[$section][$field]
        && !str_contains(json_encode([$public, $result], JSON_THROW_ON_ERROR), 'CANARY'));
    // Clear one value with its consumer disabled, leaving every other value intact.
    $empty[$section] += $section === 'general' ? ['http_user' => ''] : ['enabled' => false];
    [$cleared] = Settings::edit($retained, $base + ['alloy' => $empty, 'clear' => [$key]], false);
    $private[$key] = '';
    verifyModel(Settings::split($cleared['alloy'])[1] === $private);
}
foreach (['host', 'enabled'] as $field) {
    [$disabled, $view] = Settings::edit($active, $base + ['alloy' => ['metrics' => [$field => false]]], false);
    verifyModel(!in_array('metrics.host.relabel', $view['blocks'], true));
    [$resumed] = Settings::edit($disabled, $base + ['alloy' => ['metrics' => [$field => true]]], false);
    verifyModel($active === $resumed);
}
$unknown = array_key_first($local['customisations']);
rejectEdit($disabled, $base + ['alloy' => ['customisations' => [$unknown => ['target' => 'metrics.invalid']]]],
    'customisations.target');
echo "Model, secret updates, enrolment and revision checks passed\n";
