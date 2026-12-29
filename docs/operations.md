---
description: Apply an Alloy configuration in OPNsense, check delivery in Grafana Cloud and keep the right queue when you move storage or restore a backup.
kind: guide
reader: operator
---

# Operate Grafana Alloy on OPNsense

Use **Settings** to control the collector and **Status** to see which revision is running. After each change, check that your destinations received fresh data.

## First configuration

1. If you already run an unmanaged collector, [check the migration procedure](migration.md) first. On a fresh appliance, [install the plugin and runtime](distribution.md).
2. As a full administrator with write access, open **Services → Grafana Alloy → Settings**. Expand **Set up Grafana Cloud collection**.
3. Choose [Fleet Management](fleet.md) to manage pipelines remotely or [Local pipelines](local.md) to configure the sources and destinations here. Switching modes keeps the inactive settings.
4. On **Service**, review the [service account, stability level and listener](settings.md). Keep the dedicated `alloy` account and loopback address unless your pipelines require different access. Select **Enable Alloy**.
5. Review **Redacted preview**. This view omits managed credentials and custom bodies. Choose **Validate**. Follow any links to missing fields and review any Fleet access or [state decision](#choose-what-happens-to-stored-data).
6. Choose **Save**, then **Apply saved settings**. Wait for the operation to finish and [check the active revision and delivery](#monitor-alloy).

Use the arrow keys to move between tabs and Home or End to reach the first or last tab. When you remove a source, review the linked customisations. Use **Undo** immediately if you removed the wrong row.

The **Customise** buttons take you to the block selector. After a service action, look for the result beside the controls. If the action button becomes unavailable, keyboard focus moves to that result. You can keep editing while status updates arrive. The page announces changes to pending settings and missing fields without repeating an unchanged warning.

## Grant access

| Task | OPNsense access |
| --- | --- |
| View the status page, dashboard summary or [status API](api.md#service) | **Status: Grafana Alloy** allows read-only access to the status data. |
| Read settings, edit pipelines or control the service | **Services: Grafana Alloy** and full administrator access with configuration writes enabled. |
| Read **Services → Grafana Alloy → Log File** | The native OPNsense log viewer requires its own core permissions. The status privilege grants no log access. |

An administrator who changes Alloy can send data elsewhere. In Fleet mode, publishers can also read exported variables and access files available to the service account. Running as root extends that access to privileged firewall files and devices.

## Service controls

| Control | What changes |
| --- | --- |
| **Validate** | Checks the draft. For an enabled collector, Alloy also checks the rendered configuration as the selected account. A disabled draft can have incomplete destinations. |
| **Save** | Checks and writes settings to `config.xml`. The saved revision can take effect on the next normal boot, even if you leave it pending now. |
| **Apply saved settings** | Activates the saved revision. Effective changes can interrupt collection. An unchanged, ready collector can stay running. Unsaved edits stay in the form. |
| **Stop** | Stops the collector temporarily. To keep it off across boots, clear **Enable Alloy**, save and apply. |
| **Start** or **Restart** | Uses the active configuration. Apply a pending revision separately. |
| **Refresh status** | Checks the service and an outstanding operation without replacing the draft. |
| **Reload saved settings** | Fetches the current saved revision. Preserve any edits you need before discarding a draft. |

If you lose the response to an operation, refresh its status before starting another. See [troubleshooting](troubleshooting.md) for conflicts and interrupted changes.

## Monitor Alloy

Refreshing status checks the plugin directories. The plugin leaves correct permissions alone and can repair a changed group or mode. If a directory is writable by its group or by other users, fix the ownership and permissions before retrying.

Add **Grafana Alloy** to the OPNsense dashboard for a summary of the process, readiness, health, mode, Fleet, delivery and revision state. Open **Services → Grafana Alloy → Status** for the counters and recovery details.

Status refreshes every 30 seconds while the page is visible. Choose **Pause automatic refresh** to read the results at your own pace. A check already in progress can finish. **Refresh status** still works while paused. **Resume automatic refresh** checks immediately and restarts polling. These controls only affect the open page. Alloy continues collecting.

1. Compare **Saved revision** with **Active revision**. If they differ, check for a pending edit, rejection or recovery message before applying. If **Recovery** shows **Service changes in progress**, wait and refresh status before starting another change.
2. For an enabled collector, look for **Running**, **Ready** set to **Yes** and **Healthy** under **Component health**. These checks cover the managed process and its local endpoints.
3. In Fleet mode, check **Last successful fetch**, **Load failures** and **In sync with Fleet** together. Cached pipelines can keep running during an outage. [Check the Fleet indicators](troubleshooting.md#fleet-shows-failed-after-an-outage) if they disagree. Local mode shows **Not applicable**.
4. Compare delivery counters over time. Look for a growing backlog, new failed samples or dropped log entries. Counters combine writers and can reset at restart. **Sample send attempts** includes retries. A metrics-only collector can show **Unknown** for activity even when delivery succeeds.
5. At each destination, query a known metric or a new non-sensitive log line from this collector. Check its labels, tenant and timestamp against the change time. Check both signals if you send both.

## Inspect live telemetry

Enable **Service → Live debugging**, save and apply. Confirm **Live debugging** shows **Yes** on **Status**. This setting works in both modes.

Open the Alloy listener over a trusted connection. The default listener is on the firewall at `127.0.0.1:12345`. If you already have authorised SSH forwarding, you can keep Alloy on loopback. From your workstation, substitute your firewall address and account.

```sh
ssh -N -L 127.0.0.1:12346:127.0.0.1:12345 admin@firewall.example.invalid
```

With the default listener, open `http://127.0.0.1:12346/` on your workstation. For a protected listener, use its configured authentication and a hostname that matches the server certificate. The plugin does not proxy the stream.

Open a [supported component](https://grafana.com/docs/alloy/latest/troubleshoot/debug/#live-debugging-page) and select **Live debugging**. The stream can expose sensitive telemetry. Close the tunnel when finished, clear **Live debugging**, save and apply. Check that **Status** shows **No**.

## Choose what happens to stored data

Alloy keeps queued telemetry, file positions and the Fleet cache under the storage directory. Drain the old writers where possible before switching destinations. Starting empty leaves the old data offline and can change which log lines you read again.

- Changing mode, an active destination URL or username, or the Fleet collector ID requires fresh state once a queue exists. Choose **Start with empty state**.
- If a change to active environment variables or Local customisations could redirect data, the plugin may also offer **Keep state**. Choose it only after confirming that every destination stays the same.
- Rotating a managed token alone keeps the queue. Review changes inside remote pipelines in Fleet itself. The plugin cannot infer their destinations.

Choose an offered **State decision** and save within five minutes. The form warns in the final minute. After expiry, choose **Validate** and review the options again.

## Move storage or change account

Choose **Storage directory** before first use. For existing state, use **Move storage**. The move copies the stopped queue to a new location and keeps the original offline. Allow time for a collection gap.

The target needs room for the queue plus a reserve of **5% of its size or 16 MiB, whichever is larger**. The plugin measures the live queue before stopping Alloy. It checks again after the stop because new data may have arrived. A reserve cannot guarantee that a copy will fit on every filesystem.

1. Check that Alloy is enabled and has an active configuration. If the saved configuration disables Alloy, **Move storage** is unavailable. Enable Alloy, save the settings and apply them before moving storage. Resolve pending destination changes first. Review all saved changes because the move applies the saved configuration with a new storage path.
2. Choose a separate, empty directory or a new path under an existing parent. Neither storage path can contain the other. Keep the new root and its parent root-owned, without symbolic links or write access for group or others.
3. On **Service**, expand **Move storage**. Enter the **New absolute path** and select **Move storage**. The plugin checks the copy, assigns it to the saved service account and records a new revision.
4. Check the new path and revisions. A previously running collector should resume delivery. A stopped collector should stay stopped. If the move was interrupted, [recover it](troubleshooting.md#recover-an-interrupted-operation) before editing settings.

To change **Service account** in place, confirm that the new account can traverse the parent directories and read and write the whole state tree. Save and apply. Ownership stays unchanged, so files created by root can prevent a return to `alloy`. If the account needs its own copy, save the new account and use **Move storage** before applying it in place. Avoid changing ownership on a live queue.

## Restoring a stopped collector backup

An OPNsense configuration export contains credentials and settings. Queued data lives separately. To capture both, pause edits, confirm that saved and active revisions match, choose **Stop** and verify **Stopped**. Protect these three items from the same stopped snapshot.

- The OPNsense configuration export.
- The complete directory named by the state UUID under **Storage directory**. Find the UUID in the saved `OPNsense/Alloy/state` element of `config.xml`.
- The matching `/var/db/alloy-plugin/private/state-<uuid>.json` marker. It binds the queue to its absolute path and destination identity.

If you took the backup for later use, restart the intended collector after the snapshot. Keep only one writer active during a restore.

1. Stop the old writer. On a clean installation, install the compatible [package pair](distribution.md) and restore the OPNsense configuration. Keep Alloy stopped while you verify the service account, listener certificates, storage and destinations. In Fleet mode, check that the collector ID and current remote pipelines still belong to this queue.
2. Restore the UUID directory at its original absolute path with ownership and permissions intact. Check access as described under [Move storage](#move-storage-or-change-account).
3. Restore the matching marker as a regular file owned by root with mode `0600` in the `root:wheel` private directory with mode `0700`. Keep other private runtime files out of the restore.
4. Validate and explicitly apply the intended settings. Verify [readiness and new data](#monitor-alloy). Check for gaps or duplicate entries across the restored time window.

If an existing queue has no matching marker, Apply refuses it. Keep that queue offline until you can establish its origin and restore the original marker. Never fabricate a marker or merge queues. For a failed package upgrade, use the [package recovery procedure](upgrade.md#recover-an-interrupted-upgrade).
