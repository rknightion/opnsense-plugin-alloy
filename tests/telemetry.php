<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Telemetry;

require_once dirname(__DIR__) . '/src/opnsense/mvc/app/library/OPNsense/Alloy/Telemetry.php';

function expectTelemetry(string $metrics, bool $fleet, array $expected, string $case): void
{
    $empty = [
        'fleet' => $fleet ? 'unknown' : 'not-applicable', 'last_load' => null, 'load_failures' => null,
        'in_sync' => null, 'metrics_pending' => null, 'metrics_failed' => null, 'logs_dropped' => null,
        'metrics_sent' => null, 'logs_sent' => null, 'delivery' => 'unknown',
    ];
    if (Telemetry::parse($metrics, $fleet) !== array_replace($empty, $expected)) {
        throw new RuntimeException("Unexpected Alloy telemetry for $case");
    }
}

// Extract from a local Alloy v1.23.0 run with synthetic Fleet, remote_write and Loki receivers.
// Addresses, hash and remote_name replaced. The build did not export last_received_hash.
$capture = <<<'METRICS'
loki_write_dropped_entries_total{component_id="loki.write.synthetic",component_path="/remotecfg",host="example.invalid",reason="ingester_error"} 0
loki_write_sent_entries_total{component_id="loki.write.synthetic",component_path="/remotecfg",host="example.invalid"} 1
prometheus_remote_storage_samples_failed_total{component_id="prometheus.remote_write.synthetic",component_path="/remotecfg",remote_name="demo",url="http://example.invalid/api/v1/write"} 0
prometheus_remote_storage_samples_pending{component_id="prometheus.remote_write.synthetic",component_path="/remotecfg",remote_name="demo",url="http://example.invalid/api/v1/write"} 0
prometheus_remote_storage_samples_total{component_id="prometheus.remote_write.synthetic",component_path="/remotecfg",remote_name="demo",url="http://example.invalid/api/v1/write"} 6
remotecfg_hash{hash="1234abcd"} 1
remotecfg_last_load_not_modified 0
remotecfg_last_load_success_timestamp_seconds 1.798308712920181e+09
remotecfg_last_load_successful 1
remotecfg_load_attempts_total 1
remotecfg_load_failures_total 0
METRICS;
$activity = ['metrics_pending' => 0, 'metrics_failed' => 0, 'logs_dropped' => 0,
    'metrics_sent' => 6, 'logs_sent' => 1, 'delivery' => 'activity'];
$loaded = ['fleet' => 'loaded', 'last_load' => 1798308712, 'load_failures' => 0];
expectTelemetry($capture, true, $loaded + $activity, 'Fleet capture');
expectTelemetry($capture, false, $activity, 'local ignores remote data');
expectTelemetry('', true, [], 'unavailable');
expectTelemetry("remotecfg_last_load_successful 0\nremotecfg_load_attempts_total 0\n"
    . "remotecfg_last_load_success_timestamp_seconds 0\n", true, [], 'no fetch yet');
expectTelemetry("remotecfg_last_load_successful 0\nremotecfg_load_attempts_total 3\nremotecfg_load_failures_total 2\n",
    true, ['fleet' => 'failed', 'load_failures' => 2], 'failed poll');
foreach (['1234abcd' => true, '1234abcf' => false] as $hash => $sync) {
    $withHash = "$capture\nremotecfg_last_received_hash{hash=\"$hash\"} 1\n";
    expectTelemetry($withHash, true, $loaded + $activity + ['in_sync' => $sync], 'hash comparison');
    expectTelemetry($withHash . 'remotecfg_hash{hash="abcdef01"} 1', true, $loaded + $activity, 'old active hashes');
}
$multiple = <<<'METRICS'
# HELP loki_write_dropped_entries_total No raw values in results.
loki_write_dropped_entries_total{reason="ingester_error",component_id="loki.write.a"} 1
loki_write_dropped_entries_total{reason="queue_is_full",component_id="loki.write.b"} 2
loki_write_sent_entries_total{host="synthetic}\"canary"} 20
prometheus_remote_storage_samples_pending{component_id="a"} 5
prometheus_remote_storage_samples_pending{component_id="b"} 1.2e+03
prometheus_remote_storage_samples_failed_total{component_id="a"} 3
prometheus_remote_storage_samples_total{component_id="b"} 9
prometheus_remote_storage_samples_total_extra 500
METRICS;
expectTelemetry($multiple, false, ['metrics_pending' => 1205, 'metrics_failed' => 3, 'logs_dropped' => 3,
    'metrics_sent' => 9, 'logs_sent' => 20, 'delivery' => 'loss-reported'], 'multiple writers and drop reasons');
expectTelemetry('prometheus_remote_storage_samples_total 4', false, ['metrics_sent' => 4], 'attempts only');
foreach (['-5', '+Inf', 'NaN', '0.5', '1e+88', '9007199254740992', '4 text', '7"'] as $value) {
    expectTelemetry("loki_write_sent_entries_total{host=\"a\"} 4\nloki_write_sent_entries_total{host=\"b\"} $value",
        false, [], 'invalid series must not leave a partial sum');
}
expectTelemetry("loki_write_sent_entries_total{host=\"a\"} 9007199254740991\nloki_write_sent_entries_total{host=\"b\"} 1",
    false, [], 'unsafe aggregate');
expectTelemetry($capture . "\n" . str_repeat('x', Telemetry::MAX_BYTES), true, [], 'oversized payload');
expectTelemetry($capture . str_repeat("\n", 32769), true, [], 'line count bound');
echo "Alloy telemetry capture, aggregation, redaction and unknown-state checks passed\n";
