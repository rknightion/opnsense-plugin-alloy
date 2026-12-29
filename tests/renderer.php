<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Catalogue;
use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Settings;
use OPNsense\Alloy\ValidationError;

require_once __DIR__ . '/../tools/renderer-bootstrap.php';
loadAlloyRenderer(__DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy');
require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Candidates.php';
require_once __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy/Settings.php';

function expectRender(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function rejected(array $model, string $category, ?string $field = null): void
{
    try {
        Renderer::render($model);
    } catch (InvalidArgumentException $error) {
        expectRender($error->getMessage() === $category, 'Unexpected error for ' . $category);
        if ($field !== null) {
            expectRender(($error->location ?? []) === ['field' => $field], "Missing field for $category");
        }
        return;
    }
    throw new RuntimeException('Missing rejection for ' . $category);
}

function commandOutput(array $argv, array $env = [], int $expected = 0): string
{
    $process = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env + getenv());
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expectRender(proc_close($process) === $expected, $text);
    return $text;
}

function validateDocument(string $binary, array $rendered, bool $duplicate = false): void
{
    $file = tempnam(sys_get_temp_dir(), 'alloy-render-');
    try {
        file_put_contents($file, $rendered['config']);
        $output = commandOutput([$binary, 'validate', $file], $rendered['environment'], $duplicate ? 1 : 0);
        if ($duplicate) {
            expectRender(str_contains($output, 'may only be provided once'), 'Duplicate attribute diagnostic');
        }
    } finally {
        unlink($file);
    }
}

/** Exercise the validator's stderr and the configd reply boundaries without an appliance. */
function diagnostic($stream, array $draft, array $expected): void
{
    $position = (new ReflectionMethod(Candidates::class, 'diagnosticPosition'))->invoke(null, $stream);
    expectRender(feof($stream), 'Validator output was not drained');
    expectRender(preg_match('/^(?::[0-9]+:[0-9]+)?$/D', $position) === 1, 'Unexpected configd data');
    try {
        (new ReflectionMethod(Candidates::class, 'checkValidation'))->invoke(null, "invalid_configuration$position", $draft);
    } catch (InvalidArgumentException $error) {
        expectRender($error->getMessage() === 'invalid_configuration' && ($error->location ?? []) === $expected,
            'Expected only the safe draft location and original error code');
        return;
    }
    throw new RuntimeException('Failed validator accepted');
}

function diagnosticFixture(string $output, array $draft, array $expected): void
{
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $output);
    rewind($stream);
    diagnostic($stream, $draft, $expected);
    fclose($stream);
}

function fixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__ . "/fixtures/$name.json"), true, flags: JSON_THROW_ON_ERROR);
}

function withMarkers(array $model): array
{
    $keys = Renderer::render($model)['blocks'];
    foreach ($keys as $i => $key) {
        $model['customisations'][sprintf('99999999-0000-4000-8000-%012d', $i)] = [
            'target' => $key, 'order' => 50, 'text' => "// inserted <$key>",
        ];
    }
    $r = Renderer::render($model);
    foreach ($keys as $key) {
        expectRender(substr_count($r['config'], "// inserted <$key>") === 1, "Insertion into $key");
        expectRender(str_contains($r['preview'], "omitted ($key)"), "Missing preview key $key");
    }
    expectRender(!str_contains($r['preview'], 'inserted <'), 'Custom body disclosed');
    return $r;
}

$fleet = fixture('fleet');
$fleet['general']['http_password'] = implode('_', ['HTTP', 'CANARY']);
$local = fixture('local');
$uuid = '20000000-0000-4000-8000-000000000001';
$target = '30000000-0000-4000-8000-000000000001';
$logFile = array_key_first($local['logs']['files']);

$invalid = 'invalid-duration';
$localDraft = ['revision' => '1', 'alloy' => array_replace_recursive(Renderer::defaults(), $local)];
// A blank override clears a saved value, and later edits still follow the metrics interval.
$inherited = $localDraft;
foreach ([['interval' => '45s', 'targets' => [$target => ['interval' => '']]], ['interval' => '90s']] as $metrics) {
    [$inherited, $result] = Settings::edit($inherited, [
        'expected_revision' => '1', 'alloy' => ['metrics' => $metrics],
    ], false);
    $expected = $inherited['alloy'];
    unset($expected['metrics']['targets'][$target]['interval']);
    expectRender($result['preview'] === Renderer::render($expected)['preview'],
        'Cleared target interval differs from inherited interval');
}

$fleetDraft = ['revision' => '1', 'alloy' => array_replace_recursive(Renderer::defaults(), $fleet)];
$fleetDraft['alloy']['arguments'] = [
    $uuid => ['flag' => 'cluster.rejoin-interval', 'value' => '1m30s'],
    $target => ['flag' => 'cluster.wait-timeout', 'value' => '0'],
];
foreach ([
    ['general.stop_timeout', $fleetDraft, ['general' => ['stop_timeout' => $invalid]]],
    ['general.shutdown', $fleetDraft, ['general' => ['shutdown' => $invalid]]],
    ['general.restart_delay', $fleetDraft, ['general' => ['restart_delay' => $invalid]]],
    ['fleet.poll', $fleetDraft, ['fleet' => ['poll' => $invalid]]],
    ['metrics.interval', $localDraft, ['metrics' => ['interval' => $invalid]]],
    ["metrics.targets.$target.interval", $localDraft, ['metrics' => ['targets' => [$target => ['interval' => $invalid]]]]],
    ["arguments.$uuid.value", $fleetDraft, ['arguments' => [$uuid => ['value' => $invalid]]]],
    ["arguments.$target.value", $fleetDraft, ['arguments' => [$target => ['value' => $invalid]]]],
] as [$field, $snapshot, $patch]) {
    try {
        Settings::edit($snapshot, ['expected_revision' => '1', 'alloy' => $patch], true);
    } catch (InvalidArgumentException $error) {
        expectRender($error->getMessage() === 'duration', "Wrong duration error code for $field");
        expectRender($error instanceof ValidationError && $error->location === ['field' => $field],
            "Missing duration location for $field");
        continue;
    }
    throw new RuntimeException("Invalid duration accepted for $field");
}
foreach (['0', '0s'] as $wait) {
    $arguments = $fleetDraft['alloy'];
    $arguments['arguments'][$target]['value'] = $wait;
    $args = Renderer::render($arguments)['arguments'];
    expectRender(in_array('--cluster.rejoin-interval=1m30s', $args, true)
        && in_array("--cluster.wait-timeout=$wait", $args, true), 'Valid startup durations changed');
}
foreach ([
    [$localDraft, [], ['fleet' => ['poll' => $invalid]]],
    [$fleetDraft, [], ['metrics' => ['enabled' => true, 'interval' => $invalid,
        'targets' => [$target => ['interval' => $invalid]]]]],
    [$localDraft, ['metrics' => ['enabled' => false]], ['metrics' => [
        'interval' => $invalid, 'targets' => [$target => ['interval' => $invalid]],
    ]]],
] as [$snapshot, $baseline, $inactive]) {
    [, $before] = Settings::edit($snapshot, ['expected_revision' => '1', 'alloy' => $baseline], true);
    [, $after] = Settings::edit($snapshot, [
        'expected_revision' => '1', 'alloy' => array_replace_recursive($baseline, $inactive),
    ], true);
    expectRender($before === $after, 'Inactive duration affected the editable draft');
}
echo "Editable duration locations and active-mode validation passed\n";

rejected(array_replace_recursive($local, ['metrics' => ['targets' => [$target => ['address' => '']]]]),
    'metrics.targets.address', "metrics.targets.$target.address");
rejected(array_replace_recursive($local, ['logs' => ['files' => [$logFile => ['path' => 'relative']]]]),
    'logs.files.path', "logs.files.$logFile.path");
// Source indexes follow the submitted paths, even when sorting the UUIDs would reverse them.
$sources = $local;
$sources['logs']['files'] = [$logFile => ['path' => __FILE__], $uuid => ['path' => __DIR__]];
$checkSource = new ReflectionMethod(Candidates::class, 'checkValidation');
foreach (['unmatched_source', 'unreadable_source'] as $reason) {
    try {
        $checkSource->invoke(null, "$reason:1", $sources);
        throw new RuntimeException('Bad log file accepted');
    } catch (OPNsense\Alloy\ValidationError $error) {
        expectRender($error->getMessage() === $reason && $error->location === ['field' => "logs.files.$uuid.path"],
            'Log validation selected the wrong row');
    }
}
expectRender(Candidates::sourceFailure([__FILE__]) === null, 'Readable source refused');
expectRender(Candidates::sourceFailure([__FILE__, __DIR__ . '/missing-*.log']) === 'unmatched_source:1',
    'Empty match must carry only the source index');
expectRender(Candidates::sourceFailure([__FILE__, __DIR__]) === 'unreadable_source:1',
    'A matched non-file must be distinguished from an empty glob');
foreach ([
    ["unmatched_source:0\n", ['unmatched_source', 0]],
    ["unreadable_source:1\n", ['unreadable_source', 1]],
    ["unreadable_source:1:private\n", null], ["unmatched_source:01\n", null],
    ["unmatched_source:12345678\n", null], ["warning\nunreadable_source:1\n", null],
] as [$header, $expected]) {
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $header . str_repeat('private', 2048));
    rewind($stream);
    $source = null;
    $position = (new ReflectionMethod(Candidates::class, 'diagnosticPosition'))->invokeArgs(null, [$stream, &$source]);
    expectRender($source === $expected && $position === '' && feof($stream), 'Unexpected launcher diagnostic');
    fclose($stream);
}
foreach ([
    ['unmatched_source:2', $sources], ['unreadable_source:-1', $sources], ['unreadable_source:1:private', $sources],
    ['unmatched_source:1', array_replace_recursive($sources, ['general' => ['mode' => 'fleet']])],
    ['unmatched_source:1', array_replace_recursive($sources, ['logs' => ['enabled' => false]])],
] as [$reply, $draft]) {
    try {
        $checkSource->invoke(null, $reply, $draft);
    } catch (RuntimeException $error) {
        expectRender($error->getMessage() === 'alloy_backend', 'Unexpected control response was disclosed');
        continue;
    }
    throw new RuntimeException('Unexpected source position accepted');
}
echo "Log file diagnostics selected the exact active row and rejected stale or malformed replies\n";
$both = array_replace_recursive($local, $fleet);
$both['general']['mode'] = 'fleet';
$both['general']['tracing_enabled'] = false;
$r = Renderer::render($both);
expectRender(str_contains($r['config'], 'remotecfg {') && !preg_match('/prometheus|loki|tracing/', $r['config']), 'Fleet isolation');
expectRender($r['environment']['GCLOUD_RW_API_KEY'] === 'WRITE_CANARY'
    && $r['environment']['GCLOUD_FM_TOKEN'] === 'ENROL_CANARY'
    && !isset($r['environment']['EXAMPLE']) && !isset($r['environment']['ALLOY_METRICS_TOKEN']), 'Credential scope');
expectRender(!preg_match('/(WRITE|ENROL|HTTP|LOCAL)_CANARY/', $r['config'])
    && !str_contains($r['preview'], 'CANARY'), 'Managed secret or custom text disclosed');
$shared = $fleet;
unset($shared['fleet']['write_token']);
expectRender(!isset(Renderer::render($shared)['environment']['GCLOUD_RW_API_KEY']), 'Implicit reuse of Fleet credential');
$shared['fleet']['share_token'] = true;
expectRender(Renderer::render($shared)['environment']['GCLOUD_RW_API_KEY'] === 'ENROL_CANARY', 'Explicit sharing');

$windows = $fleet;
$windows['customisations'][$uuid]['text'] = str_replace("\n", "\r\n", $fleet['customisations'][$uuid]['text']);
$windowsResult = Renderer::render($windows);
expectRender(str_replace("\r\n", "\n", $windowsResult['config']) === Renderer::render($fleet)['config'],
    'Windows line endings');
$raw = $local;
$raw['customisations'][$uuid] = ['target' => 'local.additional', 'order' => 3,
    'text' => "declare \"example\" {\n  export \"message\" {\n    value = `one\ntwo`\n  }\n}"];
$rawResult = Renderer::render($raw);
expectRender(str_contains($rawResult['config'], "value = `one\ntwo`"), 'Preserve a raw string');
foreach (['} logging {' => 'escape', '/*' => 'comment', '"abc' => 'string', 'nested {' => 'braces',
    "// first\r// second" => 'newline',
    "\"one\ntwo\"" => 'string', "\"one\\\r\ntwo\"" => 'string', "/* first\rsecond */" => 'newline',
    'tls_config { insecure_skip_verify = true }' => 'tls'] as $text => $category) {
    $bad = $fleet;
    $bad['customisations'][$uuid]['text'] = $text;
    rejected($bad, "fragment.$category", "customisations.$uuid.text");
}
rejected(array_replace_recursive($fleet, ['fleet' => ['poll' => '9999ms']]), 'fleet.poll');
rejected(array_replace_recursive($local, ['customisations' => [$uuid => [
    'target' => 'local.additional', 'text' => 'prometheus.exporter.self "opnsense_host" {}',
]]]), 'fragment.reserved');
rejected(array_replace_recursive($fleet, ['fleet' => ['attributes' => ['collector.os' => 'override']]]), 'fleet.attributes');
rejected(array_replace_recursive($fleet, ['environment' => [$uuid => ['name' => 'LD_PRELOAD', 'scope' => 'shared']]]), 'environment.name');
rejected(array_replace_recursive($fleet, ['arguments' => [$uuid => ['flag' => 'storage.path', 'value' => '/tmp']]]), 'arguments.duplicate');
$advanced = $fleet;
$advanced['arguments'][$uuid] = ['flag' => 'server.http.enable-graphql', 'value' => true];
rejected($advanced, 'arguments.stability');
$advanced['general']['stability'] = 'experimental';
$advanced['arguments'][$target] = ['flag' => 'cluster.advertise-interfaces', 'value' => ['em0', 'em1']];
$args = Renderer::render($advanced)['arguments'];
expectRender(in_array('--cluster.advertise-interfaces=em0,em1', $args, true)
    && in_array('--server.http.enable-graphql=true', $args, true), 'Typed argument vector');
$advanced['arguments'][$uuid]['value'] = 'true';
rejected($advanced, 'arguments.flag_or_value');

$both['general']['mode'] = 'local';
$localResult = Renderer::render($both);
$config = $localResult['config'];
expectRender(!str_contains($config, 'remotecfg') && !str_contains($config, 'CANARY')
    && !isset($localResult['environment']['GCLOUD_FM_TOKEN'])
    && $localResult['environment']['EXAMPLE'] === 'LOCAL_CANARY', 'Local isolation');
expectRender(str_contains($config, 'targets = discovery.relabel.opnsense_host.output')
    && str_contains($config, 'forward_to = [prometheus.relabel.opnsense_host.receiver]')
    && str_contains($config, 'forward_to = [prometheus.remote_write.opnsense_metrics.receiver]')
    && preg_match('/discovery.relabel "opnsense_host".*role.*prometheus.scrape "opnsense_host".*prometheus.relabel "opnsense_host".*labeldrop/s', $config),
    'Discovery, target relabel, scrape and sample relabel');
expectRender(substr_count($config, 'example-firewall') === 2
    && str_contains($config, 'targets = local.file_match.opnsense_')
    && str_contains($config, 'forward_to = [loki.process.opnsense_')
    && str_contains($config, 'forward_to = [loki.write.opnsense_logs.receiver]'), 'Identity or log route');
// A blank token input keeps stored Basic Auth until the token is explicitly cleared.
[, $retainedAuth] = Settings::edit($localDraft, ['expected_revision' => '1', 'alloy' => [
    'metrics' => ['token' => ''], 'logs' => ['token' => ''],
]], false);
expectRender(substr_count($retainedAuth['preview'], 'basic_auth {') === 2
    && in_array('ALLOY_METRICS_TOKEN', $retainedAuth['exposed'], true)
    && in_array('ALLOY_LOGS_TOKEN', $retainedAuth['exposed'], true), 'Stored local credentials must keep Basic Auth');
[$noAuthDraft, $noAuthPreview] = Settings::edit($localDraft, [
    'expected_revision' => '1', 'alloy' => ['metrics' => ['username' => ''], 'logs' => ['username' => '']],
    'clear' => ['metrics.token', 'logs.token'],
], false);
$noAuth = Renderer::render($noAuthDraft['alloy']);
expectRender(!str_contains($noAuth['config'], 'basic_auth') && !str_contains($noAuthPreview['preview'], 'basic_auth')
    && !isset($noAuth['environment']['ALLOY_METRICS_TOKEN']) && !isset($noAuth['environment']['ALLOY_LOGS_TOKEN'])
    && in_array('metrics.remote_write.endpoint', $noAuth['blocks'], true)
    && in_array('logs.writer.endpoint', $noAuth['blocks'], true)
    && !preg_grep('/\.basic_auth$/', $noAuth['blocks']), 'Omit only Basic Auth for unauthenticated local destinations');
foreach (['metrics', 'logs'] as $pipeline) {
    foreach (['username', 'token'] as $missing) {
        $partial = $local;
        $partial[$pipeline][$missing] = '';
        rejected($partial, "$pipeline.$missing");
    }
}

$both['metrics']['targets'][$uuid] = ['address' => 'localhost:9999'];
$before = Renderer::render($both);
$both['metrics']['targets'] = array_reverse($both['metrics']['targets'], true);
expectRender($before === Renderer::render($both), 'Reordering affected output');
$both['metrics']['targets'][$uuid]['address'] = 'localhost:8888';
expectRender(str_replace('localhost:9999', 'localhost:8888', $before['config']) === Renderer::render($both)['config'], 'Target identity changed');
$both['customisations'][$uuid] = ['target' => "metrics.targets.$target.scrape", 'text' => '// edit'];
unset($both['metrics']['targets'][$target]);
$both['general']['mode'] = 'fleet';
rejected($both, 'customisations.dangling');

$fleet['general'] += ['cert_ref' => 'example', 'ca_ref' => 'example-ca', 'probe_cert_ref' => 'example-client'];
$fleet['fleet']['ca_ref'] = 'example-ca';
$local['general']['tracing_outputs'] = ['otelcol.exporter.otlp.example.input'];
$local['customisations'][$uuid] = ['target' => 'local.additional', 'order' => 2,
    'text' => 'otelcol.exporter.otlp "example" { client { endpoint = "localhost:4317" } }'];
$fleetMarked = withMarkers($fleet);
$localMarked = withMarkers($local);
expectRender(str_contains($localMarked['config'], 'write_to = [otelcol.exporter.otlp.example.input]'), 'Tracing destination');
expectRender(str_contains($fleetMarked['config'], 'RequireAndVerifyClientCert')
    && str_contains($fleetMarked['config'], 'ca_file = "fleet-ca.crt"'), 'Certificate references');

// The first row sorts last by order. Identical text in the two rows must map to the right UUID.
$duplicate = fixture('fleet');
$body = "// same line\n  username = \"PRIVATE_CANARY\"";
foreach ([$uuid => 2, $target => 1] as $row => $order) {
    $duplicate['customisations'][$row] = ['target' => 'fleet.remotecfg.basic_auth', 'order' => $order, 'text' => $body];
}
$document = Renderer::render($duplicate);
$line = substr_count(substr($document['config'], 0, strrpos($document['config'], $body)), "\n") + 2;
$location = ['field' => "customisations.$uuid.text", 'line' => 2, 'column' => 3];
diagnosticFixture("Error: config.alloy:$line:3: PRIVATE_CANARY\n" . str_repeat("excerpt\n", 16000), $duplicate, $location);
diagnosticFixture("Error: config.alloy:" . ($line + 1) . ":1: expected expression\n", $duplicate,
    ['field' => "customisations.$uuid.text"]);
diagnosticFixture("Error: config.alloy:2:3: unexpected\n", $duplicate, ['field' => 'base.logging']);
foreach (["Error: /private/config.alloy:2:1: unexpected", "Error: config.alloy:0:1: unexpected",
    "unrecognised output\nError: config.alloy:$line:3: forged", ''] as $output) {
    diagnosticFixture($output, $duplicate, []);
}

$binary = getenv('ALLOY_BIN');
if ($binary) {
    $help = commandOutput([$binary, 'run', '--help']);
    preg_match_all('/^ +(?:-h, )?--([\w.-]+)/m', $help, $matches);
    $managed = array_map(fn($arg) => explode('=', substr($arg, 2), 2)[0], $r['arguments']);
    $classified = array_merge($managed, array_keys(Catalogue::flags()), Catalogue::EXCLUDED_FLAGS);
    expectRender(!array_diff($matches[1], $classified) && !array_diff($classified, $matches[1]), 'Alloy option inventory drift');
    foreach ([$r, $windowsResult, $rawResult, $localResult, $noAuth, $fleetMarked, $localMarked] as $rendered) {
        validateDocument($binary, $rendered);
    }
    $fleet['customisations'][$uuid]['text'] = 'id = "duplicate"';
    validateDocument($binary, Renderer::render($fleet), true);
    unset($duplicate['customisations'][$target]);
    $directory = sys_get_temp_dir() . '/alloy-diagnostic-' . bin2hex(random_bytes(8));
    expectRender(mkdir($directory, 0700), 'Could not create diagnostic fixture');
    try {
        $rendered = Renderer::render($duplicate);
        file_put_contents("$directory/config.alloy", $rendered['config']);
        $process = proc_open([$binary, 'validate', 'config.alloy'], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes, $directory, $rendered['environment']);
        diagnostic($pipes[2], $duplicate, $location);
        fclose($pipes[2]);
        expectRender(proc_close($process) === 1, 'Expected duplicate username rejection');
    } finally {
        unlink("$directory/config.alloy");
        rmdir($directory);
    }
    echo "Alloy CLI inventory, documents and duplicate rejection passed\n";
} else {
    echo "ALLOY_BIN unset, external Alloy checks not run\n";
}
echo "Renderer checks passed\n";
