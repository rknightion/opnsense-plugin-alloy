<?php

// SPDX-License-Identifier: BSD-2-Clause
// Fresh, disconnected OPNsense 26.7 guest only. Restore its snapshot afterwards.
// Run from a checkout with the matching release package pair in dist.

declare(strict_types=1);

require_once __DIR__ . '/acceptance.php';
require_once dirname(__DIR__) . '/migration/legacy.php';
require_once dirname(__DIR__, 2) . '/tools/repository.php';

function protoField(int $tag, string $content): string
{
    $length = strlen($content);
    $wire = chr(($tag << 3) | 2);
    while ($length > 127) {
        $wire .= chr(($length & 127) | 128);
        $length >>= 7;
    }
    return $wire . chr($length) . $content;
}

function migrationConfig(string $run, string $address, ?string $log = null): string
{
    $credential = json_encode('synthetic-' . $run, JSON_THROW_ON_ERROR);
    $metrics = <<<ALLOY
prometheus.remote_write "migration" {
  external_labels = { lab_run = "$run" }
  endpoint {
    url = "http://$address/api/v1/write"
    basic_auth {
      username = "metrics"
      password = $credential
    }
  }
}
prometheus.scrape "migration" {
  targets = [{ "__address__" = "$address" }]
  scrape_interval = "5s"
  scrape_timeout = "3s"
  forward_to = [prometheus.remote_write.migration.receiver]
}

ALLOY;
    if ($log === null) {
        return $metrics;
    }
    return $metrics . <<<ALLOY

loki.write "migration" {
  external_labels = { lab_run = "$run" }
  endpoint {
    url = "http://$address/loki/api/v1/push"
    basic_auth {
      username = "logs"
      password = $credential
    }
  }
}
loki.source.file "migration" {
  targets = [{ "__path__" = "$log", "job" = "migration" }]
  forward_to = [loki.write.migration.receiver]
}

ALLOY;
}

// Connect unary protobuf from alloy-remote-config v0.0.12 collector.v1.
// Respond to GetConfig only for this guest's collector and synthetic credential.
function fleetRequest($client, string $id, string $config, bool $unavailable = false): bool
{
    stream_set_timeout($client, 3);
    $line = trim((string)fgets($client, 1024));
    verifyLab(preg_match('~^POST /collector\.v1\.CollectorService/(GetConfig|RegisterCollector|UnregisterCollector) HTTP/1\.1$~D',
        $line, $method) === 1, 'Unexpected Fleet method');
    $headers = [];
    for ($i = 0; $i < 64; $i++) {
        $line = fgets($client, 4096);
        if ($line === "\r\n") {
            break;
        }
        verifyLab($line !== false && str_contains($line, ':'), 'Invalid Fleet headers');
        [$key, $value] = explode(':', $line, 2);
        $headers[strtolower($key)] = trim($value);
    }
    $size = (int)($headers['content-length'] ?? 0);
    verifyLab(($headers['authorization'] ?? '') === 'Basic ' . base64_encode("synthetic:enrol-$id")
        && ($headers['content-type'] ?? '') === 'application/proto' && $size > 0 && $size <= 1048576, 'Invalid Fleet request');
    $body = stream_get_contents($client, $size);
    verifyLab(strlen($body) === $size && (LabMessage::fields($body)[1][0] ?? '') === $id, 'Collector identity changed');
    if ($unavailable) {
        fwrite($client, "HTTP/1.1 503 Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        return false;
    }
    $get = $method[1] === 'GetConfig';
    $response = $get ? protoField(1, $config) . protoField(2, hash('sha256', $config)) : '';
    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/proto\r\nConnection: close\r\nContent-Length: "
        . strlen($response) . "\r\n\r\n$response");
    fclose($client);
    return $get;
}

function receiver($fleet, array $targets, string $dir, string $id, bool $daemon): void
{
    $seen = [];
    $deadline = time() + 900;
    while (time() < $deadline && !file_exists("$dir/end")) {
        $sockets = [$fleet, ...array_values($targets)];
        $write = $except = null;
        if (!stream_select($sockets, $write, $except, 1)) {
            continue;
        }
        foreach ($sockets as $server) {
            $client = stream_socket_accept($server, 3);
            verifyLab(is_resource($client), 'Receiver failed to accept a connection');
            if ($server === $fleet) {
                $run = trim(file_get_contents("$dir/phase"));
                $config = migrationConfig($run, stream_socket_get_name($targets[$run], false), $daemon ? "$dir/$run.log" : null);
                $down = is_file("$dir/outage");
                if (fleetRequest($client, $id, $config, $down)) {
                    $seen[$run]['fleet'] = true;
                } elseif ($down) {
                    touch("$dir/unavailable");
                }
            } else {
                $run = array_search($server, $targets, true);
                $seen[$run] ??= [];
                if ($run === "plugin-$id" && is_file("$dir/outage")) {
                    $fresh = [];
                    serveLab($client, $run, $fresh);
                    foreach (array_keys($fresh) as $kind) {
                        touch("$dir/cached-$kind");
                    }
                    continue;
                }
                serveLab($client, $run, $seen[$run]);
            }
            if ((!$daemon || isset($seen[$run]['logs'])) && isset($seen[$run]['fleet'], $seen[$run]['metrics'], $seen[$run]['scrape'])) {
                touch("$dir/received-$run");
            }
        }
    }
}

function awaitMetric(string $dir, string $phase): void
{
    // Switch only after the new process has started. Cached configuration and
    // buffered samples still go to the previous receiver and cannot pass.
    file_put_contents("$dir/next", $phase);
    rename("$dir/next", "$dir/phase");
    $until = time() + 70;
    do {
        if (is_file("$dir/received-$phase")) {
            echo "$phase authenticated Fleet request and labelled metric received\n";
            return;
        }
        verifyLab(!is_file("$dir/error"), 'Loopback receiver failed');
        usleep(200000);
    } while (time() < $until);
    throw new RuntimeException('Timed out waiting for receiver evidence');
}

function warmRestart(string $dir, string $operation): void
{
    // Run the real boot path in a new process. Close the old process before
    // counting any scrapes or writes and reject every new Fleet request.
    putenv("ALLOY_MIGRATION_ID=$operation");
    $host = new MigrationHost();
    $control = '/usr/local/opnsense/scripts/OPNsense/Alloy/control.php';
    verifyLab($host->command([$control, 'stop']) === 'succeeded', 'Could not stop the imported process');
    touch("$dir/outage");
    try {
        verifyLab($host->command([$control, 'boot']) === 'succeeded', 'Boot failed with Fleet unavailable');
        $deadline = time() + 70;
        do {
            if (is_file("$dir/unavailable") && is_file("$dir/cached-scrape") && is_file("$dir/cached-metrics")) {
                echo "New scrape and matching write after cold start with Fleet returning HTTP 503\n";
                return;
            }
            usleep(200000);
        } while (time() < $deadline);
        throw new RuntimeException('Missing evidence of warm-cache recovery');
    } finally {
        unlink("$dir/outage");
        putenv('ALLOY_MIGRATION_ID');
    }
}

function verifyCleanGuest(MigrationHost $host): void
{
    verifyLab(PHP_OS === 'FreeBSD' && $host->command(['/usr/bin/id', '-u']) === '0'
        && extension_loaded('openssl') && function_exists('pcntl_fork'), 'Requires a disposable FreeBSD guest as root');
    $host->unmanaged(LegacyLayout::FILES);
    $host->command(['/bin/pgrep', '-x', 'alloy'], [1]);
    verifyLab(!array_intersect(['os-alloy', 'os-alloy-devel', 'alloy-runtime', 'alloy', 'grafana-alloy'],
        array_keys($host->inventory())), 'Requires a fresh package inventory');
    foreach (['/usr/local/bin/alloy', '/usr/local/etc/alloy', '/var/db/alloy-plugin', '/var/db/alloy-test',
        '/usr/local/opnsense/version/alloy', ...LegacyLayout::FILES] as $file) {
        verifyLab(!file_exists($file) && !is_link($file), 'Legacy or plugin paths already exist');
    }
    $host->command(['/usr/sbin/pw', 'usershow', 'alloy'], [67]);
    $host->command(['/usr/sbin/pw', 'groupshow', 'alloy'], [65]);
    $repo = dirname(__DIR__, 2);
    foreach (packageVersions() as $package => $version) {
        $file = "$repo/dist/$package-$version.pkg";
        $files = $host->command(['/usr/local/sbin/pkg', 'query', '-F', $file, '%Fp']);
        foreach (explode("\n", $files) as $path) {
            verifyLab(str_starts_with($path, '/usr/local/') && !file_exists($path) && !is_link($path),
                'Package would replace an existing file');
        }
    }
    verifyLab(disk_free_space('/var/db') > 2000000000 && disk_free_space('/usr/local') > 2000000000, 'Insufficient guest space');
}

function migrateGuest(bool $daemon): void
{
    umask(0077);
    $host = new MigrationHost();
    verifyCleanGuest($host);
    if ($daemon) {
        foreach (['/data-alloy', '/var/db/alloy', '/var/log/alloy.log', '/var/run/alloy.pid'] as $path) {
            verifyLab(!file_exists($path) && !is_link($path), 'Existing daemon files');
        }
        // The old listener binds all IPv4 interfaces. Never expose it to a network.
        $interfaces = $host->command(['/sbin/ifconfig', '-a']);
        foreach (preg_split('/\n(?=\S)/', $interfaces) as $interface) {
            verifyLab(str_starts_with($interface, 'lo0:') || !preg_match('/^\s*status:\s*active\b/m', $interface),
                'Disconnect every guest network link before testing the wildcard listener');
        }
        $port = stream_socket_server('tcp://0.0.0.0:12345');
        verifyLab(is_resource($port), 'The legacy port is unavailable');
        fclose($port);
    }
    $repo = dirname(__DIR__, 2);
    $id = bin2hex(random_bytes(10));
    $dir = "/var/db/lab-migration-$id";
    verifyLab(mkdir($dir, 0700), 'Cannot create isolated lab directory');
    echo "Private recovery directory $dir/stage\n";
    $host->command([PHP_BINARY, "$repo/tools/migrate.php", 'stage', "$dir/stage", "$repo/dist"]);
    $release = Migration::read("$repo/packaging/upstream.json");
    $version = Migration::read("$dir/stage/release.json")['versions']['alloy-runtime'];
    $archive = "$dir/stage/alloy-runtime-$version.pkg";
    $out = fopen(LegacyLayout::BIN, 'xb');
    $tar = proc_open(['/usr/bin/tar', '-xOf', $archive, '*/bin/alloy'], [STDIN, $out, STDERR], $pipes);
    verifyLab(proc_close($tar) === 0 && fclose($out)
        && hash_file('sha256', LegacyLayout::BIN) === $release['binary_sha256'], 'Unexpected legacy executable');
    chmod(LegacyLayout::BIN, 0755);
    $host->command(['/usr/bin/openssl', 'req', '-new', '-newkey', 'rsa:2048', '-nodes', '-x509', '-days', '1',
        '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1', '-out', "$dir/ca.pem", '-keyout', "$dir/key.pem"]);
    $context = stream_context_create(['ssl' => ['local_cert' => "$dir/ca.pem", 'local_pk' => "$dir/key.pem",
        'verify_peer' => false, 'verify_peer_name' => false]]);
    $fleet = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    $url = 'https://' . stream_socket_get_name($fleet, false);
    foreach (['legacy', 'plugin', 'restored'] as $phase) {
        if ($daemon) {
            file_put_contents("$dir/$phase-$id.log", "alloy-lab-$phase-$id\n");
        }
        $targets["$phase-$id"] = stream_socket_server('tcp://127.0.0.1:0');
    }
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $rc = str_replace(['alloy run ', '127.0.0.1:12345'], ['alloy run --disable-reporting ', $address], LAUNCHER);
    $config = str_replace(['https://fleet.example.invalid', '"1m"'], [$url, '"10s"'], BOOTSTRAP);
    $environment = "GCLOUD_FM_COLLECTOR_ID=$id\nGCLOUD_FM_TOKEN=enrol-$id\nSSL_CERT_FILE=$dir/ca.pem\n";
    if ($daemon) {
        $rc = DAEMON_RC;
        $config = str_replace(['https://fleet.example.invalid', 'synthetic-collector',
            'https://metrics.example.invalid', 'https://logs.example.invalid'], [$url, $id, $url, $url], DAEMON_BOOTSTRAP);
        $environment = "ALLOY_LOCAL_TOKEN=enrol-$id\nSSL_CERT_FILE=$dir/ca.pem\n"
            . "GCLOUD_RW_API_KEY=writer-$id\nGCLOUD_FM_COLLECTOR_ID=$id\n";
    }
    $layout = LegacyLayout::parse($rc, $config, $environment);
    $legacyStorage = $daemon ? '/data-alloy' : '/var/db/alloy-test';
    $storage = getenv('ALLOY_LAB_STORAGE');
    verifyLab($storage === false || ($daemon && $storage === '/alloy-queue/collector'
        && is_dir('/alloy-queue') && !file_exists($storage)), 'Expected a fresh supervised fixture storage root');
    $destination = $storage === false ? [] : [$storage];
    $pluginStorage = $storage ?: ($daemon ? '/var/db/alloy' : $legacyStorage);
    mkdir('/usr/local/etc/alloy', 0700);
    mkdir($legacyStorage, 0700);
    file_put_contents(LegacyLayout::RC, $rc);
    chmod(LegacyLayout::RC, 0755);
    file_put_contents(LegacyLayout::CONFIG, $config);
    file_put_contents(LegacyLayout::ENV, $environment);
    file_put_contents("$legacyStorage/legacy-marker", $id);
    file_put_contents("$dir/phase", "legacy-$id");
    $child = pcntl_fork();
    verifyLab($child >= 0, 'Cannot start receiver');
    if (!$child) {
        try {
            receiver($fleet, $targets, $dir, $id, $daemon);
            exit(0);
        } catch (Throwable $error) {
            touch("$dir/error");
            fwrite(STDERR, 'Loopback receiver failed at line ' . $error->getLine() . "\n");
            exit(1);
        }
    }
    foreach ([$fleet, ...array_values($targets)] as $socket) {
        fclose($socket);
    }
    $cli = static function (string ...$args) use ($dir): array {
        $command = [PHP_BINARY, "$dir/stage/migrate.php", ...$args];
        $process = proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        verifyLab(proc_close($process) === 0, "Migration step failed: {$args[0]}");
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    };
    try {
        $host->restart($layout);
        $host->ready($layout);
        awaitMetric($dir, "legacy-$id");
        $report = $cli('preflight', ...$destination);
        verifyLab($report['running'] && $report['reporting'] === $daemon && $report['collector'] === $id
            && $report['endpoint'] === $url && $report['storage'] === $legacyStorage
            && !str_contains(json_encode($report), "enrol-$id"), 'Preflight mismatch');
        if ($daemon) {
            verifyLab($report['listener'] === '127.0.0.1:12345' && $report['legacy_listener'] === '0.0.0.0:12345'
                && !$report['shared_write_credential'] && count($report['removed_writers']) === 2, 'Unexpected daemon migration proposal');
            echo "Independent remote metrics and log writers verified before handover\n";
        }
        $result = $cli('handover', $report['trust'], $report['confirm_remote_writers'] ?? '', ...$destination);
        verifyLab($result['running'] && $result['owner'] === 'handover', 'Unexpected ownership after migration');
        awaitMetric($dir, "plugin-$id");
        // A restart would mask an inherited lock by closing the original child's descriptors.
        $receipt = fopen("$dir/stage/release.json", 'r+');
        verifyLab(flock($receipt, LOCK_EX | LOCK_NB), 'Imported collector retained the handover lock');
        fclose($receipt);
        if ($daemon) {
            $base = '/var/db/alloy-plugin/private';
            $generation = Migration::read("$base/active.json")['generation'];
            $values = Migration::read("$base/$generation/environment.json");
            verifyLab($values['GCLOUD_RW_API_KEY'] === "writer-$id"
                && $values['GCLOUD_FM_TOKEN'] === "enrol-$id", 'Write credential changed during import');
        }
        if ($daemon) {
            $listeners = $host->command(['/usr/bin/sockstat', '-4l', '-P', 'tcp', '-p', '12345']);
            verifyLab(str_contains($listeners, '127.0.0.1:12345') && !preg_match('/(?:\*|0\.0\.0\.0):12345/', $listeners),
                'Plugin did not narrow the legacy listener');
            echo "Remote metrics and logs delivered through the imported collector\n";
            warmRestart($dir, $result['operation']);
        }
        $state = glob("$pluginStorage/*/legacy-marker");
        verifyLab(count($state) === 1 && file_get_contents($state[0]) === $id, 'Legacy state missing');
        file_put_contents(dirname($state[0]) . '/plugin-marker', $id);
        verifyLab($cli('commit', $result['operation'])['owner'] === 'plugin', 'Migration commit failed');
        $private = '/var/db/alloy-plugin/private';
        $active = Migration::read("$private/active.json");
        file_put_contents("$private/journal.json", json_encode([
            'old' => [], 'new' => $active, 'phase' => $daemon ? 'committed' : 'starting', 'running' => false,
        ], JSON_THROW_ON_ERROR));
        verifyLab($cli('rollback', $result['operation'])['owner'] === 'legacy', 'Legacy rollback failed');
        verifyLab(!file_exists("$private/journal.json"), 'Rollback retained the interrupted Apply journal');
        awaitMetric($dir, "restored-$id");
        $intervening = glob(dirname($pluginStorage) . "/.alloy-{$result['operation']}/intervening/*/plugin-marker");
        verifyLab(count($intervening) === 1 && file_get_contents($intervening[0]) === $id
            && file_get_contents("$legacyStorage/legacy-marker") === $id
            && !file_exists("$legacyStorage/plugin-marker") && file_get_contents(LegacyLayout::ENV) === $environment
            && file_get_contents(LegacyLayout::CONFIG) === $config && file_get_contents(LegacyLayout::RC) === $rc
            && hash_file('sha256', LegacyLayout::BIN) === $release['binary_sha256'], 'Rollback state mismatch');
        $host->stop($layout, $host->legacyPid($layout));
        $host->unmanaged(LegacyLayout::FILES);
        verifyLab(!array_intersect(['os-alloy', 'alloy-runtime'], array_keys($host->inventory())), 'Packages remained installed');
        echo "Legacy files and stopped snapshot restored. New queue retained separately. Revert the guest snapshot.\n";
    } finally {
        touch("$dir/end");
        pcntl_waitpid($child, $status);
    }
}

if (realpath($argv[0]) === __FILE__) {
    $daemon = $argv === [$argv[0], '--disposable-guest', '--daemon'];
    verifyLab($daemon || $argv === [$argv[0], '--disposable-guest'], 'Explicit --disposable-guest required');
    migrateGuest($daemon);
}
