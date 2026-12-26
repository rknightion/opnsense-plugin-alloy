# Alloy settings API

Use the normal OPNsense session or API authentication over verified HTTPS. Only a full administrator with configuration write access may read or change settings. A separate ACL grants read-only service status. A user allowed to change Alloy can direct telemetry and run code within the privileges of the selected collector account.

## Settings

Read `GET /api/alloy/settings/get` before editing. It returns API version 1, an opaque revision, the typed `alloy` model, `is_set` indicators keyed by secret path, the supported flags, certificate and authority choices, a Fleet trust indicator and the names of exported variables. An empty installation has revision `"0"`. The [configuration catalogue](design.md#3-model-renderer-and-settings-contract) defines the fields.

Post JSON to `/api/alloy/settings/blocks`, `preview`, `validate` or `set` using the same envelope. For example, this disabled draft changes the stability level and enables live debugging.

```json
{
  "expected_revision": "0",
  "alloy": {"general": {"enabled": false, "stability": "public-preview", "live_debugging": true}}
}
```

Validate returns `validated=true` when Alloy checked the enabled draft. Disabled drafts return `validated=false` after the settings checks. On HTTP 422 the stable `message` may include a separate `field` that identifies the form control, row or block. Fragment positions use a one-based `line` and UTF-8 byte `column` within the submitted row. The response omits diagnostic text and submitted values.

For an ordinary save, POST `set` with `plan_if_required: true`. Supply neither `state_plan` nor `state_action` on this first call. With a required decision, HTTP 200 returns `result=state_required`, the unchanged revision, `validated`, `state_plan` and `state_actions`. No settings were written. Review the choices, then submit the same edit with the returned plan and chosen action, omitting `plan_if_required`. After expiry, validate the edit again. Existing callers can continue to Validate before Set.

Only Set writes settings. It returns `result=saved` and the new revision. Apply that revision separately. Validate and Set run the packaged validator for enabled drafts. Preview and Blocks also accept incomplete drafts. Preview omits custom bodies. The settings response includes custom text so the administrator can edit it. Keep credentials out of custom text.

Omitted settings retain their value. Labels, lists and attributes replace the whole map or list. Rows in environment, arguments, targets, files and customisations use lower-case UUID keys. Send a partial row to edit it, or null to delete the row. Remove dependent customisations with a deleted source. Disabling a source keeps its customisations.

Managed passwords, tokens and environment values return empty. Blank writes retain these values. To remove one, include an exact path in the top-level `clear` array, for example `["fleet.write_token"]`. Never send both a replacement and a clear. These values remain readable to anyone with access to config.xml or its backup history.

In Fleet mode, inspect the endpoint, username, collector ID, OS account and exposed names from Blocks. Only after confirming trust in publishers, submit `acknowledge_fleet: true` for that edit to Validate and Set. Fleet owns the pipelines. No local metrics or logs are appended. If Validate returns `state_plan`, include that ID and a permitted `state_action` with the same edit on Set within five minutes. The new state starts empty unless the operator explicitly confirms the destination is unchanged and retain is offered.

TLS references resolve against the appliance trust store. Select a server identity in `general.cert_ref`. To require mutual TLS, also select a client authority in `general.ca_ref` and a separate client identity in `general.probe_cert_ref`. Choose a current certificate issued directly by that authority, valid for TLS client authentication and backed by its own private key. Both probes pin the staged server certificate. The server can use a different authority and a server-only certificate.

Before applying an older mutual TLS configuration, add the probe identity. For server-only TLS leave both client fields empty. The probe key stays in the root-only private generation, outside the dedicated Alloy account's readable files. An administrator running Alloy as root gives it access to root-owned files.

## Service

`GET /api/alloy/service/status` reports saved and active revisions, process state, readiness, component health, restore or maintenance state and the last rejected revision. The status privilege also grants the read-only page at `/ui/alloy/status`. The dashboard widget uses the same GET. The page and widget require no settings access.

| Status field | Meaning |
| --- | --- |
| `mode`, `live_debugging` | Configuration of the selected generation, independent of unsaved edits |
| `fleet` | `not-applicable` in Local mode, otherwise `loaded`, `failed` or `unknown` |
| `last_load`, `load_failures` | Last successful fetch in Unix seconds and cumulative failures |
| `in_sync` | Comparison of the active and received configuration hashes when both are available and unambiguous |
| `metrics_pending`, `metrics_failed`, `metrics_sent` | Pending samples, failed samples and attempted sends including retries |
| `logs_sent`, `logs_dropped` | Entries sent and dropped |
| `delivery` | `loss-reported` for observed failures or drops, `activity` for observed sends and `unknown` without evidence |

Missing numbers and unknown synchronisation are null. The plugin reads up to 2 MiB of plain metrics from the managed listener. It returns only aggregate values. Series, labels, hashes and credentials stay off the API. Cumulative counters can reset on restart. A cached load can succeed while Fleet is unreachable. Check receipt at the destination separately.

POST `apply`, `start`, `restart`, `stop`, `recover` or `moveStorage` under `/api/alloy/service/` with `expected_revision` and a fresh UUID `request_id`. Move also needs a `target` path. An accepted job returns HTTP 202 with `operation_id`. Poll status with the `request_id` query parameter. If configd cannot accept a request, retry it with the same ID and arguments. An identical retry resubmits only an unclaimed job. Once a worker claims it, retries return the existing operation. Reusing the ID for another action is a conflict.

A `recovery` phase can describe an operation in progress. Offer Recover only when `recoverable` is true. The worker checks that the same journal is still interrupted and the saved revision still matches. A successful recovery job reports `succeeded`. The original interrupted operation keeps its own outcome. Package rollback requires the [offline procedure](operations.md#package-replacement-rehearsal). An operation may include a `reason` code to explain a conflict.

Treat a 403 as access denied, a 409 as a stale edit or state conflict, a 422 as invalid input and a 503 as an unavailable backend. Re-read the revision after any uncertain write. Never log request bodies.
