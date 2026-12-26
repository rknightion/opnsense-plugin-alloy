<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

use OPNsense\Alloy\Config;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\Runtime;

function insist(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new DomainException($reason);
    }
}

final class LegacyLayout
{
    public const BIN = '/usr/local/sbin/alloy';
    public const RC = '/usr/local/etc/rc.d/alloy';
    public const CONFIG = '/usr/local/etc/alloy/config.alloy';
    public const ENV = '/usr/local/etc/alloy/alloy.env';
    public const FILES = [self::BIN, self::RC, self::CONFIG, self::ENV];

    public static function environment(string $text): array
    {
        $result = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line, " \t\r");
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            insist(!preg_match('/[\x00-\x1f\x7f$`\\\\]/', $line)
                && preg_match(<<<'REGEX'
~^(?:export +)?([a-zA-Z_][a-zA-Z_0-9]*)=(?:'([^']*)'|"([^"]*)"|([a-zA-Z0-9._:/+=,@%-]*))$~D
REGEX, $line, $match, PREG_UNMATCHED_AS_NULL) === 1, 'unsupported_environment');
            insist(!isset($result[$match[1]]), 'duplicate_environment');
            $result[$match[1]] = $match[2] ?? $match[3] ?? $match[4];
        }
        return $result;
    }

    private static function daemon(string $rc, string $bootstrap): array
    {
        // Compare data only. Neither rc.subr nor the legacy launcher is executed.
        $rc = preg_replace('/^[ \t]*(?:#[^\n]*)?\n/m', '', $rc);
        $rc = trim(preg_replace('/^[ \t]+|[ \t]+$/m', '', $rc));
        $pattern = <<<'PATTERN'
~\A\. /etc/rc\.subr
name="alloy"
desc="[a-zA-Z0-9 ._()/,-]+"
rcvar=alloy_enable
: \$\{alloy_enable="NO"\}
pidfile="/var/run/\$\{name\}\.pid"
config_file="/usr/local/etc/\$\{name\}/config\.alloy"
output_file="/var/log/\$\{name\}\.log"
required_files="\$\{config_file\}"
exec_path="/usr/local/sbin/\$\{name\}"
exec_args="run \$\{config_file\} --stability\.level=experimental --server\.http\.listen-addr=0\.0\.0\.0:12345"
command="/usr/sbin/daemon"
command_args="-t \$\{name\} -H -o \$\{output_file\} -P \$\{pidfile\} \$\{exec_path\} \$\{exec_args\}"
load_rc_config \$\{name\}
set -a(?:; *|\n)\. /usr/local/etc/alloy/alloy\.env(?:; *|\n)set \+a
run_rc_command "\$1"\z~
PATTERN;
        insist(preg_match($pattern, $rc) === 1, 'unsupported_launcher');
        $bootstrap = preg_replace('~^[ \t]*(?://|#)[^\n]*$~m', '', $bootstrap);
        $auth = 'basic_auth\s*\{\s*username\s*=\s*"([a-zA-Z0-9_.-]+)"\s+password\s*=\s*sys\.env\(\s*"ALLOY_LOCAL_TOKEN"\s*\)\s*\}';
        $url = 'url\s*=\s*"(https://[a-zA-Z0-9.:/_-]+)"';
        $writer = '\s+"([a-zA-Z_][a-zA-Z0-9_]*)"\s*\{\s*endpoint\s*\{\s*' . $url . '\s+' . $auth . '\s*\}\s*\}';
        $pattern = '~\A\s*remotecfg\s*\{\s*' . $url . '\s+id\s*=\s*"([a-zA-Z0-9._-]+)"'
            . '\s+poll_frequency\s*=\s*"([0-9]+[smh])"\s+' . $auth . '\s*\}\s+prometheus\.remote_write'
            . $writer . '\s+loki\.write' . $writer . '\s+livedebugging\s*\{\s*enabled\s*=\s*true\s*\}\s*\z~D';
        insist(preg_match($pattern, $bootstrap, $fields) === 1, 'unsupported_bootstrap');
        [, $url, $id, $poll, $account, $metrics, $metricsUrl, $metricsUser, $logs, $logsUrl, $logsUser] = $fields;
        insist(filter_var($metricsUrl, FILTER_VALIDATE_URL) && filter_var($logsUrl, FILTER_VALIDATE_URL), 'invalid_writer');
        $writers = [
            'prometheus.remote_write' => ['label' => $metrics, 'url' => $metricsUrl, 'username' => $metricsUser],
            'loki.write' => ['label' => $logs, 'url' => $logsUrl, 'username' => $logsUser],
        ];
        return [compact('url', 'id', 'poll', 'account') + ['debug' => 'true', 'level' => 'info'], $writers];
    }

    public static function parse(string $rc, string $bootstrap, string $environment): array
    {
        // Whole-file matching is deliberate. Unsupported launchers require review.
        $launcher = <<<'REGEX'
~\A#!/bin/sh
cd (?<cwd>/[a-zA-Z0-9_/.-]+) \|\| exit 1
exec /usr/local/sbin/alloy run(?<disabled> --disable-reporting)? --storage\.path=(?<path>[a-zA-Z0-9_/.-]+) --stability\.level=(?<stability>generally-available|public-preview|experimental) --server\.http\.listen-addr=(?<address>[0-9.]+):(?<port>[0-9]+) /usr/local/etc/alloy/config.alloy\n?\z~
REGEX;
        $fleet = <<<'REGEX'
~\Alogging \{\s*level = "(?<level>debug|info|warn|error)"\s*\}
livedebugging \{\s*enabled = (?<debug>true|false)\s*\}
remotecfg \{
  url = "(?<url>https://[a-zA-Z0-9.:/-]+)"
  id = sys\.env\("GCLOUD_FM_COLLECTOR_ID"\)
  poll_frequency = "(?<poll>[0-9]+[smh])"
  basic_auth \{
    username = "(?<account>[a-zA-Z0-9_.-]+)"
    password = sys\.env\("GCLOUD_FM_TOKEN"\)
  \}
\}\n?\z~
REGEX;
        $legacyEnvironment = $env = self::environment($environment);
        $shareToken = false;
        $daemon = preg_match($launcher, $rc, $run) !== 1;
        if ($daemon) {
            [$f, $writers] = self::daemon($rc, $bootstrap);
            insist(($env['ALLOY_LOCAL_TOKEN'] ?? '') !== '' && !isset($env['GCLOUD_FM_TOKEN'])
                && ($env['GCLOUD_FM_COLLECTOR_ID'] ?? $f['id']) === $f['id']
                && ($env['GCLOUD_RW_API_KEY'] ?? null) !== '', 'ambiguous_environment');
            $shareToken = !isset($env['GCLOUD_RW_API_KEY']);
            $run = ['cwd' => '/', 'address' => '127.0.0.1', 'port' => '12345', 'stability' => 'experimental'];
            $path = '/data-alloy';
            $env['GCLOUD_FM_COLLECTOR_ID'] = $f['id'];
            $env['GCLOUD_FM_TOKEN'] = $env['ALLOY_LOCAL_TOKEN'];
            $env['GCLOUD_RW_API_KEY'] ??= $env['ALLOY_LOCAL_TOKEN'];
        } else {
            insist(preg_match($fleet, $bootstrap, $f) === 1, 'unsupported_layout');
            $path = str_starts_with($run['path'], '/') ? $run['path'] : $run['cwd'] . '/' . $run['path'];
            insist(preg_match('~^/var/db/alloy(?:-[a-zA-Z0-9_-]+)?$~D', $path) === 1
                && $path !== '/var/db/alloy-plugin' && $run['cwd'] === '/var/db', 'unsupported_storage');
            insist($run['address'] === '127.0.0.1', 'listener_decision_required');
        }
        foreach (['GCLOUD_FM_COLLECTOR_ID', 'GCLOUD_FM_TOKEN'] as $key) {
            insist(($env[$key] ?? '') !== '', 'missing_fleet_environment');
        }
        insist(preg_match('/^[a-zA-Z0-9._-]+$/D', $env['GCLOUD_FM_COLLECTOR_ID']) === 1, 'invalid_identity');
        $model = [
            'general' => [
                'enabled' => true, 'mode' => 'fleet', 'user' => 'root', 'stability' => $run['stability'],
                'reporting' => empty($run['disabled']), 'storage' => $daemon ? '/var/db/alloy' : $path, 'address' => $run['address'], 'port' => (int)$run['port'],
                'live_debugging' => $f['debug'] === 'true', 'log_level' => $f['level'],
            ],
            'fleet' => [
                'url' => $f['url'], 'username' => $f['account'], 'id' => $env['GCLOUD_FM_COLLECTOR_ID'],
                'token' => $env['GCLOUD_FM_TOKEN'], 'share_token' => $shareToken,
                'write_token' => $shareToken ? '' : ($env['GCLOUD_RW_API_KEY'] ?? ''), 'poll' => $f['poll'],
            ],
            'environment' => [],
        ];
        foreach (array_diff_key($env, array_flip(['GCLOUD_FM_COLLECTOR_ID', 'GCLOUD_FM_TOKEN', 'GCLOUD_RW_API_KEY'])) as $name => $value) {
            $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr(hash('sha256', $name), 0, 32), 4));
            $model['environment'][$uuid] = compact('name', 'value') + ['scope' => 'fleet'];
        }
        ksort($env);
        $rendered = Renderer::render($model);
        insist($rendered['environment'] === $env, 'environment_mapping');
        $summary = [
            'endpoint' => $f['url'], 'account' => $f['account'], 'collector' => $model['fleet']['id'],
            'user' => 'root', 'environment_names' => array_keys($env), 'storage' => $path,
            'listener' => $run['address'] . ':' . $run['port'], 'live_debugging' => $model['general']['live_debugging'],
            'reporting' => empty($run['disabled']), 'stability' => $run['stability'], 'pprof' => false, 'support_bundle' => false,
        ];
        if ($daemon) {
            $summary += ['legacy_listener' => '0.0.0.0:12345', 'plugin_storage' => '/var/db/alloy',
                'removed_writers' => $writers, 'requires_independent_remote_writers' => true];
            $args = [self::BIN, 'run', self::CONFIG, '--stability.level=experimental', '--server.http.listen-addr=0.0.0.0:12345'];
            $summary['shared_write_credential'] = $shareToken;
        } else {
            $args = explode(' ', substr(explode("\n", $rc)[2], strlen('exec ')));
        }
        return compact('model', 'summary', 'args', 'daemon') + ['env' => $legacyEnvironment, 'cwd' => $run['cwd']];
    }
}

/** Only this boundary invokes a process or the installed OPNsense model. */
class MigrationHost
{
    public function command(array $args, array $codes = [0], ?string $cwd = null, ?array $env = null, ?int &$code = null): string
    {
        $process = proc_open($args, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $cwd, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        insist(in_array($code, $codes, true), 'command_' . basename($args[0]));
        return trim($output);
    }

    public function inventory(): array
    {
        $this->command(['/usr/bin/pgrep', '-x', 'pkg|pkg-static'], [1]);
        $list = $this->command(['/usr/local/sbin/pkg', 'query', '%n %v']);
        $result = [];
        foreach (explode("\n", $list) as $line) {
            [$name, $version] = explode(' ', $line, 2);
            $result[$name] = $version;
        }
        return $result;
    }

    public function unmanaged(array $paths): void
    {
        foreach ($paths as $path) {
            insist($this->command(['/usr/local/sbin/pkg', 'which', $path], [1])
                === "$path was not found in the database", 'ownership_unknown');
        }
        insist($this->command(['/usr/local/sbin/opnsense-version', '-a']) === '26.7'
            && PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 && extension_loaded('pcntl'), 'unsupported_platform');
        $this->command(['/usr/local/bin/php', '-r',
            'require "/usr/local/etc/inc/config.inc"; exit(isset(\\OPNsense\\Core\\Config::getInstance()->object()->OPNsense->Alloy) ? 1 : 0);']);
    }

    public function version(): string
    {
        $version = $this->command([LegacyLayout::BIN, '--version']);
        insist(preg_match('/\bversion v?(\d+\.\d+\.\d+)\b/i', $version, $match) === 1, 'unknown_legacy_version');
        return $match[1];
    }

    private function supervisor(int $child): int
    {
        $file = '/var/run/alloy.pid';
        clearstatcache(true, $file);
        insist(is_file($file) && !is_link($file) && fileowner($file) === 0 && !(fileperms($file) & 0022), 'unsafe_supervisor_pid');
        $pid = trim(file_get_contents($file));
        insist(ctype_digit($pid) && (int)$pid > 1
            && $this->command(['/bin/ps', '-p', (string)$child, '-o', 'ppid=']) === $pid
            && str_ends_with($this->command(['/usr/bin/procstat', '-b', $pid]), ' /usr/sbin/daemon')
            && $this->command(['/bin/ps', '-p', $pid, '-o', 'uid=']) === '0'
            && str_contains($this->command(['/bin/ps', '-ww', '-p', $pid, '-o', 'args=']), "daemon: alloy[$child]"),
            'unexpected_supervisor');
        return (int)$pid;
    }

    public function legacyPid(array $layout): ?int
    {
        $pid = $this->command(['/usr/bin/pgrep', '-x', 'alloy'], [0, 1], code: $code);
        if ($code === 1) {
            return null;
        }
        insist(ctype_digit($pid) && (int)$pid > 1, 'ambiguous_process');
        $binary = $this->command(['/usr/bin/procstat', '-b', $pid]);
        $files = $this->command(['/usr/bin/procstat', '-f', $pid]);
        $args = $this->command(['/bin/ps', '-ww', '-p', $pid, '-o', 'args=']);
        insist(str_ends_with($binary, ' ' . LegacyLayout::BIN)
            && preg_match('~\bcwd\s+.*\s' . preg_quote($layout['cwd'], '~') . '[ \t]*$~m', $files)
            && $args === implode(' ', $layout['args'])
            && $this->command(['/bin/ps', '-p', $pid, '-o', 'uid=']) === '0', 'unexpected_process');
        if ($layout['daemon']) {
            $this->supervisor((int)$pid);
        }
        return (int)$pid;
    }

    public function stop(array $layout, ?int $pid): void
    {
        insist($pid === $this->legacyPid($layout), 'changed_process');
        if ($pid !== null) {
            $target = $layout['daemon'] ? $this->supervisor($pid) : $pid;
            $this->command(['/bin/kill', '-TERM', (string)$target]);
            insist($this->drained($layout), 'stop_timeout');
        }
    }

    private function drained(array $layout): bool
    {
        $deadline = time() + 90;
        do {
            usleep(200000);
            $this->command(['/usr/bin/pgrep', '-x', 'alloy'], [0, 1], code: $code);
            clearstatcache(true, '/var/run/alloy.pid');
            if ($code === 1 && (!$layout['daemon'] || !file_exists('/var/run/alloy.pid'))) {
                return true;
            }
        } while (time() < $deadline);
        return false;
    }

    public function finishStop(array $layout, int $pid): void
    {
        // The journal precedes TERM. Give an in-flight stop time to drain. If the
        // interruption preceded delivery, stop only the exact original process.
        if (!$this->drained($layout)) {
            $this->stop($layout, $pid);
        }
    }

    public function restart(array $layout): void
    {
        $options = ['-f'];
        if ($layout['daemon']) {
            insist(!file_exists('/var/run/alloy.pid') && !is_link('/var/run/alloy.pid')
                && !is_link('/var/log/alloy.log'), 'unsafe_daemon_paths');
            $options = ['-t', 'alloy', '-H', '-o', '/var/log/alloy.log', '-P', '/var/run/alloy.pid'];
        }
        // The supervisor may keep inherited descriptors open for its lifetime.
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open(['/usr/sbin/daemon', ...$options, ...$layout['args']],
            [['file', '/dev/null', 'r'], $null, $null], $pipes, $layout['cwd'],
            $layout['env'] + ['PATH' => '/bin:/usr/bin:/usr/local/bin']);
        insist(proc_close($process) === 0, 'legacy_launch_failed');
    }

    public function ready(array $layout): void
    {
        $deadline = time() + 30;
        $address = $layout['summary']['listener'];
        do {
            usleep(250000);
            $pid = $this->legacyPid($layout);
            $stream = @stream_socket_client("tcp://$address", $errno, $error, 1);
            if (!$stream) {
                continue;
            }
            try {
                stream_set_timeout($stream, 1);
                fwrite($stream, "GET /-/ready HTTP/1.0\r\nHost: $address\r\nConnection: close\r\n\r\n");
                $response = stream_get_contents($stream, 4096);
                if ($pid && preg_match('/^HTTP\/1\.[01] 200 /', $response)
                    && trim(explode("\r\n\r\n", $response, 2)[1] ?? '') === 'Alloy is ready.'
                    && $this->legacyPid($layout) === $pid) {
                    return;
                }
            } finally {
                fclose($stream);
            }
        } while (time() < $deadline);
        throw new DomainException('legacy_readiness');
    }

    public function install(string $archive): void
    {
        $this->command(['/usr/local/sbin/pkg', 'add', $archive]);
    }

    public function remove(string $package): void
    {
        insist($this->command(['/usr/local/sbin/pkg', 'query', '%#r', $package]) === '0', 'unexpected_dependents');
        $this->command(['/usr/local/sbin/pkg', 'delete', '-y', $package]);
    }

    public function save(array $model): array
    {
        require_once '/usr/local/etc/inc/config.inc';
        Config::submit('set', ['expected_revision' => '0', 'alloy' => $model, 'acknowledge_fleet' => true]);
        $snapshot = Config::snapshot();
        insist($snapshot['revision'] !== '0' && $snapshot['alloy']['fleet']['id'] === $model['fleet']['id']
            && $snapshot['alloy']['fleet']['url'] === $model['fleet']['url']
            && $snapshot['alloy']['fleet']['username'] === $model['fleet']['username']
            && $snapshot['alloy']['general']['storage'] === $model['general']['storage'], 'import_mismatch');
        return $snapshot;
    }

    public function activate(array $snapshot): void
    {
        Runtime::adopt($snapshot);
        insist(Runtime::control('apply', '') === 'succeeded', 'apply_failed');
    }

    public function verify(string $revision, bool $running): void
    {
        require_once '/usr/local/etc/inc/config.inc';
        $status = Runtime::status();
        insist($status['saved_revision'] === $revision && $status['active_revision'] === $revision
            && !$status['restore_required'] && !$status['maintenance'] && !$status['recovery']
            && $status['process'] === ($running ? 'running' : 'stopped')
            && (!$running || ($status['ready'] && $status['health'] === 'healthy')), 'plugin_changed');
    }

    public function undo(?string $revision): void
    {
        require_once '/usr/local/etc/inc/config.inc';
        $current = Config::snapshot()['revision'];
        insist($current === '0' || $revision === $current, 'changed_model');
        if (Runtime::status()['recovery'] !== null) {
            insist($current !== '0', 'unknown_journal');
            Runtime::control('recover', '');
            insist(Runtime::status()['recovery'] === null, 'unresolved_journal');
        }
        insist(Runtime::control('stop', '') === 'succeeded', 'plugin_stop');
        if ($current !== '0') {
            Config::remove($revision);
        }
    }
}

final class Migration
{
    private const PRIVATE_DIR = '/var/db/alloy-plugin/private';
    private const PACKAGES = ['alloy-runtime', 'os-alloy'];
    private array $journal = [];
    private string $private;
    private string $owner;
    private string $journalFile;

    public function __construct(
        private string $work,
        private MigrationHost $host,
        private string $root = '',
        private ?Closure $checkpoint = null,
    ) {
        $this->private = $root . self::PRIVATE_DIR;
        $this->owner = $this->private . '/ownership.json';
        $this->journalFile = "$work/journal.json";
    }

    public static function read(string $path): array
    {
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function write(string $path, array $value): void
    {
        $temp = $path . '.' . bin2hex(random_bytes(8));
        $fp = fopen($temp, 'xb');
        $data = json_encode($value, JSON_THROW_ON_ERROR);
        insist(fwrite($fp, $data) === strlen($data) && fsync($fp), 'journal_write');
        fclose($fp);
        rename($temp, $path);
        $dir = fopen(dirname($path), 'r');
        insist(fsync($dir), 'journal_sync');
        fclose($dir);
    }

    public static function stage(string $work, string $dist): void
    {
        insist(str_starts_with($work, '/') && realpath(dirname($work)) === dirname($work)
            && !str_starts_with($work, '/usr/local/') && !file_exists($work), 'unsafe_stage');
        require_once __DIR__ . '/repository.php';
        $repo = dirname(__DIR__);
        $lib = "$repo/src/opnsense/mvc/app/library/OPNsense/Alloy";
        $sources = [__FILE__, __DIR__ . '/recover.php', "$lib/Renderer.php", "$lib/Fragments.php", "$lib/Catalogue.php"];
        $manifest = ['versions' => packageVersions(), 'files' => []];
        foreach ($manifest['versions'] as $name => $version) {
            $sources[] = "$dist/$name-$version.pkg";
        }
        mkdir($work, 0700);
        foreach ($sources as $source) {
            $base = basename($source);
            insist(is_file($source) && !is_link($source), 'missing_artifact');
            $manifest['files'][$base] = hash_file('sha256', $source);
            copy($source, "$work/$base");
            chmod("$work/$base", 0600);
        }
        self::write("$work/release.json", $manifest);
    }

    public function verifyRelease(): array
    {
        insist(realpath($this->work) === $this->work && !(fileperms($this->work) & 0077)
            && ($this->root !== '' || fileowner($this->work) === 0), 'unsafe_stage');
        $manifest = self::read("$this->work/release.json");
        $required = ['migrate.php', 'recover.php', 'Renderer.php', 'Fragments.php', 'Catalogue.php'];
        foreach (self::PACKAGES as $name) {
            $version = $manifest['versions'][$name];
            insist(preg_match('/^\d+\.\d+\.\d+(?:_\d+)?$/D', $version) === 1, 'invalid_version');
            $required[] = "$name-$version.pkg";
        }
        foreach ($required as $base) {
            $file = "$this->work/$base";
            insist(is_file($file) && !is_link($file) && hash_file('sha256', $file) === $manifest['files'][$base], 'release_changed');
        }
        return $manifest['versions'];
    }

    /** @return resource Held by the CLI for the duration of a mutating command. */
    public function acquireGuard()
    {
        // Use the immutable receipt so rejected approvals create no file.
        // Close on exec so a service launched during handover or rollback cannot retain the lock.
        $guard = fopen("$this->work/release.json", 'r+e');
        insist(flock($guard, LOCK_EX | LOCK_NB), 'concurrent_handover');
        return $guard;
    }

    private function locked(Closure $fn): mixed
    {
        foreach (['maintenance', 'service', 'writer'] as $name) {
            $stream = fopen("$this->private/$name.lock", 'ce');
            insist(flock($stream, LOCK_EX | LOCK_NB), 'concurrent_management');
            $locks[] = $stream;
        }
        insist(!file_exists("$this->private/maintenance.json"), 'maintenance_active');
        return $fn();
    }

    private function mark(string $phase): void
    {
        $this->journal['phase'] = $phase;
        self::write($this->journalFile, $this->journal);
        if ($this->checkpoint) {
            ($this->checkpoint)($phase);
        }
    }

    private function transfer(string $from, string $to): void
    {
        $this->locked(function () use ($from, $to) {
            $actual = file_exists($this->owner) ? self::read($this->owner) : ['owner' => 'legacy'];
            insist($actual['owner'] === $from && ($from === 'legacy' || $actual['id'] === $this->journal['id']), 'owner_changed');
            self::write($this->owner, ['id' => $this->journal['id'], 'owner' => $to]);
        });
    }

    private function parse(string $prefix): array
    {
        return LegacyLayout::parse(file_get_contents($prefix . LegacyLayout::RC),
            file_get_contents($prefix . LegacyLayout::CONFIG), file_get_contents($prefix . LegacyLayout::ENV));
    }

    private function destinationParent(string $destination): array
    {
        clearstatcache(true);
        $parent = dirname($destination);
        insist(is_dir($parent) && realpath($parent) === $parent && is_writable($parent), 'unsafe_destination_parent');
        for ($dir = $parent; ; $dir = dirname($dir)) {
            insist(($this->root !== '' || fileowner($dir) === 0) && !(fileperms($dir) & 0022), 'unsafe_destination_parent');
            if ($dir === '/' || $dir === $this->root) {
                break;
            }
        }
        $stat = stat($parent);
        return [$stat['dev'], $stat['ino']];
    }

    private function checkDestination(string $storage, string $state): array
    {
        insist(preg_match('~\A(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,254})+\z~', $storage) === 1, 'invalid_destination');
        insist(dirname($storage) !== '/', 'dedicated_parent_required');
        $destination = $this->root . $storage;
        foreach ([$state, $this->work, dirname($this->private), $this->root . '/usr/local',
            $this->root . '/var/run', $this->root . '/var/log/alloy.log'] as $protected) {
            insist(!str_starts_with("$destination/", "$protected/") && !str_starts_with("$protected/", "$destination/"),
                'storage_conflict');
        }
        $parent = $this->destinationParent($destination);
        insist(!file_exists($destination) && !is_link($destination), 'storage_conflict');
        return $parent;
    }

    private function inspect(?string $storage = null): array
    {
        $versions = $this->verifyRelease();
        $packages = $this->host->inventory();
        insist(!array_intersect(array_keys($packages), [...self::PACKAGES, 'alloy', 'grafana-alloy'])
            && !file_exists($this->root . '/usr/local/bin/alloy') && !file_exists("$this->private/maintenance.json")
            && (!file_exists($this->owner) || self::read($this->owner)['owner'] === 'legacy'), 'conflicting_installation');
        $this->host->unmanaged(LegacyLayout::FILES);
        $size = 0;
        $metadata = [];
        foreach (LegacyLayout::FILES as $file) {
            $path = $this->root . $file;
            insist(realpath($path) === $path && is_file($path) && ($this->root !== '' || fileowner($path) === 0)
                && !(fileperms($path) & ($file === LegacyLayout::ENV ? 0077 : 0022)), 'unsafe_legacy_file');
            $metadata[$file] = ['uid' => fileowner($path), 'gid' => filegroup($path), 'mode' => fileperms($path) & 0777,
                'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
            $size += filesize($path);
        }
        $layout = $this->parse($this->root);
        $state = $this->root . $layout['summary']['storage'];
        insist(realpath($state) === $state && is_dir($state) && !str_starts_with($this->work . '/', "$state/")
            && ($this->root !== '' || fileowner($state) === 0) && !(fileperms($state) & 0022), 'unsafe_state');
        $originalState = [fileinode($state), stat($state)['dev']];
        $pid = $this->host->legacyPid($layout);
        insist($storage === null || $layout['daemon'], 'destination_requires_supervisor');
        $destinationParent = null;
        if ($storage !== null) {
            $destinationParent = $this->checkDestination($storage, $state);
            $layout['model']['general']['storage'] = $layout['summary']['plugin_storage'] = $storage;
        }
        $destination = $this->root . $layout['model']['general']['storage'];
        if ($layout['daemon']) {
            insist($pid !== null, 'daemon_cwd_unconfirmed');
            insist(!file_exists($destination) && !is_link($destination) && !is_link('/var/log/alloy.log')
                && !str_starts_with($this->work . '/', "$destination/"), 'storage_conflict');
        }
        $stateBytes = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            insist(!$entry->isLink() && ($entry->isDir() || $entry->isFile()), 'unsupported_state');
            $stateBytes += max(4096, $entry->getSize());
        }
        $installBytes = 0;
        foreach ($versions as $name => $version) {
            $bytes = $this->host->command(['/usr/local/sbin/pkg', 'query', '-F', "$this->work/$name-$version.pkg", '%sb']);
            insist(ctype_digit($bytes) && (int)$bytes > 0, 'invalid_package_size');
            $installBytes += (int)$bytes;
        }
        $required = $size + $stateBytes + $installBytes;
        foreach ([$this->work, $this->root . '/usr/local', dirname($state), dirname($destination)] as $dir) {
            insist(disk_free_space($dir) > $required, 'insufficient_space');
        }
        $summary = $layout['summary'] + [
            'owner' => 'legacy', 'running' => $pid !== null, 'packages' => $versions,
            'legacy_version' => $this->host->version(), 'legacy_binary_sha256' => $metadata[LegacyLayout::BIN]['sha256'],
            'required_free_bytes' => $required, 'files' => array_map(fn($file) => array_diff_key($file, ['sha256' => true]), $metadata),
        ];
        $summary['trust'] = hash('sha256', json_encode([
            $layout['summary'], $metadata, $summary['legacy_version'], $summary['running'], $originalState,
            hash_file('sha256', "$this->work/release.json"),
            ...($destinationParent === null ? [] : [$destinationParent]),
        ], JSON_THROW_ON_ERROR));
        if ($layout['daemon']) {
            $summary['confirm_remote_writers'] = hash('sha256', 'remote-writers-verified:' . $summary['trust']);
        }
        return compact('summary', 'versions', 'metadata', 'packages', 'pid', 'layout', 'state', 'destination',
            'originalState', 'destinationParent');
    }

    public function preflight(?string $storage = null): array
    {
        return $this->inspect($storage)['summary'];
    }

    private function reserved(string $file): string
    {
        return rtrim(dirname($file), '/') . '/.alloy-' . $this->journal['id'] . '/' . basename($file);
    }

    private function reserve(string $file): void
    {
        $target = $this->reserved($file);
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0700);
        }
        insist(realpath(dirname($target)) === dirname($target) && !file_exists($target), 'backup_exists');
        rename($file, $target);
    }

    public function handover(string $trust, string $writers = '', ?string $storage = null): array
    {
        insist(!file_exists($this->journalFile), 'stage_already_used');
        $plan = $this->inspect($storage);
        insist(hash_equals($plan['summary']['trust'], $trust), 'fleet_acknowledgement_required');
        if ($plan['layout']['daemon']) {
            insist(hash_equals($plan['summary']['confirm_remote_writers'], $writers), 'confirm_remote_writers_required');
        }
        foreach ([dirname($this->private), $this->private] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0700);
            }
            insist(realpath($dir) === $dir && ($this->root !== '' || fileowner($dir) === 0)
                && !(fileperms($dir) & ($dir === $this->private ? 0077 : 0022)), 'unsafe_management_directory');
        }
        $id = bin2hex(random_bytes(16));
        $this->journal = array_diff_key($plan, ['layout' => true]) + ['id' => $id];
        $this->mark('claim');
        $this->transfer('legacy', 'handover');
        putenv("ALLOY_MIGRATION_ID=$id");
        $this->mark('copy');
        foreach (LegacyLayout::FILES as $file) {
            $target = "$this->work/legacy$file";
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            $this->host->command(['/bin/cp', '-p', $this->root . $file, $target]);
            insist(hash_file('sha256', $target) === $plan['metadata'][$file]['sha256'], 'source_changed');
        }
        $this->mark('stop');
        $this->host->stop($plan['layout'], $plan['pid']);
        $this->mark('snapshot');
        $state = $plan['state'];
        $this->verifyState($state);
        $this->reserve($state);
        foreach (LegacyLayout::FILES as $index => $file) {
            $this->mark("reserve-$index");
            insist(hash_file('sha256', $this->root . $file) === $plan['metadata'][$file]['sha256'], 'source_changed');
            $this->reserve($this->root . $file);
        }
        foreach ($plan['versions'] as $name => $version) {
            $this->journal['attempted'][$name] = true;
            $this->mark("install-$name");
            $this->host->install("$this->work/$name-$version.pkg");
            insist(($this->host->inventory()[$name] ?? '') === $version, 'wrong_package');
        }
        $this->mark('import');
        $model = $plan['layout']['model'];
        $model['general']['enabled'] = $plan['pid'] !== null;
        $snapshot = $this->host->save($model);
        $this->journal['revision'] = $snapshot['revision'];
        $this->mark('adopt');
        insist(preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $snapshot['state']) === 1, 'invalid_state_id');
        $destination = $plan['destination'];
        insist(!file_exists($destination) && !is_link($destination), 'destination_changed');
        if ($plan['destinationParent'] !== null) {
            insist($this->destinationParent($destination) === $plan['destinationParent'], 'destination_parent_changed');
            // Record the directory identity before publishing it, so recovery will
            // only move state created by this operation.
            $backup = dirname($this->reserved($destination));
            insist(mkdir($backup, 0700) && mkdir("$backup/staged", 0700), 'destination_create');
            $this->journal['destinationInode'] = fileinode("$backup/staged");
            $this->mark('copy-state');
            $this->host->command(['/bin/cp', '-a', $this->reserved($state), "$backup/staged/{$snapshot['state']}"]);
            insist($this->destinationParent($destination) === $plan['destinationParent']
                && !file_exists($destination) && !is_link($destination)
                && rename("$backup/staged", $destination), 'destination_changed');
        } else {
            mkdir($destination, 0700);
            $this->host->command(['/bin/cp', '-a', $this->reserved($state), "$destination/{$snapshot['state']}"]);
        }
        $this->mark('apply');
        $this->host->activate($snapshot);
        $this->mark('await-delivery');
        return ['operation' => $id, 'owner' => 'handover', 'running' => $plan['pid'] !== null];
    }

    public function resume(string $action, string $confirmation = ''): array
    {
        $this->verifyRelease();
        $this->journal = self::read($this->journalFile);
        $j = $this->journal;
        $id = $j['id'];
        insist(preg_match('/^[0-9a-f]{32}$/D', $id) === 1, 'invalid_operation');
        $owner = file_exists($this->owner) ? self::read($this->owner) : ['owner' => 'legacy'];
        if ($owner['owner'] === 'legacy' && in_array($j['phase'], ['claim', 'release', 'reverted'], true)) {
            return ['owner' => 'legacy'];
        }
        insist(($owner['id'] ?? '') === $id, 'wrong_operation');
        putenv("ALLOY_MIGRATION_ID=$id");
        if ($action === 'commit') {
            if ($owner['owner'] === 'plugin' && hash_equals($id, $confirmation)
                && in_array($j['phase'], ['await-delivery', 'committed'], true)) {
                $this->mark('committed');
                return ['owner' => 'plugin'];
            }
            insist($owner['owner'] === 'handover' && $j['phase'] === 'await-delivery'
                && hash_equals($id, $confirmation), 'delivery_confirmation_required');
            $this->host->verify($j['revision'], $j['pid'] !== null);
            $this->transfer('handover', 'plugin');
            if ($this->checkpoint) {
                ($this->checkpoint)('transferred');
            }
            $this->mark('committed');
            return ['owner' => 'plugin'];
        }
        if ($owner['owner'] === 'plugin') {
            insist($action === 'rollback' && hash_equals($id, $confirmation), 'explicit_rollback_required');
            $this->transfer('plugin', 'handover');
        } else {
            insist($owner['owner'] === 'handover', 'unexpected_owner');
        }
        if (!in_array($j['phase'], ['claim', 'copy'], true)) {
            $this->reverse();
        }
        $this->mark('release');
        $this->transfer('handover', 'legacy');
        $this->mark('reverted');
        return ['owner' => 'legacy'];
    }

    private function verifyState(string $state): void
    {
        clearstatcache(true);
        insist(realpath($state) === $state && is_dir($state)
            && [fileinode($state), stat($state)['dev']] === $this->journal['originalState'], 'original_state_missing');
    }

    private function reverse(): void
    {
        $j = $this->journal;
        $state = $j['state'];
        $savedState = $this->reserved($state);
        $this->verifyState(is_dir($savedState) ? $savedState : $state);
        if ($j['phase'] === 'stop' && $j['pid'] !== null) {
            $this->host->finishStop($this->parse($this->root), $j['pid']);
        }
        $inventory = $this->host->inventory();
        $permitted = array_keys($j['attempted'] ?? []);
        foreach (array_reverse(self::PACKAGES) as $name) {
            if (!isset($inventory[$name])) {
                continue;
            }
            insist(in_array($name, $permitted, true) && !isset($j['packages'][$name]) && $inventory[$name] === $j['versions'][$name], 'unexpected_package');
            if ($name === 'os-alloy') {
                $this->mark('undo-import');
                $this->host->undo($j['revision'] ?? null);
            }
            $this->mark("remove-$name");
            $this->host->remove($name);
            insist(!isset($this->host->inventory()[$name]), 'removal_failed');
        }
        $this->mark('restore-files');
        foreach (array_reverse(LegacyLayout::FILES) as $file) {
            $target = $this->root . $file;
            $saved = $this->reserved($target);
            if (is_file($saved)) {
                insist(!file_exists($target) && !is_link($target), 'unexpected_service_file');
                rename($saved, $target);
            }
            $meta = $j['metadata'][$file];
            insist(realpath($target) === $target && hash_file('sha256', $target) === $meta['sha256']
                && fileowner($target) === $meta['uid'] && filegroup($target) === $meta['gid']
                && (fileperms($target) & 0777) === $meta['mode'], 'restored_file_mismatch');
        }
        $this->mark('restore-state');
        $saved = $savedState;
        if (is_dir($saved)) {
            $destination = $j['destination'] ?? $state;
            if (isset($j['destinationParent'])) {
                if (isset($j['destinationInode'])) {
                    $this->retainDestination($destination, $j);
                }
            } elseif (isset($j['revision']) && is_dir($destination)) {
                $intervening = dirname($this->reserved($destination));
                if (!is_dir($intervening)) {
                    mkdir($intervening, 0700);
                }
                insist(realpath($destination) === $destination && realpath($intervening) === $intervening
                    && !file_exists("$intervening/intervening"), 'unsafe_intervening_state');
                rename($destination, "$intervening/intervening");
            }
            insist(!file_exists($state) && !is_link($state), 'legacy_storage_changed');
            rename($saved, $state);
        }
        $this->verifyState($state);
        $this->mark('restart');
        $layout = $this->parse($this->root);
        if ($j['pid'] !== null) {
            if ($this->host->legacyPid($layout) === null) {
                $this->host->restart($layout);
            }
            $this->host->ready($layout);
        }
        insist(($this->host->legacyPid($layout) !== null) === ($j['pid'] !== null), 'legacy_status_changed');
    }

    private function retainDestination(string $destination, array $journal): void
    {
        [$device] = $journal['destinationParent'];
        $backup = dirname($this->reserved($destination));
        insist($this->destinationParent($destination) === $journal['destinationParent'], 'destination_parent_changed');
        if (!file_exists($destination) && !is_link($destination)) {
            return;
        }
        insist($this->destinationParent("$backup/intervening")[0] === $device && !(fileperms($backup) & 0077)
            && is_dir($destination) && realpath($destination) === $destination
            && fileinode($destination) === $journal['destinationInode'] && stat($destination)['dev'] === $device
            && !file_exists("$backup/intervening") && !is_link("$backup/intervening")
            && rename($destination, "$backup/intervening"), 'unsafe_intervening_state');
    }
}

function migrationFailure(string $action, Throwable $error, bool $journal): string
{
    $reason = $error instanceof DomainException && preg_match('/^[a-z_]+$/D', $error->getMessage())
        ? $error->getMessage() : 'operation_failed';
    $hint = match (true) {
        $action === 'preflight' => 'This check is read-only. Correct the refusal and repeat preflight.',
        $action === 'stage' => 'Check the source packages and use a fresh directory. Staging does not transfer ownership.',
        $reason === 'concurrent_handover' => 'Check the release.json lock holder. Wait for it to finish.',
        !$journal && $action === 'handover' => 'No handover journal found. Check the staged release and repeat preflight.',
        !$journal => 'Check the operation and use the original staged directory with its journal.',
        $reason === 'explicit_rollback_required' => 'A committed transfer requires rollback with its original operation ID.',
        $action === 'commit' => 'Check delivery and ownership before repeating commit with the original operation ID.',
        default => 'Preserve the journal and check ownership in the original staged directory. '
            . 'Use recover only to undo an interrupted or uncommitted handover.',
    };
    return "Alloy migration stopped ($reason). $hint\n";
}

if (realpath($argv[0]) === __FILE__) {
    $usage = <<<'USAGE'
Usage
  php tools/migrate.php stage ABSOLUTE_NEW_DIRECTORY PACKAGE_DIRECTORY

Run the following from the staged directory as root on OPNsense.
  php migrate.php preflight [STORAGE]
  php migrate.php handover TRUST_DIGEST [WRITERS_DIGEST [STORAGE]]
  php migrate.php commit OPERATION_ID
  php migrate.php recover
  php migrate.php rollback OPERATION_ID

Preflight is read-only. Check delivery before commit. Use recover to undo
an interrupted or uncommitted handover and rollback for a committed transfer.
USAGE;
    $action = $argv[1] ?? '';
    if (in_array($action, ['-h', '--help'], true) && $argc === 2) {
        fwrite(STDOUT, "$usage\n");
        exit(0);
    }
    $valid = match ($action) {
        'stage' => $argc === 4,
        'preflight' => $argc <= 3,
        'handover' => $argc >= 3 && $argc <= 5,
        'commit', 'rollback' => $argc === 3,
        'recover' => $argc === 2,
        default => false,
    };
    if (!$valid) {
        fwrite(STDERR, "$usage\n");
        exit(64);
    }
    umask(0077);
    ini_set('display_errors', '0');
    set_error_handler(static function (int $severity): bool {
        if (error_reporting() & $severity) {
            throw new RuntimeException('io_error');
        }
        return true;
    });
    try {
        insist(PHP_OS === 'FreeBSD' && (new MigrationHost())->command(['/usr/bin/id', '-u']) === '0', 'requires_freebsd_root');
        if ($action === 'stage') {
            Migration::stage($argv[2], $argv[3]);
            $migration = new Migration($argv[2], new MigrationHost());
            $result = $migration->verifyRelease();
        } else {
            $migration = new Migration(__DIR__, new MigrationHost());
            $migration->verifyRelease();
            require_once __DIR__ . '/Renderer.php';
            if ($action !== 'preflight') {
                $guard = $migration->acquireGuard();
            }
            $result = match ($action) {
                'preflight' => $migration->preflight($argv[2] ?? null),
                'handover' => $migration->handover($argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? null),
                'commit', 'recover', 'rollback' => $migration->resume($action, $argv[2] ?? ''),
                default => throw new DomainException('unknown_action'),
            };
        }
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
    } catch (Throwable $error) {
        fwrite(STDERR, migrationFailure($action, $error, is_file(__DIR__ . '/journal.json')));
        exit(1);
    }
}
