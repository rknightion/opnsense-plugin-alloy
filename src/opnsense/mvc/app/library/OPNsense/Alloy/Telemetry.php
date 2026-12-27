<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

/** A single local Alloy /metrics snapshot. Never return series, labels or diagnostic text. */
final class Telemetry
{
    public const MAX_BYTES = 2097152;
    private const MAX_INTEGER = 9007199254740991; // Exact in both Prometheus float64 and the UI.
    private const WRITERS = [
        'prometheus_remote_storage_samples_pending' => 'metrics_pending',
        'prometheus_remote_storage_samples_failed_total' => 'metrics_failed',
        'prometheus_remote_storage_samples_total' => 'metrics_sent',
        'loki_write_dropped_entries_total' => 'logs_dropped',
        'loki_write_sent_entries_total' => 'logs_sent',
    ];
    private const FLEET = [
        'remotecfg_last_load_successful' => 'success',
        'remotecfg_load_attempts_total' => 'attempts',
        'remotecfg_load_failures_total' => 'load_failures',
        'remotecfg_last_load_success_timestamp_seconds' => 'last_load',
        'remotecfg_hash' => 'active',
        'remotecfg_last_received_hash' => 'received',
    ];
    private const LABEL = '[a-zA-Z_][a-zA-Z0-9_]*="(?:[^"\\\\\r\n]++|\\\\["\\\\n])*+"';
    private const SAMPLE = '~^(?:\{(' . self::LABEL . '(?:,' . self::LABEL . ')*+)\})?[ \t]+'
        . '([0-9]{1,17}(?:\.[0-9]{1,17})?(?:[eE][+-]?[0-9]{1,2})?)\r?$~D';

    private static function value(string $sample, string $field, bool $writer): int|string|null
    {
        if (strlen($sample) > 8192 || !preg_match(self::SAMPLE, $sample, $match)) {
            return null;
        }
        $value = (float)$match[2];
        if ($field === 'active' || $field === 'received') {
            // Alloy 1.23.0's getHash emits eight hex digits. Only a unique active series is useful.
            return $value === 1.0 && preg_match('/^hash="([a-f0-9]{8})"$/D', $match[1], $hash) ? $hash[1] : null;
        }
        if (!$writer && $match[1] !== '') {
            return null;
        }
        if ($field === 'last_load') {
            // SetToCurrentTime() runs on a successful fetch, before parsing. Zero means no fetch yet.
            return $value >= 1 && $value < 253402300800 ? (int)$value : null;
        }
        return $value <= self::MAX_INTEGER && floor($value) === $value ? (int)$value : null;
    }

    public static function parse(string $metrics, bool $fleet): array
    {
        $data = [];
        // Bound explode() even on a body consisting entirely of empty lines.
        if (strlen($metrics) <= self::MAX_BYTES && substr_count($metrics, "\n") <= 32768) {
            foreach (explode("\n", $metrics) as $line) {
                $name = substr($line, 0, strcspn($line, "{ \t"));
                $writer = isset(self::WRITERS[$name]);
                $field = self::WRITERS[$name] ?? ($fleet ? self::FLEET[$name] ?? null : null);
                if ($field === null) {
                    continue;
                }
                $value = self::value(substr($line, strlen($name)), $field, $writer);
                if (!array_key_exists($field, $data)) {
                    $data[$field] = $value;
                } elseif (
                    $writer && $data[$field] !== null && $value !== null
                    && $data[$field] <= self::MAX_INTEGER - $value
                ) {
                    $data[$field] += $value;
                } else {
                    // Avoid partial sums and ambiguous singleton gauges, including old hash series.
                    $data[$field] = null;
                }
            }
        }
        $state = $fleet ? 'unknown' : 'not-applicable';
        if (($data['success'] ?? null) === 1) {
            $state = 'loaded';
        } elseif (($data['success'] ?? null) === 0 && (!empty($data['attempts']) || !empty($data['load_failures']))) {
            $state = 'failed';
        }
        // Prometheus counts *attempted* samples, including retries. They cannot establish success.
        $delivery = 'unknown';
        if (!empty($data['metrics_failed']) || !empty($data['logs_dropped'])) {
            $delivery = 'loss-reported';
        } elseif (!empty($data['logs_sent'])) {
            $delivery = 'activity';
        }
        return [
            'fleet' => $state,
            'last_load' => $data['last_load'] ?? null,
            'load_failures' => $data['load_failures'] ?? null,
            'in_sync' => isset($data['active'], $data['received']) ? $data['active'] === $data['received'] : null,
            'metrics_pending' => $data['metrics_pending'] ?? null,
            'metrics_failed' => $data['metrics_failed'] ?? null,
            'logs_dropped' => $data['logs_dropped'] ?? null,
            'metrics_sent' => $data['metrics_sent'] ?? null,
            'logs_sent' => $data['logs_sent'] ?? null,
            'delivery' => $delivery,
        ];
    }
}
