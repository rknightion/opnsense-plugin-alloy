# Grafana Alloy for OPNsense

This independent plugin is in development for OPNsense 26.7 on FreeBSD 15 amd64.
It manages Grafana Alloy through pkg, the OPNsense settings page and its API.
Fleet Management owns the pipelines in Fleet mode. Local mode provides guided
Prometheus and Loki settings with per-block customisation.

Open **Services → Grafana Alloy** as a full administrator. Choose Fleet Management
or Local, then set the stability level and live debugging under General.
Use Preview and Validate before saving. Save leaves the active collector alone.
Apply activates the saved revision. Check readiness and delivery separately.

The renderer supports both modes. To test it against a local Alloy 1.23.0
binary, run `ALLOY_BIN=/path/to/alloy just check` with PHP 8.5.

Rehearse [migration and rollback](docs/migration.md) before replacing an unmanaged collector.
There is no qualified release yet. See the [design](docs/design.md) for the
package and migration plan and [testing guide](docs/testing.md) for the proof required.
The [distribution guide](docs/distribution.md) covers offline lab bundles,
catalogue signing and the separate client trust setup. See the
[appliance qualification log](docs/qualification.md) for tested builds and open checks.

Run `just` to list tasks and `just check` for portable checks.
The [native test](docs/testing.md) packages and exercises Grafana's FreeBSD
amd64 executable. The standalone runtime installs no service or configuration.
The separate `os-alloy` package adds the [settings API](docs/api.md) and
[service controls](docs/operations.md). Install only on a disposable test appliance.
The plugin uses the [BSD 2-Clause licence](LICENSE). The separately packaged
Alloy runtime retains its upstream licence.
