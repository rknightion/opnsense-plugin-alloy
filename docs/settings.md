---
description: Look up the OPNsense settings for Grafana Alloy, including service defaults, Fleet credentials, local sources, environment variables and startup options.
kind: reference
reader: operator
---

# Grafana Alloy settings reference

Open **Services → Grafana Alloy → Settings** to edit these fields. The tables pair each label with its [API key](api.md) and the plugin's initial value.

In `os-alloy 1.0.0_5`, dynamic messages appear in English. Builds that include
the [interface translation update](https://github.com/rknightion/opnsense-plugin-alloy/pull/89)
use the OPNsense language for settings feedback, Status values and dashboard
messages where a translation is available. Other messages stay in English.
Changing language leaves API keys, Alloy configuration, service options
and your own labels unchanged.

Use [Fleet Management](fleet.md) or [Local pipelines](local.md) for first setup. Changing mode retains inactive fields. The [service controls](operations.md) apply the saved revision.

## Field formats

Format examples appear beside the fields. If a check fails, the editor links the explanation to the affected control. Save your draft before leaving the page. After an edit, the browser can warn about unsaved changes when you navigate away or reload.

- Use positive durations such as `500ms`, `30s` or `1m30s`. If a duration cannot be parsed, **Validate** focuses the field or row that needs correcting. The service rounds stop and restart times up to whole seconds.
- Enter one unique `name=value` pair per line for labels and attributes. A JSON object with string values also works. Label names start with a letter or underscore and contain only letters, digits and underscores.
- Supply absolute paths without `..` segments. Only the file log source accepts glob patterns.
- Leave a stored password, token or environment value blank to keep it. Type a new value to replace it, or select **Clear stored value** to remove it. Protect `config.xml` and its backup history because they contain these values.

## Service

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `general.enabled` | Enable Alloy | Off | Enables the service on Apply or boot. Enabled drafts also go through the Alloy validator. |
| `general.mode` | Configuration mode | Fleet | Fleet loads remote pipelines. Local generates pipelines from this form. |
| `general.stability` | Stability level | `generally-available` | Select `public-preview` or `experimental` when a component requires it. Test less stable features before enabling them on a production firewall. |
| `general.live_debugging` | Live debugging | Off | Streams component data to the Alloy UI. [Restrict access](operations.md#inspect-live-telemetry) and turn this off after diagnosis. |

### Process and storage

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `general.user` | Service account | `alloy` | The alternative `root` lets local and remote pipelines read privileged files and devices. Grant the dedicated account access to the specific sources it needs. |
| `general.storage` | Storage directory | `/var/db/alloy` | Parent directory for Alloy state. Use [Move storage](operations.md#move-storage-or-change-account) for existing data. The directory and its parent must belong to root and disallow group and other writes. |
| `general.shutdown` | Component shutdown deadline | `60s` | Maximum time Alloy allows a component to stop. |
| `general.stop_timeout` | Service stop timeout | `90s` | Must exceed the component deadline. Leave time for queued data to drain. |
| `general.restart_delay` | Restart delay | `30s` | Supervisor delay before restarting a child that exits. |
| `general.reporting` | Usage reporting | On | Allows Alloy to report enabled components to Grafana. |
| `general.community` | Community components | Off | Allows pipelines to use community components. |

### Logging and HTTP server

The listener serves Alloy's own UI and diagnostic endpoints. The OPNsense login does not protect this listener. Keep it on loopback unless you have restricted network access and configured authentication and TLS.

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `general.log_level` | Log level | `info` | `error`, `warn`, `info` or `debug`. Debug logging can record sensitive details. |
| `general.log_format` | Log format | `logfmt` | `logfmt` or `json` for Alloy's own logs. |
| `general.address` | Listen address | `127.0.0.1` | IPv4 or IPv6 address without a port. Wildcard addresses expose the listener on multiple interfaces. |
| `general.port` | Listen port | `12345` | Integer from `1` to `65535`. |
| `general.http_user` | HTTP username | Empty | Set together with the HTTP password for basic authentication. |
| `general.http_password` | HTTP password | Empty | Exported as `ALLOY_HTTP_PASSWORD` when set. Basic authentication alone leaves traffic unencrypted. |
| `general.cert_ref` | Server certificate | No TLS | Select an OPNsense certificate with a private key to serve HTTPS. |
| `general.ca_ref` | Client certificate authority | No client authentication | Requires a server certificate. Every client must present a certificate trusted by the selected authority. |
| `general.probe_cert_ref` | Readiness client certificate | No client certificate | Required only with client authentication. Choose a current client certificate directly issued by that authority with a private key distinct from the server key. |
| `general.pprof` | Profiling endpoints | Off | Enables `/debug/pprof`. Profiles can reveal process details. |
| `general.support_bundle` | Support bundle | Off | Enables retrieval at `/-/support`. Treat diagnostic bundles as sensitive. |

### Internal tracing

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `general.tracing_enabled` | Enable tracing | Off | Adds Alloy's internal `tracing` block. |
| `general.sampling_fraction` | Sampling fraction | `0.1` | Number from `0` to `1`. Higher values can increase exported trace volume. |
| `general.send_traceparent` | Send traceparent | Off | Enables propagation of the trace context header. |
| `general.tracing_outputs` | Local tracing outputs | Empty | One component input per line, such as `otelcol.exporter.otlp.example.input`. Define the component in Local mode. Fleet omits this list. |

## Fleet

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `fleet.url` | Fleet HTTPS endpoint | Empty | Required HTTPS base URL for `remotecfg`, without embedded credentials. |
| `fleet.username` | Fleet account ID | Empty | Required Fleet instance ID for basic authentication. |
| `fleet.id` | Collector ID | Empty | Required unique identity. Exported as `GCLOUD_FM_COLLECTOR_ID`. |
| `fleet.name` | Display name | Empty | Optional human-readable name in Fleet. |
| `fleet.token` | Enrolment token | Empty | Required to fetch configuration. Exported as `GCLOUD_FM_TOKEN`. |
| `fleet.write_token` | Pipeline write token | Empty | Optional separate write credential exported as `GCLOUD_RW_API_KEY`. |
| `fleet.share_token` | Use enrolment token for writes | Off | Uses the enrolment token for `GCLOUD_RW_API_KEY` even if a separate token is stored. Check [policy scopes](fleet.md#prepare-the-stack) first. |
| `fleet.attributes` | Collector attributes | Empty | Local attributes for matching pipelines. Keys starting with `collector.` are reserved. |
| `fleet.poll` | Polling interval | `1m` | Time between configuration polls. Minimum `10s`. |
| `fleet.ca_ref` | Fleet certificate authority | System trust store | Select an OPNsense authority to verify the Fleet server against a custom certificate authority. |

**Review Fleet access** shows the account and exposed names before you enable Fleet. The plugin manages the trust record internally. You cannot supply `fleet.trust` as an editable setting.

## Local pipelines

An enabled destination requires its URL, username, token and at least one guided source. Both writers accept HTTP or HTTPS URLs without embedded credentials. Use HTTPS to protect the credentials and data.

### Metrics

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `metrics.enabled` | Enable metrics | Off | Creates a Prometheus remote writer and the selected sources. |
| `metrics.url` | Prometheus remote write URL | Empty | Full write endpoint including the path. |
| `metrics.username` | Metrics username | Empty | Basic authentication username, normally the Prometheus instance ID. |
| `metrics.token` | Metrics write token | Empty | Exported as `ALLOY_METRICS_TOKEN` for this writer. |
| `metrics.labels` | External labels | Empty | Labels for outgoing metrics. The plugin uses `instance` only to set host and self target identity before scraping. |
| `metrics.host` | Unix host exporter | Off | Enables the firewall's host metrics. |
| `metrics.self` | Alloy self metrics | Off | Scrapes the running Alloy instance. |
| `metrics.interval` | Scrape interval | `60s` | Interval for host and self metrics. New scrape rows copy the current value. |
| `metrics.collectors` | Unix collectors | Empty | One collector name per line. Empty uses exporter defaults. A list replaces those defaults. |
| `metrics.textfile_dir` | Textfile directory | Empty | Directory for the Unix exporter's textfile collector. Include `textfile` if you set an explicit collector list. |
| `metrics.targets` | Add scrape target | No rows | Creates a separate discovery, scrape and sample relabelling chain for each target. |

Each scrape target has these fields. Row keys in this and the following tables are relative to the row's UUID in the [settings API](api.md).

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `address` | Scrape address (host:port) | Empty | Target host and port. Set a custom path in the [scrape block](customisations.md#label-a-target-before-scraping). |
| `interval` | Scrape interval | Current metrics interval | Set an override or clear it to follow `metrics.interval`, including later changes. |
| `labels` | Labels (one name=value per line) | Empty | Per-target labels. The plugin supplies `__address__`. |

### Logs

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `logs.enabled` | Enable logs | Off | Creates a Loki writer and the selected file sources. |
| `logs.url` | Loki push URL | Empty | Full Loki ingestion endpoint including the path. |
| `logs.username` | Logs username | Empty | Basic authentication username, normally the Loki instance ID. |
| `logs.token` | Logs write token | Empty | Exported as `ALLOY_LOGS_TOKEN` for this writer. |
| `logs.labels` | External labels | Empty | Labels for the Loki writer. |
| `logs.files` | Add log file | No rows | Creates a file matcher, reader and processing block per row. Overlapping patterns can duplicate logs. |

Each log file has these fields.

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `path` | Absolute file path or glob | Empty | Must match at least one file during enabled validation. Every match must be a regular file readable by the service account. |
| `labels` | Labels (one name=value per line) | Empty | Per-file labels. The plugin supplies `__path__`. |

## Advanced

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `advanced.target` | Add configuration to | From the draft | Selects a generated block or `local.additional`. This selector only creates rows. |
| `customisations` | Add configuration | No rows | Adds [Alloy text](customisations.md) to the selected block. |
| `environment` | Add variable | No rows | Exports a value to the Alloy process in the selected modes. |
| `arguments` | Add option | No rows | Passes a supported startup option to Alloy in either mode. |

### Configuration additions

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `target` | Add configuration to | Selected block | Fixed for this row. |
| `order` | Order | Starts at `1` | The UI suggests the next integer per target. Each order must be unique within that target. |
| `text` | Additional configuration | Empty | Up to `65536` bytes per row. The entire settings model is limited to `1048576` bytes as encoded JSON. |

### Environment

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `name` | Variable name | Empty | Use letters, digits and underscores, starting with a letter or underscore. Each active name must be unique. |
| `scope` | Export to | Current mode | `local`, `fleet` or `shared`. A shared variable is visible to pipelines in both modes. |
| `value` | Value | Empty | Stored as a secret. Read it in a component with `sys.env("NAME")`. |

The plugin reserves the managed names listed above, shell and process names such as `PATH`, and dynamic loader prefixes such as `LD_`. See the [full list of reserved names](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/src/opnsense/mvc/app/library/OPNsense/Alloy/Catalogue.php).

### Startup options

| Setting | Field | Default | Effect |
| --- | --- | --- | --- |
| `flag` | Option | First list item | Choose an option once. Service fields already supply the managed flags. |
| `value` | Value (type) | Depends on type | Use the checkbox, a non-negative integer, a duration, an absolute path, a non-empty string or one list entry per line. |

The following options have no plugin override until you add a row. Keep credentials out of command arguments because they can appear in process listings.

| Setting | Type | Purpose |
| --- | --- | --- |
| `cluster.enabled` | Boolean | Start in clustered mode. |
| `cluster.name` | String | Cluster name. |
| `cluster.node-name` | String | Name of this member. |
| `cluster.advertise-address` | String | Address announced to peers. |
| `cluster.advertise-interfaces` | List | Interfaces used to infer the advertised address. |
| `cluster.join-addresses` | String | Comma-separated peer addresses. |
| `cluster.discover-peers` | String | Discovery key-value pairs. |
| `cluster.max-join-peers` | Integer | Number of discovered peers to join. |
| `cluster.rejoin-interval` | Duration | How often to rejoin peers. |
| `cluster.wait-for-size` | Integer | Required members before clustered processing begins. Zero disables the wait. |
| `cluster.wait-timeout` | Duration | Maximum wait for the minimum size. `0` or `0s` allows an indefinite wait. |
| `cluster.enable-tls` | Boolean | Use TLS between peers. |
| `cluster.tls-ca-path` | Path | Peer certificate authority file. |
| `cluster.tls-cert-path` | Path | Peer certificate file. |
| `cluster.tls-key-path` | Path | Peer private key file. Restrict file permissions to the required accounts. |
| `cluster.tls-server-name` | String | Server name for peer TLS. |
| `server.http.memory-addr` | String | In-memory HTTP address. |
| `server.http.ui-path-prefix` | String | Path prefix for the Alloy UI. |
| `server.http.enable-graphql` | Boolean | Enable the GraphQL API. Requires `experimental` stability. |
| `server.http.enable-graphql-playground` | Boolean | Enable the GraphQL playground. Requires GraphQL and `experimental` stability. |
| `feature.prometheus.direct-fanout.enabled` | Boolean | Enable direct metric forwarding without a global label store. Requires `experimental` stability. |
