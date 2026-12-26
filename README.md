# Grafana Alloy for OPNsense

This independent plugin supports OPNsense 26.7 on FreeBSD 15 amd64 with PHP 8.5.
It manages Grafana Alloy through pkg, the OPNsense settings page and its API.
Fleet Management owns the pipelines in Fleet mode. Local mode provides guided
Prometheus and Loki settings with per-block customisation.

Follow the [installation guide](docs/distribution.md#install-from-github-pages)
to add the signed GitHub Pages package feed. Get versioned packages and trust
bootstrap files from [GitHub Releases](https://github.com/rknightion/opnsense-plugin-alloy/releases).
Use the [migration guide](docs/migration.md) if Alloy is already running outside
pkg.

Open **Services → Grafana Alloy → Settings** as a full administrator. Follow the [first configuration steps](docs/operations.md#first-configuration). Choose Fleet Management
or Local, then set the stability level and live debugging under General.
Use Preview and Validate before saving. Save leaves the active collector alone.
Apply activates the saved revision. Check readiness and delivery separately.

Use [Status](docs/operations.md#monitor-alloy) or the dashboard widget for Fleet
fetches, queued samples and writer failures. Administrators can open the native
Alloy log from the same menu.

The renderer supports both modes. To test it against a local Alloy 1.23.0
binary, run `ALLOY_BIN=/path/to/alloy just check` with PHP 8.5.

The [design](docs/design.md) describes package management and migration. The
[distribution guide](docs/distribution.md) also covers offline release bundles,
catalogue signing and planned upgrades. See the [testing guide](docs/testing.md)
and [appliance qualification log](docs/qualification.md) for test procedures
and results.

Run `just` to list tasks and `just check` for portable checks.
The [native test](docs/testing.md) packages and exercises Grafana's FreeBSD
amd64 executable. The standalone runtime installs no service or configuration.
The separate `os-alloy` package adds the [settings API](docs/api.md) and
[service controls](docs/operations.md).
The plugin uses the [BSD 2-Clause licence](LICENSE). The separately packaged
Alloy runtime retains its upstream licence.
