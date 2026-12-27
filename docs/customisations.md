---
description: Add Alloy rules to generated OPNsense blocks, relabel scrape targets and samples, rewrite log lines and connect an extra local component.
kind: guide
reader: operator
---

# Customise Alloy blocks

Use **Advanced** to add Alloy syntax inside a generated block. In Local mode you can also define complete components and connect them to the plugin's writers.

## Choose the insertion point

1. Open **Services → Grafana Alloy → Settings**. Configure the source or destination first. The examples below use the [Local pipelines guide](local.md).
2. The selector under **Advanced** initially lists blocks from the saved settings. After changing the draft, choose **Customise metric blocks** or **Customise log blocks** beside the source, or **Advanced → Refresh available blocks** for the full list.
3. Select the block in **Add configuration to**, then choose **Add configuration**. Check the target printed above **Order**. The list shows numbered names such as **Log file 1 · process** for individual rows.
4. Paste one example into **Additional configuration**. Set a distinct integer **Order** for each addition to the same block. Lower numbers come first, after the fields and nested blocks the plugin generates.

| Choose | What goes inside |
| --- | --- |
| `base.logging`, `base.livedebugging`, `base.http` or `base.tracing` | Extra settings for a generated base block in either mode. Enable the relevant feature first. |
| `fleet.remotecfg` and its nested blocks | Fleet connection settings only. Publish pipelines in [Fleet Management](fleet.md). The plugin rejects `insecure_skip_verify` in Fleet additions. |
| `metrics.host`, `metrics.self` or a numbered scrape target, followed by `target_relabel`, `scrape` or `relabel` | Rules for target discovery, scrape options or rules for collected samples, respectively. |
| A numbered log file followed by `match`, `source` or `process` | File discovery options, file reader options or processing stages. |
| `metrics.remote_write`, `logs.writer` and their nested blocks | Writer or endpoint options shared by sources using that destination. |
| `local.additional` | Complete top-level components in Local mode. |

For a generated block, paste only the contents. Do not repeat its outer braces or set a generated field such as `forward_to` twice. Use the [settings fields](settings.md) to change values the plugin already supplies.

Use UTF-8 text without null bytes and LF or CRLF line endings. Keep double-quoted strings on one line. For a literal value that spans multiple lines, enclose it in backticks. The renderer preserves the indentation and line breaks you supply.

In `local.additional`, choose component labels without backslashes.

## Label a target before scraping

Select `metrics.self.target_relabel`. This rule adds a stable label to the self target. It runs before the scrape, so the scrape result also carries the label.

```alloy
rule {
  target_label = "source_role"
  replacement  = "collector"
}
```

For a separate exporter that serves metrics at `/internal/metrics`, select its **Scrape target 1 · scrape** block, adjusting the row number to match. Add the following attribute only to that target.

```alloy
metrics_path = "/internal/metrics"
```

## Filter samples after scraping

Select `metrics.self.relabel` to try the following rule on a test collector. It discards every self metric except `up` before remote write. Dashboards and alerts that need other self metrics will lose those samples. Remove the rule after testing.

```alloy
rule {
  source_labels = ["__name__"]
  regex         = "up"
  action        = "keep"
}
```

After applying both self rules, check for a recent scrape result in Prometheus.

```promql
up{source_role="collector", instance="edge-demo"}
```

## Rewrite part of a log line

Select **Log file 1 · process** for the synthetic file in the Local guide. Add a replacement stage to change a matching user identifier before Loki receives the line.

```alloy
stage.replace {
  expression = "(lab-user-[0-9]+)"
  replace    = "test-user"
}
```

After applying the addition, append the marker from the Local guide again. Check Loki for `actor=test-user`.

```logql
{job="opnsense_example"} |= "opnsense-alloy-check actor=test-user"
```

This pattern covers only the example format. Unmatched content passes through. Previously sent lines remain at the destination.

## Connect an extra component

Use `local.additional` when you need a complete component. For example, to scrape an authenticated HTTPS endpoint, enable the Local metrics writer and keep at least one guided metrics source. In **Advanced → Environment**, choose **Add variable**. Set **Variable name** to `APP_SCRAPE_PASSWORD`, **Export to** to `local` and **Value** to the application's scrape password.

Add this component to `local.additional`. Replace the example host and username with your own. Avoid scraping the same endpoint again through a guided target.

```alloy
prometheus.scrape "application" {
  targets         = [{ __address__ = "app.example.org:443" }]
  scheme          = "https"
  scrape_interval = "60s"
  basic_auth {
    username = "metrics"
    password = sys.env("APP_SCRAPE_PASSWORD")
  }
  forward_to = [prometheus.remote_write.opnsense_metrics.receiver]
}
```

The equivalent receiver for an enabled Local logs writer is `loki.write.opnsense_logs.receiver`. Use your own component labels. The plugin reserves `opnsense_host`, `opnsense_self`, `opnsense_metrics`, `opnsense_logs` and `opnsense_` followed by 32 lower-case hexadecimal digits.

## Check and change an addition

**Redacted preview** marks insertion points but omits custom bodies. Administrators can still read the full text in Settings and the API. Keep credentials in scoped variables and refer to them with `sys.env`.

Select **Enable Alloy** and **Validate** to check the assembled configuration. If validation points to a row, inspect that row's syntax and the enclosing block. Save and apply the change, then check the destination. [Troubleshoot validation errors](troubleshooting.md#settings-fail-validation) if the draft fails.

Switching modes or disabling a source retains its additions. Removing a source row also removes its linked additions after confirmation. Use **Undo removal** before saving or reloading to restore them. To move an addition, copy its body into a new row on the desired target and remove the old row.
