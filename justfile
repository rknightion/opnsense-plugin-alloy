set shell := ["bash", "-euo", "pipefail", "-c"]

# renovate: datasource=github-releases depName=PHPCSStandards/PHP_CodeSniffer
phpcs_version := "4.0.5"

# List development and release tasks.
default:
    @just --list

# Check the local toolchain.
setup:
    just --version
    php --version

# Format the task definitions.
[group('dev')]
fmt:
    just --fmt

# Verify the task definitions are formatted.
[group('check')]
fmt-check:
    just --fmt --check

# Check committed and pending changes, configuration syntax and executable scripts.
[group('check')]
lint:
    git diff --check "$(git hash-object -t tree /dev/null)" HEAD
    git diff --check HEAD
    git ls-files -z | php tools/lint.php
    git ls-files -z -- '*.php' '*.inc' | xargs -0 -n 1 php -l

# Verify that the task interface can be read by automation.
[group('check')]
test:
    just --dump --dump-format json > /dev/null
    php tests/package_contract.php
    php tests/publish.php
    php tests/renderer.php
    php tests/model_contract.php
    php tests/upgrade_plan.php
    php tests/upgrade_recovery.php
    php tests/move_recovery.php
    php tests/state_allocation.php
    php tests/probe_tls.php
    php tests/status_probe.php
    php tests/service_queue.php
    php tests/settings_submit.php
    php tests/telemetry.php
    php tests/ui.php
    node tests/status-refresh.mjs
    node --input-type=module --check < src/opnsense/www/js/alloy-status.js
    node --input-type=module --check < src/opnsense/www/js/widgets/Alloy.js
    just migration-check
    node --check src/opnsense/www/js/alloy.js
    node --check tests/lab/ui.js
    node --check tests/lab/browser.cjs

# Run the portable checks.
[group('check')]
check: fmt-check lint test

# Check the same plugin directories and PHP rules as an OPNsense core checkout.
[group('check')]
style-php core:
    phpcs --standard={{ quote(core / "ruleset.xml") }} src/etc/inc src/opnsense

# Run the network-disabled editor exercise with the matching core's JavaScript.
[group('check')]
[positional-arguments]
[script('bash')]
check-editor core chrome="google-chrome":
    set -euo pipefail
    work=$(mktemp -d)
    trap 'rm -r -- "$work"' EXIT
    just lab-page "$1/src/opnsense" > "$work/editor.html"
    timeout 90 "$2" --headless --disable-gpu --disable-background-networking --no-first-run \
        --no-default-browser-check --user-data-dir="$work/profile" --virtual-time-budget=30000 \
        --dump-dom "file://$work/editor.html" > "$work/result.html"
    grep -oE '<output id="proof"[^<]*</output>' "$work/result.html"
    grep -qF '<output id="proof" data-result="passed">' "$work/result.html"

# Verify the upstream archive and unpacked executable offline.
[group('package')]
verify-runtime archive:
    php tools/package.php verify {{ quote(archive) }}

# Build the pinned runtime on a disposable FreeBSD 15.1 amd64 host.
[group('package')]
package-runtime archive='':
    php tools/package.php runtime {{ quote(archive) }}

# Build a throwaway upgrade target without changing the release pair.
[group('package')]
package-next-runtime archive='':
    PKG_REVISION="$(php -r 'require "tools/repository.php"; echo packageRevision() + 1;')" just package-runtime {{ quote(archive) }}

# Build the release and upgrade-test runtimes from one verified download.
[group('build')]
[script('bash')]
package-runtimes:
    set -euo pipefail
    work=$(mktemp -d)
    trap 'rm -f "$work/alloy.zip"; rmdir "$work"' EXIT
    php tools/package.php fetch "$work/alloy.zip"
    just package-runtime "$work/alloy.zip"
    just package-next-runtime "$work/alloy.zip"

# Install, exercise and remove the runtime in a clean FreeBSD guest.
[group('check')]
native-test:
    php tests/package_contract.php --native

# Build the service package on FreeBSD.
[group('package')]
package-plugin:
    php tools/package.php plugin

# Check the signed package pair and wrong-fingerprint rejection on FreeBSD.
[group('check')]
catalogue-test:
    php tests/catalogue.php

# Show the supported release track for the specified OPNsense series and ABI.
[group('release')]
release-track family abi:
    php tools/repository.php track {{ quote(family) }} {{ quote(abi) }}

# Collect the reviewed package pair and offline migration kit.
[group('release')]
release-bundle:
    php tools/repository.php bundle dist release

# Bind the FreeBSD pkg indexes to the candidate manifest.
[group('release')]
prepare-catalogue:
    php tools/publish.php prepare

# Sign the approved manifest on the isolated release runner.
[group('release')]
sign-public:
    php tools/publish.php sign

# Fetch from the staged public repository with native pkg and check its trust root.
[group('release')]
verify-catalogue:
    php tests/catalogue.php --published

# Collect versioned release assets after native verification.
[group('release')]
archive-release:
    php tools/archive.php

# Sign a verified bundle offline and prepare separate bootstrap files.
[group('release')]
sign-catalogue source destination pem host:
    php tools/repository.php sign {{ quote(source) }} {{ quote(destination) }} {{ quote(pem) }} {{ quote(host) }}

# Preserve both installed packages for rollback before upgrading.
[group('package')]
retain-packages directory='dist':
    php tools/recover.php retain {{ quote(directory) }}

# Stage a verified pair and print the maintenance plan.
[group('package')]
plan-update directory:
    php tools/recover.php plan {{ quote(directory) }}

# Restore a particular offline maintenance backup.
[group('package')]
recover id:
    [[ {{ quote(id) }} =~ ^[a-f0-9]{32}$ ]]
    php /var/db/alloy-plugin/private/recovery/{{ quote(id) }}/recover.php restore {{ quote(id) }}

# Exercise synthetic telemetry in a fresh disposable offline appliance.
[group('lab')]
lab-acceptance:
    php tests/lab/acceptance.php --disposable-guest

# Exercise Fleet polling, a simulated outage and both writers on loopback.
[group('lab')]
lab-telemetry:
    php -d allow_url_fopen=1 tests/lab/telemetry.php --disposable-guest

# Recreate interrupted activation phases on the acceptance guest.
[group('lab')]
lab-lifecycle:
    php tests/lab/lifecycle.php --disposable-guest

# Check authenticated settings with disposable users on the isolated guest.
[group('lab')]
lab-api:
    php -d allow_url_fopen=1 tests/lab/api_secrets.php --disposable-guest

# Prove firmware account sync and restore on the rebooted acceptance guest.
[group('lab')]
lab-restore:
    test "$(id -u alloy)" -gt 0 && test "$(id -u alloy)" -lt 2000
    test "$(id -gn alloy)" = alloy && test "$(id -g alloy)" -lt 2000
    php tests/lab/restore.php --disposable-guest

# Generate an offline test page on OPNsense or from a matching core checkout.
[group('lab')]
lab-page core='':
    @php tests/lab/ui.php {{ if core == "" { "" } else { quote(core) } }}

# Exercise the rendered form with an operator-supplied, isolated guest transport.
[group('lab')]
lab-browser chrome page transport:
    node tests/lab/browser.cjs {{ quote(chrome) }} {{ quote(page) }} {{ quote(transport) }}

# Verify literal imports, writer acknowledgement and interrupted handovers.
[group('check')]
migration-check:
    php tests/migration/cli.php
    php tests/migration/guard.php
    php tests/migration/legacy.php
    php tests/migration/interrupt.php

# Stage the independently retained importer with the verified package pair.
[group('package')]
migration-stage directory:
    php tools/migrate.php stage {{ quote(directory) }} dist

# Inspect or advance a staged migration, with optional storage for a daemon layout.
[group('package')]
[positional-arguments]
migration directory action *arguments:
    php "$1/migrate.php" "${@:2}"

# Test a direct or daemon launcher on a clean isolated appliance.
[group('lab')]
lab-migration layout='direct':
    [[ {{ quote(layout) }} == direct || {{ quote(layout) }} == daemon ]]
    php tests/lab/migration.php --disposable-guest {{ if layout == "daemon" { "--daemon" } else { "" } }}
