<?php

// SPDX-License-Identifier: BSD-2-Clause
// Run on a disposable guest with the packaged runtime or locally with ALLOY_BIN set.

declare(strict_types=1);

use OPNsense\Alloy\Telemetry;

require_once __DIR__ . '/migration.php';
require_once dirname(__DIR__, 2) . '/src/opnsense/mvc/app/library/OPNsense/Alloy/Telemetry.php';

function awaitTelemetry(string $address, string $dir, string $id, string $state): array
{
    $context = stream_context_create(['http' => ['timeout' => 2, 'follow_location' => 0]]);
    $deadline = microtime(true) + 35;
    do {
        $body = @file_get_contents("http://$address/metrics", false, $context, 0, Telemetry::MAX_BYTES + 1);
        if (is_string($body)) {
            $result = Telemetry::parse($body, true);
            if (is_file("$dir/received-$id") && $result['fleet'] === $state && $result['metrics_sent'] > 0
                && $result['logs_sent'] > 0 && $result['delivery'] === 'activity') {
                return $result;
            }
        }
        usleep(250000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException("No matching local telemetry for the $state state");
}

verifyLab($argv === [$argv[0], '--disposable-guest'], 'Explicit --disposable-guest required');
$binary = getenv('ALLOY_BIN') ?: '/usr/local/bin/alloy';
verifyLab(is_executable($binary), 'Alloy runtime required');
$id = 'telemetry-' . bin2hex(random_bytes(8));
$dir = sys_get_temp_dir() . "/alloy-telemetry-$id";
verifyLab(mkdir($dir, 0700), 'Unable to create isolated test directory');
$fleet = stream_socket_server('tcp://127.0.0.1:0');
$target = stream_socket_server('tcp://127.0.0.1:0');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
$remote = stream_socket_get_name($fleet, false);
file_put_contents("$dir/phase", $id);
file_put_contents("$dir/$id.log", "alloy-lab-$id\n");
file_put_contents("$dir/config.alloy", <<<ALLOY
remotecfg {
  url = "http://$remote"
  id = "$id"
  poll_frequency = "10s"
  basic_auth {
    username = "synthetic"
    password = sys.env("GCLOUD_FM_TOKEN")
  }
}

ALLOY);
$child = pcntl_fork();
verifyLab($child !== -1, 'Receiver fork failed');
if ($child === 0) {
    fclose($listener);
    receiver($fleet, [$id => $target], $dir, $id, true);
    exit(0);
}
fclose($fleet);
fclose($target);
fclose($listener);
$process = null;
try {
    $process = proc_open([$binary, 'run', '--disable-reporting', '--storage.path=./state',
        "--server.http.listen-addr=$address", '--feature.component-shutdown-deadline=3s', 'config.alloy'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes, $dir, ['GCLOUD_FM_TOKEN' => "enrol-$id", 'HOME' => $dir, 'TMPDIR' => $dir, 'PATH' => '/usr/bin:/bin']);
    verifyLab(is_resource($process), 'Alloy failed to start');
    $loaded = awaitTelemetry($address, $dir, $id, 'loaded');
    verifyLab($loaded['last_load'] > 0 && $loaded['load_failures'] === 0 && $loaded['metrics_pending'] !== null
        && $loaded['metrics_failed'] === 0 && $loaded['logs_dropped'] === 0, 'Incomplete writer or Fleet telemetry');
    echo "Local Fleet fetch, received synthetic samples and logs, and parsed writer counters\n";
    touch("$dir/outage");
    $failed = awaitTelemetry($address, $dir, $id, 'failed');
    verifyLab(is_file("$dir/unavailable") && $failed['load_failures'] > 0 && $failed['last_load'] >= $loaded['last_load'],
        'Fleet outage did not preserve the prior fetch time');
    echo "HTTP 503 produced Fleet failure with the last successful fetch retained\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        $deadline = microtime(true) + 8;
        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(100000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
    }
    touch("$dir/end");
    pcntl_waitpid($child, $status);
    $files = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
    verifyLab(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Synthetic receiver failed');
}
