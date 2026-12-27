---
description: Diagnose missing telemetry, Fleet load failures and rejected OPNsense settings, then recover an interrupted Alloy service or storage change.
kind: guide
reader: operator
---

# Troubleshoot Grafana Alloy on OPNsense

Open **Services → Grafana Alloy → Status** and choose **Refresh status**. Compare the active revision, process, readiness and component health before changing settings or restarting the collector.

## No new metrics or logs

1. Check the time range and tenant at the receiver. Look for one known metric and a fresh, non-sensitive log line with identifying labels from this firewall. Compare the last successful timestamps for each signal.
2. On [Status](operations.md#monitor-alloy), check the **Mode** and **Active revision**. For **Saved changes pending**, inspect the saved settings and the most recent operation. **Restart** uses the active revision. Choose **Apply saved settings** if the pending settings are correct.
3. In [Local mode](local.md), check that each intended source and destination is enabled. Check reachability from the firewall and file access as the selected account. In [Fleet mode](fleet.md), confirm the collector ID and matching remote pipelines. Local writers stay inactive.
4. Compare **Samples pending**, **Samples failed** and **Log entries dropped** across two or more refreshes. A growing backlog suggests the writer cannot keep up. Look for connection errors, rejected credentials or rate limits in **Services → Grafana Alloy → Log File**. Check the configured write URL, instance ID and token scope for the affected writer.
5. If only one stream is missing, [inspect a supported component](operations.md#inspect-live-telemetry) to see where data stops. Turn live debugging off after the check.

**Loss reported** can persist after an incident because the counters are cumulative. Compare the increase since your previous check. A restart can reset the counters and erase useful evidence.

### Activity or counters show Unknown

A metrics send attempt may be a retry. The plugin reports activity for observed log sends and cannot infer successful sample delivery from attempts alone. Check fresh samples at the receiver.

An absent metric also shows **Unknown**. If all counters disappear at once, check the listener and probes. The plugin reads a complete, plain-text `/metrics` response from the managed collector. It discards truncated, encoded or oversized responses. The limits are 2097152 bytes and 32768 newline characters. Unknown values cannot establish zero loss.

## Fleet shows Failed after an outage

A cached pipeline can keep running while the firewall cannot reach Fleet. Compare **Last reported load**, **Last successful fetch**, **Load failures** and **In sync with Fleet** over several polling intervals.

- If failures continue to rise, check the Fleet endpoint, connectivity, certificate trust and enrolment credentials. Check the last delivery time separately.
- If fetches resume and the load still shows **Failed**, inspect the component logs before changing anything. After HTTP 503, Alloy 1.23.0 can receive an identical configuration over HTTP 200. It updates the fetch timestamp and skips the reload. The load indicator can stay failed until a changed configuration loads successfully. If Fleet instead signals that the configuration is unmodified, Alloy can restore the indicator when the hashes match. See [Alloy's fetch and load checks](https://github.com/grafana/alloy/blob/79c9f9a8a312938a5652662fea82b92b7e69f752/internal/service/remotecfg/config_manager.go#L248-L303).
- If **In sync with Fleet** shows **No**, check the most recent remote change and any parse or component errors. Correct the affected pipeline in Fleet. A successful fetch happens before Alloy checks the content.
- If synchronisation shows **Unknown**, the plugin could not compare a unique pair of active and received configuration hashes. Verify the collector and its expected pipelines in Fleet.

Check for current data at every receiver before declaring recovery. Avoid changing a working pipeline solely to clear the load indicator.

## Settings fail validation

| Symptom | What to check |
| --- | --- |
| The form focuses a field or fragment | Correct that entry first. For a [customisation](customisations.md), check its target block, braces, order and any deleted source. Then validate again. |
| A certificate error does not identify a field | Check that the selected certificates and authorities still exist and contain valid certificates. Check that selected certificates have their matching private keys. Validate again. |
| Alloy skipped validation | The draft is disabled. Enable it and choose **Validate** to check the rendered configuration before saving. |
| No files matched | Check the highlighted row for a typo or a file that has yet to be created. Check the pattern again after log rotation. |
| A source is unreadable | Check the highlighted row. The service account needs access to every parent directory and read access to every matching file. Narrow a glob that includes directories or restricted files. |
| Fleet access needs confirmation | Review the proposed endpoint, identity, service account and exposed variables in [Fleet settings](fleet.md). A change can invalidate earlier trust. |
| The state decision expired | Validate again. Review the [new queue options](operations.md#choose-what-happens-to-stored-data) before saving. |
| Settings changed elsewhere | Preserve your intended edits privately, reload saved settings and review the differences. Reapply only the edits you still need. |

## The collector is stopped or unhealthy

Check **Enable Alloy**, the selected revision and the service log. If you have shell access, these commands check the installed packages and local services without changing them.

```sh
pkg info alloy-runtime os-alloy
service configd status
service alloy status
```

| Observation | Likely cause and next step |
| --- | --- |
| **Status unavailable** | Check your [status privilege](operations.md#grant-access) and the OPNsense connection. If service requests also fail, check `configd`. |
| **Stopped** after saving | Saving alone leaves a stopped process stopped. Apply the intended enabled revision. Use **Start** to resume a temporarily stopped active configuration. |
| **Running**, **Ready** shows **No** | Check for a listener conflict, startup errors or a failed authenticated probe. Verify the configured address, port and [listener certificates](settings.md#logging-and-http-server). For mutual TLS the probe needs its own client identity. |
| **Ready** shows **Yes**, health is **Unhealthy** | Inspect individual components and the Alloy log. A failed health probe can also produce this result. |
| **Restart loop** | The supervisor is running without the expected child. Check the log for repeated startup errors and verify access to the storage tree. |
| **Orphaned** | The managed child survived its supervisor. Use **Stop** and verify that it exits before starting another collector. The plugin checks the process identity before signalling it. |

## Service operation failed

Read the failed step and the outcome together. For example, **Copying storage** followed by **The previous configuration was restored** means the original queue is in use again. Look for the same operation, result, phase and reason under the `alloy` tag in the local log. These entries omit paths, configuration and raw validator output.

- For a failed **Capacity check**, check the target mount and [space reserve](operations.md#move-storage-or-change-account). A refusal before shutdown leaves collection running. The second check can fail after shutdown if space changed.
- For a failed **Copying storage** step, verify the original queue, keep the partial copy offline and use a fresh empty target. Never merge the two trees.

If rollback itself fails, the original job keeps the first failure. Check the outcome and the recovery warning before taking further action. A later recovery can update the outcome while retaining the original cause.

If a request times out, use **Refresh status** to check the original operation. With the [service API](api.md#service), query the original request ID. Avoid submitting another change while the first one may still be running.

| Result or message | Next step |
| --- | --- |
| `conflict` | Check the returned reason, current revision and maintenance state. Wait for an active job to finish before trying again. |
| `failed-restored` | The previous configuration resumed. Verify its delivery. Correct the rejected revision and explicitly apply the intended settings. |
| `failed-stopped` | Collection is stopped. Check readiness, storage permissions and any recovery message before starting again. |
| `failed-stopping` | The plugin could not establish a safe stop. Inspect the supervisor and child. Keep the current queue and service records intact. Never launch a second writer. |
| `failed` | Check the active revision, process and log before retrying. A failure can happen before the old collector stops. |
| **Restore detected** | Check the restored model, credentials, certificates, account, storage path and destination identity. Validate and apply the intended settings. For restored data, use the [stopped backup procedure](operations.md#restoring-a-stopped-collector-backup). |
| **Offline package restore required** | Wait for the package manager to exit, then use [package recovery](upgrade.md#recover-an-interrupted-upgrade). |

## Recover an interrupted operation

A service journal records how far Apply or Move storage progressed. A phase can also indicate a running operation. If the service reports work in progress, wait and refresh. For an interrupted legacy handover, use the [staged migration tool](migration.md#interruption-and-rollback).

1. Resolve the reported cause, such as an unavailable mount. Leave the journal, receipts, locks and ownership markers in place.
2. When **Status** shows **Interrupted operation needs attention**, open **Settings** and refresh. Choose **Recover interrupted operation** when offered. This can interrupt collection. It finishes committed cleanup or rolls back an incomplete change.
3. Check the saved and active revisions again. A successful recovery can leave the proposed revision rejected. Verify the process and [delivery](operations.md#monitor-alloy) before applying corrected settings.

An interrupted storage move blocks further edits. Recovery requires the recorded settings and restores the previous path for an incomplete move. A previously stopped collector stays stopped. Keep the copied tree offline and choose a fresh, empty target for another attempt. If the saved revision changed unexpectedly, reconcile the restored configuration before retrying.

After an interrupted first allocation, recover and explicitly apply the intended revision again. The plugin can finish the recorded allocation only if the directory still matches and is empty. Preserve both paths for inspection if they conflict.

## Collect diagnostics safely

Record the package versions, operation time and result, revision IDs, process state, counter changes and the last confirmed receipt time. The native viewer uses the `alloy` program tag and the firewall's log retention settings. Restrict access and set finite retention.

Logs and live telemetry can contain private data. Share only the relevant redacted error. Keep `config.xml`, its backups, custom text, raw telemetry and the contents of `/var/db/alloy-plugin` private.

## Report a plugin problem

Use the [Alloy plugin issue form](https://github.com/rknightion/opnsense-plugin-alloy/issues/new?template=bug_report.yml).
Include the steps, expected behaviour, actual result and whether you used Fleet or Local mode.
For an upgrade, give the last working version and the installation method.
These read-only commands show the firmware and both package versions.

```sh
opnsense-version
pkg query '%n %v' os-alloy alloy-runtime
```

Keep revision suffixes in the report. If installation failed, say which package is missing.
For a security concern, follow the [private reporting instructions](https://github.com/rknightion/opnsense-plugin-alloy/security/policy).
