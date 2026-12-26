# Operating Alloy on OPNsense

Use this procedure on an isolated, disposable OPNsense 26.7 amd64 guest. It changes settings, starts Alloy and exercises recovery. Keep the guest disconnected from production. Native qualification, public release and a live handover are separate decisions.

## Offline acceptance

1. Start from a cold clone with inherited identities removed, external interfaces disconnected and loopback available. Disable automatic start and backup of the clone on the host. Keep a clean snapshot. Check the installed release with `opnsense-version -a`, `freebsd-version -ku` and `php -v`. The target is FreeBSD 15.1 amd64 with PHP 8.5 and pcntl.
2. Stage the reviewed `alloy-runtime` and `os-alloy` packages and the two PHP files from `tests/lab` at the same commit. Record the commit, package versions and SHA-256 digests. Install both local packages together as root with `pkg add`, runtime first. Use a fresh guest without a legacy collector. Check `pkg info alloy-runtime os-alloy`, `service configd status`, `id alloy` and `service alloy status`. The last command should report stopped. Keep TCP port 12345 free on loopback. The guest needs writable space under `/var/db`.
3. As root, from the staged source directory, run the commands below in order. No external receiver, network access, compiler or additional PHP extension for decompression is needed.

```sh
php tests/lab/acceptance.php --disposable-guest
php tests/lab/lifecycle.php --disposable-guest
```

**Acceptance** requires the initial disabled model at revision `0`. It validates a synthetic Fleet bootstrap without saving or enrolling it, then saves a local model and checks that Save left the process stopped. It queues Apply through configd. One ephemeral loopback port serves a synthetic Prometheus target and receives both writes. The check decodes the Snappy-compressed protobuf messages and requires the expected credentials, a sample of `alloy_lab_value` equal to `17.25`, a matching file-log line and the same unique `lab_run` label on both. It compares the active file with the saved render, checks secret masking and rejects bad syntax and duplicate blocks. A repeated Apply must preserve the PID and generation.

**Lifecycle** needs the ready local collector left by acceptance. It saves a logging change and recreates the durable prepared, stopping, stopped, promoted and starting states. Each recovery must restore the old generation, start a new child, keep the saved edit pending and report the rejected revision. The final cases check another boot, a newer save and committed cleanup without a restart. This tests recovery from recorded states. It does not simulate a torn filesystem write or an actual power cut.

The receiver exits after the first command. The synthetic collector keeps running for the second command and can queue retries. Run both promptly, then stop Alloy with `service alloy stop` and discard the guest or revert its clean snapshot. Revert before repeating acceptance. Never point this fixture at another tenant. Record pass or failure and the stage reached. Do not publish the private store, payloads or raw logs. Qualify browser and API access, real reboot, package replacement, restore, uninstallation, Fleet outage and end-to-end cloud delivery separately.

## Authenticated API check

On the disposable guest after the lifecycle test, stop the collector. Run `php -d allow_url_fopen=1 tests/lab/api_secrets.php --disposable-guest`. Only this PHP CLI invocation enables the HTTP wrapper. The script uses temporary accounts and verifies HTTPS against the configured WebGUI certificate over loopback. It restores the synthetic settings under a new pending revision and removes the accounts. Only use this on an isolated guest with an HTTPS WebGUI and synthetic settings.

## Monitor Alloy

Open **Services → Grafana Alloy → Status** or add **Grafana Alloy** to the dashboard. The **Status: Grafana Alloy** privilege allows viewing the summary. Only grant settings and log access to trusted administrators. **Log File** opens the native log viewer for the Alloy facility.

In Fleet mode, check the last successful fetch time and recent changes in the failure count. A cached configuration can keep pipelines running during an outage. If Alloy omits either comparison gauge, synchronisation shows Unknown. Local mode shows Not applicable for Fleet. Watch pending samples and changes in failed samples and dropped log entries. Counters span all configured writers and can reset at restart. Check both receivers for current data.

For live debugging, enable it in Settings, save and Apply. Open the configured Alloy listener through a trusted connection and inspect the component. Keep the listener restricted. The plugin does not proxy live payloads. Turn debugging off when finished.

## First configuration

Open **Services → Grafana Alloy → Settings**. Expand **Set up Grafana Cloud collection** to return to the setup instructions. Choose Fleet for remotely managed pipelines or Local to define scrape targets, log files and destinations on the firewall. Switching modes keeps inactive fields for later. Confirm the operating system account, listener and remote access before saving.

Use the arrow keys to move between tabs, or Home and End for the first and last. Follow the missing-field links to finish required entries. When removing a row, review any linked customisations and use Undo before continuing if you removed it by mistake. Preview is keyboard scrollable. Validation moves focus to the relevant control when a field or fragment can be identified.

If a change needs a decision about stored data, review it within five minutes. The form warns in the final minute. After expiry, Validate again and make a new choice. A saved revision still needs Apply or a normal boot. A hidden settings tab pauses polling and checks pending work when visible again.

## Service controls

Use the plugin page or its service API as a full administrator. The general services widget shows status only. A status-only account can inspect the plugin summary. Keep settings access restricted to administrators you trust with all privileges of the service account. Root and Fleet publishers can expose privileged firewall data.

- **Validate** checks the complete enabled candidate as the selected account. Disabled drafts receive settings checks only. Follow the highlighted field or fragment location to correct a failure. Preview masks managed credentials and omits custom bodies. Treat editable fragments as private.
- **Save** writes settings to config.xml. A pending edit takes effect on Apply or a normal boot. A disabled model can contain incomplete destinations. Apply it to stop the collector and revoke the previous launchable configuration.
- **Apply** selects the saved revision. When all effective inputs match a ready generation it keeps the child running. A changed generation needs a stop and start. **Stop** is temporary. **Start** and **Restart** select the eligible active generation.
- **Change service account** and Apply to reuse the current queue if the new account can traverse the directories and read and write the entire tree. Alloy checks access again on restart and rollback. Existing ownership stays unchanged. Files created by root can prevent a later return to the dedicated account.
- **Move storage** if the proposed account lacks access or if you need to preserve the old account's queue separately. This copies stopped state to an empty, dedicated root and preserves the original for rollback. Check available space for both trees. Never change ownership of an existing live queue by hand.
- Before switching tenant or mode, drain the old destination where possible and confirm fresh state. A credential rotation under the same identity retains the queue. For an opaque edit only choose retain after checking that every destination is unchanged. Fleet publishers must manage changes inside their remote pipelines separately.

Each service POST carries the saved `expected_revision` and a unique lower-case UUID in `request_id`. Move storage also takes `target`. Poll `GET /api/alloy/service/status?request_id=<uuid>` after the 202 response. Retry with the same request body and ID after a disconnect. Keep a newer saved revision separate from the revision that finished applying. A running process, local readiness, component health, Fleet connectivity and actual delivery answer different questions. Verify arrival at the intended receiver.

A running supervisor without its expected child reports **restart-loop**. An Alloy child left behind by a lost supervisor reports **orphaned**. Stop checks the executable, generation, parent and start time before signalling a surviving child. Both the native shutdown command and the OPNsense stop hook request a graceful stop.

## Faults and recovery

| Observation | Action |
| --- | --- |
| Pending or conflict | Check the operation ID and reload the saved revision before resubmitting an edit. |
| Failed and restored | Confirm the old receiver still gets data. Correct the pending edit and explicitly Apply it. |
| Failed and stopped | Inspect readiness, service account access and the journal. A rejected revision stays pending. |
| Failed while stopping | Keep the old pointer and state intact. Inspect the supervisor and child. Never start another writer over this state. |
| Restore required | Inspect the restored model, identity, certificates and state path. Validate and Apply the intended settings before starting manually. |
| Rollback required | Leave the service stopped and use the retained package recovery tool after pkg exits. |

Inspect the sanitised status first. Native syslog uses the `alloy` program tag and the firewall's local log retention and size settings. Set finite limits on the guest. Logs can contain third-party messages. Restrict access to config.xml, its backups and `/var/db/alloy-plugin/private`. The service reads a generation beneath `/var/db/alloy-plugin/runtime`. The [stopped collector backup](#restoring-a-stopped-collector-backup) includes the separate queue, log positions and Fleet cache.

When a service transaction was interrupted, resolve the reported cause first. Refresh status, then select **Recover** to restore the prior generation or finish an already committed operation. Refresh again and compare the active and saved revisions. If confirmation is lost, check the original operation before starting another. Leave a failed recovery journal in place for retry. On the isolated guest run `/usr/local/opnsense/scripts/OPNsense/Alloy/control.php recover` to reconcile an uncommitted journal. A restored prior process reports `failed-restored` and a non-zero exit because the proposed operation failed. Verify the active revision, readiness and destination. Do not remove lock files, receipts, journals or ownership markers to force a launch.

An interrupted Move storage operation blocks further edits until recovery. Recovery recognises the exact journalled revision and settings, including an interruption between saving config.xml and recording its receipt. It restores the previous state path and leaves a previously stopped collector stopped. A different revision or changed settings require separate restore reconciliation. Keep the copied tree offline and choose a fresh empty target for another attempt.

## Reboot and configuration restore

Reboot the disconnected acceptance guest after saving the fixture. Confirm the Alloy account and group still resolve, the service is ready and the active revision matches the saved revision. OPNsense synchronises local accounts at boot. A service ID in its managed range can disappear. Run `just lab-restore` on that guest alone. The test changes the synthetic log level and token, restores only the old Alloy model, checks for a stale generation, then exercises boot reconciliation and verifies state continuity. It does not import a whole appliance backup.

After recovery from an interrupted first allocation, explicitly Apply the saved revision again. The pending state marker lets Apply finish publishing the same empty directory. If the directory has changed, contains files or conflicts with another path, Apply refuses it. Preserve both paths for inspection. A crash before the marker was written can leave an empty hidden `.alloy-new-*` directory. The next Apply ignores it.

### Restoring a stopped collector backup

Confirm Alloy is stopped and pause settings changes before taking a backup. Keep the OPNsense configuration export, the complete UUID directory beneath the configured storage root and its matching `/var/db/alloy-plugin/private/state-<uuid>.json` from the same stopped snapshot. Keep this backup private. The UUID comes from the saved Alloy model. The marker binds that queue to its absolute path and destination identity. The configuration export carries the settings but contains no queued telemetry.

1. With the old collector stopped, reinstall the verified compatible package pair and restore the OPNsense configuration. Keep Alloy stopped while checking the restored storage path, service account, certificates and destinations. For Fleet, confirm the endpoint, account, collector ID and current pipelines still belong to that queue.
2. Restore the saved UUID directory at the original absolute path. Preserve ownership and permissions, and check that the selected service account can traverse the parent directories and read and write the queue. Keep the storage root and its parent root-owned and unwritable by group or others. Restore the matching marker as a regular root-owned file with mode `0600` under the `root:wheel` private directory with mode `0700`.
3. Validate and explicitly **Apply** the restored revision after a clean reinstall. Check that the service is ready and healthy, that the active revision matches the saved revision and that fresh data reaches the expected receivers.

Apply refuses an existing queue when its matching marker is missing. Keep the queue offline if its provenance or matching marker is uncertain. Never fabricate a marker, combine queue contents or restore other private files wholesale. The plugin regenerates the active configuration on Apply.

## Package replacement rehearsal

The plugin automatically retains the current pair after installation and replacement. Wait for retention to finish before upgrading. For older versions or a manual repair, keep trusted archives of both **currently installed** versions, named `<package>-<version>.pkg`, including the package revision. Verify their provenance independently. With no package transaction active, run the installed recovery helper against their directory.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php retain /root/verified-packages
```

Check free space for the old pair, replacement pair and a stopped-state snapshot. Upgrade the compatible pair together. The pre-hook pins the active inputs and prior running state, stops Alloy and snapshots the model and mutable state. The deferred worker checks the installed pair after pkg exits. Confirm the previously active revision remains selected, pending edits are still pending and a previously stopped process remains stopped. Check both receivers when it was running.

For rollback, wait for pkg to exit. Read the operation ID privately from `/var/db/alloy-plugin/private/maintenance.json`. Check it against the corresponding recovery directory. Use that directory's independently retained helper with the same ID.

```sh
printf 'Verified maintenance ID: '
read -r operation
php "/var/db/alloy-plugin/private/recovery/$operation/recover.php" restore "$operation"
```

Enter the verified 32-character hexadecimal ID at the prompt. Preserve intervening edits and queues for reconciliation. Restoring the older stopped-state copy can replay samples or lose later writes. Measure both effects. Uninstalling the plugin stops the service and retains the model and state. A legacy handover uses its own staged migration journal and recovery procedure.
