<?php

// SPDX-License-Identifier: BSD-2-Clause
// On the disposable guest: php tests/lab/ui.php > /tmp/alloy-ui.html
// Portable: php tests/lab/ui.php /path/to/core/src/opnsense > /tmp/alloy-ui.html
// Open the result offline or use Chrome --headless --virtual-time-budget=15000 --dump-dom file:///tmp/alloy-ui.html.
// Require <output id="proof" data-result="passed">, and check the rendering mode in the output.

declare(strict_types=1);

use OPNsense\Alloy\Catalogue;
use OPNsense\Alloy\IndexController;
use OPNsense\Alloy\Renderer;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function view_html_safe(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function view_cache_safe(string $url): string
{
    return $url;
}

function nativePage(string $app): string
{
    $config = require "$app/config/config.php";
    require "$app/config/loader.php";
    $controller = new IndexController();
    // Render only the partial. No session, ACL lookup, saved config, system menu or API request.
    $params = ['allowed' => true, 'lang' => new class {
        public function _(string $text): string
        {
            return view_html_safe($text);
        }
    }];
    foreach (['general', 'fleet', 'metrics', 'logs', 'advanced'] as $name) {
        $params[$name . 'Form'] = $controller->getForm($name);
    }
    return $controller->view->getPartial('OPNsense/Alloy/index', $params);
}

function portablePage(string $app): string
{
    $view = file_get_contents("$app/views/OPNsense/Alloy/index.volt");
    $view = preg_replace('/^.*?{% else %}|{% endif %}.*$/s', '', $view);
    $view = str_replace(
        "{{ partial(\"OPNsense/Alloy/messages\", ['lang':lang]) }}",
        file_get_contents("$app/views/OPNsense/Alloy/messages.volt"),
        $view
    );
    $view = preg_replace_callback(
        "/{{ lang\._\('([^']+)'\) }}/",
        static fn(array $match) => view_html_safe($match[1]),
        $view
    );
    $view = str_replace("{{ cache_safe('/ui/js/alloy.js') }}", '/ui/js/alloy.js', $view);
    return preg_replace_callback("/{{ partial\(.*?'fields':(\w+)Form, 'id':'(\w+)'.*?}}/", function ($match) use ($app) {
        $form = simplexml_load_file("$app/controllers/OPNsense/Alloy/forms/{$match[1]}.xml");
        $html = '<form id="' . $match[2] . '">';
        foreach ($form->field as $field) {
            $id = view_html_safe((string)$field->id);
            $html .= view_html_safe((string)$field->label) . ' ';
            $html .= match ((string)$field->type) {
                'header' => '',
                'dropdown' => "<select id=\"$id\"></select>",
                'textbox' => "<textarea id=\"$id\"></textarea>",
                'text', 'password', 'checkbox' => "<input type=\"$field->type\" id=\"$id\">",
            };
            $html .= '<br>';
        }
        return $html . '</form>';
    }, $view);
}

function script(string $source): string
{
    return '<script src="data:text/javascript;base64,' . base64_encode($source) . '"></script>';
}

$native = !isset($argv[1]);
$plugin = $native ? '/usr/local/opnsense' : dirname(__DIR__, 2) . '/src/opnsense';
$core = $argv[1] ?? $plugin;
$app = "$plugin/mvc/app";
if (!$native) {
    require_once dirname(__DIR__, 2) . '/tools/renderer-bootstrap.php';
    loadAlloyRenderer("$app/library/OPNsense/Alloy");
}
$page = $native ? nativePage($app) : portablePage($app);
$page = str_replace('<script src="/ui/js/alloy.js"></script>', '', $page, $count);
if ($count !== 1 || str_contains($page, '<script')) {
    throw new RuntimeException('Unexpected UI assets');
}
$model = Renderer::defaults();
unset($model['fleet']['trust']);
$secrets = [];
foreach (['general.http_password', 'fleet.token', 'fleet.write_token', 'metrics.token', 'logs.token'] as $key) {
    [$section, $name] = explode('.', $key);
    unset($model[$section][$name]);
    $secrets[$key] = false;
}
$blank = Renderer::render([], false);
$fixture = [
    'get' => [
        'version' => 1, 'revision' => '0', 'alloy' => $model, 'is_set' => $secrets, 'flags' => Catalogue::flags(),
        'certificates' => [], 'authorities' => [], 'trusted' => false, 'exposed' => array_keys($blank['environment']),
    ],
    'fleet' => $blank['blocks'],
    'local' => Renderer::render(['general' => ['mode' => 'local']], false)['blocks'],
];
?>
<!doctype html>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src data:; style-src 'unsafe-inline'; connect-src 'none'; form-action 'none'">
<title>Alloy UI contract</title>
<p><?= $native ? 'Native Volt and core forms' : 'Portable XML controls' ?> · Synthetic data · Network disabled</p>
<output id="proof" data-result="pending">Waiting for browser checks</output>
<?= $page ?>
<?php
foreach (['jquery-3.5.1.min.js', 'bootstrap.min.js', 'opnsense.js'] as $asset) {
    echo script(file_get_contents("$core/www/js/$asset"));
}
echo script('const fixture = ' . json_encode($fixture, JSON_THROW_ON_ERROR) . ';');
echo script(file_get_contents(__DIR__ . '/ui.js'));
echo script(file_get_contents("$plugin/www/js/alloy.js"));
