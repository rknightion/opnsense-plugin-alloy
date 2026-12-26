# Testing the plugin

Run `just check` with PHP and just. The foundation checks cover task formatting, configuration syntax and the machine-readable task list. Pull requests also run workflow linting, secret scanning and metadata checks on GitHub-hosted runners.

## Native qualification

Use `just verify-runtime /path/to/alloy-freebsd-amd64.zip` to check both upstream
digests locally. In a **clean disposable FreeBSD 15.1 amd64 guest** with bash,
just, PHP 8.5, pkg and root certificates, run `just package-runtime` as root.
Pass the archive path to build offline. Then run `just native-test`. This
installs the package, checks file ownership and version, tests successful and
failed validation, queries the embedded UI on loopback and removes the package.
The VM job sets `PKG_REVISION=1` for both build and test on main and pull
requests. Leave it unset for both commands to qualify an unrevisioned build.

Use a disposable OPNsense 26.7 guest with FreeBSD 15 amd64. Record the exact firmware, runtime and package digests with each result. Keep workstation paths, guest identifiers and credentials out of reports.

Before release, demonstrate fresh installation, UI and API parity, collector enrolment, metrics and log delivery, bad settings rejection, restart recovery, upgrade, reboot, restore and removal. Rehearse importing and rolling back an unmanaged installation with synthetic inputs. Include cold Fleet startup with a warm cache and an unavailable server. The [design](design.md) defines the failure cases and limits.

The foundation checks alone establish no runtime or release qualification.
