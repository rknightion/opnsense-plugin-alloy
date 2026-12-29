<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use InvalidArgumentException;
use OPNsense\Alloy\Catalogue as C;

final class Renderer
{
    private array $environment = [];
    private array $blocks = [];
    private array $additions = [];
    private bool $preview = false;
    private bool $locating = false;

    public static function defaults(): array
    {
        $destination = ['enabled' => false, 'url' => '', 'username' => '', 'token' => '', 'labels' => []];
        return [
            'general' => [
                'enabled' => false, 'mode' => 'fleet', 'stability' => 'generally-available',
                'address' => '127.0.0.1', 'port' => 12345, 'user' => 'alloy', 'storage' => '/var/db/alloy',
                'log_level' => 'info', 'log_format' => 'logfmt', 'live_debugging' => false,
                'pprof' => false, 'support_bundle' => false, 'reporting' => true, 'community' => false,
                'http_user' => '', 'http_password' => '', 'cert_ref' => '', 'ca_ref' => '', 'probe_cert_ref' => '',
                'shutdown' => '60s', 'stop_timeout' => '90s', 'restart_delay' => '30s',
                'tracing_enabled' => false, 'sampling_fraction' => 0.1, 'send_traceparent' => false,
                'tracing_outputs' => [],
            ],
            'fleet' => [
                'url' => '', 'username' => '', 'token' => '', 'write_token' => '', 'share_token' => false,
                'id' => '', 'name' => '', 'attributes' => [], 'poll' => '1m', 'ca_ref' => '', 'trust' => '',
            ],
            'metrics' => $destination + [
                'host' => false, 'self' => false, 'interval' => '60s', 'collectors' => [],
                'textfile_dir' => '', 'targets' => [],
            ],
            'logs' => $destination + ['files' => []],
            'environment' => [], 'arguments' => [], 'customisations' => [],
        ];
    }

    private static function fields(mixed $data, array $defaults, string $key): array
    {
        C::check(is_array($data) && !array_diff_key($data, $defaults), $key);
        foreach ($data as $name => $value) {
            $default = $defaults[$name];
            C::check($default === null || gettype($value) === gettype($default)
                || (is_float($default) && is_int($value)), "$key.$name");
            if (is_string($value)) {
                C::check(!str_contains($value, "\0") && preg_match('//u', $value) === 1, "$key.$name");
            }
        }
        return $data + $defaults;
    }

    private static function rows(array $rows, array $defaults, string $key): array
    {
        ksort($rows);
        foreach ($rows as $id => $row) {
            C::check(self::uuid((string)$id), $key);
            $rows[$id] = self::fields($row, $defaults, $key);
        }
        return $rows;
    }

    private static function uuid(string $value): bool
    {
        return preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value) === 1;
    }

    /** Preserve submitted order at both ends of validation, independent of sorted block rendering. */
    public static function logSources(array $model): array
    {
        $sources = [];
        if ($model['general']['mode'] === 'local' && $model['logs']['enabled']) {
            foreach ($model['logs']['files'] as $id => $file) {
                C::check(self::uuid((string)$id), 'logs.files');
                $sources[$id] = $file['path'];
            }
        }
        return $sources;
    }

    private static function normalise(array $model): array
    {
        $defaults = self::defaults();
        $m = self::fields($model, $defaults, 'model');
        foreach (['general', 'fleet', 'metrics', 'logs'] as $key) {
            $m[$key] = self::fields($m[$key], $defaults[$key], $key);
        }
        $m['environment'] = self::rows($m['environment'], ['name' => '', 'value' => '', 'scope' => ''], 'environment');
        $m['arguments'] = self::rows($m['arguments'], ['flag' => '', 'value' => null], 'arguments');
        $m['customisations'] = self::rows($m['customisations'], [
            'target' => '', 'order' => 0, 'text' => '',
        ], 'customisations');
        $m['metrics']['targets'] = self::rows($m['metrics']['targets'], [
            'address' => '', 'labels' => [], 'interval' => $m['metrics']['interval'],
        ], 'metrics.targets');
        $m['logs']['files'] = self::rows($m['logs']['files'], ['path' => '', 'labels' => []], 'logs.files');
        return $m;
    }

    public static function render(array $model, bool $full = true): array
    {
        $m = self::normalise($model);
        $g = $m['general'];
        $mode = $g['mode'];
        C::check(in_array($mode, ['fleet', 'local'], true), 'general.mode');
        C::check(in_array($g['user'], ['alloy', 'root'], true), 'general.user');
        C::check(
            in_array($g['stability'], ['generally-available', 'public-preview', 'experimental'], true),
            'general.stability'
        );
        C::check(in_array($g['log_level'], ['error', 'warn', 'info', 'debug'], true), 'general.log_level');
        C::check(in_array($g['log_format'], ['logfmt', 'json'], true), 'general.log_format');
        C::check(C::path($g['storage']), 'general.storage');
        C::check(
            C::seconds($g['stop_timeout'], 'general.stop_timeout') > C::seconds($g['shutdown'], 'general.shutdown'),
            'general.stop_timeout'
        );
        C::seconds($g['restart_delay'], 'general.restart_delay');
        C::check($g['sampling_fraction'] >= 0 && $g['sampling_fraction'] <= 1, 'general.sampling_fraction');
        C::check(array_is_list($g['tracing_outputs']) && array_all(
            $g['tracing_outputs'],
            fn($v) => is_string($v) && preg_match('/^otelcol(\.[a-zA-Z_]\w*)+\.input$/D', $v)
        ), 'general.tracing_outputs');
        C::check(($g['http_user'] === '') === ($g['http_password'] === ''), 'general.http_password');
        C::check($g['ca_ref'] === '' || $g['cert_ref'] !== '', 'general.cert_ref');
        if ($full) {
            C::check(($g['ca_ref'] === '') === ($g['probe_cert_ref'] === '')
                && ($g['probe_cert_ref'] === '' || $g['probe_cert_ref'] !== $g['cert_ref']), 'general.probe_cert_ref');
        }

        $renderer = new self();
        $arguments = C::arguments($g, $m['arguments']);
        $renderer->environment = C::environment($mode, $m['environment']);
        $renderer->prepare($m, $full);
        $config = $renderer->document($m);
        $renderer->preview = true;
        $preview = $renderer->document($m);
        ksort($renderer->environment);
        return [
            'config' => $config, 'environment' => $renderer->environment, 'arguments' => $arguments,
            'blocks' => array_keys($renderer->blocks), 'preview' => $preview,
        ];
    }

    /** A known target can outlive a temporary mode, destination or source change. */
    private static function knownTarget(string $target): bool
    {
        return preg_match('/^(?:base\.(?:logging|livedebugging|tracing|http(?:\.auth(?:\.basic)?|\.tls)?)'
            . '|fleet\.remotecfg(?:\.basic_auth|\.tls_config)?|local\.additional'
            . '|(?:metrics\.remote_write|logs\.writer)(?:\.endpoint(?:\.basic_auth)?)?'
            . '|metrics\.(?:host\.exporter\.textfile|(?:host|self)\.(?:exporter|target_relabel\.rule))'
            . '|metrics\.(?:host|self|targets\.[^.]+)\.(?:target_relabel|scrape|relabel)'
            . '|logs\.files\.[^.]+\.(?:match|source|process))$/D', $target) === 1;
    }

    private static function env(string $name): string
    {
        return 'sys.env("' . $name . '")';
    }

    private function prepare(array $m, bool $full): void
    {
        $fleet = $m['general']['mode'] === 'fleet';
        $orders = [];
        foreach ($m['customisations'] as $id => $row) {
            $target = $row['target'];
            $field = "customisations.$id";
            ValidationError::check(self::knownTarget($target), 'customisations.target', "$field.target");
            $order = $row['order'];
            ValidationError::check(!isset($orders[$target][$order]), 'customisations.order', "$field.order");
            $orders[$target][$order] = true;
            if (preg_match('/^(metrics\.targets|logs\.files)\.([^.]+)\./', $target, $parts)) {
                $sources = $parts[1] === 'metrics.targets' ? $m['metrics']['targets'] : $m['logs']['files'];
                ValidationError::check(isset($sources[$parts[2]]), 'customisations.dangling', "$field.target");
            }
            if (
                ($fleet && preg_match('/^(metrics\.|logs\.|local\.)/', $target))
                || (!$fleet && str_starts_with($target, 'fleet.'))
            ) {
                continue;
            }
            try {
                Fragments::check($row['text'], $fleet, $target === 'local.additional');
            } catch (InvalidArgumentException $error) {
                throw new ValidationError($error->getMessage(), ['field' => "$field.text"]);
            }
            $this->additions[$target][$order] = $this->mark("$field.text") . $row['text'];
        }
        foreach ($this->additions as &$fragments) {
            ksort($fragments);
        }

        foreach ($fleet ? ['fleet'] : ['metrics', 'logs'] as $key) {
            $d = $m[$key];
            if (!$fleet && !$d['enabled']) {
                continue;
            }
            if ($full) {
                C::check(trim($d['url']) !== '', "$key.url");
                if ($fleet || $d['username'] !== '' || $d['token'] !== '') {
                    C::check(trim($d['username']) !== '', "$key.username");
                    C::check(trim($d['token']) !== '', "$key.token");
                }
            }
            if ($d['url'] !== '') {
                $url = parse_url($d['url']);
                C::check(filter_var($d['url'], FILTER_VALIDATE_URL) !== false && !isset($url['user'])
                    && in_array($url['scheme'] ?? '', $fleet ? ['https'] : ['https', 'http'], true), "$key.url");
            }
            if ($fleet) {
                C::check(!$full || trim($d['id']) !== '', 'fleet.id');
                C::check(C::seconds($d['poll'], 'fleet.poll') >= 10, 'fleet.poll');
                $this->environment['GCLOUD_FM_COLLECTOR_ID'] = $d['id'];
                $this->environment['GCLOUD_FM_TOKEN'] = $d['token'];
                if ($d['share_token'] || $d['write_token'] !== '') {
                    $this->environment['GCLOUD_RW_API_KEY'] = $d['share_token'] ? $d['token'] : $d['write_token'];
                }
            } else {
                if (trim($d['username']) !== '' && trim($d['token']) !== '') {
                    $this->environment['ALLOY_' . strtoupper($key) . '_TOKEN'] = $d['token'];
                }
                $sources = $key === 'metrics' ? ($d['host'] || $d['self'] || $d['targets']) : (bool)$d['files'];
                C::check(!$full || $sources, "$key.sources");
            }
        }
        if ($m['general']['http_password'] !== '') {
            $this->environment['ALLOY_HTTP_PASSWORD'] = $m['general']['http_password'];
        }
    }

    private static function quote(string $value): string
    {
        C::check(!str_contains($value, "\0") && preg_match('//u', $value) === 1, 'string');
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function map(array $values, bool $attributes = false): string
    {
        ksort($values);
        $pairs = [];
        foreach ($values as $key => $value) {
            C::check(is_string($key) && is_string($value) && ($attributes
                ? !str_starts_with($key, 'collector.')
                : preg_match('/^[a-zA-Z_]\w*$/D', $key)), $attributes ? 'fleet.attributes' : 'labels');
            $pairs[] = self::quote($key) . ' = ' . self::quote($value);
        }
        return '{' . implode(', ', $pairs) . '}';
    }

    private function extra(string $key): string
    {
        $this->blocks[$key] = true;
        if (!isset($this->additions[$key])) {
            return '';
        }
        return $this->preview ? "// Additional configuration omitted ($key)\n"
            : implode("\n", $this->additions[$key]) . "\n";
    }

    /** Only the in-memory diagnostic pass inserts markers. Field values cannot contain NUL. */
    private function mark(string $field): string
    {
        return $this->locating ? "\0$field\0" : '';
    }

    public static function locate(array $model, int $line, int $column): array
    {
        if ($line < 1 || $column < 1) {
            return [];
        }
        $m = self::normalise($model);
        $renderer = new self();
        $renderer->locating = true;
        $renderer->prepare($m, true);
        $field = null;
        $previous = null;
        foreach (explode("\0", $renderer->document($m)) as $index => $part) {
            if ($index % 2) {
                $field = $part;
                continue;
            }
            $lines = substr_count($part, "\n");
            if ($line <= $lines) {
                if (str_starts_with($field, 'customisations.')) {
                    return compact('field', 'line', 'column');
                }
                // An unfinished expression often points at the enclosing block's closing brace.
                if ($line === 1 && $column === 1 && $part === "}\n" && $previous !== null) {
                    return ['field' => $previous];
                }
                return ['field' => $field];
            }
            $line -= $lines;
            $previous = str_starts_with($field ?? '', 'customisations.') ? $field : null;
        }
        return $line === 1 && $column === 1 && $previous !== null ? ['field' => $previous] : [];
    }

    /** Field values are Alloy expressions. Preserve raw multiline strings in additions byte for byte. */
    private function block(string $key, string $header, array $fields = [], string $nested = ''): string
    {
        $body = $this->mark($key) . "$header {\n";
        foreach ($fields as $name => $value) {
            $body .= "  $name = $value\n";
        }
        return $body . $nested . $this->extra($key) . $this->mark($key) . "}\n";
    }

    private function document(array $m): string
    {
        $g = $m['general'];
        $fleet = $g['mode'] === 'fleet';
        $out = $this->block('base.logging', 'logging', [
            'level' => self::quote($g['log_level']), 'format' => self::quote($g['log_format']),
        ]);
        $out .= $this->block('base.livedebugging', 'livedebugging', ['enabled' => json_encode($g['live_debugging'])]);
        $http = '';
        if ($g['http_user'] !== '') {
            $http .= $this->block('base.http.auth', 'auth', [], $this->block('base.http.auth.basic', 'basic', [
                'username' => self::quote($g['http_user']), 'password' => self::env('ALLOY_HTTP_PASSWORD'),
            ]));
        }
        if ($g['cert_ref'] !== '') {
            $tls = ['cert_file' => '"http.crt"', 'key_file' => '"http.key"'];
            if ($g['ca_ref'] !== '') {
                $tls += ['client_ca_file' => '"client-ca.crt"', 'client_auth_type' => '"RequireAndVerifyClientCert"'];
            }
            $http .= $this->block('base.http.tls', 'tls', $tls);
        }
        if ($http !== '' || isset($this->additions['base.http'])) {
            $out .= $this->block('base.http', 'http', [], $http);
        }
        if ($g['tracing_enabled']) {
            $tracing = [
                'sampling_fraction' => json_encode($g['sampling_fraction']),
                'send_traceparent' => json_encode($g['send_traceparent']),
            ];
            if (!$fleet && $g['tracing_outputs']) {
                $tracing['write_to'] = '[' . implode(', ', $g['tracing_outputs']) . ']';
            }
            $out .= $this->block('base.tracing', 'tracing', $tracing);
        }
        if ($fleet) {
            $f = $m['fleet'];
            $fields = [
                'url' => self::quote($f['url']), 'id' => 'sys.env("GCLOUD_FM_COLLECTOR_ID")',
                'poll_frequency' => self::quote($f['poll']), 'attributes' => self::map($f['attributes'], true),
            ];
            if ($f['name'] !== '') {
                $fields['name'] = self::quote($f['name']);
            }
            $auth = $this->block('fleet.remotecfg.basic_auth', 'basic_auth', [
                'username' => self::quote($f['username']), 'password' => self::env('GCLOUD_FM_TOKEN'),
            ]);
            $tls = $f['ca_ref'] === '' ? [] : ['ca_file' => '"fleet-ca.crt"'];
            $client = $auth . $this->block('fleet.remotecfg.tls_config', 'tls_config', $tls);
            return $out . $this->block('fleet.remotecfg', 'remotecfg', $fields, $client);
        }
        if ($m['metrics']['enabled']) {
            $out .= $this->metrics($m['metrics']);
        }
        if ($m['logs']['enabled']) {
            $out .= $this->logs($m['logs']);
        }
        return $out . $this->extra('local.additional');
    }

    private function destination(array $d, bool $metrics): string
    {
        $key = $metrics ? 'metrics.remote_write' : 'logs.writer';
        $header = $metrics ? 'prometheus.remote_write "opnsense_metrics"' : 'loki.write "opnsense_logs"';
        $token = $metrics ? 'ALLOY_METRICS_TOKEN' : 'ALLOY_LOGS_TOKEN';
        $auth = isset($this->environment[$token]) ? $this->block("$key.endpoint.basic_auth", 'basic_auth', [
            'username' => self::quote($d['username']), 'password' => self::env($token),
        ]) : '';
        $endpoint = $this->block("$key.endpoint", 'endpoint', ['url' => self::quote($d['url'])], $auth);
        $labels = $d['labels'];
        if ($metrics) {
            unset($labels['instance']);
        }
        return $this->block($key, $header, ['external_labels' => self::map($labels)], $endpoint);
    }

    private function metrics(array $d): string
    {
        C::seconds($d['interval'], 'metrics.interval');
        $out = $this->destination($d, true);
        foreach (['host' => 'unix', 'self' => 'self'] as $source => $exporter) {
            if (!$d[$source]) {
                continue;
            }
            $key = "metrics.$source";
            $id = "opnsense_$source";
            $fields = [];
            $nested = '';
            if ($source === 'host') {
                if ($d['collectors']) {
                    C::check(array_is_list($d['collectors']) && array_all(
                        $d['collectors'],
                        fn($v) => is_string($v) && preg_match('/^[a-z0-9_]+$/D', $v)
                    ), 'metrics.collectors');
                    $fields['set_collectors'] = json_encode($d['collectors']);
                }
                if ($d['textfile_dir'] !== '') {
                    C::check(C::path($d['textfile_dir']), 'metrics.textfile_dir');
                    $nested = $this->block("$key.exporter.textfile", 'textfile', [
                        'directory' => self::quote($d['textfile_dir']),
                    ]);
                }
            }
            $out .= $this->block("$key.exporter", "prometheus.exporter.$exporter \"$id\"", $fields, $nested);
            $out .= $this->scrape(
                $key,
                $id,
                "prometheus.exporter.$exporter.$id.targets",
                $d['interval'],
                $d['labels']['instance'] ?? ''
            );
        }
        foreach ($d['targets'] as $uuid => $target) {
            $key = "metrics.targets.$uuid";
            ValidationError::check(trim($target['address']) !== '', 'metrics.targets.address', "$key.address");
            ValidationError::check(!isset($target['labels']['__address__']), 'metrics.targets.address', "$key.labels");
            // A cleared override follows future changes to the metrics interval too.
            $interval = $target['interval'] === '' ? $d['interval'] : $target['interval'];
            C::seconds($interval, "$key.interval");
            $targets = '[' . self::map(['__address__' => $target['address']] + $target['labels']) . ']';
            $out .= $this->scrape(
                $key,
                'opnsense_' . str_replace('-', '', $uuid),
                $targets,
                $interval,
                ''
            );
        }
        return $out;
    }

    private function scrape(string $key, string $id, string $targets, string $interval, mixed $instance): string
    {
        C::check(is_string($instance), 'metrics.labels.instance');
        $rule = $instance === '' ? '' : $this->block("$key.target_relabel.rule", 'rule', [
            'target_label' => '"instance"', 'replacement' => self::quote($instance),
        ]);
        $out = $this->block("$key.target_relabel", "discovery.relabel \"$id\"", ['targets' => $targets], $rule);
        $out .= $this->block("$key.scrape", "prometheus.scrape \"$id\"", [
            'targets' => "discovery.relabel.$id.output", 'scrape_interval' => self::quote($interval),
            'forward_to' => "[prometheus.relabel.$id.receiver]",
        ]);
        return $out . $this->block("$key.relabel", "prometheus.relabel \"$id\"", [
            'forward_to' => '[prometheus.remote_write.opnsense_metrics.receiver]',
        ]);
    }

    private function logs(array $d): string
    {
        $out = $this->destination($d, false);
        foreach ($d['files'] as $uuid => $file) {
            $key = "logs.files.$uuid";
            ValidationError::check(C::path($file['path'], true), 'logs.files.path', "$key.path");
            ValidationError::check(!isset($file['labels']['__path__']), 'logs.files.path', "$key.labels");
            $id = 'opnsense_' . str_replace('-', '', $uuid);
            $out .= $this->block("$key.match", "local.file_match \"$id\"", [
                'path_targets' => '[' . self::map(['__path__' => $file['path']] + $file['labels']) . ']',
            ]);
            $out .= $this->block("$key.source", "loki.source.file \"$id\"", [
                'targets' => "local.file_match.$id.targets", 'forward_to' => "[loki.process.$id.receiver]",
            ]);
            $out .= $this->block("$key.process", "loki.process \"$id\"", [
                'forward_to' => '[loki.write.opnsense_logs.receiver]',
            ]);
        }
        return $out;
    }
}
