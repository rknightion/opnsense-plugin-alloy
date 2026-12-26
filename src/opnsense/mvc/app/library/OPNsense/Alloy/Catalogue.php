<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use InvalidArgumentException;

/** The standalone migration renderer also uses these checks. Keep the error code separate from its location. */
final class ValidationError extends InvalidArgumentException
{
    public function __construct(string $code, public readonly array $location)
    {
        parent::__construct($code);
    }

    public static function check(bool $valid, string $code, string $field): void
    {
        if (!$valid) {
            throw new self($code, ['field' => $field]);
        }
    }
}

final class Catalogue
{
    public const MANAGED_ENV = [
        'GCLOUD_FM_COLLECTOR_ID', 'GCLOUD_FM_TOKEN', 'GCLOUD_RW_API_KEY',
        'ALLOY_HTTP_PASSWORD', 'ALLOY_METRICS_TOKEN', 'ALLOY_LOGS_TOKEN',
    ];

    // Alloy v1.23.0 run --help. The plugin always supplies a native configuration file.
    public const EXCLUDED_FLAGS = [
        'config.base64.from-env', 'config.bypass-conversion-errors', 'config.extra-args', 'config.format', 'help',
    ];

    public static function flags(): array
    {
        return [
            'cluster.advertise-address' => 'string',
            'cluster.advertise-interfaces' => 'list',
            'cluster.discover-peers' => 'string',
            'cluster.enable-tls' => 'bool',
            'cluster.enabled' => 'bool',
            'cluster.join-addresses' => 'string',
            'cluster.max-join-peers' => 'int',
            'cluster.name' => 'string',
            'cluster.node-name' => 'string',
            'cluster.rejoin-interval' => 'duration',
            'cluster.tls-ca-path' => 'path',
            'cluster.tls-cert-path' => 'path',
            'cluster.tls-key-path' => 'path',
            'cluster.tls-server-name' => 'string',
            'cluster.wait-for-size' => 'int',
            'cluster.wait-timeout' => 'duration',
            'feature.prometheus.direct-fanout.enabled' => 'bool',
            'server.http.enable-graphql' => 'bool',
            'server.http.enable-graphql-playground' => 'bool',
            'server.http.memory-addr' => 'string',
            'server.http.ui-path-prefix' => 'string',
        ];
    }

    public static function check(bool $valid, string $field): void
    {
        if (!$valid) {
            throw new InvalidArgumentException($field);
        }
    }

    public static function seconds(string $duration, ?string $field = null): float
    {
        $units = ['h' => 3600, 'm' => 60, 's' => 1, 'ms' => .001, 'us' => 1e-6, 'µs' => 1e-6, 'μs' => 1e-6, 'ns' => 1e-9];
        $total = 0.0;
        $offset = 0;
        while (preg_match('/\G(\d+(?:\.\d*)?|\.\d+)(ms|us|µs|μs|ns|h|m|s)/', $duration, $m, 0, $offset)) {
            $total += (float)$m[1] * $units[$m[2]];
            $offset += strlen($m[0]);
        }
        if (!($offset === strlen($duration) && $total >= 1e-9 && $total <= 9223372036)) {
            throw $field === null ? new InvalidArgumentException('duration')
                : new ValidationError('duration', ['field' => $field]);
        }
        return $total;
    }

    public static function path(string $value, bool $glob = false): bool
    {
        return str_starts_with($value, '/') && trim($value, '/.') !== ''
            && !in_array('..', explode('/', $value), true) && !preg_match('/[\x00-\x1f]/', $value)
            && ($glob || strpbrk($value, '*?[]{}') === false);
    }

    public static function arguments(array $g, array $rows): array
    {
        $address = $g['address'];
        self::check(filter_var($address, FILTER_VALIDATE_IP) !== false, 'general.address');
        self::check($g['port'] >= 1 && $g['port'] <= 65535, 'general.port');
        if (str_contains($address, ':')) {
            $address = '[' . $address . ']';
        }
        $args = [
            'storage.path' => $g['storage'],
            'stability.level' => $g['stability'],
            'server.http.listen-addr' => $address . ':' . $g['port'],
            'server.http.enable-pprof' => $g['pprof'],
            'server.http.disable-support-bundle' => !$g['support_bundle'],
            'disable-reporting' => !$g['reporting'],
            'feature.community-components.enabled' => $g['community'],
            'feature.component-shutdown-deadline' => $g['shutdown'],
        ];
        foreach ($rows as $id => $row) {
            $flag = $row['flag'];
            $v = $row['value'];
            self::check(!isset($args[$flag]), 'arguments.duplicate');
            $valid = match (self::flags()[$flag] ?? null) {
                'bool' => is_bool($v),
                'int' => is_int($v) && $v >= 0,
                'string' => is_string($v) && $v !== '' && !preg_match('/[\x00-\x1f]/', $v),
                'duration' => is_string($v) && (($flag === 'cluster.wait-timeout' && in_array($v, ['0', '0s'], true))
                    || self::seconds($v, "arguments.$id.value") > 0),
                'path' => is_string($v) && self::path($v),
                'list' => is_array($v) && array_is_list($v) && $v !== []
                    && array_all($v, fn($s) => is_string($s) && preg_match('/^[\w.:-]+$/D', $s)),
                default => false,
            };
            self::check($valid, 'arguments.flag_or_value');
            $args[$flag] = is_array($v) ? implode(',', $v) : $v;
        }
        foreach (['feature.prometheus.direct-fanout.enabled', 'server.http.enable-graphql',
            'server.http.enable-graphql-playground'] as $flag) {
            self::check(empty($args[$flag]) || $g['stability'] === 'experimental', 'arguments.stability');
        }
        self::check(empty($args['server.http.enable-graphql-playground'])
            || !empty($args['server.http.enable-graphql']), 'arguments.graphql');
        ksort($args);
        $result = [];
        foreach ($args as $flag => $value) {
            $result[] = '--' . $flag . '=' . (is_bool($value) ? json_encode($value) : $value);
        }
        return $result;
    }

    public static function environment(string $mode, array $rows): array
    {
        $environment = [];
        $reserved = array_merge(self::MANAGED_ENV, [
            'PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'IFS', 'CDPATH', 'ENV', 'BASH_ENV', 'SHELLOPTS',
            'BASHOPTS', 'ZDOTDIR', 'GCONV_PATH', 'LIBPATH', 'SHLIB_PATH', 'ALLOY_CONFIG_BASE64',
        ]);
        foreach ($rows as $row) {
            $name = $row['name'];
            self::check(in_array($row['scope'], ['fleet', 'local', 'shared'], true), 'environment.scope');
            self::check(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1
                && !preg_match('/^(?:LD_|LD32_|DYLD_|_RLD|BASH_FUNC_)/i', $name)
                && !in_array(strtoupper($name), $reserved, true), 'environment.name');
            if (in_array($row['scope'], [$mode, 'shared'], true)) {
                self::check(!isset($environment[$name]), 'environment.duplicate');
                $environment[$name] = $row['value'];
            }
        }
        return $environment;
    }
}
