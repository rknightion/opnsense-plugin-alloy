# Testing the plugin

Run `just check` with PHP and just. The foundation checks cover task formatting, configuration syntax and the machine-readable task list. Pull requests also run workflow linting, secret scanning and metadata checks on GitHub-hosted runners.

## Native qualification

Use a disposable OPNsense 26.7 guest with FreeBSD 15 amd64. Record the exact firmware, runtime and package digests with each result. Keep workstation paths, guest identifiers and credentials out of reports.

Before release, demonstrate fresh installation, UI and API parity, collector enrolment, metrics and log delivery, bad settings rejection, restart recovery, upgrade, reboot, restore and removal. Rehearse importing and rolling back an unmanaged installation with synthetic inputs. Include cold Fleet startup with a warm cache and an unavailable server. The [design](design.md) defines the failure cases and limits.

The foundation checks alone establish no runtime or release qualification.
