<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/tools/migrate.php';
require_once dirname(__DIR__, 2) . '/tools/renderer-bootstrap.php';
loadAlloyRenderer(dirname(__DIR__, 2) . '/src/opnsense/mvc/app/library/OPNsense/Alloy');

const LAUNCHER = <<<'RC'
#!/bin/sh
cd /var/db || exit 1
exec /usr/local/sbin/alloy run --storage.path=alloy-test --stability.level=experimental --server.http.listen-addr=127.0.0.1:12345 /usr/local/etc/alloy/config.alloy
RC;

const BOOTSTRAP = <<<'ALLOY'
logging {
  level = "info"
}
livedebugging {
  enabled = true
}
remotecfg {
  url = "https://fleet.example.invalid"
  id = sys.env("GCLOUD_FM_COLLECTOR_ID")
  poll_frequency = "1m"
  basic_auth {
    username = "synthetic"
    password = sys.env("GCLOUD_FM_TOKEN")
  }
}
ALLOY;

const LEGACY_ENV = <<<'ENV'
# Synthetic values only.
GCLOUD_FM_COLLECTOR_ID=synthetic-collector
export GCLOUD_FM_TOKEN='test-token-only'
GCLOUD_RW_API_KEY="test-write-only"
TEST_LABEL='literal spaces'
ENV;

const DAEMON_RC = <<<'RC'
#!/bin/sh
# PROVIDE: alloy
. /etc/rc.subr
name="alloy"
desc="Synthetic collector"
rcvar=alloy_enable
: ${alloy_enable="NO"}
pidfile="/var/run/${name}.pid"
config_file="/usr/local/etc/${name}/config.alloy"
output_file="/var/log/${name}.log"
required_files="${config_file}"
exec_path="/usr/local/sbin/${name}"
exec_args="run ${config_file} --stability.level=experimental --server.http.listen-addr=0.0.0.0:12345"
command="/usr/sbin/daemon"
command_args="-t ${name} -H -o ${output_file} -P ${pidfile} ${exec_path} ${exec_args}"
load_rc_config ${name}
set -a
. /usr/local/etc/alloy/alloy.env
set +a
run_rc_command "$1"
RC;

const DAEMON_BOOTSTRAP = <<<'ALLOY'
// Only these four blocks are supported.
remotecfg {
  url = "https://fleet.example.invalid"
  id = "synthetic-collector"
  poll_frequency = "10s"
  basic_auth {
    username = "synthetic"
    password = sys.env("ALLOY_LOCAL_TOKEN")
  }
}
prometheus.remote_write "old_metrics" {
  endpoint {
    url = "https://metrics.example.invalid/api/v1/write"
    basic_auth {
      username = "metrics"
      password = sys.env("ALLOY_LOCAL_TOKEN")
    }
  }
}
loki.write "old_logs" {
  endpoint {
    url = "https://logs.example.invalid/loki/api/v1/push"
    basic_auth {
      username = "logs"
      password = sys.env("ALLOY_LOCAL_TOKEN")
    }
  }
}
livedebugging {
  enabled = true
}
ALLOY;

const DAEMON_ENV = 'ALLOY_LOCAL_TOKEN=synthetic-value';

function rejected(Closure $fn): void
{
    try {
        $fn();
    } catch (DomainException|InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Unsafe migration input was accepted');
}

if (realpath($argv[0]) === __FILE__) {
    $layout = LegacyLayout::parse(LAUNCHER, BOOTSTRAP, LEGACY_ENV);
    insist($layout['summary']['storage'] === '/var/db/alloy-test', 'wrong_storage');
    insist($layout['model']['fleet']['id'] === 'synthetic-collector'
        && $layout['model']['fleet']['token'] === 'test-token-only'
        && $layout['model']['fleet']['write_token'] === 'test-write-only', 'credential_mapping');
    insist(!str_contains(json_encode($layout['summary']), 'test-token-only'), 'secret_disclosed');
    foreach (['A=$(command)', 'A=$HOME', 'A=`command`', 'A=one;two', 'A=bad\\escape', 'A="bad',
        "A=x\nexport A=y", 'A=value # trailing comment', 'A="x" && echo y', 'source file'] as $line) {
        rejected(fn() => LegacyLayout::environment($line));
    }
    rejected(fn() => LegacyLayout::parse(LAUNCHER . "\necho extra", BOOTSTRAP, LEGACY_ENV));
    rejected(fn() => LegacyLayout::parse(LAUNCHER, BOOTSTRAP . "\nlogging {}", LEGACY_ENV));
    rejected(fn() => LegacyLayout::parse(LAUNCHER, BOOTSTRAP, LEGACY_ENV . "\nLD_PRELOAD=unsafe"));
    rejected(fn() => LegacyLayout::parse(str_replace('alloy-test', '../other', LAUNCHER), BOOTSTRAP, LEGACY_ENV));
    $daemon = LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP, DAEMON_ENV);
    $render = \OPNsense\Alloy\Renderer::render($daemon['model']);
    insist($daemon['summary']['storage'] === '/data-alloy' && $daemon['model']['general']['storage'] === '/var/db/alloy'
        && $daemon['summary']['listener'] === '127.0.0.1:12345'
        && count($daemon['summary']['removed_writers']) === 2
        && !str_contains($render['config'], 'prometheus.remote_write') && !str_contains($render['config'], 'loki.write')
        && !str_contains(json_encode($daemon['summary']), 'synthetic-value'), 'daemon_projection');
    foreach (['ALLOY_LOCAL_TOKEN', 'GCLOUD_FM_TOKEN', 'GCLOUD_RW_API_KEY'] as $key) {
        insist($render['environment'][$key] === 'synthetic-value', 'lost_required_variable');
    }
    $split = DAEMON_ENV . "\nGCLOUD_RW_API_KEY=write-only\nGCLOUD_FM_COLLECTOR_ID=synthetic-collector";
    $import = LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP, $split);
    $actual = \OPNsense\Alloy\Renderer::render($import['model']);
    insist(!$import['model']['fleet']['share_token'] && $actual['environment']['GCLOUD_RW_API_KEY'] === 'write-only'
        && $actual['environment']['GCLOUD_FM_TOKEN'] === 'synthetic-value'
        && $import['env'] === LegacyLayout::environment($split)
        && !str_contains(json_encode($import['summary']), 'write-only'), 'split_credentials');
    rejected(fn() => LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP, DAEMON_ENV . "\nGCLOUD_FM_COLLECTOR_ID=other"));
    rejected(fn() => LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP, DAEMON_ENV . "\nGCLOUD_RW_API_KEY="));
    rejected(fn() => LegacyLayout::parse(DAEMON_RC . "\nexec other", DAEMON_BOOTSTRAP, DAEMON_ENV));
    rejected(fn() => LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP . "\nextra {}", DAEMON_ENV));
    rejected(fn() => LegacyLayout::parse(DAEMON_RC, str_replace('ALLOY_LOCAL_TOKEN', 'WRONG', DAEMON_BOOTSTRAP), DAEMON_ENV));
    rejected(fn() => LegacyLayout::parse(DAEMON_RC, DAEMON_BOOTSTRAP, DAEMON_ENV . "\nGCLOUD_FM_TOKEN=other"));
    echo "Literal parsing, Fleet mapping and preflight redaction passed\n";
}
