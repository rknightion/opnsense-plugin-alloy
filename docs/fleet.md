---
description: Enrol an OPNsense firewall in Grafana Cloud Fleet Management, assign a test pipeline and check that a fresh sample reaches your stack.
kind: guide
reader: operator
---

# Connect to Grafana Cloud Fleet Management

Use Fleet when you want to publish pipelines from Grafana Cloud. The plugin starts Alloy and writes a small bootstrap configuration on the firewall.

## Prepare the stack

You need an [installed plugin](distribution.md), a full OPNsense administrator with write access and permission to manage Fleet pipelines and Cloud Access Policies. If another collector already runs on this firewall, follow the [migration guide](migration.md) before installing the plugin.

1. In the destination stack, open **Connections → Fleet Management → API**. Copy the **Base URL** for `remotecfg` and the Fleet instance ID. Grafana's [standalone collector instructions](https://grafana.com/docs/grafana-cloud/send-data/fleet-management/set-up/onboard-collectors/standalone-alloy/) show where to find these values.
2. Pick a stable **Collector ID** unique to this firewall, for example `edge-demo`. Give a test firewall a different ID from production. Check existing pipeline matchers before enrolling a new collector. Broad matches can start collecting data as soon as it connects.
3. Create [access policies and tokens](https://grafana.com/docs/grafana-cloud/platform/security-and-account-management/security-and-access/authentication-and-permissions/access-policies/) scoped to this stack. Use a separate policy for each permission set.

| Plugin field | Permission | What Alloy does |
| --- | --- | --- |
| **Enrolment token** | `fleet-management:read` | Fetches configuration with `GCLOUD_FM_TOKEN`. |
| **Pipeline write token** | `metrics:write` for the example below. Include `logs:write` if your pipelines also send logs. | Makes `GCLOUD_RW_API_KEY` available to remote components, including Fleet self-monitoring pipelines that use it. |

Grafana's onboarding flow can issue a combined token with `set:alloy-data-write`. If you intend to use that token for both jobs, confirm its scopes and select **Use enrolment token for writes**. This overrides any separate write token. With sharing off and no write token, the plugin leaves `GCLOUD_RW_API_KEY` unset.

## Enrol the firewall

!!! warning "Fleet publishers can read data on the firewall"
    Remote pipelines can send any data the service account can read, including exported variables. Running as `root` extends that access to privileged files and devices. Keep unrelated credentials out of Fleet and shared variables.

1. Open **Services → Grafana Alloy → Settings**. Expand **Set up Grafana Cloud collection** and choose **Select Fleet and enter details**.
2. Paste the base URL into **Fleet HTTPS endpoint** and the Fleet instance ID into **Fleet account ID**. Enter the **Collector ID** and the two tokens. Leave sharing off for separate tokens.
3. In **Collector attributes**, enter `rollout=edge-demo` on its own line for this example. Use a value unique to your test collector. Attributes select pipelines. They become telemetry labels only when a pipeline uses them.
4. On **Service**, keep the `alloy` account and loopback listener. Select **Enable Alloy**. Leave **Stability level** at `generally-available` unless your pipelines require `public-preview` or `experimental`.
5. Open **Redacted preview**. Expect `logging`, `livedebugging` and `remotecfg`, plus any configured HTTP or tracing settings. Fleet owns every pipeline. Local metrics, logs, standalone components and their credentials stay inactive.
6. Select **Validate**. Under **Review Fleet access**, check the endpoint, certificate authority or system trust store, account, collector ID, operating system user and exported names. On a narrow screen, tab to the summary and use the arrow keys to scroll. Acknowledge access only if you trust everyone who can publish matching pipelines. Select **Validate** again.
7. Review any [stored state decision](operations.md#choose-what-happens-to-stored-data), then select **Save** and **Apply saved settings**. Check that the active revision matches the saved revision.

## Assign a test pipeline

In **Fleet Management → Inventory**, open your collector by ID and check its effective attributes. A remote attribute with the same name overrides the local value. If the collector is absent, check **Fleet and delivery details** and [troubleshoot the connection](troubleshooting.md) first.

Use an existing pipeline if you can identify its data at the destination. Otherwise, follow Grafana's [custom Alloy pipeline procedure](https://grafana.com/docs/grafana-cloud/send-data/fleet-management/set-up/configuration-pipelines/create-custom-alloy-pipeline/). This example sends only the scrape result once a minute.

1. Under **Remote configuration**, select **Create configuration pipeline → Custom configuration**. Choose a unique name.
2. Paste the following into the **Fleet** editor. Replace the two placeholders with the full Prometheus remote write URL and Prometheus instance ID from the stack. Keep the token reference as written.

```alloy
prometheus.exporter.self "edge_check" {}

prometheus.scrape "edge_check" {
  targets         = prometheus.exporter.self.edge_check.targets
  scrape_interval = "60s"
  forward_to      = [prometheus.relabel.edge_check.receiver]
}

prometheus.relabel "edge_check" {
  rule {
    source_labels = ["__name__"]
    regex         = "up"
    action        = "keep"
  }
  rule {
    target_label = "job"
    replacement  = "opnsense-fleet-check"
  }
  rule {
    target_label = "instance"
    replacement  = sys.env("GCLOUD_FM_COLLECTOR_ID")
  }
  forward_to = [prometheus.remote_write.edge_check.receiver]
}

prometheus.remote_write "edge_check" {
  endpoint {
    url = "<prometheus-remote-write-url>"
    basic_auth {
      username = "<prometheus-instance-id>"
      password = sys.env("GCLOUD_RW_API_KEY")
    }
  }
}
```

Select **Test configuration pipeline**, then **Next**. Match `rollout` to `edge-demo` or your chosen value. Include inactive collectors in the list and confirm only the intended firewall matches. Save the pipeline and turn on **Active**.

## Check delivery

Allow a Fleet poll and a scrape. In **Fleet and delivery details**, look for a recent successful fetch. A [cached configuration](troubleshooting.md#fleet-shows-failed-after-an-outage) can load during an outage. Confirm receipt independently in Grafana Explore with the stack's Prometheus data source.

```promql
up{job="opnsense-fleet-check", instance="edge-demo"}
```

Expect a fresh sample with value `1` for the ID you used. An empty result after several intervals calls for checking the matcher, write endpoint, Prometheus instance ID and token scope. Deactivate the test pipeline after verification to stop its ingestion.

To inspect samples on a supported component, turn on **Service → Live debugging** and apply the change. Use a [trusted connection to the Alloy listener](operations.md#inspect-live-telemetry). Samples can contain sensitive data. Turn the setting off and apply again when finished.
