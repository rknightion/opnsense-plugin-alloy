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

# Verify that the task interface can be read by automation.
[group('check')]
test:
    just --dump --dump-format json > /dev/null

# Run the portable checks.
[group('check')]
check: fmt-check lint test
