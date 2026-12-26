<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use LogicException;

$lib = __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy';
require_once "$lib/Runtime.php";
require_once "$lib/Telemetry.php";

// Serve both the old one-request connections and a persistent connection.
// Report each request with its actual connection number before replying.
if (($argv[1] ?? '') === 'serve') {
    $case = $argv[2];
    $server = stream_socket_server('tcp://127.0.0.1:0');
    fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
    $requests = 0;
    for ($connection = 1; $requests < 3 && $connection <= 3; ++$connection) {
        $client = stream_socket_accept($server, 3);
        stream_set_timeout($client, 2);
        while ($requests < 3 && ($line = fgets($client)) !== false) {
            if (!preg_match('~^GET (/[^ ]+) HTTP/1\\.[01]\\r\\n$~', $line, $match)) {
                throw new LogicException('Invalid request');
            }
            $authenticated = false;
            while (($header = fgets($client)) !== "\r\n") {
                Candidates::check($header !== false);
                if (str_starts_with($header, 'Authorization:')) {
                    $expected = base64_encode('fixture:' . getenv('ALLOY_HTTP_PASSWORD'));
                    $authenticated = $header === "Authorization: Basic $expected\r\n";
                }
            }
            Candidates::check($authenticated === ($case === 'auth'));
            $target = $match[1];
            fwrite(STDOUT, "$connection $target\n");
            ++$requests;
            if ($target === '/metrics') {
                if ($case === 'slow') {
                    // Both delays fit separate one-second timeouts, but exceed the shared budget.
                    usleep(900000);
                    exit(0);
                }
                $body = "prometheus_remote_storage_samples_total 17\n";
                $size = 'Content-Length: ' . strlen($body) . "\r\n";
                $headers = match ($case) {
                    'truncated' => "Content-Length: 500\r\n",
                    'auth' => $size,
                    'duplicate' => $size . $size,
                    'compressed' => "Content-Encoding: gzip\r\n",
                    'chunked' => "Transfer-Encoding: chunked\r\n",
                    default => '',
                };
                fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n$headers\r\n$body");
                break;
            }
            Candidates::check(in_array($target, ['/-/ready', '/-/healthy'], true));
            if ($case === 'slow' && $target === '/-/ready') {
                usleep(700000);
            }
            $code = $case === $target ? '503 Service Unavailable' : '200 OK';
            $length = $case === 'misframed' && $target === '/-/healthy' ? '' : "Content-Length: 3\r\n";
            fwrite($client, "HTTP/1.1 $code\r\n$length\r\nok\n");
        }
        fclose($client);
    }
    exit(0);
}

final class Config
{
    public static function snapshot(): array
    {
        return ['revision' => 'saved'];
    }
}

final class Candidates
{
    public const PRIVATE_DIR = '/synthetic';
    public const PUBLIC_DIR = '/public';
    public const BINARY = '/bin/alloy';

    public static function init(): void {}

    public static function check(bool $ok): void
    {
        if (!$ok) {
            throw new LogicException('Status fixture failed');
        }
    }

    public static function read(string $file): array
    {
        global $files;
        return $files[$file];
    }
}

function file_exists(string $file): bool
{
    global $files;
    return isset($files[$file]);
}

function file_get_contents(string $file): string
{
    return match ($file) {
        '/synthetic/supervisor.pid' => '101',
        '/synthetic/child.pid' => '102',
    };
}

// Substitute only FreeBSD command output. The second observation may see
// the same PID with a new start time, or another process owning the socket.
function proc_open(array $command, array $descriptors, &$pipes)
{
    global $case, $address, $children, $owners, $log, $requests;
    $requests .= stream_get_contents($log);
    $after = str_contains($requests, '/metrics');
    if ($requests !== '' && !$after) {
        throw new LogicException('Repeated identity check between requests');
    }
    $start = $after && $case === 'respawn' ? '12:00:01' : '12:00:00';
    $owner = $after && $case === 'rebound' ? 103 : 102;
    $output = match ($command[0]) {
        '/usr/bin/procstat' => $command[2] === '101' ? '101 /usr/sbin/daemon' : '102 /bin/alloy',
        '/bin/ps' => $command[3] === '101' ? 'os-alloy-gen[102]' :
            "101 Sat Dec 26 $start 2026 alloy run /public/gen/config.alloy",
        '/usr/bin/sockstat' => "alloy alloy $owner 3 tcp4 $address *:*",
    };
    if ($command[0] === '/bin/ps' && $command[3] === '102') {
        $children[] = $after;
    } elseif ($command[0] === '/usr/bin/sockstat') {
        $owners[] = $after;
    }
    return \proc_open(['/bin/echo', $output], $descriptors, $pipes);
}

function observe(string $scenario): array
{
    global $case, $address, $children, $owners, $files, $log, $requests;
    $case = $scenario;
    $children = $owners = [];
    $requests = '';
    $environment = ['ALLOY_HTTP_PASSWORD' => bin2hex(random_bytes(18))];
    $server = \proc_open([PHP_BINARY, __FILE__, 'serve', $case], [STDIN, ['pipe', 'w'], STDERR],
        $pipes, null, $environment);
    try {
        $log = $pipes[1];
        $address = trim(fgets($log));
        Candidates::check(str_starts_with($address, '127.0.0.1:'));
        stream_set_blocking($log, false);
        $files = [
            '/synthetic/active.json' => ['generation' => 'gen', 'revision' => 'active'],
            '/synthetic/gen/snapshot.json' => ['alloy' => ['general' => ['mode' => 'local']]],
            '/synthetic/gen/runtime.json' => [
                'address' => '127.0.0.1', 'port' => (int)explode(':', $address)[1],
                'tls' => false, 'http_user' => $case === 'auth' ? 'fixture' : '',
            ],
            '/synthetic/gen/environment.json' => $environment,
        ];
        $start = hrtime(true);
        $status = Runtime::status();
        $elapsed = (hrtime(true) - $start) / 1e9;
        stream_set_blocking($log, true);
        $requests .= stream_get_contents($log);
        // A detected change can short-circuit the other final check.
        $childOK = $children === [false, true] || ($case === 'rebound' && $children === [false]);
        $ownerOK = $owners === [false, true] || ($case === 'respawn' && $owners === [false]);
        if ($requests !== "1 /-/ready\n1 /-/healthy\n1 /metrics\n"
            || !$childOK || !$ownerOK) {
            throw new LogicException("$case: " . count($children) . ' child checks, ' . count($owners)
                . " socket checks, observed requests\n$requests");
        }
        if ($case === 'slow' && $elapsed > 1.45) {
            throw new LogicException("Status exceeded shared deadline ($elapsed seconds)");
        }
        return [$status['ready'], $status['health'], $status['metrics_sent']];
    } finally {
        fclose($pipes[1]);
        Candidates::check(proc_close($server) === 0);
    }
}

foreach ([
    'ok' => [true, 'healthy', 17],
    'auth' => [true, 'healthy', 17],
    '/-/ready' => [false, 'healthy', 17],
    '/-/healthy' => [true, 'unhealthy', 17],
    'truncated' => [true, 'healthy', null],
    'duplicate' => [true, 'healthy', null],
    'compressed' => [true, 'healthy', null],
    'chunked' => [true, 'healthy', null],
    'misframed' => [true, 'unhealthy', null],
    'slow' => [true, 'healthy', null],
    'respawn' => [false, 'unhealthy', null],
    'rebound' => [false, 'unhealthy', null],
] as $scenario => $expected) {
    $actual = observe($scenario);
    if ($actual !== $expected) {
        throw new LogicException("$scenario: unexpected status " . json_encode($actual));
    }
}
echo "Single connection, bounded identity checks, independent health, metrics and turnover verified\n";
