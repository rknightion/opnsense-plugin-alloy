---
description: Read Alloy status, validate settings, save a revision and track asynchronous service operations through the OPNsense API without exposing credentials.
kind: reference
reader: integrator
---

# Alloy settings and service API

Use the OPNsense API on the firewall's verified HTTPS endpoint. The Alloy listener serves a separate interface for inspecting components.

## Authentication

Use a normal OPNsense session or HTTP Basic authentication. For Basic authentication, use an OPNsense API key as the username and its secret as the password. Give monitoring clients [status access](operations.md#grant-access). Reading settings or posting changes requires a full administrator with configuration write access.

For these examples, replace the firewall hostname and use a private curl netrc file with mode `0600`. Its machine name must match the hostname. Set `login` to the key and `password` to the secret. If you use a private certificate authority, supply its public certificate with `--cacert`. Keep request bodies and settings responses out of logs.

```sh
curl --fail --silent --show-error --netrc-file "$HOME/.opnsense.netrc" \
  https://firewall.example.invalid/api/alloy/service/status
```

Send JSON objects with `Content-Type: application/json` on POST. Use JSON booleans and numbers for the corresponding [settings](settings.md).

## Settings

| Method and path | Result |
| --- | --- |
| `GET /api/alloy/settings/get` | Returns the saved model, its revision and the block list for that revision. |
| `POST /api/alloy/settings/blocks` | Lists available blocks and exported variable names for the draft. |
| `POST /api/alloy/settings/preview` | Returns a preview without managed credentials or custom bodies. |
| `POST /api/alloy/settings/validate` | Checks the draft and returns `validated` plus any required state decision. |
| `POST /api/alloy/settings/set` | Saves a revision or requests a state decision. Activation is separate. |

The GET response contains `version` (currently `1`), `revision`, `alloy`, `is_set`, `flags`, `certificates`, `authorities`, `trusted`, `blocks` and `exposed`. Treat `revision` as an opaque string. A fresh installation has revision `"0"`. The `alloy` object contains saved values, including inactive sections and editable custom text.

`blocks` is an array of target names for the saved settings. Use these names to populate the block selector on load. After editing, request `settings/blocks` with the current draft to refresh that list.

Certificate validation can identify the server certificate (`general.cert_ref`), client authority (`general.ca_ref`) or readiness certificate (`general.probe_cert_ref`) in the error's `field`. A generic `certificate` error means a reference was not found, a certificate could not be parsed, or a private key was missing or did not match. It does not identify a field. Check the selected certificates and authorities.

Use certificate and authority reference IDs from this response for [listener settings](settings.md#logging-and-http-server). A client authority in `general.ca_ref` requires both `general.cert_ref` and a separate `general.probe_cert_ref`. The plugin pins the server certificate for probes and keeps the probe key in its root-only private directory. Running Alloy as root also gives the collector access to that directory.

### Validate a draft

Each settings POST needs the last read `expected_revision` and an `alloy` patch. This example needs an administrator's API credentials. It checks a disabled draft on a fresh installation and leaves settings and service state unchanged.

```sh
curl --fail --silent --show-error --netrc-file "$HOME/.opnsense.netrc" \
  --header 'Content-Type: application/json' \
  --data '{"expected_revision":"0","alloy":{"general":{"enabled":false,"stability":"public-preview","live_debugging":true}}}' \
  https://firewall.example.invalid/api/alloy/settings/validate
```

Expect `result: "ok"` and `validated: false`. A disabled draft passes settings checks only. On an enabled draft, Validate and Set also run the packaged Alloy validator. A successful Validate then returns `validated: true`. Blocks and Preview accept incomplete drafts. Both return `blocks`, `preview`, `exposed` and the unchanged revision.

### Patch fields and secrets

- Omit a setting to retain it. Replace lists, label maps and attribute maps as a whole.
- Key rows in `environment`, `arguments`, `metrics.targets`, `logs.files` and `customisations` by lower-case UUID. Use a new UUID for a new row. Send a partial object to update a row or `null` to remove it. Delete [dependent customisations](customisations.md) in the same patch. Disabling a source keeps them.
- Managed passwords, tokens and environment values read back as empty strings. Check the corresponding path in `is_set`. A blank string retains the stored value. Send a non-empty string to replace it.
- To remove a secret, include its exact path in the top-level `clear` array, for example `"clear": ["fleet.write_token"]`. An environment value uses `environment.<uuid>.value`. Never replace and clear the same value in one request.
- Protect `config.xml` and its backups. They hold the stored credentials. Keep credentials out of custom text, which settings readers can see.

### Confirm Fleet access

Use Blocks to check `exposed` against the proposed model. Review the Fleet endpoint, username, collector ID, authority, service account and exported names. `trusted` on GET applies to the saved configuration. An enabled [Fleet configuration](fleet.md) needs a matching trust decision. Only after reviewing the publishers' access, send `"acknowledge_fleet": true` at the top level on Validate and Set for that edit.

### Save a revision

1. POST the reviewed patch to Set with `"plan_if_required": true`. Omit `state_plan` and `state_action`. A successful save returns `result: "saved"` and the new `revision`.
2. If the response is HTTP 200 with `result: "state_required"`, nothing was saved. The response includes the old revision, `validated`, `state_plan` and `state_actions`. Review [what happens to stored data](operations.md#choose-what-happens-to-stored-data).
3. Submit the identical edit to Set within five minutes. Remove `plan_if_required` and supply the returned `state_plan` and one offered `state_action`. Use `fresh` for an empty queue. Choose `retain` only if offered and every destination is unchanged.
4. After `result: "saved"`, use the new revision to [apply the settings](#service). An ordinary boot can also activate a saved edit.

Validate can also supply a plan for Set. Plans are single-use and tied to the exact edit and saved state. After expiry or a conflict, read the current model and validate again.

Only Set accepts `plan_if_required`. Use a JSON Boolean. If you send either `state_plan` or `state_action`, omit `plan_if_required` entirely. Even `false` counts as supplying it.

## Service

`GET /api/alloy/service/status` returns a snapshot. Add `?request_id=<uuid>` to retrieve a specific job in `operation`. The [dashboard and status page](operations.md#monitor-alloy) read this endpoint.

Readiness, health and metrics share one local connection and a one-second network budget. Process and socket checks add time to the request. A slow or incomplete metrics response leaves counters unknown. Completed readiness and health results still count unless the process or socket owner changed during the check.

| Field | Meaning |
| --- | --- |
| `saved_revision`, `active_revision`, `rejected_revision` | Saved settings, selected revision and any rejected revision. Selection alone does not imply a running process. |
| `process` | `running`, `stopped`, `restart-loop` or `orphaned`. |
| `ready`, `health` | Boolean readiness and `healthy`, `unhealthy` or `unknown` from local probes. |
| `mode`, `live_debugging` | Selected configuration mode and debugging flag. Both can be `null` without an active collector configuration. |
| `fleet` | `loaded`, `failed`, `unknown` or `not-applicable` in Local mode. |
| `last_load`, `load_failures` | Last successful **fetch** in Unix seconds and cumulative failures. [Fetch and load can disagree](troubleshooting.md#fleet-shows-failed-after-an-outage). |
| `in_sync` | Whether unambiguous active and received configuration hashes match. |
| `metrics_pending`, `metrics_failed`, `metrics_sent` | Pending samples, cumulative failed samples and sample send attempts including retries. |
| `logs_sent`, `logs_dropped` | Cumulative log entries sent and dropped. |
| `delivery` | `loss-reported` for positive failures or drops, otherwise `activity` for positive log sends or `unknown`. |
| `restore_required`, `maintenance` | Configuration restore indicator and any package maintenance phase. |
| `recovery`, `recoverable` | Journal phase and whether you can request recovery. A phase can belong to work still in progress. |
| `operation` | Requested job's `id`, `result` and optional failure codes in `phase` and `reason`. Returns `null` without a matching job. |

Missing numbers and unknown synchronisation are `null`. Writer counters aggregate all destinations and can reset at restart. Status excludes raw series, labels, hashes and credentials. Check actual receipt at the destination.

### Submit a service job

Start, stop and restart use the controller paths below. The plugin registers three internal configd actions, `validate`, `enqueue` and `status`. Use the HTTP API for service operations.

POST to one path below. Supply the current saved `expected_revision` and a fresh lower-case UUID as `request_id`. Only Move storage accepts a `target`.

| Path | Action |
| --- | --- |
| `/api/alloy/service/apply` | Activate saved settings, including a saved disable. |
| `/api/alloy/service/start` | Start the eligible active configuration. |
| `/api/alloy/service/restart` | Stop and start the eligible active configuration. |
| `/api/alloy/service/stop` | Stop temporarily. |
| `/api/alloy/service/moveStorage` | [Move the saved state](operations.md#move-storage-or-change-account) to the absolute path in `target`. This changes the saved revision. |
| `/api/alloy/service/recover` | [Recover an interrupted operation](troubleshooting.md#recover-an-interrupted-operation) when `recoverable` is true. |

Replace both IDs in this example before posting to Apply.

```json
{
  "expected_revision": "146e2471-a0f4-4259-aa15-553c88bb5714",
  "request_id": "8ceaad3a-6400-492a-9a3e-19d725b038c0"
}
```

HTTP 202 returns `operation_id` equal to `request_id` and a `result`. While the result is `pending`, poll status with the same ID. A job can finish with `succeeded`, `conflict`, `failed`, `failed-restored`, `failed-stopped` or `failed-stopping`. Inspect `reason` and [check the outcome](troubleshooting.md#service-operation-failed) before another change. A successful recovery job leaves the original operation's outcome separate.

Use `operation.phase` to locate a failure and `result` to determine what happened to collection. For example, `checking_space` can report `insufficient_space` or `space_unavailable`. A job with `copying` and `copy_failed` can still end in `failed-restored`. These fields can be absent or null for older jobs, pending operations and successes. Check `recovery` separately for a live journal.

If the response is lost, look up the original ID first. Retry promptly with the same action, ID and arguments. Only an unclaimed job can be resubmitted. A claimed job returns its existing result. Changing the action or arguments under a retained ID causes a conflict. Job records older than 86400 seconds can expire on a later submission. Reconcile the current state before acting on an old request.

## Handle errors

| HTTP status | Client action |
| --- | --- |
| 403 | Check access, including configuration write permission for settings reads. |
| 405 | Use the method listed for the endpoint. |
| 409 | Check for a stale revision, state conflict, maintenance or a busy worker. Reload and reconcile changes. |
| 422 | Correct the request. A settings body can contain at most 2097152 bytes. |
| 503 | Check the OPNsense backend and `configd`. Read back any uncertain write before retrying. |

Settings failures use `message`. A validation error can also include `field` and a one-based `line` and UTF-8 byte `column` within the submitted fragment. Service request errors use `error`. A worker conflict after acceptance appears in the job result.

For enabled Local logs, `unmatched_source` means a pattern matched no files. `unreadable_source` means the service account could not inspect the pattern or read every match as a regular file. Both identify the first failing row as `logs.files.<uuid>.path` in `field`. Use the UUID in your submitted draft, even if the page order has changed.
