# Grafana Alloy for OPNsense

Install the `os-alloy` plugin to configure and run Grafana Alloy from the
OPNsense web interface. You can manage pipelines with Grafana Cloud Fleet
Management or configure local pipelines to send metrics via Prometheus remote
write and logs to Loki.
This independent plugin supports OPNsense 26.7 on FreeBSD 15 amd64 with PHP 8.5.

Start with the [operator guides on m7kni.io](https://m7kni.io/opnsense-plugin-alloy/).
Follow the [installation guide](docs/distribution.md#install-from-github-pages)
to add the signed GitHub Pages package feed. Get versioned packages and trust
bootstrap files from [GitHub Releases](https://github.com/rknightion/opnsense-plugin-alloy/releases).
Use the [migration guide](docs/migration.md) if Alloy is already running outside
pkg.

Open **Services → Grafana Alloy → Settings** as a full administrator. Follow
the [first configuration steps](docs/operations.md#first-configuration).
Choose [Fleet Management](docs/fleet.md) or [Local pipelines](docs/local.md).
Set the stability level and live debugging under [Service](docs/settings.md#service).
Review the redacted preview and validate before saving. **Save** leaves the
active collector alone. **Apply saved settings** activates the saved revision.
Check readiness and delivery separately.

Use [Status](docs/operations.md#monitor-alloy) or the dashboard widget for Fleet
fetches, queued samples and writer failures. Administrators can open the native
Alloy log from the same menu.

The renderer supports both modes. To test it against a local Alloy 1.23.0
binary, run `ALLOY_BIN=/path/to/alloy just check` with PHP 8.5.

The [design](docs/design.md) describes package management and migration. See the
[upgrade and recovery guide](docs/upgrade.md) before changing versions. The
[publishing guide](docs/publishing.md) covers release bundles and signing. See the [testing guide](docs/testing.md)
and [appliance qualification log](docs/qualification.md) for test procedures
and results.

Run `just` to list tasks and `just check` for portable checks.
The [native test](docs/testing.md) packages and exercises Grafana's FreeBSD
amd64 executable. The standalone runtime installs no service or configuration.
The separate `os-alloy` package adds the [settings API](docs/api.md) and
[service controls](docs/operations.md).
The plugin uses the [BSD 2-Clause licence](LICENSE). The separately packaged
Alloy runtime retains its upstream licence.

## Support

For help with this independent plugin, [check the troubleshooting guide](https://m7kni.io/opnsense-plugin-alloy/troubleshooting/)
or [report a problem here](https://github.com/rknightion/opnsense-plugin-alloy/issues/new?template=bug_report.yml).
Keep configuration files and private data out of public issues. Use the
[security policy](https://github.com/rknightion/opnsense-plugin-alloy/security/policy)
for private reports.
