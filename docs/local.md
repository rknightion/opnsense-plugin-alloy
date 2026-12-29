---
description: Configure Prometheus metrics and Loki file logs in OPNsense, then verify your firewall's samples and a synthetic log line in Grafana Explore.
kind: guide
reader: operator
---

# Collect metrics and logs locally

Use Local mode to build pipelines in OPNsense and send data directly to Prometheus and Loki. You can run either pipeline on its own or enable both.

## Choose the destinations

Open **Services → Grafana Alloy → Settings** as a full administrator. Under **Set up Grafana Cloud collection**, choose **Select Local and choose pipelines**. Switching from [Fleet](fleet.md) retains its settings but stops fetching remote pipelines once you apply the change.

In the Grafana Cloud Portal, open your stack and check **Details** for each service you use. Copy the complete write URL and the corresponding instance ID. Create a separate [stack access token](https://grafana.com/docs/grafana-cloud/platform/security-and-account-management/security-and-access/authentication-and-permissions/access-policies/create-access-policies/) for each destination.

| Under **Local pipelines** | URL field | Username field | Token field |
| --- | --- | --- | --- |
| **Metrics** | **Prometheus remote write URL**, ending in `/api/prom/push` for Grafana Cloud | **Metrics username** takes the Prometheus instance ID | **Metrics write token** with `metrics:write` |
| **Logs** | **Loki push URL**, ending in `/loki/api/v1/push` | **Logs username** takes the Loki instance ID | **Logs write token** with `logs:write` |

For your own receivers, enter their write URLs. If a receiver requires Basic Auth, enter both the username and write token. Otherwise leave both empty. To remove Basic Auth from an existing destination, empty the username and select **Clear stored value** beside the token. Leaving the token field blank on its own keeps the stored token. Use HTTPS outside an isolated test. Plain HTTP exposes telemetry and any credentials.

## Collect Alloy metrics

1. Select **Enable metrics** and enter the metrics destination URL. If it requires Basic Auth, enter both metrics credentials.
2. Select **Alloy self metrics**. Keep **Scrape interval** at `60s`. A shorter interval sends more samples and can increase your bill.
3. In the metrics **External labels** field, enter these two lines. Replace the example identity with a stable value unique to this firewall.

```text
site=demo
instance=edge-demo
```

The plugin applies `instance` to the host and self targets before scraping. It keeps the identity of each extra scrape target separate. The other external labels apply at the remote writer.

To collect firewall metrics, also select **Unix host exporter**. Start with **Unix collectors** empty for the exporter's defaults. Choosing collectors explicitly replaces the default selection. Check which collectors work on your FreeBSD host before narrowing the list.

For an existing Prometheus exporter, select **Add scrape target**. Enter a reachable **Scrape address (host:port)** such as `127.0.0.1:9100` and check its own **Scrape interval**. Add `job=edge_exporter` under **Labels**. Use this only when an exporter is listening there. You can [customise its scrape path](customisations.md) if it serves metrics elsewhere.

## Collect a test log

Start with one file containing only synthetic data. A broad glob can send historical lines and private firewall events to the destination.

In a POSIX shell on a test firewall, create a file that the `alloy` account can read. Keep the shell open for the next steps.

```sh
sample=$(mktemp /tmp/alloy-example.XXXXXX) && chmod 0644 "$sample" && printf '%s\n' "$sample"
```

1. Select **Enable logs** and enter the logs destination URL. If it requires Basic Auth, enter both logs credentials.
2. Enter `site=demo` in the logs **External labels** field.
3. Select **Add log file**. Paste the printed path into **Absolute file path or glob**.
4. Enter `job=opnsense_example` under the file's **Labels**. Keep labels stable. Unique request IDs or timestamps create many separate streams and increase ingestion costs.

Validation checks each pattern as the selected service account. If it focuses a log file row, check whether the pattern matches any files and whether that account can read every match. Narrow a broad glob if it includes directories or restricted files.

## Apply and check receipt

On **Service**, select **Enable Alloy**. Select **Validate**, review any [stored state decision](operations.md#choose-what-happens-to-stored-data), then choose **Save** and **Apply saved settings**. Check that the active revision matches the saved revision and that Alloy is ready.

For self metrics, wait for a scrape and query the Prometheus data source in Grafana Explore. Use the labels you entered.

```promql
up{site="demo", instance="edge-demo"}
```

Expect a recent value of `1` for each successful scrape. If you also enabled the host exporter, inspect the `job` label to distinguish the sources.

For logs, append a marker in the same shell after Alloy is ready.

```sh
printf '%s\n' 'opnsense-alloy-check actor=lab-user-42' >> "$sample"
```

Select the Loki data source in Explore and look for the new line.

```logql
{site="demo", job="opnsense_example"} |= "opnsense-alloy-check"
```

If data is missing, [check the source and writer](troubleshooting.md#no-new-metrics-or-logs). A ready process alone cannot confirm delivery.

## Replace the test file

Use [block customisations](customisations.md) to try a rewrite against the test file before collecting real events. Then remove the test row. Add a file the service account can read, or disable logs if you have no other files. Save and apply the change before deleting the temporary file in the same shell.

```sh
rm -- "$sample"
```
