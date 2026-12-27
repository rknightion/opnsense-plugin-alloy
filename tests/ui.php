<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Renderer;

$app = __DIR__ . '/../src/opnsense/mvc/app';
require_once __DIR__ . '/../tools/renderer-bootstrap.php';
loadAlloyRenderer("$app/library/OPNsense/Alloy");

function checkForm(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$view = file_get_contents("$app/views/OPNsense/Alloy/index.volt");
$menu = simplexml_load_file("$app/models/OPNsense/Alloy/Menu/Menu.xml");
$items = $menu->Services->Alloy;
checkForm((string)$items->Settings['url'] === '/ui/alloy'
    && (string)$items->Status['url'] === '/ui/alloy/status'
    && (string)$items->LogFile['url'] === '/ui/diagnostics/log/core/alloy', 'Missing Alloy service navigation');
$acl = simplexml_load_file("$app/models/OPNsense/Alloy/ACL/ACL.xml");
$widget = simplexml_load_file("$app/../../www/js/widgets/Metadata/Alloy.xml")->alloy;
$patterns = (array)$acl->{'page-status-alloy'}->patterns->pattern;
sort($patterns);
checkForm((string)$acl->{'page-status-alloy'}->authority === 'limited'
    && $patterns === ['api/alloy/service/status', 'ui/alloy/status'], 'Unexpected read-only permissions');
checkForm((string)$widget->link === (string)$items->Status['url']
    && (array)$widget->endpoints->endpoint === ['/api/alloy/service/status']
    && is_file("$app/../../www/js/widgets/" . $widget->filename), 'Widget must use the read-only endpoint and link');
foreach ($acl->xpath('//pattern') as $pattern) {
    checkForm(preg_match('~^(ui|api)/alloy(/|$)~D', (string)$pattern) === 1, 'Alloy cannot grant access to diagnostic logs');
}
$defaults = Renderer::defaults();
$seen = [];
foreach (['general', 'fleet', 'metrics', 'logs', 'advanced'] as $section) {
    $form = simplexml_load_file("$app/controllers/OPNsense/Alloy/forms/$section.xml");
    checkForm(str_contains($view, "'fields':{$section}Form"), "Missing $section form");
    foreach ($form->field as $field) {
        $id = (string)$field->id;
        $type = (string)$field->type;
        if ($type === 'header') {
            continue;
        }
        checkForm(!isset($seen[$id]) && str_starts_with($id, "$section."), "Invalid or repeated control $id");
        $seen[$id] = true;
        if ($id === 'advanced.target') {
            checkForm($type === 'dropdown', 'Missing block selector');
            continue;
        }
        $name = explode('.', $id, 2)[1];
        checkForm(isset($defaults[$section][$name]), "Unknown control $id");
        if (in_array($name, ['token', 'write_token', 'http_password'], true)) {
            checkForm($type === 'password', "Exposed credential field $id");
        }
        if (is_bool($defaults[$section][$name])) {
            checkForm($type === 'checkbox', "Boolean field $id");
        }
        if (in_array($id, ['general.stability', 'general.live_debugging'], true)) {
            checkForm(empty($field->advanced) && !$field->xpath('preceding-sibling::field[type="header" and collapse]'),
                "Required control hidden on initial load $id");
        }
        unset($defaults[$section][$name]);
    }
}
// Trust is a server-side record. Only UUID collections are handled outside native fields.
unset($defaults['fleet']['trust']);
foreach (['metrics.targets', 'logs.files', 'environment', 'arguments', 'customisations'] as $group) {
    checkForm(str_contains($view, 'data-rows="' . $group . '"') && str_contains($view, 'data-add="' . $group . '"'),
        "Missing row editor $group");
    if (str_contains($group, '.')) {
        [$section, $name] = explode('.', $group);
        unset($defaults[$section][$name]);
    } else {
        unset($defaults[$group]);
    }
}
checkForm(isset($seen['advanced.target']) && !array_filter($defaults), 'Incomplete settings coverage');

// Rare errors can use labels the browser's happy path never displays.
$editor = file_get_contents("$app/../../www/js/alloy.js");
$messages = file_get_contents("$app/views/OPNsense/Alloy/messages.volt");
preg_match_all('/\bmessages\.([a-zA-Z0-9]+)/', $editor, $used);
preg_match_all('/\bdata-([a-z0-9-]+)="{{ lang\._\(\x27[^\x27]+\x27\) }}"/', $messages, $defined);
$keys = array_map(
    fn($name) => preg_replace_callback('/-([a-z])/', fn($part) => strtoupper($part[1]), $name),
    $defined[1]
);
checkForm($keys && count($keys) === count(array_unique($keys)), 'Missing or duplicate translated editor messages');
foreach (array_diff($used[1], $keys) as $missing) {
    throw new RuntimeException("Missing translated editor message $missing");
}
checkForm(!array_diff($keys, $used[1]), 'Unused translated editor message');
echo "Native Alloy forms cover the settings model and UUID editors\n";
