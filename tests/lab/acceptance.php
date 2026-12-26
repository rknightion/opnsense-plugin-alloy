<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Candidates;
use OPNsense\Alloy\Config;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Runtime;

function verifyLab(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

/** Read only the wire types used by remote_write v1 and Loki PushRequest. */
final class LabMessage
{
    private int $position = 0;

    public function __construct(private readonly string $bytes)
    {
    }

    private function take(int $size): string
    {
        verifyLab($size >= 0 && $size <= strlen($this->bytes) - $this->position, 'Truncated payload');
        $result = substr($this->bytes, $this->position, $size);
        $this->position += $size;
        return $result;
    }

    private function varint(): int
    {
        $value = 0;
        for ($shift = 0; $shift < 64; $shift += 7) {
            $byte = ord($this->take(1));
            $value |= ($byte & 127) << $shift;
            if ($byte < 128) {
                return $value;
            }
        }
        throw new RuntimeException('Malformed wire integer');
    }

    private function little(int $size): int
    {
        return unpack('V', str_pad($this->take($size), 4, "\0"))[1];
    }

    /** Both senders use raw Snappy blocks. Copy records may overlap their source. */
    public function decompress(): string
    {
        $size = $this->varint();
        verifyLab($size > 0 && $size <= 8388608, 'Unexpected decoded length');
        $out = '';
        while ($this->position < strlen($this->bytes)) {
            $tag = ord($this->take(1));
            $type = $tag & 3;
            $n = $tag >> 2;
            if ($type === 0) {
                $out .= $this->take(1 + ($n < 60 ? $n : $this->little($n - 59)));
            } else {
                $length = $type === 1 ? 4 + ($n & 7) : 1 + $n;
                $back = $type === 1 ? (($n >> 3) << 8) + $this->little(1) : $this->little($type === 2 ? 2 : 4);
                verifyLab($back > 0 && $back <= strlen($out), 'Bad Snappy reference');
                while ($length > 0) {
                    $count = min($length, $back);
                    $out .= substr($out, -$back, $count);
                    $length -= $count;
                }
            }
            verifyLab(strlen($out) <= $size, 'Oversized Snappy block');
        }
        verifyLab(strlen($out) === $size, 'Short Snappy block');
        return $out;
    }

    public static function fields(string $data): array
    {
        $reader = new self($data);
        $fields = [];
        while ($reader->position < strlen($data)) {
            $tag = $reader->varint();
            $fields[$tag >> 3][] = match ($tag & 7) {
                0 => $reader->varint(),
                1 => $reader->take(8),
                2 => $reader->take($reader->varint()),
                5 => $reader->take(4),
                default => throw new RuntimeException('Unsupported protobuf field'),
            };
        }
        return $fields;
    }

    public static function received(string $body, string $kind, string $run): bool
    {
        $message = self::fields((new self($body))->decompress());
        foreach ($message[1] ?? [] as $item) {
            $series = self::fields($item);
            if ($kind === 'metrics') {
                $labels = [];
                foreach ($series[1] ?? [] as $pair) {
                    $parts = self::fields($pair);
                    $labels[$parts[1][0]] = $parts[2][0] ?? '';
                }
                if (($labels['__name__'] ?? '') !== 'alloy_lab_value' || ($labels['lab_run'] ?? '') !== $run) {
                    continue;
                }
                foreach ($series[2] ?? [] as $data) {
                    $sample = self::fields($data);
                    if (isset($sample[1][0], $sample[2][0]) && unpack('e', $sample[1][0])[1] === 17.25) {
                        return true;
                    }
                }
            } else {
                $labels = $series[1][0] ?? '';
                if (!preg_match('/(?:^|[,{]\s*)lab_run="' . preg_quote($run, '/') . '"(?:,|})/', $labels)) {
                    continue;
                }
                foreach ($series[2] ?? [] as $data) {
                    $entry = self::fields($data);
                    if (isset($entry[1][0]) && ($entry[2][0] ?? '') === "alloy-lab-$run") {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}

/** Accept one bounded loopback request. Never log headers, credentials or payloads. */
function serveLab($socket, string $run, array &$seen): void
{
    stream_set_timeout($socket, 3);
    $request = trim((string)fgets($socket, 1024));
    $headers = [];
    for ($count = 0; $count < 64; $count++) {
        $line = fgets($socket, 4096);
        if ($line === "\r\n") {
            break;
        }
        verifyLab($line !== false && str_contains($line, ':'), 'Bad request headers');
        [$key, $value] = explode(':', $line, 2);
        $headers[strtolower($key)] = trim($value);
    }
    $content = '';
    if ($request === 'GET /metrics HTTP/1.1') {
        $content = "# TYPE alloy_lab_value gauge\nalloy_lab_value 17.25\n";
        $seen['scrape'] = true;
    } else {
        $kind = match ($request) {
            'POST /api/v1/write HTTP/1.1' => 'metrics',
            'POST /loki/api/v1/push HTTP/1.1' => 'logs',
            default => throw new RuntimeException('Unexpected request path'),
        };
        verifyLab(($headers['authorization'] ?? '') === 'Basic ' . base64_encode("$kind:synthetic-$run"), 'Wrong writer credentials');
        $length = (int)($headers['content-length'] ?? 0);
        verifyLab($length > 0 && $length <= 4194304, 'Expected bounded protobuf request');
        $body = stream_get_contents($socket, $length);
        verifyLab(strlen($body) === $length, 'Incomplete request');
        if (LabMessage::received($body, $kind, $run)) {
            $seen[$kind] = true;
        }
    }
    $code = $content === '' ? '204 No Content' : '200 OK';
    fwrite($socket, "HTTP/1.1 $code\r\nContent-Type: text/plain; version=0.0.4\r\nConnection: close\r\n"
        . 'Content-Length: ' . strlen($content) . "\r\n\r\n$content");
    fclose($socket);
}

function applyLab(string $revision, $server, string $run, array &$seen, bool $delivery): void
{
    $id = 'a1100000-0000-4000-8000-' . bin2hex(random_bytes(6));
    $request = ['request_id' => $id, 'expected_revision' => $revision];
    $job = Runtime::enqueue('apply', $request);
    verifyLab($job['operation_id'] === $id && Runtime::enqueue('apply', $request)['operation_id'] === $id,
        'Apply retry lost its operation ID');
    $deadline = microtime(true) + 90;
    $nextPoll = 0;
    do {
        if ($client = @stream_socket_accept($server, 0.25)) {
            serveLab($client, $run, $seen);
        }
        if (microtime(true) >= $nextPoll) {
            $status = Runtime::status($id);
            $result = $status['operation']['result'] ?? 'missing';
            verifyLab(in_array($result, ['pending', 'succeeded'], true), "Apply result $result");
            $nextPoll = microtime(true) + 1;
            if ($result === 'succeeded' && (!$delivery || isset($seen['metrics'], $seen['logs'], $seen['scrape']))) {
                verifyLab($status['ready'] && $status['process'] === 'running' && $status['active_revision'] === $revision
                    && $status['saved_revision'] === $revision && !$status['recovery'], 'Wrong active generation or process');
                verifyLab($status['mode'] === 'local' && $status['fleet'] === 'not-applicable'
                    && $status['metrics_sent'] > 0 && $status['logs_sent'] > 0,
                    'Missing local writer counters from the managed child');
                return;
            }
        }
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Timed out waiting for Apply and delivery. Observed ' . implode(', ', array_keys($seen)));
}

function acceptanceSettings(string $run, string $address, string $file): array
{
    $destination = ['enabled' => true, 'token' => "synthetic-$run", 'labels' => ['lab_run' => $run]];
    return [
        'general' => ['enabled' => true, 'mode' => 'local', 'reporting' => false],
        'metrics' => $destination + [
            'username' => 'metrics', 'url' => "http://$address/api/v1/write",
            'targets' => ['10000000-0000-4000-8000-000000000001' => [
                'address' => $address, 'interval' => '15s', 'labels' => ['job' => 'lab'],
            ]],
        ],
        'logs' => $destination + [
            'username' => 'logs', 'url' => "http://$address/loki/api/v1/push",
            'files' => ['20000000-0000-4000-8000-000000000002' => ['path' => $file, 'labels' => ['job' => 'lab']]],
        ],
    ];
}

function acceptance(): void
{
    require_once '/usr/local/etc/inc/config.inc';
    $initial = Config::snapshot();
    $status = Runtime::status();
    verifyLab($initial['revision'] === '0' && !$initial['alloy']['general']['enabled']
        && $status['process'] === 'stopped' && !$status['active_revision'] && !$status['maintenance']
        && !$status['restore_required'] && !$status['recovery'], 'Requires fresh disabled clone');
    $run = bin2hex(random_bytes(12));
    $server = stream_socket_server('tcp://127.0.0.1:0');
    verifyLab(is_resource($server), 'Unable to bind test receiver');
    $address = stream_socket_get_name($server, false);
    $file = Candidates::PUBLIC_DIR . "/acceptance-$run.log";
    Candidates::write($file, "alloy-lab-$run\n", true);
    $local = acceptanceSettings($run, $address, $file);
    $fleet = $local;
    $fleet['general']['mode'] = 'fleet';
    $fleet['fleet'] = ['username' => 'fixture', 'id' => $run, 'url' => 'https://fleet.example.invalid',
        'token' => "enrol-$run", 'write_token' => "write-$run"];
    $disabled = Config::submit('validate', ['expected_revision' => '0', 'alloy' => ['general' => ['enabled' => false]]]);
    verifyLab($disabled['validated'] === false, 'Disabled draft claimed full validation');
    $request = ['expected_revision' => '0', 'alloy' => $fleet, 'acknowledge_fleet' => true];
    verifyLab(Config::submit('validate', $request)['validated'] === true, 'Fleet validation did not run');
    $uuid = '30000000-0000-4000-8000-000000000003';
    $request['alloy']['customisations'][$uuid] = [
        'target' => 'fleet.remotecfg', 'order' => 1, 'text' => 'id = "duplicate"',
    ];
    try {
        Config::submit('validate', $request);
        throw new RuntimeException('Duplicate Fleet ID accepted');
    } catch (OPNsense\Alloy\ValidationError $error) {
        verifyLab(($error->location['field'] ?? null) === "customisations.$uuid.text"
            && ($error->location['line'] ?? null) === 1, 'Missing safe fragment location');
    }
    $bootstrap = Renderer::render(array_replace_recursive(Renderer::defaults(), $fleet));
    verifyLab(str_contains($bootstrap['config'], 'remotecfg {') && !str_contains($bootstrap['config'], $address)
        && !str_contains($bootstrap['config'], $file) && !str_contains($bootstrap['preview'], "enrol-$run")
        && !isset($bootstrap['environment']['ALLOY_METRICS_TOKEN']) && !isset($bootstrap['environment']['ALLOY_LOGS_TOKEN'])
        && Config::snapshot()['revision'] === '0', 'Fleet validation leaked local inputs or changed settings');
    echo "Fleet bootstrap validated with inactive local inputs suppressed\n";
    $row = '20000000-0000-4000-8000-000000000003';
    $private = Candidates::PUBLIC_DIR . "/restricted-$run.log";
    Candidates::write($private, "synthetic\n");
    try {
        foreach (['validate' => ['unmatched_source', "$private-missing*"], 'set' => ['unreadable_source', $private]] as $action => [$reason, $path]) {
            $draft = $local;
            $draft['logs']['files'][$row] = ['path' => $path];
            try {
                Config::submit($action, ['expected_revision' => '0', 'alloy' => $draft]);
                throw new RuntimeException('Invalid second log source accepted');
            } catch (OPNsense\Alloy\ValidationError $error) {
                verifyLab($error->getMessage() === $reason && $error->location === ['field' => "logs.files.$row.path"]
                    && Config::snapshot()['revision'] === '0', 'Bad source diagnostic or changed settings');
            }
        }
    } finally {
        unlink($private);
    }
    echo "Unmatched and unreadable second log sources refused by service account without saving\n";
    $saved = Config::submit('set', ['expected_revision' => '0', 'alloy' => $local]);
    $revision = $saved['revision'];
    verifyLab($revision !== '0' && Runtime::status()['process'] === 'stopped', 'Save changed running process');
    $seen = [];
    applyLab($revision, $server, $run, $seen, true);
    echo "Verified labelled remote_write sample and matching Loki entry for run $run\n";
    $dir = Candidates::PRIVATE_DIR;
    $pointer = Candidates::read("$dir/active.json");
    $pid = trim(file_get_contents("$dir/child.pid"));
    $rendered = Renderer::render(Config::snapshot()['alloy']);
    $active = file_get_contents(Candidates::PUBLIC_DIR . '/' . $pointer['generation'] . '/config.alloy');
    verifyLab($active === $rendered['config'] && !str_contains($active, "synthetic-$run")
        && !str_contains($rendered['preview'], "synthetic-$run") && !str_contains($active, 'remotecfg {'),
        'Local render mismatch or exposed credentials');
    foreach (['logging { level = }', "logging {}\nlogging {}"] as $text) {
        $patch = ['customisations' => ['30000000-0000-4000-8000-000000000003' => [
            'target' => 'local.additional', 'order' => 1, 'text' => $text,
        ]]];
        try {
            Config::submit('set', ['expected_revision' => $revision, 'alloy' => $patch]);
            throw new RuntimeException('Accepted invalid Alloy');
        } catch (InvalidArgumentException $error) {
            verifyLab(!str_contains($error->getMessage(), $text), 'Diagnostic exposed source');
        }
        verifyLab(Config::snapshot()['revision'] === $revision && Runtime::status()['ready']
            && Candidates::read("$dir/active.json") === $pointer && trim(file_get_contents("$dir/child.pid")) === $pid,
            'Rejected edit changed active state');
    }
    applyLab($revision, $server, $run, $seen, false);
    verifyLab(trim(file_get_contents("$dir/child.pid")) === $pid && Candidates::read("$dir/active.json") === $pointer,
        'Unchanged Apply replaced the process or active generation');
    echo "Invalid syntax and duplicate blocks rejected. Reapplying preserved child PID and generation\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    verifyLab(PHP_OS === 'FreeBSD' && ($argv[1] ?? '') === '--disposable-guest', 'Requires --disposable-guest on FreeBSD');
    acceptance();
}
