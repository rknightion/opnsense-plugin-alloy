set shell := ["bash", "-euo", "pipefail", "-c"]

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

# Check tracked whitespace and the dependency update configuration.
[group('check')]
lint:
    git diff --check HEAD
    php -r 'json_decode(file_get_contents("renovate.json"), true, flags: JSON_THROW_ON_ERROR);'
    git ls-files -z -- '*.php' '*.inc' | xargs -0 -n 1 php -l

# Verify that the task interface can be read by automation.
[group('check')]
test:
    just --dump --dump-format json > /dev/null
    php tests/package_contract.php
    php tests/renderer.php
    php tests/model_contract.php

# Run the portable checks.
[group('check')]
check: fmt-check lint test

# Verify the upstream archive and unpacked executable offline.
[group('package')]
verify-runtime archive:
    php tools/package.php verify {{ quote(archive) }}

# Build the pinned runtime on a disposable FreeBSD 15.1 amd64 host.
[group('package')]
package-runtime archive='':
    php tools/package.php runtime {{ quote(archive) }}

# Install, exercise and remove the runtime in a clean FreeBSD guest.
[group('check')]
native-test:
    php tests/package_contract.php --native
