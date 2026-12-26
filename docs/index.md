---
description: Run Grafana Alloy on OPNsense, choose between Grafana Cloud Fleet Management and local pipelines, and check that your first metrics and logs arrive.
---

# Grafana Alloy for OPNsense

Use **Services → Grafana Alloy** to run a collector on your firewall. The plugin manages the service, checks configuration changes and shows whether Alloy is running. You can manage collection centrally in Grafana Cloud or configure metrics and logs on the firewall.

## Start with your firewall

This independent plugin supports OPNsense 26.7 on FreeBSD 15 amd64 with PHP 8.5. You need a full administrator account to configure Alloy.

- **New installation**. [Install the signed plugin and runtime](distribution.md) from the project’s package feed.
- **Alloy already runs outside the plugin**. [Plan the handover](migration.md) before you install. Two collectors using the same identity or reading the same files can duplicate data.
- **Plugin already installed**. [Upgrade the package pair](upgrade.md) and keep a recovery copy of the current versions and stored data.

## Choose who manages the pipelines

| If you want to… | Start here | What the firewall controls |
| --- | --- | --- |
| Assign pipelines to collectors in Grafana Cloud | [Connect to Fleet Management](fleet.md) | Startup, local service settings, debugging and the connection to Fleet. Local pipelines stay inactive. |
| Pick your own sources and send data to Prometheus and Loki | [Collect local metrics and logs](local.md) | Sources, destinations, credentials and [custom rules](customisations.md) as well as the service. |

Both guides include a delivery test. To change the stability level or turn on live debugging in either mode, open the [Service settings](settings.md#service). Debugging can reveal the contents of telemetry. Turn it off when you finish.

## Check the first delivery

**Save** stores a revision. **Apply saved settings** activates it. Open [Status](operations.md#monitor-alloy) to check the running revision and readiness. In Fleet mode, check the last configuration fetch too. Then query the destination for a fresh sample or log entry.

If you see a healthy process and no data, [trace the problem from source to destination](troubleshooting.md). For automation, the [settings and service API](api.md) exposes the same distinction between saving a revision and applying it.
