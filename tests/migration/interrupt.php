<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/legacy.php';

/** Only external OS and framework calls are simulated. The files, markers,
 * package receipts, journal, state copies and interruption recovery are real. */
final class SyntheticHost extends MigrationHost
{
    public array $installed = [];
    public ?int $pid = 101;
    public ?string $revision = null;
    public bool $plugin = false;
    public bool $draining = false;
    public bool $ready = false;
    public string $cut = '';

    public function __construct(public string $root)
    {
    }

    public function command(array $args, array $codes = [0], ?string $cwd = null, ?array $env = null, ?int &$code = null): string
    {
        if ($args[0] === '/usr/local/sbin/pkg' && end($args) === '%sb') {
            return '8192';
        }
        insist($args[0] === '/bin/cp', 'unexpected_command');
        return parent::command($args);
    }

    public function inventory(): array
    {
        return $this->installed;
    }

    public function unmanaged(array $paths): void
    {
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function legacyPid(array $layout): ?int
    {
        return $this->pid;
    }

    public function stop(array $layout, ?int $pid): void
    {
        insist($this->pid === $pid, 'wrong_pid');
        if ($this->cut === 'draining') {
            $this->draining = true;
            throw new UnexpectedValueException('power cut');
        }
        $this->pid = null;
    }

    public function finishStop(array $layout, int $pid): void
    {
        insist($this->pid === $pid, 'unexpected_process');
        $this->draining = false;
        $this->pid = null;
    }

    public function restart(array $layout): void
    {
        insist(!$this->plugin && $this->pid === null && !$this->installed, 'double_writer');
        $this->pid = 102;
        if ($this->cut === 'launched') {
            throw new UnexpectedValueException('power cut');
        }
    }

    public function ready(array $layout): void
    {
        insist($this->pid !== null && !$this->draining, 'not_ready');
        $this->ready = true;
    }

    public function install(string $archive): void
    {
        insist($this->pid === null && !file_exists($this->root . LegacyLayout::RC), 'legacy_conflict');
        $this->installed[file_get_contents($archive)] = '1.0.0';
    }

    public function remove(string $package): void
    {
        insist(!$this->plugin && isset($this->installed[$package]), 'unsafe_removal');
        unset($this->installed[$package]);
    }

    public function save(array $model): array
    {
        $this->revision = 'saved';
        return ['revision' => $this->revision, 'state' => '01234567-89ab-cdef-0123-456789abcdef', 'alloy' => $model];
    }

    public function activate(array $snapshot): void
    {
        $wal = $this->root . $snapshot['alloy']['general']['storage'] . "/{$snapshot['state']}/wal";
        insist(file_get_contents($wal) === 'before' && $this->pid === null, 'wrong_state');
        $this->plugin = $snapshot['alloy']['general']['enabled'];
        if ($this->plugin) {
            file_put_contents($wal, 'after');
        }
    }

    public function verify(string $revision, bool $running): void
    {
        insist($revision === $this->revision && $running === $this->plugin, 'unexpected_status');
    }

    public function undo(?string $revision): void
    {
        insist($this->revision === $revision || $this->revision === null, 'wrong_revision');
        $this->plugin = false;
        $this->revision = null;
    }
}

function syntheticTree(string $root): SyntheticHost
{
    $work = "$root/work";
    foreach (['/usr/local/sbin', '/usr/local/etc/rc.d', '/usr/local/etc/alloy', '/var/db/alloy-test', '/work'] as $path) {
        mkdir($root . $path, 0700, true);
    }
    file_put_contents($root . LegacyLayout::BIN, 'synthetic executable');
    file_put_contents($root . LegacyLayout::RC, LAUNCHER);
    file_put_contents($root . LegacyLayout::CONFIG, BOOTSTRAP);
    file_put_contents($root . LegacyLayout::ENV, LEGACY_ENV);
    chmod($root . LegacyLayout::ENV, 0600);
    file_put_contents("$root/var/db/alloy-test/wal", 'before');
    $manifest = ['versions' => ['alloy-runtime' => '1.0.0', 'os-alloy' => '1.0.0']];
    foreach ([
        'migrate.php', 'recover.php', 'renderer-bootstrap.php',
        'Renderer.php', 'Fragments.php', 'Catalogue.php', 'ValidationError.php',
        'alloy-runtime-1.0.0.pkg', 'os-alloy-1.0.0.pkg',
    ] as $file) {
        file_put_contents("$work/$file", str_replace('-1.0.0.pkg', '', $file));
        $manifest['files'][$file] = hash_file('sha256', "$work/$file");
    }
    file_put_contents("$work/release.json", json_encode($manifest));
    return new SyntheticHost($root);
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    $phases = ['claim', 'copy', 'stop', 'snapshot', 'reserve-0', 'reserve-1', 'reserve-2', 'reserve-3',
        'install-alloy-runtime', 'install-os-alloy', 'import', 'adopt', 'apply', 'await-delivery', 'transferred', 'committed',
        'undo-import', 'remove-os-alloy', 'remove-alloy-runtime', 'restore-files', 'restore-state', 'restart', 'release', 'reverted'];
    foreach ([[true, false, null], [false, false, null], [true, true, null],
        [true, true, '/quota/queues/collector']] as [$running, $daemon, $storage]) {
        $cuts = $running ? [...$phases, 'draining', 'launched'] : $phases;
        if ($storage !== null) {
            $cuts[] = 'copy-state';
        }
        foreach ($cuts as $cut) {
            $root = realpath(sys_get_temp_dir()) . '/alloy-migration-' . bin2hex(random_bytes(10));
            $host = syntheticTree($root);
            $host->cut = $cut;
            if ($daemon) {
                rename("$root/var/db/alloy-test", "$root/data-alloy");
                file_put_contents($root . LegacyLayout::RC, DAEMON_RC);
                file_put_contents($root . LegacyLayout::CONFIG, DAEMON_BOOTSTRAP);
                file_put_contents($root . LegacyLayout::ENV, DAEMON_ENV);
            }
            if (!$running) {
                $host->pid = null;
            }
            if ($storage !== null) {
                mkdir("$root/quota/queues", 0700, true);
            }
            $tool = new Migration("$root/work", $host, $root, static function ($phase) use ($cut) {
                if ($phase === $cut) {
                    throw new UnexpectedValueException('power cut');
                }
            });
            try {
                $report = $tool->preflight($storage);
                insist(!str_contains(json_encode($report), 'test-token-only'), 'secret_leak');
                rejected(fn() => $tool->handover('wrong-trust'));
                if ($cut === 'claim') {
                    file_put_contents($root . LegacyLayout::BIN, 'different executable');
                    insist($report['trust'] !== $tool->preflight($storage)['trust'], 'binary_change_accepted');
                    file_put_contents($root . LegacyLayout::BIN, 'synthetic executable');
                    $receipt = file_get_contents("$root/work/release.json");
                    file_put_contents("$root/work/release.json", $receipt . "\n");
                    insist($report['trust'] !== $tool->preflight($storage)['trust'], 'changed_receipt_accepted');
                    file_put_contents("$root/work/release.json", $receipt);
                    if (!$daemon) {
                        mkdir("$root/quota", 0700);
                        rejected(fn() => $tool->preflight('/quota/collector'));
                        rejected(fn() => $tool->handover($report['trust'], '', '/quota/collector'));
                    } elseif ($storage !== null) {
                        mkdir("$root/var/db/alloy-plugin/private", 0700, true);
                        mkdir("$root/unsafe/writable", 0700, true);
                        chmod("$root/unsafe", 0777);
                        file_put_contents("$root/quota/file", 'not a directory');
                        symlink("$root/quota/queues", "$root/quota/alias");
                        symlink("$root/missing", "$root/quota/queues/dangling");
                        foreach (['quota/queues/collector', '/quota/./queues/collector', '/quota/../collector',
                            '/quota/queues/collector/', '/quota//queues/collector', '/quota/missing/collector',
                            '/quota/file/collector', '/quota/alias/collector', '/quota/queues/dangling',
                            '/collector', '/unsafe/writable/collector', '/quota/queues', '/data-alloy', '/data-alloy/collector',
                            '/work/collector', '/var/db/alloy-plugin/private/collector', '/usr/local/etc/alloy/collector'] as $invalid) {
                            rejected(fn() => $tool->preflight($invalid));
                        }
                        $default = $tool->preflight();
                        $other = $tool->preflight('/quota/queues/other');
                        insist($default['plugin_storage'] === '/var/db/alloy' && $report['plugin_storage'] === $storage
                            && $report['storage'] === '/data-alloy' && $other['trust'] !== $report['trust']
                            && $other['confirm_remote_writers'] !== $report['confirm_remote_writers'], 'destination_not_bound');
                        rejected(fn() => $tool->handover($default['trust'], $default['confirm_remote_writers'], $storage));
                        rejected(fn() => $tool->handover($report['trust'], $report['confirm_remote_writers']));
                        rejected(fn() => $tool->handover($report['trust'], $other['confirm_remote_writers'], $storage));
                        rename("$root/quota/queues", "$root/quota/original");
                        mkdir("$root/quota/queues", 0700);
                        rejected(fn() => $tool->handover($report['trust'], $report['confirm_remote_writers'], $storage));
                        rmdir("$root/quota/queues");
                        rename("$root/quota/original", "$root/quota/queues");
                        insist(!file_exists($root . $storage) && !$host->installed
                            && !file_exists("$root/var/db/alloy-plugin/private/ownership.json"), 'stale_approval_mutated_host');
                    }
                }
                if ($daemon) {
                    rejected(fn() => $tool->handover($report['trust'], storage: $storage));
                    rejected(fn() => $tool->handover($report['trust'], 'different-writers', $storage));
                    insist($host->pid === 101 && !file_exists("$root/work/journal.json"), 'stopped_before_ack');
                }
                $result = $tool->handover($report['trust'], $report['confirm_remote_writers'] ?? '', $storage);
                rejected(fn() => $tool->resume('commit', 'wrong-id'));
                $tool->resume('commit', $result['operation']);
                $tool->resume('rollback', $result['operation']);
                throw new RuntimeException("Unexercised cut $cut");
            } catch (UnexpectedValueException $error) {
                insist($error->getMessage() === 'power cut', 'unexpected_failure');
                $tool = new Migration("$root/work", $host, $root);
                $id = Migration::read("$root/work/journal.json")['id'];
                if ($cut === 'transferred') {
                    rejected(fn() => $tool->resume('commit', 'wrong-id'));
                    insist($tool->resume('commit', $id)['owner'] === 'plugin', 'commit_retry');
                }
                if ($cut === 'await-delivery' && !$daemon) {
                    $saved = "$root/var/db/.alloy-$id/alloy-test";
                    rename($saved, "$root/held");
                    rejected(fn() => $tool->resume('recover'));
                    insist($host->pid === null && (bool)$host->installed, 'missing_snapshot_ignored');
                    rename("$root/held", $saved);
                }
                $host->cut = '';
                $result = $tool->resume('rollback', $id);
                if (in_array($cut, ['launched', 'draining'], true)) {
                    insist($host->pid === 102 && !$host->draining && $host->ready, 'premature_release');
                }
                insist($result['owner'] === 'legacy' && !$host->installed && !$host->plugin
                    && ($host->pid !== null) === $running && $host->revision === null, "wrong_owner_$cut");
                insist(file_get_contents($root . LegacyLayout::ENV) === ($daemon ? DAEMON_ENV : LEGACY_ENV)
                    && file_get_contents($root . LegacyLayout::RC) === ($daemon ? DAEMON_RC : LAUNCHER)
                    && file_get_contents($daemon ? "$root/data-alloy/wal" : "$root/var/db/alloy-test/wal") === 'before', "rollback_failed_$cut");
                if ($storage !== null) {
                    $parent = dirname($root . $storage);
                    $saved = "$parent/.alloy-$id/intervening";
                    insist(is_dir($parent) && !file_exists($root . $storage), 'destination_not_retired');
                    if ($cut === 'apply' || array_search($cut, $phases, true) > array_search('apply', $phases, true)
                        || $cut === 'launched') {
                        insist(file_get_contents("$saved/01234567-89ab-cdef-0123-456789abcdef/wal")
                            === ($cut === 'apply' ? 'before' : 'after') && stat($saved)['dev'] === stat($parent)['dev'],
                            'intervening_queue_not_retained');
                    } else {
                        insist(!file_exists($saved), 'unexpected_intervening_queue');
                    }
                }
            } finally {
                (new MigrationHost())->command(['/bin/rm', '-rf', $root]);
            }
        }
    }
    echo "Interrupted every migration phase for running and stopped collectors, including custom supervised storage\n";
}
