<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use DomainException;
use OPNsense\Core\Backend;
use Throwable;

final class Runtime
{
    private const DIR = Candidates::PRIVATE_DIR;
    private const UUID = '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D';
    private static ?string $request = null;
    // One worker runs one job. This diagnostic phase never changes journal recovery semantics.
    private static string $step = 'preflight';
    private const FAILURES = [
        'preflight' => 'preflight_failed', 'validating' => 'validation_failed',
        'stopping' => 'stop_failed', 'storage' => 'storage_failed',
        'checking_space' => 'space_unavailable', 'copying' => 'copy_failed',
        'moving' => 'move_failed', 'activating' => 'activation_failed',
        'starting' => 'start_failed', 'committing' => 'commit_failed',
        'recovering' => 'recovery_failed',
    ];
    private const REASONS = [
        'busy', 'stale', 'maintenance', 'restore_required', 'apply_required', 'unsafe_move',
        'recovery_required', 'handover', 'no_recovery', 'invalid_configuration', 'unreadable_source',
        'insufficient_space', 'interrupted', 'unmatched_source',
    ];

    private static function lock(string $name, callable $fn): mixed
    {
        $stream = fopen(self::DIR . "/$name.lock", 'ce');
        Candidates::check($stream !== false);
        try {
            if (!flock($stream, LOCK_EX | LOCK_NB)) {
                throw new DomainException('busy');
            }
            return $fn();
        } finally {
            fclose($stream);
        }
    }

    private static function get(string $name): array
    {
        $file = self::DIR . "/$name.json";
        clearstatcache(true, $file);
        return file_exists($file) ? Candidates::read($file) : [];
    }

    private static function put(string $name, array $data): void
    {
        Candidates::write(self::DIR . "/$name.json", $data);
    }

    private static function remove(string $name): void
    {
        $file = self::DIR . "/$name.json";
        if (file_exists($file)) {
            Candidates::check(unlink($file));
            Candidates::sync(dirname($file));
        }
    }

    private static function digest(array $values): string
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = [self::digest($value)];
            }
        }
        ksort($values);
        return hash('sha256', serialize($values));
    }

    private static function restored(array $snapshot): bool
    {
        $receipt = self::get('receipt');
        if (!$receipt && $snapshot['revision'] === '0' && !self::get('active')) {
            return false;
        }
        if (($receipt['digest'] ?? '') === self::digest($snapshot)) {
            return false;
        }
        // The previous schema omitted this empty default. Existing receipts remain valid.
        if (($snapshot['alloy']['general']['probe_cert_ref'] ?? null) === '') {
            unset($snapshot['alloy']['general']['probe_cert_ref']);
            return ($receipt['digest'] ?? '') !== self::digest($snapshot);
        }
        return true;
    }

    private static function checkReceipt(array $snapshot): bool
    {
        if (self::restored($snapshot) && !self::interruptedMove($snapshot)) {
            self::put('restore', ['revision' => $snapshot['revision']]);
        }
        if (self::get('restore')) {
            self::remove('active');
            self::remove('journal');
            self::remove('rejected');
            return false;
        }
        return true;
    }

    private static function ownership(bool $requireHandover = false): void
    {
        $marker = self::get('ownership');
        if (!$requireHandover && (!$marker || ($marker['owner'] ?? '') === 'plugin')) {
            return;
        }
        if (
            ($marker['owner'] ?? '') !== 'handover' || !is_string($marker['id'] ?? null)
            || !preg_match('/^[a-f0-9]{32}$/D', $marker['id']) || getenv('ALLOY_MIGRATION_ID') !== $marker['id']
        ) {
            throw new DomainException('handover');
        }
    }

    /** The migration tool has stopped the legacy writer and checked the imported identity. */
    public static function adopt(array $snapshot): void
    {
        Candidates::init();
        self::exclusive(function () use ($snapshot) {
            self::ownership(true);
            Candidates::check(!self::get('maintenance') && !self::get('journal') && self::stopped());
            self::pin($snapshot, []);
            $key = 'state-' . $snapshot['state'];
            $path = self::statePath($snapshot);
            $record = [
                'storage' => $path, 'identity' => self::identity($snapshot['alloy']),
                'user' => $snapshot['alloy']['general']['user'],
            ];
            Candidates::check(!self::get($key) || self::get($key) === $record);
            self::storageRoot(dirname($path));
            self::put($key, $record);
            self::state($snapshot, false);
        });
    }

    public static function writer(callable $fn): mixed
    {
        Candidates::init();
        return self::lock('writer', function () use ($fn) {
            self::ownership();
            $journal = self::get('journal');
            if (isset($journal['move']) && $journal['phase'] !== 'committed') {
                throw new DomainException('recovery_required');
            }
            if (self::get('maintenance')) {
                throw new DomainException('maintenance');
            }
            self::checkReceipt(Config::locked(fn() => Config::snapshot()));
            return $fn();
        });
    }

    /** Called by the settings writer only after a successful save and reread. */
    public static function receipt(array $snapshot): void
    {
        self::put('receipt', ['digest' => self::digest($snapshot)]);
    }

    private static function uuid(): string
    {
        $hex = Candidates::nonce();
        $hex[12] = '4';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }

    private static function identity(array $model): string
    {
        $mode = $model['general']['mode'];
        $keys = $mode === 'fleet' ? ['fleet'] : ['metrics', 'logs'];
        $identity = [$mode];
        foreach ($keys as $key) {
            $section = $model[$key];
            $identity[] = [$section['url'], $section['username'], $section['id'] ?? ''];
        }
        return self::digest($identity);
    }

    private static function opaque(array $model): string
    {
        $mode = $model['general']['mode'];
        return self::digest([
            $mode === 'local' ? $model['customisations'] : [],
            Catalogue::environment($mode, $model['environment']),
        ]);
    }

    private static function actions(array $old, array $candidate): array
    {
        $before = $old['alloy'];
        $after = $candidate['alloy'];
        if (
            empty($old['state']) || (!$before['general']['enabled'] && preg_match(self::UUID, $old['state'])
            && !self::get('state-' . $old['state']))
        ) {
            return [];
        }
        if ($before['general']['storage'] !== $after['general']['storage']) {
            throw new DomainException('move_required');
        }
        if (self::identity($before) !== self::identity($after)) {
            return ['fresh'];
        }
        return self::opaque($before) === self::opaque($after) ? [] : ['fresh', 'retain'];
    }

    public static function plan(array $existing, array $candidate): array
    {
        $actions = self::actions($existing, $candidate);
        if (!$actions) {
            return [];
        }
        Candidates::init();
        $id = Candidates::nonce();
        self::put("plan-$id", [
            'digest' => self::digest([$existing, $candidate]), 'expires' => time() + 300, 'state' => self::uuid(),
        ]);
        return ['state_plan' => $id, 'state_actions' => $actions];
    }

    /** Under the writer lock, consume a plan once, even if persistence later fails. */
    public static function select(array $existing, array $candidate, ?string $plan, ?string $action): string
    {
        $actions = self::actions($existing, $candidate);
        if (!$actions) {
            return ($existing['state'] ?? '') ?: self::uuid();
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $plan ?? '') && in_array($action, $actions, true)) {
            $saved = self::get("plan-$plan");
            if ($saved && $saved['expires'] >= time() && $saved['digest'] === self::digest([$existing, $candidate])) {
                self::remove("plan-$plan");
                return $action === 'retain' ? $existing['state'] : $saved['state'];
            }
        }
        throw new DomainException('state_conflict');
    }

    private static function command(array $args, ?int &$exit = null): string
    {
        $process = proc_open($args, [
            ['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w'],
        ], $pipes, '/', ['PATH' => '/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin']);
        Candidates::check(is_resource($process));
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        return trim($output);
    }

    private static function run(array $args): void
    {
        self::command($args, $exit);
        Candidates::check($exit === 0);
    }

    private static function pid(string $name): int
    {
        $value = trim((string)@file_get_contents(self::DIR . "/$name.pid"));
        return ctype_digit($value) ? (int)$value : 0;
    }

    private static function executable(int $pid, string $path): bool
    {
        if ($pid < 2) {
            return false;
        }
        $info = self::command(['/usr/bin/procstat', '-b', (string)$pid], $exit);
        return !$exit && str_ends_with($info, $path) && preg_match('/\s' . preg_quote($path, '/') . '$/D', $info);
    }

    private static function supervisor(string $generation): int
    {
        $pid = self::pid('supervisor');
        if (self::executable($pid, '/usr/sbin/daemon')) {
            $title = self::command(['/bin/ps', '-ww', '-p', (string)$pid, '-o', 'args=']);
            if (str_contains($title, "os-alloy-$generation" . '[')) {
                return $pid;
            }
        }
        return 0;
    }

    /** Identity changes on a daemon respawn, even when the config and socket are identical. */
    private static function child(array $active): ?array
    {
        if (empty($active['generation']) || !($parent = self::supervisor($active['generation']))) {
            return null;
        }
        return self::identify($active['generation'], $parent);
    }

    private static function identify(string $generation, int $parent): ?array
    {
        $pid = self::pid('child');
        if (!self::executable($pid, Candidates::BINARY)) {
            return null;
        }
        $line = self::command(['/bin/ps', '-ww', '-p', (string)$pid, '-o', 'ppid=', '-o', 'lstart=', '-o', 'args=']);
        $config = Candidates::PUBLIC_DIR . '/' . $generation . '/config.alloy';
        if (
            !preg_match('/^' . $parent . '\s+(.{24})\s+/', $line, $match)
            || !str_ends_with($line, ' ' . $config)
        ) {
            return null;
        }
        return [$pid, $parent, $match[1]];
    }

    private static function ownsSocket(int $pid, string $address, int $port): bool
    {
        $ipv6 = str_contains($address, ':');
        $lines = self::command(['/usr/bin/sockstat', $ipv6 ? '-6l' : '-4l', '-P', 'tcp', '-p', (string)$port], $exit);
        if ($exit !== 0) {
            return false;
        }
        $owners = [];
        foreach (explode("\n", $lines) as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (!isset($fields[5]) || !str_ends_with($fields[5], ":$port")) {
                continue;
            }
            $ip = trim(substr($fields[5], 0, -strlen(":$port")), '[]');
            if ($ip === '*' || @inet_pton($ip) === inet_pton($address)) {
                $owners[] = (int)$fields[2];
            }
        }
        return $owners === [$pid];
    }

    private static function probe(array $active, ?array $identity): bool
    {
        return self::readProbes($active, $identity, false)[0];
    }

    private static function readProbes(array $active, ?array $identity, bool $status): array
    {
        $empty = [false, false, ''];
        if (!$identity) {
            return $empty;
        }
        $id = $active['generation'];
        $runtime = self::get("$id/runtime");
        $ip = match ($runtime['address']) {
            '0.0.0.0' => '127.0.0.1', '::' => '::1', default => $runtime['address'],
        };
        $port = $runtime['port'];
        if (!self::ownsSocket($identity[0], $ip, $port)) {
            return $empty;
        }
        $host = str_contains($ip, ':') ? "[$ip]" : $ip;
        $options = ['socket' => ['bindto' => "$host:0"]];
        if ($runtime['tls']) {
            $options['ssl'] = Candidates::probeOptions(Candidates::PUBLIC_DIR . "/$id", self::DIR . "/$id");
        }
        $scheme = $runtime['tls'] ? 'tls' : 'tcp';
        $deadline = hrtime(true) + 1000000000;
        $stream = @stream_socket_client(
            "$scheme://$host:$port",
            $errno,
            $error,
            1,
            STREAM_CLIENT_CONNECT,
            stream_context_create($options)
        );
        if (!$stream) {
            return $empty;
        }
        $headers = "Host: $host:$port\r\n";
        if ($runtime['http_user'] !== '') {
            $password = self::get("$id/environment")['ALLOY_HTTP_PASSWORD'];
            $headers .= 'Authorization: Basic ' . base64_encode($runtime['http_user'] . ':' . $password) . "\r\n";
        }
        // Keep activation readiness-only. Status requests the two small, length-framed
        // replies first, then uncompressed, close-delimited HTTP/1.0 metrics.
        $keep = "\r\n{$headers}Connection: keep-alive\r\n\r\n";
        $close = "\r\n{$headers}Connection: close\r\n\r\n";
        $request = $status
            ? "GET /-/ready HTTP/1.1{$keep}GET /-/healthy HTTP/1.1{$keep}GET /metrics HTTP/1.0{$close}"
            : "GET /-/ready HTTP/1.0{$close}";
        $result = $empty;
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if (
            $remaining > 0 && stream_set_timeout($stream, 0, $remaining)
            && @fwrite($stream, $request) === strlen($request)
        ) {
            if ($status) {
                $result = self::statusReplies($stream, $deadline);
            } else {
                $result[0] = (bool)preg_match('#^HTTP/1\.[01] 200 #', (string)@fgets($stream, 256));
            }
        }
        fclose($stream);
        return self::ownsSocket($identity[0], $ip, $port) && self::child($active) === $identity ? $result : $empty;
    }

    private static function statusReplies($stream, int $deadline): array
    {
        $result = [false, false, ''];
        $limit = 16384;
        $response = '';
        $complete = false;
        if (!stream_set_blocking($stream, false)) {
            return $result;
        }
        // Three headers and two short bodies in addition to the metrics budget.
        while (strlen($response) <= Telemetry::MAX_BYTES + 5 * $limit && hrtime(true) < $deadline) {
            $chunk = @fread($stream, $limit);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                if (feof($stream)) {
                    $complete = true;
                    break;
                }
                $read = [$stream];
                $write = $except = null;
                $remaining = intdiv($deadline - hrtime(true), 1000);
                if ($remaining <= 0 || @stream_select($read, $write, $except, 0, $remaining) !== 1) {
                    break;
                }
            }
            $response .= $chunk;
        }
        $offset = 0;
        for ($i = 0; $i < 3; $i++) {
            $end = strpos($response, "\r\n\r\n", $offset);
            if ($end === false || $end - $offset > $limit) {
                break;
            }
            $header = substr($response, $offset, $end - $offset);
            $offset = $end + 4;
            if (
                !preg_match('#^HTTP/1\.[01] ([2-5][0-9]{2}) #', $header, $code)
                || preg_match('/^(Transfer-Encoding|Content-Encoding):/mi', $header)
                || preg_match_all('/^Content-Length:[ \t]*([^\r\n]*)/mi', $header, $matches) > 1
            ) {
                break;
            }
            $length = $matches[1][0] ?? null;
            if ($i < 2) {
                if (
                    $length === null || (string)(int)$length !== $length || (int)$length < 0
                    || (int)$length > $limit || $offset + (int)$length > strlen($response)
                ) {
                    break;
                }
                $result[$i] = $code[1] === '200';
                $offset += (int)$length;
            } elseif (
                $code[1] === '200' && $complete && strlen($response) - $offset <= Telemetry::MAX_BYTES
                && ($length === null || $length === (string)(strlen($response) - $offset))
                && str_ends_with($response, "\n")
            ) {
                $result[2] = substr($response, $offset);
            }
        }
        return $result;
    }

    private static function running(): bool
    {
        return self::supervisor(self::get('process')['generation'] ?? '') > 0;
    }

    private static function processState(?array $child): string
    {
        if ($child) {
            return 'running';
        }
        $generation = self::get('process')['generation'] ?? '';
        if ($generation && self::supervisor($generation)) {
            return 'restart-loop';
        }
        return $generation && self::identify($generation, 1) ? 'orphaned' : 'stopped';
    }

    private static function stopped(): bool
    {
        if (self::running() || self::executable(self::pid('child'), Candidates::BINARY)) {
            return false;
        }
        // Refuse a second writer even if both PID files disappeared.
        self::command(['/bin/pgrep', '-f', '(^|/)alloy run( |$)'], $exit);
        if ($exit !== 1) {
            return false;
        }
        self::command(['/bin/pgrep', '-f', '^daemon: os-alloy-'], $exit);
        return $exit === 1;
    }

    private static function stop(): bool
    {
        $process = self::get('process');
        $parent = self::supervisor($process['generation'] ?? '');
        if ($parent) {
            self::command(['/bin/kill', '-TERM', (string)$parent]);
        }
        $until = microtime(true) + ($process['timeout'] ?? 90);
        $signalled = false;
        do {
            // daemon may have died before forwarding TERM. Only its recorded
            // generation, reparented to init and still the same process, qualifies.
            if (!$signalled && !empty($process['generation']) && !self::running()) {
                $generation = $process['generation'];
                $orphan = self::identify($generation, 1);
                if ($orphan && $orphan === self::identify($generation, 1)) {
                    self::command(['/bin/kill', '-TERM', (string)$orphan[0]]);
                    $signalled = true;
                }
            }
            if (self::stopped()) {
                self::remove('process');
                return true;
            }
            usleep(200000);
        } while (microtime(true) < $until);
        return false;
    }

    private static function start(array $active, ?array $selected = null): bool
    {
        if (empty($active['generation']) || $active['binary'] !== Candidates::binary() || !self::stopped()) {
            return false;
        }
        self::lock('writer', function () use ($active, $selected) {
            self::ownership();
            $current = Config::locked(fn() => Config::snapshot());
            if (!$selected || self::digest($current) !== self::digest($selected)) {
                Candidates::check(self::checkReceipt($current));
            }
            Candidates::check(self::get('active') === $active);
            self::put('process', $active);
            self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/launcher.php', 'run']);
        });
        $until = microtime(true) + 30;
        $identity = null;
        do {
            $current = self::child($active);
            if ($identity !== null && $identity !== $current) {
                return false;
            }
            $identity = $current;
            if (self::probe($active, $identity)) {
                return true;
            }
            usleep(200000);
        } while (microtime(true) < $until);
        return false;
    }

    private static function statePath(array $snapshot): string
    {
        $root = $snapshot['alloy']['general']['storage'];
        Candidates::check(Catalogue::path($root) && preg_match(self::UUID, $snapshot['state'] ?? ''));
        return $root . '/' . $snapshot['state'];
    }

    private static function storageRoot(string $root): void
    {
        Candidates::check(!str_starts_with($root . '/', Candidates::BASE . '/'));
        $parent = dirname($root);
        Candidates::check(realpath($parent) === $parent && fileowner($parent) === 0 && !(fileperms($parent) & 0022));
        if (!file_exists($root)) {
            Candidates::directory($root, true);
        }
        Candidates::check(realpath($root) === $root && fileowner($root) === 0 && !(fileperms($root) & 0022));
    }

    /** A pending marker survives service rollback. Only Apply can complete it. */
    private static function allocate(string $marker, array $expected, array $record): void
    {
        $path = $expected['storage'];
        $root = dirname($path);
        self::storageRoot($root);
        if (!$record) {
            Candidates::check(!file_exists($path) && !is_link($path));
            // Never occupy the saved UUID before its allocation is durable. A crash
            // here can leave only an empty random sibling, never a launchable tree.
            $stage = $root . '/.alloy-new-' . Candidates::nonce();
            Candidates::check(mkdir($stage, 0700));
            Candidates::sync($root);
            $stat = lstat($stage);
            Candidates::check($stat !== false);
            $record = $expected + ['allocation' => [
                'stage' => $stage, 'device' => $stat['dev'], 'inode' => $stat['ino'],
            ]];
            self::put($marker, $record);
        }
        $allocation = $record['allocation'];
        Candidates::check($record === $expected + ['allocation' => $allocation]);
        $stage = $allocation['stage'];
        Candidates::check(dirname($stage) === $root && preg_match('/^\.alloy-new-[0-9a-f]{32}$/D', basename($stage)));
        clearstatcache(true);
        if (file_exists($stage) || is_link($stage)) {
            self::checkAllocation($stage, $allocation);
            Candidates::check(!file_exists($path) && !is_link($path) && rename($stage, $path));
        }
        self::checkAllocation($path, $allocation);
        Candidates::check(chown($path, $expected['user']));
        Candidates::sync($path);
        Candidates::sync($root);
        self::checkAllocation($path, $allocation);
        self::put($marker, $expected);
    }

    private static function checkAllocation(string $path, array $allocation): void
    {
        clearstatcache(true, $path);
        Candidates::check(is_dir($path) && realpath($path) === $path);
        $stat = lstat($path);
        Candidates::check($stat && $stat['dev'] === $allocation['device'] && $stat['ino'] === $allocation['inode']
            && scandir($path) === ['.', '..']);
    }

    private static function state(array $snapshot, bool $create, bool $boot = false): void
    {
        $path = self::statePath($snapshot);
        $model = $snapshot['alloy'];
        $user = $model['general']['user'];
        $marker = 'state-' . $snapshot['state'];
        $expected = ['storage' => $path, 'identity' => self::identity($model), 'user' => $user];
        $record = self::get($marker);
        Candidates::check(!$boot || !isset($record['allocation']));
        if ($create && (!$record || isset($record['allocation']))) {
            self::allocate($marker, $expected, $record);
            $record = $expected;
        }
        // The completed marker records who received the directory at allocation.
        // Each generation selects its own account, including during rollback.
        Candidates::check(in_array($record['user'] ?? null, ['root', 'alloy'], true)
            && in_array($user, ['root', 'alloy'], true));
        $expected['user'] = $record['user'];
        Candidates::check($record === $expected && is_dir($path) && realpath($path) === $path);
        // Verify traversal and access after dropping privileges. Never source the path as shell text.
        $cmd = ['/bin/timeout', '20', '/usr/bin/su', '-m', $user, '-c',
            'exec /usr/local/bin/php ' . Candidates::SCRIPTS . '/launcher.php state'];
        $process = proc_open($cmd, [
            ['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w'],
        ], $pipes, '/', ['PATH' => '/bin:/usr/bin', 'ALLOY_STATE' => $path]);
        Candidates::check(is_resource($process) && proc_close($process) === 0);
    }

    private static function pin(array $snapshot, array $candidate): void
    {
        self::lock('writer', fn() => Config::locked(function () use ($snapshot, $candidate) {
            if (
                self::digest(Config::snapshot()) !== self::digest($snapshot)
                || (isset($candidate['dependencies'])
                    && $candidate['dependencies'] !== Candidates::dependencies($snapshot))
            ) {
                throw new DomainException('stale');
            }
        }));
    }

    private static function phase(array $transaction, string $phase): void
    {
        self::put('journal', ['phase' => $phase] + $transaction);
    }

    private static function failure(?Throwable $error = null): array
    {
        $reason = self::FAILURES[self::$step];
        if (
            ($error instanceof DomainException || $error instanceof \InvalidArgumentException)
            && in_array($error->getMessage(), self::REASONS, true)
        ) {
            $reason = $error->getMessage();
        }
        return ['phase' => self::$step, 'reason' => $reason];
    }

    private static function diagnostic(array $job): array
    {
        $phase = $job['phase'] ?? null;
        $reason = $job['reason'] ?? null;
        return [
            'phase' => is_string($phase) && isset(self::FAILURES[$phase]) ? $phase : null,
            'reason' => in_array($reason, self::REASONS, true) || in_array($reason, self::FAILURES, true)
                ? $reason : null,
        ];
    }

    private static function record(string $id, array $job, string $result, ?array $failure): void
    {
        $job['result'] = $result;
        unset($job['phase'], $job['reason']);
        self::put("job-$id", $job + ($failure ?? []));
        if (!$failure) {
            return;
        }
        $action = in_array($job['action'], ['start', 'stop', 'restart', 'apply', 'moveStorage', 'recover'], true)
            ? $job['action'] : 'unknown';
        // Job persistence and rollback must still complete if the local log is unavailable.
        try {
            openlog('alloy', LOG_PID, LOG_DAEMON);
            syslog(LOG_ERR, "operation=$action result=$result phase={$failure['phase']} reason={$failure['reason']}");
            closelog();
        } catch (Throwable) {
            // Never log a raw exception or validation output.
            return;
        }
    }

    private static function finish(array $transaction, string $result, ?array $failure = null): string
    {
        $id = $transaction['request'] ?? null;
        if ($id && preg_match(self::UUID, $id) && ($job = self::get("job-$id"))) {
            $prior = self::diagnostic($job);
            if ($result !== 'succeeded' && !$failure) {
                $failure = $prior['phase'] && $prior['reason'] ? $prior
                    : ['phase' => 'recovering', 'reason' => 'interrupted'];
            }
            if ($job['result'] !== $result || ($failure && $prior !== $failure)) {
                self::record($id, $job, $result, $failure);
            }
        }
        self::remove('journal');
        return $result;
    }

    private static function failed(array $transaction, ?array $failure = null): string
    {
        $id = $transaction['request'] ?? null;
        try {
            // Save the cause before rollback can interrupt this worker. Keep the job pending.
            $job = $failure && $id ? self::get("job-$id") : [];
            if ($job) {
                self::put("job-$id", $failure + $job);
            }
        } catch (Throwable) {
            // Roll back even on a read failure. Keep a successfully read job for terminal publication.
            $job ??= [];
        }
        self::$step = 'recovering';
        try {
            $incomplete = self::rollback($transaction);
        } catch (Throwable $error) {
            if (!$job) {
                throw $error;
            }
            $incomplete = $error instanceof DomainException ? 'conflict' : 'failed';
        }
        if ($incomplete !== null) {
            // Publish under the service lock, leaving the journal for the next recovery.
            if ($job) {
                self::record($id, $job, $incomplete, $failure);
            }
            return $incomplete;
        }
        $restored = $transaction['running'] && !empty($transaction['old']['generation']);
        return self::finish($transaction, $restored ? 'failed-restored' : 'failed-stopped', $failure);
    }

    /** Return the observed outcome only if the journal still needs recovery. */
    private static function rollback(array $transaction): ?string
    {
        if (!self::stop()) {
            return 'failed-stopping';
        }
        $old = $transaction['old'];
        $new = $transaction['new'];
        self::put('rejected', [
            'revision' => $new['revision'], 'digest' => $new['digest'] ?? '', 'running' => $transaction['running'],
        ]);
        if (isset($transaction['move'])) {
            self::undoMove($transaction);
        }
        self::put('active', $old);
        if ($transaction['running'] && !empty($old['generation'])) {
            if (!self::resume($old)) {
                return self::stop() ? 'failed-stopped' : 'failed-stopping';
            }
        }
        if (isset($new['generation']) && $new['generation'] !== ($old['generation'] ?? '')) {
            Candidates::discard($new['generation']);
        }
        return null;
    }

    private static function resume(array $active): bool
    {
        if (empty($active['generation']) || self::get('restore')) {
            return false;
        }
        $snapshot = self::get($active['generation'] . '/snapshot');
        self::state($snapshot, false);
        return self::start($active);
    }

    private static function cleanup(array $transaction): void
    {
        $old = $transaction['old'];
        $previous = self::get('previous');
        if (
            !empty($previous['generation']) && !in_array($previous['generation'], [
            $old['generation'] ?? null, $transaction['new']['generation'] ?? null,
            ], true)
        ) {
            Candidates::discard($previous['generation']);
        }
        self::put('previous', $old);
        self::remove('rejected');
        self::finish($transaction, 'succeeded');
    }

    private static function commit(array $snapshot, array $transaction): void
    {
        self::lock('writer', function () use ($snapshot, $transaction) {
            $current = Config::locked(fn() => Config::snapshot());
            if (self::digest($current) === self::digest($snapshot)) {
                self::receipt($current);
                self::remove('restore');
            } elseif (self::get('restore') || !self::checkReceipt($current)) {
                throw new DomainException('restore_required');
            }
            self::phase($transaction, 'committed');
        });
        self::cleanup($transaction);
    }

    private static function apply(array $snapshot, bool $boot, ?array $move = null): string
    {
        self::$step = 'validating';
        $old = self::get('active');
        $model = $snapshot['alloy'];
        $enabled = $model['general']['enabled'];
        $new = ['revision' => $snapshot['revision']];
        $running = self::running();
        if ($enabled) {
            $id = Candidates::nonce();
            try {
                $new = Candidates::prepare($snapshot, $id, self::statePath($snapshot));
                self::pin($move['before'] ?? $snapshot, $new);
            } catch (Throwable $e) {
                Candidates::discard($id);
                if ($boot && !self::stop()) {
                    return 'failed-stopping';
                }
                throw $e;
            }
        } else {
            self::pin($snapshot, []);
        }
        // Capture ownership once. A later recovery has its own request, even if
        // the interrupted operation was started from the CLI or predates IDs.
        $transaction = compact('old', 'new', 'running') + ['request' => self::$request];
        if ($move) {
            $transaction['move'] = $move;
        }
        if ($enabled && !$move && ($old['digest'] ?? '') === $new['digest'] && self::probe($old, self::child($old))) {
            Candidates::discard($id);
            $old['revision'] = $snapshot['revision'];
            self::put('active', $old);
            self::remove('rejected');
            return 'succeeded';
        }
        self::$step = 'activating';
        self::phase($transaction, 'prepared');
        self::$step = 'stopping';
        self::phase($transaction, 'stopping');
        if (!self::stop()) {
            return 'failed-stopping';
        }
        self::phase($transaction, 'stopped');
        try {
            if ($move) {
                $snapshot = self::copyStorage($transaction);
                $new['revision'] = $snapshot['revision'];
                $transaction['new'] = $new;
                Candidates::write(self::DIR . "/$id/snapshot.json", $snapshot);
            }
            if ($enabled) {
                self::$step = 'storage';
                self::state($snapshot, true, $boot);
            }
            self::$step = 'activating';
            self::phase($transaction, 'promoted');
            self::put('active', $new);
            if ($enabled && (!$move || $running)) {
                self::$step = 'starting';
                self::phase($transaction, 'starting');
                Candidates::check(self::start($new, $snapshot));
            }
            self::$step = 'committing';
            self::commit($snapshot, $transaction);
        } catch (Throwable $error) {
            if ((self::get('journal')['phase'] ?? '') === 'committed') {
                return 'succeeded';
            }
            return self::failed($transaction, self::failure($error));
        }
        return 'succeeded';
    }

    private static function operate(string $action, ?string $revision = null, ?string $target = null): string
    {
        self::ownership();
        if ($action === 'stop') {
            if ($revision !== null && Config::locked(fn() => Config::snapshot()['revision']) !== $revision) {
                throw new DomainException('stale');
            }
            self::$step = 'stopping';
            return self::stop() ? 'succeeded' : 'failed-stopping';
        }
        if (self::get('maintenance')) {
            throw new DomainException('maintenance');
        }
        $snapshot = self::lock('writer', function () {
            $current = Config::locked(fn() => Config::snapshot());
            $journal = self::get('journal');
            if (!self::checkReceipt($current) && isset($journal['move']) && $journal['phase'] !== 'committed') {
                throw new DomainException('restore_required');
            }
            return $current;
        });
        if ($revision !== null && $snapshot['revision'] !== $revision) {
            throw new DomainException('stale');
        }
        $journal = self::get('journal');
        if ($journal) {
            self::$step = 'recovering';
            if ($journal['phase'] === 'committed') {
                self::cleanup($journal);
                if ($action === 'recover') {
                    return 'succeeded';
                }
            } elseif ($action === 'boot' || $action === 'recover') {
                $result = self::failed($journal);
                return $action === 'recover' && $revision !== null && !self::get('journal') ? 'succeeded' : $result;
            } else {
                throw new DomainException('recovery_required');
            }
        }
        if ($action === 'recover') {
            throw new DomainException('no_recovery');
        }
        $active = self::get('active');
        $rejected = self::get('rejected');
        if ($action === 'boot' && ($rejected['revision'] ?? '') === $snapshot['revision']) {
            if (!self::stop()) {
                return 'failed-stopping';
            }
            return $rejected['running'] && self::resume($active) ? 'failed-restored' : 'failed-stopped';
        }
        if (in_array($action, ['apply', 'boot'], true)) {
            return self::apply($snapshot, $action === 'boot');
        }
        if (empty($active['generation']) || self::get('restore')) {
            throw new DomainException('apply_required');
        }
        if ($action === 'moveStorage') {
            return self::move($snapshot, $active, $target);
        }
        if ($action === 'start' && self::running()) {
            return 'succeeded';
        }
        if ($action === 'restart') {
            self::$step = 'stopping';
            if (!self::stop()) {
                return 'failed-stopping';
            }
        }
        self::$step = 'starting';
        Candidates::check(in_array($action, ['start', 'restart'], true));
        if (self::resume($active)) {
            return 'succeeded';
        }
        return self::stop() ? 'failed-stopped' : 'failed-stopping';
    }

    public static function status(?string $id = null): array
    {
        Candidates::init();
        if ($id !== null && !preg_match(self::UUID, $id)) {
            throw new DomainException('invalid_request');
        }
        $snapshot = Config::snapshot();
        $active = self::get('active');
        $child = self::child($active);
        $general = !empty($active['generation'])
            ? self::get($active['generation'] . '/snapshot')['alloy']['general'] ?? [] : [];
        $mode = $general['mode'] ?? null;
        [$ready, $healthy, $metrics] = self::readProbes($active, $child, true);
        $operation = $id ? self::get("job-$id") : [];
        $journal = self::get('journal');
        try {
            $recoverable = $journal && self::exclusive(
                fn() => !self::get('maintenance') && self::get('journal') === $journal
            );
        } catch (DomainException) {
            // A running operation owns the locks. Its journal is not an interruption.
            $recoverable = false;
        }
        return [
            'saved_revision' => $snapshot['revision'], 'active_revision' => $active['revision'] ?? null,
            'process' => self::processState($child),
            'ready' => $ready,
            'health' => !$child ? 'unknown' : ($healthy ? 'healthy' : 'unhealthy'),
            'mode' => $mode, 'live_debugging' => $general['live_debugging'] ?? null,
            'restore_required' => (self::restored($snapshot) && !self::interruptedMove($snapshot))
                || (bool)self::get('restore'),
            'rejected_revision' => self::get('rejected')['revision'] ?? null,
            'maintenance' => self::get('maintenance')['phase'] ?? null,
            'recovery' => $journal['phase'] ?? null,
            'recoverable' => $recoverable,
            'operation' => $operation
                ? ['id' => $id, 'result' => $operation['result']] + self::diagnostic($operation) : null,
        ] + Telemetry::parse($metrics, $mode !== 'local');
    }

    private static function expire(): void
    {
        foreach (['job-' => 86400, 'plan-' => 300, 'candidate-' => 3600, 'queue-' => 86400] as $prefix => $age) {
            foreach (glob(self::DIR . "/$prefix*.json") as $file) {
                if (filemtime($file) < time() - $age) {
                    unlink($file);
                }
            }
        }
    }

    public static function enqueue(string $action, array $request): array
    {
        Candidates::init();
        $id = $request['request_id'] ?? null;
        $revision = $request['expected_revision'] ?? null;
        $target = $request['target'] ?? null;
        if (
            !is_string($id) || !preg_match(self::UUID, $id) || !is_string($revision)
            || ($action === 'moveStorage' && (!is_string($target) || !Catalogue::path($target)))
            || array_diff_key($request, array_flip($action === 'moveStorage'
                ? ['request_id', 'expected_revision', 'target'] : ['request_id', 'expected_revision']))
        ) {
            throw new DomainException('invalid_request');
        }
        return self::lock('queue', function () use ($action, $id, $revision, $target) {
            self::ownership();
            self::expire();
            $digest = self::digest([$action, $revision, $target]);
            $job = self::get("job-$id");
            $response = ['operation_id' => $id, 'result' => $job['result'] ?? 'pending'];
            if ($job) {
                if ($job['digest'] !== $digest) {
                    throw new DomainException('request_conflict');
                }
                // Only the worker's atomic rename consumes the right to execute.
                // Never recreate a missing nonce, even if the job is still pending.
                if ($job['result'] !== 'pending' || !is_file(self::DIR . '/queue-' . $job['nonce'] . '.json')) {
                    return $response;
                }
            }
            if (Config::snapshot()['revision'] !== $revision) {
                throw new DomainException('stale');
            }
            if ($action === 'recover') {
                $journal = self::exclusive(function () {
                    if (self::get('maintenance')) {
                        throw new DomainException('busy');
                    }
                    $record = self::get('journal');
                    if (!$record) {
                        throw new DomainException('no_recovery');
                    }
                    return self::digest($record);
                });
            } elseif ($action !== 'stop' && (self::get('maintenance') || self::get('journal'))) {
                throw new DomainException('busy');
            }
            if (
                in_array($action, ['start', 'restart', 'moveStorage'], true)
                && (empty(self::get('active')['generation'])
                    || self::get('restore') || self::restored(Config::snapshot()))
            ) {
                throw new DomainException('apply_required');
            }
            $nonce = $job['nonce'] ?? Candidates::nonce();
            if (!$job) {
                // Publish the job last so an interrupted write cannot look like a claim.
                self::put("queue-$nonce", ['id' => $id]);
                self::put("job-$id", compact('action', 'revision', 'target', 'digest', 'nonce')
                    + ['result' => 'pending', 'journal' => $journal ?? null]);
            }
            try {
                $acknowledged = trim((new Backend())->configdpRun('alloy enqueue', [$nonce])) === 'queued';
            } catch (Throwable) {
                $acknowledged = false;
            }
            if (!$acknowledged) {
                clearstatcache(true, self::DIR . "/queue-$nonce.json");
                if (is_file(self::DIR . "/queue-$nonce.json")) {
                    throw new \RuntimeException('backend_unavailable');
                }
                // A lost reply after claim is safe. Return any result already published.
                $response['result'] = self::get("job-$id")['result'] ?? 'pending';
            }
            return $response;
        });
    }

    private static function work(string $nonce): string
    {
        Candidates::verify($nonce);
        $queue = self::DIR . "/queue-$nonce.json";
        Candidates::check(rename($queue, "$queue.claim"));
        $id = Candidates::read("$queue.claim")['id'] ?? '';
        Candidates::check(preg_match(self::UUID, $id) === 1);
        $job = self::get("job-$id");
        Candidates::check($job['nonce'] === $nonce && $job['result'] === 'pending');
        unlink("$queue.claim");
        self::$request = $id;
        self::$step = 'preflight';
        $failure = null;
        try {
            $result = self::exclusive(function () use ($job) {
                if ($job['action'] === 'recover' && $job['journal'] !== self::digest(self::get('journal'))) {
                    throw new DomainException('no_recovery');
                }
                return self::operate($job['action'], $job['revision'], $job['target']);
            });
        } catch (Throwable $error) {
            $result = $error instanceof DomainException ? 'conflict' : 'failed';
            $failure = self::failure($error);
        } finally {
            self::$request = null;
        }
        // Rollback may already have published a terminal outcome under the service lock.
        $current = self::get("job-$id");
        if (($current['result'] ?? '') !== 'pending') {
            return $current['result'] ?? $result;
        }
        // A terminal write may have failed after the cause was saved on the pending job.
        $prior = self::diagnostic($current);
        if ($prior['phase'] && $prior['reason']) {
            $failure = $prior;
        }
        self::record($id, $job, $result, $result === 'succeeded' ? null : ($failure ?? self::failure()));
        return $result;
    }

    private static function exclusive(callable $fn): mixed
    {
        return self::lock('maintenance', fn() => self::lock('service', $fn));
    }

    private static function detach(string $command, string $nonce): void
    {
        Candidates::verify($nonce);
        self::run([
            '/usr/sbin/daemon', '-f', '/usr/local/bin/php', Candidates::SCRIPTS . '/control.php', $command, $nonce,
        ]);
    }

    public static function control(string $action, string $id): string
    {
        Candidates::init();
        if ($action === 'enqueue') {
            Candidates::verify($id);
            Candidates::check((bool)self::get("queue-$id"));
            self::detach('work', $id);
            return 'queued';
        }
        if ($action === 'work') {
            return self::work($id);
        }
        if ($action === 'status') {
            return self::processState(self::child(self::get('active')));
        }
        if ($action === 'wait-retain') {
            Candidates::verify($id);
            self::waitForPackages();
            self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'retain-current']);
            return 'succeeded';
        }
        if ($action === 'wait-reconcile') {
            // The first post-hook may still be executing the previous plugin.
            // Start a fresh interpreter once both components are on disk.
            Candidates::verify($id);
            self::waitForPackages();
            pcntl_exec('/usr/local/bin/php', [Candidates::SCRIPTS . '/control.php', 'reconcile', $id]);
            throw new DomainException('reconciliation_launch_failed');
        }
        if ($action === 'reconcile') {
            self::waitForPackages();
        }
        return self::exclusive(fn() => match ($action) {
            'start', 'restart', 'stop', 'recover', 'boot' => self::operate($action),
            'apply' => self::import(),
            'install', 'pre-upgrade', 'post-upgrade', 'reconcile', 'rollback', 'pre-deinstall' =>
                self::package($action, $id),
            default => throw new DomainException('invalid_action'),
        });
    }

    private static function import(): string
    {
        self::ownership(true);
        return self::operate('apply');
    }

    private static function waitForPackages(): void
    {
        $deadline = time() + 600;
        do {
            self::command(['/bin/pgrep', '-x', 'pkg|pkg-static'], $exit);
            if ($exit === 1) {
                return;
            }
            Candidates::check($exit === 0);
            usleep(500000);
        } while (time() < $deadline);
        throw new DomainException('pkg_busy');
    }

    private static function pair(): string
    {
        $binary = Candidates::binary();
        $runtime = Candidates::read('/usr/local/share/alloy-runtime/upstream.json');
        $plugin = Candidates::read('/usr/local/share/os-alloy/upstream.json');
        Candidates::check($runtime['version'] === $plugin['runtime_version']
            && $binary === $plugin['binary_sha256'] && $binary === $runtime['binary_sha256']);
        foreach (['os-alloy' => $plugin, 'alloy-runtime' => $runtime] as $name => $release) {
            $version = self::command(['/usr/local/sbin/pkg', 'query', '%v', $name], $exit);
            Candidates::check(!$exit && $version === $release['version']);
        }
        return $binary;
    }

    private static function checkPlan(array $plan, string $name): void
    {
        $requested = getenv('ALLOY_PLAN_ID');
        if (!$plan) {
            // Firmware has no adapter plan. Never silently drop a supplied ID.
            Candidates::check($requested === false);
            return;
        }
        Candidates::verify($plan['id']);
        Candidates::check($requested === $plan['id']);
        $package = $plan['packages'][$name];
        Candidates::check(getenv('ALLOY_PACKAGE_VERSION') === $package['version']);
    }

    private static function backup(array $plan): array
    {
        $id = $plan['id'] ?? Candidates::nonce();
        if ($plan) {
            Candidates::check($plan['expires'] >= time());
            foreach (['alloy-runtime', 'os-alloy'] as $name) {
                $target = $plan['packages'][$name];
                $previous = Candidates::read("/usr/local/share/$name/upstream.json");
                Candidates::check($previous['version'] === $plan['previous'][$name]
                    && hash_file('sha256', $target['path']) === $target['sha256']);
            }
        }
        $backup = self::DIR . "/recovery/$id";
        Candidates::directory(dirname($backup));
        Candidates::directory($backup);
        $marker = self::lock('writer', function () use ($id, $backup, $plan) {
            $snapshot = Config::locked(fn() => Config::snapshot());
            Candidates::check(self::checkReceipt($snapshot) && !self::get('journal'));
            $pointer = self::get('active');
            $active = !empty($pointer['generation']) ? $pointer : [];
            $running = self::running();
            Candidates::write("$backup/model.json", $snapshot);
            $marker = compact('id', 'backup', 'active', 'pointer', 'running', 'plan') + ['phase' => 'upgrading'];
            self::put('maintenance', $marker);
            return $marker;
        });
        try {
            if ($plan) {
                self::remove('upgrade-plan');
            }
            Candidates::check(self::stop());
            self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'backup', $id]);
        } catch (Throwable $error) {
            // No package has been replaced when the first pre-hook fails.
            if (!$marker['running'] || self::running() || self::resume($marker['active'])) {
                self::completeMaintenance($marker);
            }
            throw $error;
        }
        return $marker;
    }

    /** Release only the terminal transaction's staging files. Retry on the next retain or plan. */
    private static function completeMaintenance(array $marker): void
    {
        self::remove('maintenance');
        if (!empty($marker['plan'])) {
            try {
                self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'cleanup-plans', $marker['id']]);
            } catch (Throwable) {
                error_log('Alloy package staging cleanup deferred');
            }
        }
    }

    private static function reconcile(array $marker, bool $rollback): string
    {
        try {
            Candidates::check(self::stopped());
            if (!$rollback) {
                Candidates::check(!empty($marker["started"]) && $marker["started"] == ($marker["finished"] ?? []));
                if (!empty($marker['plan'])) {
                    // Outside pkg, compare both installed file lists and disk checksums
                    // with the exact target archives before validating or resuming.
                    self::run([
                        '/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'verify-plan', $marker['id'],
                    ]);
                }
            }
            $binary = self::pair();
            $model = Candidates::read($marker['backup'] . '/model.json');
            $current = Config::locked(fn() => Config::snapshot());
            if ($rollback) {
                Candidates::write($marker['backup'] . '/intervening-' . Candidates::nonce() . '.json', $current);
                self::lock('writer', fn() => Config::locked(function () use ($model, $current) {
                    Candidates::check(self::digest(Config::snapshot()) === self::digest($current));
                    Config::restore($model);
                    $restored = Config::snapshot();
                    Candidates::check(self::digest($restored) === self::digest($model));
                    self::receipt($restored);
                    self::remove('restore');
                }));
            } else {
                Candidates::check(self::checkReceipt($current));
            }
            $active = $marker['pointer'];
            if (!empty($active['generation'])) {
                Candidates::validateGeneration($active['generation']);
                if ($active['binary'] !== $binary) {
                    // Force a full input comparison on the next explicit Apply.
                    $active['digest'] = '';
                    $active['binary'] = $binary;
                }
            }
            self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'retain-current', $marker['id']]);
            self::put('active', $active);
            if ($marker['running']) {
                Candidates::check(self::resume($active));
            }
            self::completeMaintenance($marker);
            return 'succeeded';
        } catch (Throwable $error) {
            $marker['phase'] = 'rollback-required';
            self::put('maintenance', $marker);
            self::stop();
            throw $error;
        }
    }

    private static function package(string $action, string $id): string
    {
        self::ownership();
        $marker = self::get('maintenance');
        if ($action === 'rollback' || $action === 'reconcile') {
            Candidates::verify($id);
            Candidates::check(($marker['id'] ?? '') === $id);
            if ($action === 'rollback') {
                Candidates::check($marker['phase'] === 'restoring');
                return self::reconcile($marker, true);
            }
            Candidates::check($marker['phase'] === 'upgrading');
            return self::lock('recovery', fn() => self::reconcile($marker, false));
        }
        if (($marker['phase'] ?? '') === 'restoring') {
            Candidates::check(getenv('ALLOY_RECOVERY_ID') === $marker['id']);
            return 'succeeded';
        }
        if ($action === 'install') {
            Candidates::check(!$marker && self::stopped());
            if (!self::get('ownership')) {
                self::put('ownership', ['owner' => 'plugin']);
            }
            self::remove('active');
            self::detach('wait-retain', Candidates::nonce());
            return 'succeeded';
        }
        if ($action === 'pre-deinstall') {
            Candidates::check(!$marker && self::stop());
            if ((self::get('ownership')['owner'] ?? '') === 'plugin') {
                self::remove('ownership');
            }
            self::remove('active');
            return 'succeeded';
        }
        $name = getenv('PKG_NAME');
        Candidates::check(in_array($name, ['os-alloy', 'alloy-runtime'], true));
        $plan = $marker ? ($marker['plan'] ?? []) : self::get('upgrade-plan');
        if (!$marker && $plan && $plan['expires'] < time() && getenv('ALLOY_PLAN_ID') === false) {
            $plan = [];
        }
        self::checkPlan($plan, $name);
        if ($action === 'pre-upgrade') {
            self::run(['/usr/local/bin/php', Candidates::SCRIPTS . '/recover.php', 'check-schema',
                (string)getenv('ALLOY_SCHEMA_MIN'), (string)getenv('ALLOY_SCHEMA_MAX')]);
        }
        if (!$marker && $action === 'pre-upgrade') {
            $marker = self::backup($plan);
        } else {
            // A first hook that died or failed to resume can leave a marker
            // before authorising any package. Never treat it as a continuation.
            Candidates::check(!empty($marker['started']));
        }
        Candidates::check(($marker['phase'] ?? '') === 'upgrading');
        if ($action === 'pre-upgrade') {
            Candidates::check(empty($marker['started'][$name]));
            // The backup helper publishes this receipt last, after the stopped
            // queue, model, previous pair and recovery tool are in place.
            $receipt = $marker['backup'] . '/snapshot.json';
            Candidates::check(is_file($receipt) && !is_link($receipt));
            $snapshot = Candidates::read($receipt);
            Candidates::check(isset($snapshot['hashes']['model.json'], $snapshot['hashes']['recover.php'])
                && ($snapshot['storage'] ?? null) === ($marker['active']['storage'] ?? null)
                && (empty($marker['active']) || isset($snapshot['hashes']['state.tar'])));
            foreach (['alloy-runtime', 'os-alloy'] as $component) {
                $version = $snapshot['versions'][$component] ?? '';
                Candidates::check($version !== '' && isset($snapshot['hashes']["$component-$version.pkg"])
                    && (!$plan || $plan['previous'][$component] === $version));
            }
            $marker['started'][$name] = true;
            self::put('maintenance', $marker);
        } else {
            Candidates::check(!empty($marker['started'][$name]));
            $marker['finished'][$name] = true;
            $scheduled = !empty($marker['scheduled']);
            $marker['scheduled'] = true;
            self::put('maintenance', $marker);
            if (!$scheduled) {
                self::detach('wait-reconcile', $marker['id']);
            }
        }
        return 'succeeded';
    }

    private static function move(array $before, array $active, string $target): string
    {
        $old = $before['alloy']['general']['storage'];
        $state = $before['state'];
        $prior = self::get('state-' . $state);
        if (
            !$before['alloy']['general']['enabled'] || !Catalogue::path($target)
            || str_starts_with("$old/", "$target/") || str_starts_with("$target/", "$old/")
            || ($prior['storage'] ?? '') !== $active['storage'] || self::statePath($before) !== $active['storage']
            || $prior['identity'] !== self::identity($before['alloy'])
            || (file_exists($target) && (!is_dir($target) || scandir($target) !== ['.', '..']))
        ) {
            throw new DomainException('unsafe_move');
        }
        self::$step = 'storage';
        self::storageRoot($target);
        // Count bytes only while the collector is running. Hash a stable tree after stop.
        $bytes = 0;
        foreach (self::storageEntries($prior['storage']) as $entry) {
            $bytes += $entry->getSize();
        }
        self::requireSpace($target, $bytes);
        $snapshot = $before;
        $snapshot['alloy']['general']['storage'] = $target;
        $snapshot['revision'] = self::uuid();
        return self::apply($snapshot, false, compact('target', 'before', 'prior'));
    }

    private static function requireSpace(string $target, int $bytes): void
    {
        self::$step = 'checking_space';
        $available = disk_free_space($target);
        // Allow for allocation overhead and growth between the two checks.
        if ($available === false) {
            throw new DomainException('space_unavailable');
        }
        if ($available < $bytes + max(16 * 1024 * 1024, ceil($bytes / 20))) {
            throw new DomainException('insufficient_space');
        }
    }

    private static function storageEntries(string $dir): iterable
    {
        Candidates::check(realpath($dir) === $dir && is_dir($dir));
        $entries = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            Candidates::check(!$entry->isLink() && ($entry->isFile() || $entry->isDir()));
            yield $entry;
        }
    }

    private static function inventory(string $dir): array
    {
        $files = [];
        foreach (self::storageEntries($dir) as $entry) {
            $name = substr($entry->getPathname(), strlen($dir));
            $digest = $entry->isFile() ? hash_file('sha256', $entry->getPathname()) : null;
            Candidates::check($digest !== false);
            $files[$name] = [$digest, $entry->getPerms() & 0777, $entry->getSize()];
        }
        ksort($files);
        return $files;
    }

    private static function copyStorage(array $transaction): array
    {
        $move = $transaction['move'];
        $before = $move['before'];
        $old = $move['prior']['storage'];
        $new = $transaction['new']['storage'];
        $user = $transaction['new']['user'];
        // Keep the original stopped tree as the rollback snapshot. Never merge queues.
        self::$step = 'copying';
        $inventory = self::inventory($old);
        self::requireSpace($move['target'], array_sum(array_column($inventory, 2)));
        self::$step = 'copying';
        Candidates::check(!file_exists($new) && !is_link($new));
        self::run(['/bin/cp', '-Rp', $old, $new]);
        Candidates::check(self::inventory($new) === $inventory);
        self::run(['/usr/sbin/chown', '-R', $user . ($user === 'root' ? ':wheel' : ':alloy'), $new]);
        Candidates::sync($move['target']);
        self::$step = 'moving';
        self::put('state-' . $before['state'], self::moveMarker($transaction));
        return self::lock('writer', fn() => Config::locked(function () use ($before, $move, $transaction) {
            Candidates::check(self::digest(Config::snapshot()) === self::digest($before));
            self::phase($transaction, 'moving');
            $after = Config::move($move['target'], $transaction['new']['revision']);
            Candidates::check(self::digest($after) === self::digest(self::moveTarget($transaction)));
            self::receipt($after);
            return $after;
        }));
    }

    private static function moveMarker(array $transaction): array
    {
        return [
            'storage' => $transaction['new']['storage'],
            'identity' => $transaction['move']['prior']['identity'],
            'user' => $transaction['new']['user'],
        ];
    }

    private static function moveTarget(array $transaction): array
    {
        $target = $transaction['move']['before'];
        $target['alloy']['general']['storage'] = $transaction['move']['target'];
        $target['revision'] = $transaction['new']['revision'];
        return $target;
    }

    /** Only bridge the two known settings writes while their preceding receipt is still current. */
    private static function interruptedMove(array $snapshot): bool
    {
        $journal = self::get('journal');
        if (!isset($journal['move']) || !in_array($journal['phase'], ['moving', 'undoing'], true)) {
            return false;
        }
        $before = $journal['move']['before'];
        $after = self::moveTarget($journal);
        $undo = $journal['phase'] === 'undoing';
        return $before['revision'] !== $after['revision']
            && self::digest($snapshot) === self::digest($undo ? $before : $after)
            && !self::restored($undo ? $after : $before)
            && self::get('state-' . $before['state']) === self::moveMarker($journal);
    }

    private static function undoMove(array $transaction): void
    {
        $move = $transaction['move'];
        $before = $move['before'];
        self::lock('writer', fn() => Config::locked(function () use ($move, $before, $transaction) {
            $snapshot = Config::snapshot();
            $key = 'state-' . $before['state'];
            $marker = self::get($key);
            Candidates::check($marker === $move['prior'] || $marker === self::moveMarker($transaction));
            if (self::digest($snapshot) !== self::digest($before)) {
                Candidates::check(self::digest(self::moveTarget($transaction)) === self::digest($snapshot));
                self::phase($transaction, 'undoing');
                Config::restore($before);
                Candidates::check(self::digest(Config::snapshot()) === self::digest($before));
            }
            self::receipt($before);
            if ($marker !== $move['prior']) {
                self::put($key, $move['prior']);
            }
        }));
    }
}
