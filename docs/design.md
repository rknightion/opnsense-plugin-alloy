---
kind: design
reader: contributor
design_status: built
description: How the plugin manages the Alloy process, separates Fleet and local pipelines, validates configuration and recovers after an interrupted upgrade.
---

# Plugin design and recovery model

Author: Rob Knight, with Codex. Date: 26 December 2026.
Status: approved for implementation by delegated non-interactive EGM review on 26 December 2026. Updated for lifecycle recovery, validation, package retention, native class loading and interface translations. Live package qualification is recorded separately.

The publication job attests the exact public downloads after native catalogue checks. The [publication guide](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/publishing.md) describes the scope of that evidence and the [migration guide](migration.md#verify-the-downloads) checks it before extraction.

This design record covers package management, local process configuration and Fleet-owned telemetry pipelines. For the current procedures, start with the [operator guide](index.md).

## Editing and performance

The editor asks the browser to warn before leaving a dirty draft. Fleet review includes the selected certificate authority, and its summary can be scrolled with the keyboard. Error hints sit outside labels and add their own description link without replacing existing help. Clearing a target interval restores inheritance on every render.

Duration parsing carries the control's field identifier through the renderer and settings API. A dynamic duration uses its row UUID. The editor uses that location to reveal, describe and focus the invalid control without including its value in the error.

The CLI uses the OPNsense MVC loader for process status, dispatch, validation, stop and package waits. Validation resolves certificates through the core configuration object on demand. Model writes and package operations that need legacy bindings retain their normal bootstrap.

Directory setup checks ownership and permissions on each call. It repairs a changed local group or mode and rejects unsafe writable directories. Disposable validation inputs use closed, atomically renamed files without forcing them to disk. Apply generations, queues, journals, receipts and recovery files retain file and directory synchronisation.

The settings form asks Set to return a pending state decision when required. An ordinary save runs Alloy validation once. Binary and certificate checks still surround enabled writes. Apply checks the staged generation again. A validation-only generation needs no launch digest. Only one status read runs per open settings page, with a follow-up read if the operation changes. The [form](operations.md#first-configuration) keeps keyboard focus on the current task and makes state-plan expiry explicit.

## Cloud diagnostics

The read-only Status page has a separate automatic refresh control. A manual refresh shares an outstanding request and keeps keyboard focus. The live region announces manual results, changed values, loss of access and recovery. Updating the visible timestamp alone leaves it silent. The recovery label distinguishes a service change still in progress from an interruption that needs attention. Package maintenance takes precedence.

The [status API](api.md#service) exposes a fixed set of counters from the active managed child. Use its configured authentication, TLS pin and client identity. Reject incomplete or oversized responses and treat missing evidence as unknown. Keep Fleet load, process readiness and receiver delivery distinct. The read-only page and dashboard share the status privilege. The native log route keeps its core permissions.

## Reliability changes

The settings page keeps pending and incomplete notices in persistent, polite status regions. It writes each notice only when its content changes. If a service action leaves its button disabled, focus can move to the operation result. A background poll leaves the operator's current focus alone.

The status API and service command distinguish a managed child, a restarting supervisor and a surviving child. Only an idle service journal outside package maintenance can be recovered through the administrator API. Recovery uses the normal queue, checks the saved revision and binds the worker to the journal digest. Rollback failure retains the journal. Interrupted clients query their original operation.

Enabled validation can return field identifiers and fragment coordinates without excerpts. The [customisation editor](customisations.md) accepts LF and CRLF input and preserves multiline raw strings. Disabled drafts report the skipped validation. After pkg exits, retain both checked archives. Preflight the installed schema against planned targets and check each incoming package hook. Clear completed staging files independently of rollback snapshots. See the [operating instructions](operations.md) and [API](api.md).

## Overview and goals

Grafana Alloy collects metrics and logs. A hand-installed binary leaves upgrades outside pkg and splits restore across an rc script, a credential file and an unregistered executable. The present rollback omits the environment file. A local bootstrap enrols the collector with Fleet Management, which sends telemetry pipelines to Alloy. Operators need to rebuild, update and revert this service without losing their identity or exposing credentials.

Ship a native OPNsense integration with pkg-managed updates, restorable settings in config.xml, matching UI and API operations, and a reversible import. Optimise for Grafana Cloud while supporting guided local pipelines independently. Existing automation continues through the plugin API and pkg.

Design approval does not approve changes to the live firewall. Each live installation, configuration change or restart requires separate approval with rollback ready. Lab changes and normal pull-request development are authorised. No upstream issues or submissions are authorised.

Success requires actual package/UI/API and telemetry evidence on the target OPNsense release: fresh install, invalid configuration rejection, reboot, upgrade, config restore, uninstall, migration and rollback. Configuration validation alone is insufficient.

## Verified baseline and limits

Supported inputs include hand-installed collectors with an unmanaged startup script, a Fleet bootstrap and a private environment file. Inspect each installation privately. Record readiness, health, actual delivery, effective storage and access requirements separately. A cache can contain stale configurations.

The upstream port is 1.16.1_9 on master and 1.16.1_5 on the inspected 26.7 branch. No Alloy package appears in either checked official 26.7 FreeBSD 15 amd64 repository or the target's cached query. The upstream rc filename also equals `alloy`, defaults to user `nobody`, wildcard `:9200` and `/var/alloy`. These defaults will not be inherited. Sources B1–B8.

Grafana's v1.23.0 FreeBSD ZIP is 104,313,627 bytes. Its downloaded SHA-256 matches the published digest. Its one executable is 404,917,440 bytes with SHA-256 `6c86cb833fd4976150b7d7a1b03e4566e61b1204c7e70647c673c34c8a341ebc`. The [qualification log](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/qualification.md) records native installation and execution by build. Upstream uses Apache-2.0 despite the port declaring MIT. Sources B3, B9.

OPNsense framework evidence is pinned to plugins 26.7.11 (`79dbe8caaa0445850861a360923566638a10ec7f`) and core 26.7.11 (`92892df20aa292957c5609b75c0d7c2bfd29ada6`). The p3 installation must verify those APIs in practice. The named community Alloy repository is empty and has no licence; no code was reused. Sources O1–O10.

The existing local configuration workflow formats rather than semantically validates, rewrites rc/config and restarts. Its failure branch does not restore the backed-up environment file. The daily collector workflow replaces the executable. Both must move to the plugin's supported operations while retaining their user-facing task entry points.

## Scope and decisions

- Two modes: **Fleet Management** and **Local pipelines**. There is no separate full-file override mode in v1: local customisation is additive and block-specific, with the complete rendered result validated.
- Common startup/base settings remain editable through the plugin even when Alloy is stopped or unhealthy. Stability supports generally-available, public-preview and experimental. Live debugging is an explicit common toggle.
- Local v1 provides Prometheus/Mimir and Loki destinations, host and Alloy metrics, file-log sources, labels, intervals and custom Alloy blocks/stages/rules. Additional signals can be expressed with local custom components; dedicated Tempo/Pyroscope forms are later work.
- No HA sync, clustering wizard, Linux-only collectors, bundled exporter dashboards or edits to Fleet pipelines. Supported FreeBSD clustering flags remain available through typed advanced settings; omission of a wizard does not remove local runtime controls. No claim of official catalogue admission.
- First supported platform is FreeBSD 15 amd64 with OPNsense 26.7; qualify other release families separately. The source and package licensing remain separable.
- Plugin code uses BSD-2-Clause. Runtime redistribution retains upstream licensing and notices. Public repository examples and CI contain no private infrastructure, credentials, configuration dumps or tracker references.

## User journeys

1. Fresh installation: install `os-alloy`, select Fleet or local mode, enter destination URLs and any credentials the destination requires, validate and save, then apply. The UI reports the saved and active revisions and service state. Nothing starts with an incomplete default model.
2. Fleet: configure endpoint, username/token, collector ID, attributes and polling; change experimental stability or live debugging in the UI. Only the local bootstrap/base blocks change; remote pipeline ownership remains in Fleet.
3. Local pipelines: configure metrics/log destinations and sources, then add relabel rules or text inside a selected generated block. Preview the redacted result, validate the complete candidate and apply. A duplicate or invalid block fails before active files or the running process change.
4. Failed Apply shows both saved and active revisions plus the recovery result. Restore prior settings after startup failure. Package rollback restores the executable, plugin and associated data separately. Process status alone cannot establish delivery.
5. Rebuild: restore config.xml and reinstall compatible packages. Regenerate and validate saved settings. A separate state backup is needed for WAL/log positions; config.xml does not contain telemetry state.
6. Migration: preflight the existing installation, preserve identity and state, transfer ownership while stopped, verify in the lab, and retain an independently runnable old installation for rollback.

## Architecture and ownership

```mermaid
flowchart LR
  UI[Settings UI or API] --> CHECK[Validate candidate outside lock]
  CHECK -->|Save after revision check| MODEL[Saved settings in config.xml]
  MODEL -->|Apply or normal boot| CHECK2[Validate saved revision]
  CHECK2 -->|Stop existing process| ACTIVE[Activate generation]
  ACTIVE --> RC[Service launcher]
  RC --> ALLOY[Alloy]
  ALLOY -->|Startup failure| BACK[Recover prior generation]
  BACK -->|Only if previously running| RC
  FLEET[Fleet Management] -->|Remote pipelines| ALLOY
  UPDATE[Package upgrade] -->|Revalidate active inputs| ACTIVE
```

`alloy-runtime` owns `/usr/local/bin/alloy` and upstream notices. `os-alloy` owns the single `/usr/local/etc/rc.d/alloy`, MVC/model/API, backend, launcher and service registration. Generated bundles and mutable state are never packaged files. Dependency bounds and conflicts prevent accidental coexistence with another package owning the binary/service.

OPNsense stores the versioned `OPNsense.Alloy` model in config.xml. PHP renders a candidate with service-readable `config.alloy` plus root-only `environment.json` and `runtime.json`. Once the service operation selects a generation, the launcher reads its JSON files and Alloy opens its configuration. Save, Apply, boot, restore and upgrades share the same renderer and validator.

Use native PHP 8.5 and the installed framework, avoiding a second runtime dependency. PHP pcntl is installed on the target; posix is absent. The launcher therefore reads secrets as root, sets only the approved environment, then execs the standard daemon with its selected user and an argv array. It does not require PHP posix or source user-authored shell text.

Use native MVC/form/Volt/ACL/menu/configd/service conventions. Unlike a generic Jinja template reload, the Alloy configuration renderer works on an explicit candidate snapshot. Do not expose an active Alloy file as a generic +TARGETS destination: automatic install/upgrade template reload must not bypass validation. Any template metadata is restricted to inert/generated integration, not active secrets or pipelines.

## Package source, updates and distribution

OPNsense loads each Alloy MVC class from its matching file. The standalone
migration kit has no MVC loader. Its bootstrap loads the same renderer,
fragment parser, catalogue and validation exception after the importer checks
the release files. Staging and publication use the same list of source files.
Keep each migration archive intact when transferring it between machines.

The shared repository standard protects release tags against moves and deletion. Revision 5 introduced publication attestations. Releases published after the pilot also have immutable tags and assets. Use the [publication procedure](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/publishing.md#correct-a-published-release) for corrections.

The maintainer checks the latest stable upstream release when a new version is reported by the daily automation and before each release. Qualify the newest compatible official FreeBSD amd64 binary first. Record any incompatibility against the release before using the source-port fallback. Initial candidate: v1.23.0, commit `79c9f9a8a312938a5652662fea82b92b7e69f752`, archive SHA-256 `30a661109d53daf8f9a9a4c12eeb9efba95598ec8dc200aa0d1edda34de87bf0`. Store these in a machine-readable release manifest. A new release changes that manifest in a reviewed PR, downloads from the fixed official release URL, checks the archive, builds packages and runs the target-release acceptance suite. Do not silently switch to an untested latest asset.

If the official binary cannot pass the supported-platform tests or lacks required features, maintain an updated source port at the same desired release. Treat this as an explicit source-mode change with build provenance and feature-parity evidence, not a silent downgrade. A future suitable official package can replace the runtime dependency through another reviewed migration.

The checked evidence establishes checksums but not an independent detached signature for the FreeBSD ZIP. Record the source and package digests without overstating provenance. Measure compressed/installed sizes and peak staging/rollback disk needs; block migration when measured required free space is unavailable.

### Package upgrades

The standalone recovery tool keeps plan JSON on stdout and reports the blocking package manager, collector or supervisor on stderr. Its help is available before loading private state. The configd contract exposes only `validate`, `enqueue` and `status`. Start, stop and restart go through the service queue.

The first pre-hook records maintenance before it stops Alloy. It authorises the first replacement only after the stopped backup has a complete receipt. A second hook must find both a started package and that receipt. If the first hook fails or is interrupted before authorising replacement, the installer stays blocked while the maintenance marker remains, even if the backup completed. With the collector and package manager idle, the recovery CLI can [release an unstarted upgrade](upgrade.md#release-an-unstarted-upgrade) after checking the operation ID and installed pair. It preserves the original data and backup files.

Firmware and the automation adapter use the same maintenance procedure. Pin the active generation, its inputs and running state. Check the new binary against **active** inputs, independently reporting any pending revision that will need editing before Apply or boot. An upgrade never selects an unapplied destination or starts a disabled, unconfigured or temporarily stopped collector. Preserve the old account and certificates for that generation until recovery completes.

Before replacement, the adapter or package pre-hook must have verified, retained archives of both installed packages, stopped the writer, and backed up mutable state and the versioned Alloy model subtree. Refuse replacement if recovery material or exclusive ownership is missing. Reuse a durable maintenance marker across split package hooks. Restart only after the installed pair is compatible and active inputs validate. A failed update latches rollback-required, blocking every launch route. Hooks must never start another pkg transaction.

After pkg exits, the recovery tool archives intervening edits privately, restores the previous package pair, and replaces only the Alloy subtree with the schema-compatible snapshot under an OPNsense lock. Refuse concurrent changes. Restore the matching stopped-state copy and revalidate. Resume only if previously running. Keep newer settings available for manual reconciliation. Test a schema change, concurrent save, pending disable and failed update in both Firmware and the adapter.

GitHub Pages serves the signed HTTPS pkg catalogue for the OPNsense release family and ABI. Use the same `.pkg` files for lab acceptance, the Pages site and the versioned GitHub Release. The release tag follows the complete `os-alloy` package version. Keep at least the current and previous qualified pairs with their manifests and trust material. `os-alloy` contains no precompiled binary. Clients use native pkg signature checks and an independently pinned signing fingerprint. The installer guide uses a repository directory selected explicitly for planned package transactions.

An isolated FreeBSD 15.1 amd64 builder produces native packages. Public pull-request CI uses GitHub-hosted workers and disposable trust material. The release workflow stages a candidate from the reviewed main commit. A separate publish dispatch binds that run to the SHA-256 of its approved manifest. The protected signing job authenticates to OpenBao with GitHub OIDC. It publishes only after native pkg checks the signed catalogue. The Pages deployment contains the public package tree, and the matching Release retains the bootstrap and recovery files. All local project tasks are exposed through `just`.

For a new OPNsense major release, qualify a separate track before upgrade. ABI alone omits PHP/MVC compatibility. The repository bootstrap must never select an unsupported track automatically or force an ABI override. Preserve settings/state when unsupported, report the unsupported combination, and document the operator's upgrade sequence. A rollback package is not proof of state-format downgrade compatibility.

Official catalogue compatibility requires BSD-2-Clause original plugin code, a service available in FreeBSD ports, normal MVC integration, package metadata/dependencies, no embedded binary, a small initial submission, named AI-tool disclosure and an ongoing maintainer commitment. An upstream issue/discussion is required before submission and remains separately authorised. Self-hosted packages are Tier 4; metadata cannot claim Tier 3 admission. Sources O11–O12.

## Configuration model and UI

OPNsense translates visible text. The settings view supplies escaped messages
to the editor through an authorised Volt partial. Service results use the
same labels as their buttons. Status and the dashboard share a formatter and
receive their translations from Volt and widget metadata respectively.
Keep machine values stable across languages. Display translated output as
text, including messages that contain values from the draft.

One settings read supplies both the editable model and the saved render's block names. The editor requests a fresh block list for draft changes. The validator carries a fixed set of certificate error codes back to the settings controller so it can focus the relevant field without returning certificate contents or validator output.

Model version starts at 1.0.0. Sections are `general`, `fleet`, `metrics`, `logs`, `environment`, `arguments` and `customisations`; row collections use UUID keys. An internal saved revision UUID changes only on a successful save. Every settings mutation and Apply carries its expected revision; stale edits return conflict instead of overwriting newer settings. Backend validation also records the canonical subtree digest, installed executable digest and certificate-reference digests, so an external restore or package/certificate change cannot reuse stale validation evidence. These private digests do not expose secret values to API clients.

| UI section | First-class settings |
| --- | --- |
| Service | Enabled; mode; stability enum; listener address/port; dedicated `alloy` account or root; fixed binary path; persistent storage path; shutdown/restart delay; reporting preference. |
| Base settings | Log level/format; live debugging; pprof/support-bundle enablement; HTTP authentication and TLS certificate/CA selection; internal tracing controls where compatible with the selected mode. No managed secret values in previews. |
| Fleet | Endpoint, account, token, collector ID, optional display name, attributes, polling interval and TLS verification/CA reference. Certificate verification stays on; no skip-verification setting. |
| Metrics | Remote-write URL, optional username/token pair, host/self exporter toggles, interval, instance/external labels, Unix collector selection and optional textfile directory; additional scrape targets with their own labels and intervals. |
| Logs | Loki URL, optional username/token pair, file path rows, labels and processing stages; paths are explicit and validation identifies unreadable sources for the chosen service user. |
| Advanced | Typed argument rows, named environment values, block additions, metric relabel rules, log stages and additional standalone components. |

Default settings: disabled, Fleet mode, generally-available stability, `127.0.0.1:12345`, dedicated `alloy` account, `/var/db/alloy`, log level info, live debugging off, pprof/support bundle off. Migration preserves the existing account, stability, state and required environment names; listener/debugging changes are explicit migration choices, not silent alterations. The initial live migration therefore needs a chosen exposure policy at its separate approval step.

Runtime arguments are a versioned catalogue of supported Alloy flags with typed values, not a command string. Every effective FreeBSD `alloy run` option in the pinned version must have a first-class control, a typed advanced control, or a documented incompatibility with plugin ownership. The initial inventory includes community components, HTTP memory address/UI prefix, GraphQL/playground, component shutdown deadline, direct fan-out, reporting and all clustering options. Experimental flags require experimental stability. Windows-only and deprecated no-op options are omitted; alternate config sources/formats, bypass-conversion and duplicate managed paths are rejected because the plugin owns the configuration source. Compare the shipped binary's help with this catalogue in release CI; a new unclassified option blocks release until classified. Environment entries use valid names, reject loader/shell-control names and conflicts with plugin-managed variables, and are passed without shell evaluation. Source A7.

Disabled installations may save incomplete enrolment/destination fields after field-level checks. Enabling, explicit full validation and applying an enabled configuration require a complete, semantically valid active-mode configuration. Applying disabled settings must still stop Alloy even if an inactive fragment is incomplete. The UI identifies which fields are incomplete.

### Fleet mode

Render only `remotecfg` plus explicitly configured common base blocks (`logging`, `livedebugging`, `http` and internal `tracing`). The default Fleet bootstrap contains no tracing output. A tracing destination requiring local telemetry components is unavailable in Fleet mode and must be configured by Fleet. No local metrics, log sources, remote-write/Loki destinations, local relabel rules or standalone pipeline additions are rendered. Retain inactive local settings so switching back is reversible, but label them inactive and disable their apply controls. The plugin cannot edit or overlay remote pipelines.

Use an explicit collector ID, HTTPS endpoint, account, enrolment credential, optional name and attributes, and a polling interval of at least 10 seconds. Reject reserved `collector.` keys. Make the pipeline write credential independent of Fleet authentication. Map the ID to `GCLOUD_FM_COLLECTOR_ID` and the write credential to `GCLOUD_RW_API_KEY`. Show a deliberate option to share the credential only when the operator confirms it has both scopes. Export only selected-mode and explicitly approved shared environment names.

**Fleet trust.** Only trusted administrators of the selected Fleet account should have permission to publish pipelines matching this collector. Fleet enforces that permission. The plugin cannot check or restrict those publishers locally. Their pipelines can read and transmit anything available to the selected service user, including exported credentials. With root selected this includes privileged firewall files and devices. Before enabling Fleet or importing a collector, show the endpoint, account, identity, effective OS user and exposed variable names. Require an explicit UI or API acknowledgement bound to this exact set. Invalidate it on change. Reject missing or stale acknowledgement even on restore. Record the decision without any values.

Saving validates local bootstrap structure only. Report process readiness, component health and observable Fleet connectivity separately. Authentication or remote-server failure does not automatically justify restarting healthy pipelines. Alloy 1.23's remote-cache startup fix must be exercised during a simulated Fleet outage. Sources A1–A6 and H1.

### Local pipelines and arbitrary block additions

Implemented log validation checks each active pattern as the selected service user. The launcher returns a fixed reason and a numeric position for an empty match or an unreadable input. The caller resolves that position against the submitted draft and highlights the file row by UUID. Paths and raw validator text stay out of the diagnostic.

Render guided destinations and sources, with stable reserved component names so cosmetic settings changes do not reset component state. Metrics use explicit discovery/target relabel, scrape, sample relabel and remote-write stages. Logs use file matching, tailing, processing and Loki output. Per-source identity rewrites do not leak into unrelated custom scrape pipelines. Each active destination requires its write URL. At full validation, the username and token must be set together or both empty. Render a `basic_auth` block and export its managed token only when both are set. Plain HTTP exposes telemetry and any credentials.

Every generated Alloy block, including nested blocks, has a stable target key exposed by a block catalogue. Example keys are `metrics.remote_write`, `metrics.remote_write.endpoint`, `metrics.remote_write.endpoint.basic_auth`, `metrics.host.exporter`, `metrics.host.scrape`, `metrics.host.relabel`, `logs.files.UUID.source`, `logs.files.UUID.process` and `logs.writer.endpoint`. Conditional blocks appear only when enabled. Schema migrations map renamed keys or refuse a migration requiring an owner edit; never silently discard a customisation.

Each block has an **Additional configuration** textarea. The renderer inserts that text inside that block after generated fields. Separate rewrite-rule and processing-stage fields are ordered fragments inside their designated relabel/process blocks. Additional top-level components have their own textarea. This is syntax composition, not search-and-replace. A custom fragment cannot silently replace a generated field: duplicate attributes/names must fail the complete Alloy validation. To change an owned field, use its first-class setting. Arbitrary custom component bodies remain available through the top-level additions UI.

Common base blocks remain plugin-owned and are available in both modes. Fleet mode permits additions to those base blocks and the `remotecfg` bootstrap's nested blocks, with an explicit block catalogue; no pipeline insertion targets or top-level additions. This allows supported proxy/header/TLS additions without a shell or local pipeline overlay. Before accepting a fragment, a lexical balance check rejects closing its containing block, unmatched braces/comments/strings and a second root block. Then the actual Alloy parser/validator validates the full document. This check is an ownership guard, not a replacement Alloy parser. Add tests for braces inside quoted/raw strings and comments, duplicate attributes, nested blocks and attempts to escape a Fleet base block. If the guard cannot distinguish a supported syntax construct, reject it with an actionable message rather than render unchecked text.

Only full OPNsense administrators may change configuration or invoke service mutations. Use the native full-admin requirement as well as plugin ACL checks: arbitrary Alloy fragments, destinations and environment can read/send data with the service account's privileges, including root when selected. A plugin-only delegated permission must not become a route to root-equivalent configuration. A separate status ACL may expose sanitised read-only summaries. No fragment is interpreted by a shell.

Managed credentials belong in update-only fields or named secret environment entries, referenced with `sys.env`; never interpolate their values into rendered configuration. Custom fragments remain editable by full administrators, but arbitrary text cannot be guaranteed free of secret literals. State that limit beside the editor and omit custom-fragment bodies from shared/redacted previews, showing their target keys instead. Normal settings reads expose editable fragments only to full administrators; read-only status and diagnostics expose neither fragments nor environment values. Diagnostics strip source excerpts and raw values, returning field/block locations and a concise error category; do not rely on replacing known token strings alone.

### UI sketches

Service page: enabled/mode at top; stability and live-debugging controls always available; active/saved revision indicators; listener, privilege and storage under advanced service settings. Fleet page: grouped enrolment fields, stored-token status and explicit replace/clear controls. Local page: Metrics and Logs destination/source cards with block-level expansion controls. Advanced page: block selector and additions textarea, ordered rule/stage editors, environment and allowlisted startup options. A redacted preview follows the selected mode.

Buttons are **Validate**, **Save** and **Apply saved settings**. Save does not immediately apply. Saved settings are used at the next Apply or boot, and the UI states this explicitly. A rejected save leaves config.xml and the active generation unchanged. Apply displays pending, succeeded, failed-restored, failed-stopped or failed-stopping; a pending/newer saved revision remains visible. Configuration remains accessible when Alloy cannot start.

## Secrets, permissions and service lifecycle

Use `UpdateOnlyTextField` for stored secrets with `is_set` booleans. Omitted or blank updates retain the old value; explicit separate clear flags clear it. Never serialize underlying `getValue`/`getNodeContent` data to clients. Normal authenticated API reads, list/search, status, validation errors and previews must not return secrets. Plaintext config.xml and its private Git backups retain these values under normal OPNsense conventions; UI masking is not encryption. OPNsense administrators/backup readers remain inside that trust boundary. Source O5/O7.

Separate the root-only management store from files Alloy must read. `/var/db/alloy-plugin/private` is root:wheel 0700 and holds candidates, environment/runtime JSON, journals and rollback metadata with files 0600. `/var/db/alloy-plugin` and its `runtime` child are root:alloy 0750; immutable runtime generations contain `config.alloy` and required certificate files, root:alloy 0640, with directories 0750. The dedicated account can traverse to its configuration but cannot read the private sibling or write any generation. The launcher reads private JSON before dropping privileges. Root mode can use the same layout. Storage/WAL is separate and writable by the selected account. Verify the entire path as the service user, not only the leaf mode. Validate and reject symlink candidates or a nonce outside the private spool. No candidate content, credentials or arbitrary filesystem paths travel in configd arguments: only a fixed action and opaque random identifier. Source O13.

The service's launcher is invoked as root, reads its active private JSON and execs daemon with the explicit account and argv. The daemon drops to the selected account before executing Alloy; it inherits the prepared environment. The dedicated account has no login. Root is available for pipelines needing protected logs/pf-related data. Do not broadly chmod system logs, devices or sockets to make an unprivileged configuration work. Audit required paths in the VM and preserve current effective privilege at migration.

Daemon supervises the actual Alloy child with separate supervisor/child PID files and a restart delay of 30 seconds. Only unexpected process exits respawn; health endpoint failure never causes a restart. Test repeated startup failure, stale PIDs, start idempotence and termination of the supervisor and child. Expose Alloy's component shutdown deadline separately from the supervisor stop timeout; the outer timeout must allow the configured component drain budget. The initial candidate is a 60-second component deadline and a 90-second stop timeout, subject to the native shutdown test. If the timeout expires, report failed-stopping and do not promote or start another process over the state directory. Do not silently SIGKILL to meet the timeout. Report restart-loop state rather than claiming ready from the supervisor alone.

When the running process is ready and its private digest of all runtime inputs matches (including binary, credentials, certificates, selected state and arguments), Apply advances the active revision without interruption. For changed inputs use controlled stop/start in v1. Measure the collection gap in the native test. An immutable generation path ties readiness to initial load. SIGHUP can leave the old configuration running even after reload failure. A future reload optimisation needs a verified `/-/reload` response and authenticated local handling. Restart on HTTP TLS changes to close connections on the old transport. Sources A2, A3 and A8.

Log service output through native syslog with a dedicated tag and bounded OPNsense-compatible rotation. The native syslog template inherits the appliance’s rotation and retention limits. Do not expose raw service logs through the plugin API in v1; they may contain sensitive third-party messages. Service status returns only sanitised summaries.

Status checks the child identity and sole listener owner before and after one local connection. It sends readiness, health and metrics requests in order with a shared one-second network budget. Reject all three observations on identity change. Preserve complete health responses if metrics time out, exceed the size limit or have incomplete framing. Activation continues to request readiness alone.

Start after filesystems and networking; do not delay firewall boot waiting for Grafana Cloud. Use normal rc/configd/plugin service registration. Uninstall stops the service and removes owned files while retaining config.xml and mutable state; purge is a separate explicit operation. HA sync is deliberately absent because identity and state are node-specific.

## Save, apply and recovery protocol

1. Snapshot the current model and revision, merge the update in memory and check fields, sizes, mode requirements and secret-presence rules. Bound a complete model to 1 MiB and any single fragment to 64 KiB. Enforce full-admin and read-only-user checks before creating a candidate.
2. Outside the global configuration lock, create an immutable private candidate. A fixed configd validation action receives its random ID. Run the packaged `alloy validate` as the proposed service user with the proposed stability/community-component settings and environment, a 20-second deadline, and bounded captured output. This checks configuration structure, not delivery or every runtime file access. Prepare service-readable candidate input without exposing private JSON. Do not run semantic validation or remote checks inside `setActionHook`, which is called with the global lock held. Environment construction uses arrays and exact values.
3. After validation, acquire the global configuration lock with reload, construct a fresh model, and compare the original revision/subtree and referenced dependencies. If anything changed, return conflict and discard this candidate; do not retry a merge silently. If unchanged, serialize the validated model with a new revision using the normal framework, then explicitly unlock in a finally path. Framework config.xml writes use locking and backups; do not claim power-loss-atomic replacement of the whole file. A failed validation changes neither stored settings nor active files. Test persistence errors separately. Preserve inactive-mode fields without rendering them.
4. Apply and package lifecycle operations share a dedicated service lock. For an enabled model, render/validate the selected saved snapshot with the installed binary. Briefly hold the global lock to reject stale settings or dependencies, then release it before any service wait. Establish the transaction's selected revision at that check; later saves may remain pending. Stop the old process and verify it has exited before atomically promoting the complete generation pointer. A stop timeout leaves the old pointer unchanged and forbids a second process. Disabled Apply needs no Alloy semantic validation: stop, then record the disabled revision.
5. Start the immutable generation under the service lock. Within 30 seconds require the original child PID, executable and process start time to remain unchanged. Match its listening socket to the local probe address and port using FreeBSD sockstat before and after a successful readiness request with configured authentication and verified transport. Never follow redirects or contact a remote address. A respawn, ambiguous owner or timeout fails the attempt. Prove IPv4, IPv6, wildcard, TLS, auth and a competing port owner in the spike. Report component health, Fleet connectivity and delivery independently.
6. On failed start, stop the supervisor and confirm both processes exited before reverting. Restore the previous generation and its prior running or stopped state. Never retry the rejected candidate without a new Apply. Preserve newer saves as pending. Report failed-restored, failed-stopped or failed-stopping as observed. A different installed executable requires package recovery.
7. Flush files and generation directory entries before promotion. Journal each phase, old and new generation, state location, executable digest and prior running state durably before the action it protects. Prove directory durability and interrupted writes on the target.

### Recovery and state selection

Move storage uses the saved configuration. When that configuration disables Alloy, the editor disables the action and explains how to enable, save and apply first. The backend still checks the active generation, saved state and destination when a move is requested.

All launch routes check the same state. Disabled Apply commits a disabled revision with no launchable generation. Start and Restart return a conflict until an enabled Apply or normal boot. Stop is temporary. Manual Start and Restart use only the eligible active revision. A detected restore invalidates old launch authority. On normal boot or restore validate the saved revision, including dependencies and enrolment acknowledgement. A disabled or invalid restore stays stopped. Explicit Apply of corrected settings clears a restore failure.

| Durable state on recovery | Action before normal boot logic |
| --- | --- |
| Upgrade or migration in progress, or incompatible binary | Remain stopped for the relevant recovery operation. Block manual starts. |
| Prepared, stopping, stopped, promoted or starting without a durable commit | Stop any surviving supervisor and child. Restore the previous pointer and matching state. Start only if it was running and is still eligible. Otherwise stay stopped, including first start and disabled prior revisions. Leave newer revisions pending and finish this boot without applying them. |
| Failed recovery or unconfirmed stop | Block starts. Keep the journal for explicit recovery. Never start a second writer. |
| Committed with cleanup pending | Finish cleanup idempotently. On boot follow normal saved settings policy. |

Persist the rejected revision and its private input digest outside journal cleanup. A normal boot encountering that revision recovers the eligible prior committed generation in its recorded running state, or stays stopped. Show the rejection until explicit successful Apply. A distinct newer saved revision follows normal boot rules. Rehearse both cases. An interrupted uncommitted candidate is treated as rejected. Maintain a private last-save receipt outside config.xml. Only the settings writer updates it, after persisting and rereading the revision and canonical subtree digest under the plugin writer lock. Every launch path compares the current model to that receipt under the same lock. A missing or mismatched receipt on an existing model, including a crash between save and receipt, is treated as restore. First latch restore-required durably, invalidate the old pointer and prevent any later Save from clearing the latch. Only a successful explicit Apply or boot reconciliation of the restored model issues a replacement receipt and clears it. Restoring byte-identical settings has no observable semantic change. Test identical active/saved divergence with a matching receipt, a restored older revision, a missing receipt and an interrupted Apply. A restore supersedes old configuration journals and blocks revival of old credentials. Keep only the current and previous generation plus referenced recovery material. Clean expired candidates privately.

**Move storage** is a separate UI action and admin POST to `/api/alloy/service/moveStorage` carrying expected revision and target path. On an established installation, reject ordinary path edits. With the maintenance and service locks held, check absolute path, ownership, space and non-overlap, stop, snapshot and copy to an empty dedicated directory. Verify contents and permissions, update the path under revision check and start only if previously running. Journal the old path and snapshot for rollback. A path mismatch at boot or Apply requires an explicit move or confirmed restore with matching state. Never silently switch to an empty directory.

**Change enrolment** when mode, Fleet URL/account/ID, or a local destination URL/tenant changes. Bind state to that identity independently of the credential value. Require acknowledgement of a new empty state directory before switching. Offer draining under the old identity first. Preserve old queues and caches offline for rollback, never replay them into another account. A rotated token for the same identity retains state. Fresh installs initialise a state marker. Import may adopt existing state only after a matching identity check. This isolation applies to plugin-visible destinations. For opaque local fragment or environment changes require the operator to assert unchanged destination or select new state. Fleet publishers must drain queues or assign new component identities on remote destination changes, which the plugin cannot see. Test a changed account with Fleet offline, an opaque destination change under an unchanged name and an unapplied change during recovery.

Switching service account requires verifying access to the populated state as the proposed user. Refuse Apply and boot if that fails. Use the stopped Move storage workflow to copy state to a separate directory with the target ownership, leaving the old directory intact. Verify both directions and failed-start recovery.

The stock settings controller's hook runs under the global lock and cannot implement this two-phase save by itself. Use a narrowly overridden settings action with fresh model construction and the native Config lock/save API. Prove concurrent saves, external restores, package changes and unlock-on-error in the first implementation spike; revise and re-review this seam if the framework cannot preserve the stated checks. Process-application failure leaves valid saved settings pending; it is not a distributed transaction with Fleet. Sources O14–O15.

Implemented lifecycle diagnostics record a fixed failure phase and reason in the asynchronous job and local syslog under the `alloy` tag. The settings page shows these alongside the outcome. The diagnostic phase is independent of the recovery journal. Move storage checks capacity before stopping and again on the stopped inventory, with a reserve of the larger of 5% and 16 MiB. A partial copy remains offline.

## Migration, rollback and automation

Source staging loads the package and recovery helpers inside the importer. Their CLI entry points run only when invoked directly. Staging copies the matching package pair and verifies the receipt before any handover can begin.

Implemented CLI guidance separates usage errors, offline staging, read-only preflight and refused transfers from recovery of a journalled handover. Help and argument checks run before platform, privilege and release checks. Only the staged journal and ownership records determine how to resume.

Each mutating migration command holds an exclusive lock on its staged release receipt. The descriptor closes on exec so the supervisor and collector can keep running while the next command verifies delivery and commits ownership.

A read-only preflight reports ownership, versions, metadata, runtime settings and effective state path without raw configs/secrets. It refuses unknown package owners, unexpected service layouts, insufficient space or concurrent management. Never infer `/var/db/alloy` for an imported installation; resolve relative storage from the actual working directory.

Preserve the existing collector ID, component naming, state directory and every required environment name. Parse the recognised old layout as data; never source the old environment file. Unknown syntax requires a deliberate supported mapping. Import privately through the same model/validation API contract, with a report of proposed listener/debugging/privilege changes for the live approval.

Before installation, stage the verified standalone migration and recovery PHP tools from the same release outside package paths in a root-only working directory. Use only installed system PHP, OPNsense and base commands. Verify scripts and dependencies against the release manifest before stopping. Retain that directory until successful rollback or sign-off. Run preflight there and rehearse reversal from there after package deletion.

The synthetic import fixture models these conventional unmanaged paths `/usr/local/sbin/alloy`, `/usr/local/etc/rc.d/alloy`, `/usr/local/etc/alloy/config.alloy` and `/usr/local/etc/alloy/alloy.env`. Compare launcher and bootstrap against a reviewed layout, extracting literal run flags and the supported Fleet/base fields only. Accept blank lines, comments and single-line NAME=value assignments with optional export and literal single or double quoting. Reject expansion, substitution, escapes, duplicates, arbitrary commands and ambiguous syntax. Map credentials to update-only fields, other required names to approved entries. Unsupported syntax requires explicit mapping and validation before stopping anything.

The supervised rc.subr import requires the live root-owned daemon and its matching child running from `/`. Preserve the stopped `/data-alloy` tree, copy it to a fresh UUID below `/var/db/alloy` and record the change from a wildcard listener to loopback. The legacy Fleet bootstrap uses a single token for enrolment and both local writers. Keep a separately exported write credential independent for remote pipelines and require any exported collector ID to match the bootstrap. Retain its environment name. Omit the local writers only with explicit, separate acknowledgement that remote pipelines independently supply both. The disconnected daemon fixture must verify metrics and log delivery in all three phases.

Both adapters, migration, package hooks and Move storage respect a root-only ownership marker and maintenance lock. Acquire maintenance, then service, then briefly the config lock. Release the lock before invoking pkg, leaving a durable operation ID that only the matching transition may advance. During handover neither legacy nor plugin automation writes. Never infer ownership from API reachability.

Record a private journal before each step. Copy binary, startup script, bootstrap, environment, metadata and package inventory before stopping. Stop and prove exit before snapshotting mutable state. Reserve unmanaged paths by renaming to protected backups, install the pair disabled, import and validate, then Apply and verify the collector and delivery before committing plugin ownership. On interruption before stop, abandon staging. After stop, undo completed steps in reverse, including removing only newly installed packages after pkg has exited. Restore old paths and state, restart only if previously running, verify and return ownership to legacy. If reversal fails keep the marker locked for explicit recovery.

A stopped-state rollback can replay or lose telemetry written after the snapshot. Measure both windows in rehearsal, including after the new service has written state. No exactly-once guarantee.

Retain the existing configuration task entry point, replacing direct writes with authenticated plugin API calls. Retain daily collectors automation, replacing executable swaps with pkg operations from the tested channel and version/health/Fleet checks. A new upstream release without a tested package remains waiting; no manual-binary fallback after package ownership. The adapter detects pre-migration installations and preserves their old path until the separately approved cutover. Private automation/host guidance changes are committed in their owning repositories, with no private identifiers in this public project.

## Lab and proof

Use a dedicated FreeBSD builder and a disposable clone of the release-channel OPNsense fixture. Cold-clone only while stopped under the existing lab lock; disconnect all interfaces before first boot, remove inherited tailnet/Fleet/HA identities, and establish unique synthetic telemetry before connecting any interface. Do not alter the shared exporter canary controller or fixtures. Set new-guest backup/autostart policy explicitly. Verify actual release/ABI/PHP after boot; stale VM descriptions are not evidence.

The offline lab baseline for initial qualification is OPNsense 26.7.11p3, FreeBSD 15.1-RELEASE-p8, PHP 8.5.14, pcntl present and posix absent. The lab inventory and access details are private.

CI gates: model/form/XML/PHP syntax, renderer/model contract, synthetic secret non-disclosure, snippet boundaries, argument handling, package manifests, release digests and actual Alloy validation on FreeBSD. The standard shared GitHub actionlint/zizmor/metadata/secret-scanning workflows use immutable release pins. The repository gate is `just check`; native packaging/runtime jobs have separate named recipes and required CI checks.

Lab acceptance uses exact package/commit hashes and a case ledger: fresh plugin install; Fleet and local settings through both UI and API; experimental/preview toggles; live-debugging rendering; synthetic metric and log delivery; malformed syntax and duplicate-block rejection with the existing PID/revision unchanged; stale edit/apply conflicts; secret GET/error/preview canaries; reboot; Fleet unavailable on restart; upgrade; config restore into a clean fixture; uninstall preserving state/settings; migration; complete rollback. Telemetry proof starts with local test receivers and then uses dedicated Grafana Cloud test enrolment/labels; it never impersonates the production collector.

Inject failure at validation, promotion, restart, readiness and recovery. Verify boot with an interrupted transaction and package-hook invocation. Test package repository signature rejection, previous-package installation and next-release track selection before publishing a production feed. Unsupported platform scenarios must fail clearly, not appear green through skipped tests.

### Risks and acceptance limits

An outage can fill the firewall disk even with sensible retention settings. Qualify a dedicated, quota-limited dataset or separate volume for telemetry state before production. Keep the original mount path during migration if possible. The plugin checks and reports available capacity and never repartitions the firewall automatically. Demonstrate exhaustion and recovery while the firewall can still save configuration and recover the packages. A shared unbounded filesystem is unqualified for production. Remote publishers with root access remain trusted even with quotas.

Measure CPU, peak RSS, restart interruption, queue growth, cache and package footprint under normal workloads and sustained receiver failure. Record the actual firewall reserve, state quota, memory headroom and acceptable gap/loss window in the cutover plan using those results. Live approval requires measured peaks within those agreed limits. Failure to isolate storage, verify publisher trust or restore a compatible snapshot blocks cutover.

The [qualification log](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/qualification.md) records the development builds and guest results. A production handover also requires verification of the actual credential mapping, remote writers, service health and state storage on the target.

## Alternatives considered

- Depending on the upstream port would simplify maintenance. Its package is absent from the checked catalogues and the port lags the deployed version. Keep an updated source port as fallback if official binaries fail qualification.
- A full-file editor is flexible but forces administrators to author authentication and wiring by hand. Guided fields and block fragments preserve both common workflows and local flexibility.
- Retiring the existing tasks would break scheduled checks and callers. Adapters retain these interfaces while changing who writes settings and installs packages.
- Hybrid local and Fleet ownership could create duplicate pipelines and ambiguous recovery. Each mode has one pipeline owner.
- External-only secret storage would need a separate enrolment recovery mechanism. Use native update-only fields with private backups.

## Detailed Implementation Plan

Each stage may use multiple small PRs. Each runs CI and required review on its current commit. Steps 2–7 also update `justfile`, `.github/workflows/ci.yml`, `docs/testing.md`, `README.md` and this design when their tasks, checks or delivery status change. Paths within a named directory are relative to it. Keep the private adapter change list in its owning repositories.

### 1. Repository foundation and approved contract

Create `AGENTS.md`, `justfile`, `LICENSE`, `.gitignore`, `renovate.json`, `.github/workflows/ci.yml` and `docs/testing.md`. Update `README.md` with scope and third-party status. Commit `docs/design.md`. Use the shared `rknightion/.github` just-check, secret-scan and pr-metadata workflows (including actionlint and zizmor) pinned to a release commit. Require `ci-success` for portable and native CI and `pr-metadata-success` for metadata and acceptance evidence. Keep private lab state outside tracked paths.

Proof: `just --list`, formatting/lint checks and hosted CI on the exact PR head. Enable auto-merge only when review and holds are clear. Confirm main is green.

### 2. Runtime package and native smoke test

The standalone build, revision upgrade and retained-package recovery checks are implemented. Pair recovery and service coordination follow with the plugin. Check conflicting owners in the pre-install hook. On the target, a raw manifest conflicts array causes pkg to look up absent package IDs during a clean installation and fail its database transaction.

Before freezing the settings/service seams, add a small target-environment feasibility spike covering the two-phase Config lock/save API, service-user traversal and validation, PHP exec/environment handling, generation durability and daemon shutdown. Keep the spike's temporary harness outside production paths. A failed premise changes this design and gets reviewed before dependent implementation.

Create `packaging/upstream.json` for release, commit and archive/executable digests. Under `packaging/alloy-runtime/` add `manifest.json` for native metadata and conflicts, `pkg-descr`, `LICENSE`, `+PRE_UPGRADE` and `+POST_UPGRADE`. Add `tools/recover.php` for standalone rollback and `tools/package.php` to verify and stage inputs and run pkg create, and `tests/package_contract.php` to verify ownership and contents. Add a pinned FreeBSD 15.1 VM job to CI. Every build declares a compatible plugin schema range and runtime ABI in its manifest. The update adapter writes the intended package names, versions and digests to the maintenance record before pkg. For direct Firmware updates without a plan, the first pre-hook records the old pair and blocks launch. Each post-hook only records the installed component and schedules a single deferred reconciliation after the pkg transaction has ended. Never infer completion from hook order. After pkg exits, the waiter starts a fresh PHP interpreter so it cannot mix the old coordinator with a new renderer. The worker requires exclusive maintenance ownership, an idle package manager and a compatible installed pair verified against the release manifest. Incomplete or unknown combinations stay stopped. `tools/recover.php`, staged independently with the retained packages, is the explicit rollback command after pkg exits. Test both hook orders and interruption between them. Runtime hooks defer to the installed plugin coordinator if present, doing nothing on standalone installs. For runtime-only upgrades, the same worker revalidates active inputs and resumes the prior state. A paired transaction defers resume until the coordinator confirms both versions.

Proof: install/query/remove the runtime on the disposable target, execute version/validate, exercise the embedded HTTP UI, record architecture/hash/installed size. No rc service or automatic start belongs to this package.

### 3. Model, renderer and settings contract

The schema, typed patch handling, renderer and appliance settings API are implemented. Hosted CI uses the shared setup-just action with PHP 8.5. Native sections use JsonField. The update-only fields hold managed secrets separately.

Under `src/opnsense/mvc/app/` create `models/OPNsense/Alloy/Alloy.php`, `models/OPNsense/Alloy/Alloy.xml`, `models/OPNsense/Alloy/ACL/ACL.xml`, `controllers/OPNsense/Alloy/Api/SettingsController.php` and `library/OPNsense/Alloy/{Config.php,Renderer.php,Fragments.php,Candidates.php,Catalogue.php}`. No migration for initial schema 1.0.0. Before the Save test add `src/opnsense/scripts/OPNsense/Alloy/{control.php,launcher.php}` for validation under the service account, `src/opnsense/service/conf/actions.d/actions_alloy.conf` for the nonce action, and `packaging/os-alloy/+PRE_INSTALL.pre` for account setup. Stage these on the isolated fixture. Add `tests/fixtures/{fleet.json,local.json}`, `tests/{renderer.php,model_contract.php,api_secrets.php}` and `docs/api.md`.

Use `ApiControllerBase` with explicit routes and full-admin and write checks. GET `/api/alloy/settings/get` returns `{version:1,revision:"0",alloy:{...},is_set:{...}}` on a new model. POST set, validate, preview and blocks consume the same candidate. Example JSON for set is `{"expected_revision":"0","alloy":{"general":{"enabled":false,"stability":"public-preview"}}}`. Success returns `{"result":"saved","revision":"<uuid>"}`. Only set persists. Reject unknown keys. Return 403 denied, 409 stale or state conflict, 422 invalid with field keys and stable error codes, 503 backend unavailable. Never echo submitted values.

The following is the v1 catalogue. Fields are strings defaulting to empty unless specified. Use the defaults above. Durations are positive Alloy duration strings. Booleans, ports and order use JSON booleans and integers.

- `general` includes tracing_enabled (false), sampling_fraction (number, 0.1), send_traceparent (false) and tracing_outputs (local-only list of component references). Show the enable control even when the block is absent. Test the catalogue against the pinned logging, HTTP, debugging, tracing and remotecfg schemas as well as CLI flags. `general` also contains enabled, mode (fleet/local), stability, address, port, user, storage, log_level, log_format (logfmt), live_debugging, pprof, support_bundle, reporting (true), community (false), http_user, http_password, cert_ref, ca_ref, probe_cert_ref (required with client authentication), shutdown (60s), stop_timeout (90s), restart_delay (30s). Debugging, pprof and support bundle default false.
- `fleet` contains url, username, token, write_token, share_token (false), id, name, attributes (string map), poll (1m), ca_ref and trust acknowledgement. `metrics` and `logs` each have enabled (false), url, username, token, labels (string map). Metrics adds host and self (false), interval (60s), collectors (string list), textfile_dir and targets (address, labels, interval). Logs adds files (path, labels).
- `environment` rows hold name, value and scope (local/fleet/shared). `arguments` rows hold flag and typed value per A7. `customisations` rows hold target, order and text. Collections default empty. Partial updates merge UUID-keyed rows, null deletes a row, omission preserves it. Reject dangling overrides on deletion. Require explicit deletion of those overrides in the same request. Preserve inactive overrides. Reject duplicate order per target.
- Update-only values are tokens, passwords and environment values. Omitted or blank retains. A separate `clear` list of exact secret paths removes those leaves from the locked serialised subtree before save. Do not pass blanks to setValue to clear. Reject replacement plus clear and missing required secrets on enable. Verify clearing by reloading a fresh model.
- Reserve `opnsense_host`, `opnsense_self`, `opnsense_metrics`, `opnsense_logs` and `opnsense_<uuid_without_hyphens>` component labels. Block keys follow the generated parent plus block type, using a UUID segment for repeated sources, never an array offset. Root keys are base.logging, base.livedebugging, base.http, base.tracing, fleet.remotecfg, metrics.remote_write, metrics.host, metrics.self, metrics.targets.UUID, logs.files.UUID, logs.writer and local.additional. Source suffixes are exporter, discovery, target_relabel (before scrape), scrape, relabel (after scrape), match, source and process as applicable. Verify the two positions and optional tracing in separate fixture cases. Enumerate all nested keys from the renderer. Test reorder, mode switches and one-row changes without renaming other components.

Proof: standalone renderer fixtures validated by actual Alloy, Fleet suppression checks, guided local metrics/log chains, every block insertion point, escaped string/comment braces, duplicates and managed-secret canaries. Test two-phase save on target PHP/OPNsense, including a slow validator alongside an unrelated configuration save and a stale-revision conflict.

### 4. Service transactions and lifecycle

The installer chooses a free service UID and GID below 2000. OPNsense account synchronisation removes unconfigured accounts in the managed range, including automatically allocated groups. The native service widget is limited to status. Changes require the full-admin plugin API. The hook sources use the suffixes `.pre` and `.post` to distinguish pre-install, post-install, pre-deinstall and post-deinstall.

Add `src/opnsense/mvc/app/library/OPNsense/Alloy/Runtime.php`, `src/etc/rc.d/alloy`, `src/etc/inc/plugins.inc.d/alloy.inc` for service and log registration, `src/etc/rc.syshook.d/start/50-alloy` and `src/opnsense/mvc/app/controllers/OPNsense/Alloy/Api/ServiceController.php`. Extend step 3's launcher, control and actions with the service operations. Add `tests/lab/lifecycle.php` to interrupt each journal phase and assert pointer, process identity, saved/active revision and reported status.

Use ApiControllerBase to avoid inherited service actions. GET status returns sanitised state. Admin POST apply, start, stop, restart and moveStorage require expected revision and a request UUID. Enqueue a private job by nonce with configd, return HTTP 202 with the operation ID and poll status by ID. When a state decision is required, settings Validate returns a short-lived, single-use opaque plan ID for the candidate and proposed new state UUID. Bind it privately to the previous identity, full candidate digest and expected revision. Set takes `state_plan` and `state_action` (fresh, or retain only for an operator-confirmed opaque edit) and saves the selected UUID with the acknowledged identity. Apply or boot uses a fresh empty UUID child beneath the approved state root only after stopping. Check its identity marker, reject prior content and record the old location for rollback. Publish an empty, staged directory by rename only after recording its device and inode privately. An interrupted allocation can resume on Apply only if the recorded directory is still empty and unchanged. No queue copying. An unchanged account with a token rotation retains its UUID without a plan. Test switching accounts offline and rotating a token. Persist the request digest, progress and final result for 24 hours. Same-ID retries return the existing operation, differing payloads conflict. Disconnects do not cancel work. A lost worker leaves the journal for recovery.

Create `packaging/os-alloy/{manifest.json,pkg-descr,+PRE_INSTALL.pre,+POST_INSTALL.post,+PRE_DEINSTALL.pre,+POST_DEINSTALL.post}`. Map logical upgrade phases to pkg installation hooks with the upgrade indicator. For offline builds, stage the contents of src under /usr/local and invoke native pkg create with plugin annotations and scripts matching the target plugin machinery. Retain upstream-compatible metadata for catalogue review. Set tier 4, dependency on alloy-runtime and reject conflicting service owners. Before unpacking, reject unmanaged service paths, conflicting owners and unexpected active processes. A journalled import must have reserved the old paths first. Test direct installation against an unmanaged collector, preserving its startup file, PID and state on refusal. Plugin install creates a locked account if absent, registers configd and initialises disabled. Upgrade backs up and coordinates the pair. Uninstall stops and retains state. The runtime upgrade hooks use the same marker to avoid double starts. Build two lab revisions of both packages from the same inputs using separate pkg revision numbers and a test-only model migration in `tests/fixtures/Upgrade.php`. Also qualify an actual version transition before shipping an updated binary.

Proof: actual configd-to-renderer-to-validator-to-service behaviour, rejection without PID change, service-user file access, stop-before-promotion, failed-stopping without a second writer, readiness tied to the new PID, failure recovery, bounded crash rate, stale locks/PIDs, reboot and hooks. Test package-upgrade failure and later package rollback separately from configuration rollback. Exercise writer/readers together, not just library unit tests.

### 5. Native UI and API parity

Implemented with native forms, an offline browser exercise and a disposable guest HTTPS transport for checking a real saved edit and readback.

Add `src/opnsense/mvc/app/controllers/OPNsense/Alloy/IndexController.php` and adjacent `forms/general.xml`, `forms/fleet.xml`, `forms/metrics.xml`, `forms/logs.xml` and `forms/advanced.xml`. Add `src/opnsense/mvc/app/models/OPNsense/Alloy/Menu/Menu.xml`, `src/opnsense/mvc/app/views/OPNsense/Alloy/index.volt` and `src/opnsense/www/js/alloy.js`. Extend the ACL. Reuse native form helpers and the catalogue. Keep stability and debugging visible and disable local pipeline controls in Fleet mode.

Proof: real OPNsense browser/API sessions configure both modes; synthetic credentials stay masked; stopped-service settings work; compare the same mode, block keys and non-secret generated fields after projecting the runtime output through the redaction rules. Separately assert that credentials and fragment bodies are absent. Capture public-safe screenshots from the disposable VM, with no credentials or private infrastructure visible.

### 6. Migration, adapters and lifecycle qualification

Create `tools/migrate.php`, `tests/migration/{legacy.php,interrupt.php}`, `tests/lab/acceptance.php`, `docs/migration.md`, and `docs/operations.md`. Extend the current private configuration task to call this API and the current upgrade workflow to use pkg, preserving the legacy branch until cutover. Those files stay in their separate owning repositories and require their own review.

Proof: copy the recognised legacy layout with synthetic secrets and distinct lab identity, preserve state/ownership, interrupt migration, restore all files/environment/state, verify delivery before/after and rollback. Complete the acceptance ledger for install, reboot, upgrade, restore and uninstall. Do not close the original migration objective on package build alone. Interrupt each recorded handover phase. Verify the marker permits only the expected writer after recovery.

### 7. Distribution and handover

Both FreeBSD runtime builds verify the same upstream archive. Package creation checks the rendered hooks before invoking pkg. The portable release test uses a disposable key and synthetic packages to check the archive contents and checksums.

Use the [publishing guide](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/publishing.md) to build a candidate, qualify it
on the target OPNsense track, then authorise the exact archive for publication.
FreeBSD CI checks the catalogue with a disposable key and rejects an unrelated
fingerprint in a clean package database. Repeat checks against the hosted
catalogue before switching an existing installation to it.

Record bootstrap, fresh install, pair upgrade, trust rejection, model and
queue restore, and package rollback on a disposable appliance. Retain the
working pair and matching stopped-state snapshot before a live transition.

## Public sources

### Binary and distribution

- B1: [Port Makefile at checked revision](https://github.com/opnsense/ports/blob/5dee4a54b55e0271e61b742e865ecc2138af4599/sysutils/alloy/Makefile).
- B2: [Port on the checked 26.7 branch](https://github.com/opnsense/ports/blob/1fe3e53b99ff5605faa0638022fcf1a02dd4bbfe/sysutils/alloy/Makefile).
- B3: [Grafana Alloy 1.23.0 release and assets](https://github.com/grafana/alloy/releases/tag/v1.23.0).
- B4: [OPNsense 26.7 standard package index](https://pkg.opnsense.org/FreeBSD:15:amd64/26.7/latest/All/).
- B5: [OPNsense 26.7 auxiliary package index](https://pkg.opnsense.org/FreeBSD:15:amd64/26.7/aux/All/).
- B6: [26.7 port build selection](https://github.com/opnsense/tools/blob/d09d82d9f3659b0336fc1d06149f6e9d8b5ff308/config/26.7/ports.conf).
- B7: [Port rc script](https://github.com/opnsense/ports/blob/5dee4a54b55e0271e61b742e865ecc2138af4599/sysutils/alloy/files/alloy.in).
- B8: [Port package file list](https://github.com/opnsense/ports/blob/5dee4a54b55e0271e61b742e865ecc2138af4599/sysutils/alloy/pkg-plist).
- B9: [Grafana Alloy licence](https://github.com/grafana/alloy/blob/79c9f9a8a312938a5652662fea82b92b7e69f752/LICENSE).
- B10: [OPNsense build tools](https://github.com/opnsense/tools/blob/d09d82d9f3659b0336fc1d06149f6e9d8b5ff308/README.md), [Poudriere](https://docs.freebsd.org/en/books/handbook/ports/#ports-poudriere), [pkg repository generation/signing](https://man.freebsd.org/cgi/man.cgi?query=pkg-repo&sektion=8&manpath=FreeBSD+15.1-RELEASE+and+Ports.quarterly).

### OPNsense integration

- O1: [Official MVC worked example](https://docs.opnsense.org/development/examples/helloworld.html), [models](https://docs.opnsense.org/development/frontend/models_design.html), [configd](https://docs.opnsense.org/development/backend/configd.html).
- O2: [Telegraf at the target release](https://github.com/opnsense/plugins/tree/79dbe8caaa0445850861a360923566638a10ec7f/net-mgmt/telegraf), [node_exporter at the target release](https://github.com/opnsense/plugins/tree/79dbe8caaa0445850861a360923566638a10ec7f/sysutils/node_exporter).
- O3: [26.7.11 service controller](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/mvc/app/controllers/OPNsense/Base/ApiMutableServiceControllerBase.php).
- O4: [26.7.11 template renderer](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/service/modules/template.py).
- O5: [26.7.11 update-only field](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/mvc/app/models/OPNsense/Base/FieldTypes/UpdateOnlyTextField.php).
- O6: [ACLs](https://docs.opnsense.org/development/components/acl.html), [menus](https://docs.opnsense.org/development/components/menusystem.html), [startup](https://docs.opnsense.org/development/backend/autorun.html), [model migrations](https://docs.opnsense.org/development/frontend/models_migrations.html).
- O7: [Git configuration backups](https://docs.opnsense.org/manual/git-backup.html), [HA](https://docs.opnsense.org/manual/hacarp.html).
- O8: [Plugin packaging machinery](https://github.com/opnsense/plugins/blob/deb9d4f040d5ee95e36a19c1c679d9791a13e4b8/Mk/plugins.mk).
- O9: [Named community repository](https://github.com/guismojames/opnsense-plugin-alloy).
- O10: [Exporter proposal and maintainer response](https://github.com/opnsense/plugins/pull/5216#issuecomment-3901872720).

- O11: [Upstream contribution requirements](https://github.com/opnsense/plugins/blob/deb9d4f040d5ee95e36a19c1c679d9791a13e4b8/CONTRIBUTING.md).
- O12: [OPNsense support tiers](https://docs.opnsense.org/support.html).
- O13: [Backend command transport](https://github.com/opnsense/core/blob/824668d682f8b02f56530f692468477d4de33e0b/src/opnsense/mvc/app/library/OPNsense/Core/Backend.php), [configd handler](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/service/modules/processhandler.py).
- O14: [OPNsense settings save and full-admin checks](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/mvc/app/controllers/OPNsense/Base/ApiMutableModelControllerBase.php).
- O15: [OPNsense Config lock, reload and persistence](https://github.com/opnsense/core/blob/92892df20aa292957c5609b75c0d7c2bfd29ada6/src/opnsense/mvc/app/library/OPNsense/Core/Config.php).

### Alloy runtime

- A1: [Configuration validation and limits](https://grafana.com/docs/alloy/latest/reference/cli/validate/).
- A2: [Runtime flags and reload behaviour](https://grafana.com/docs/alloy/latest/reference/cli/run/).
- A3: [HTTP health/readiness/reload endpoints](https://grafana.com/docs/alloy/latest/reference/http/).
- A4: [Remote configuration and identity](https://grafana.com/docs/alloy/latest/reference/config-blocks/remotecfg/).
- A5: [Live debugging](https://grafana.com/docs/alloy/latest/reference/config-blocks/livedebugging/), [logging](https://grafana.com/docs/alloy/latest/reference/config-blocks/logging/).
- A6: [Remote-cache startup fix merged for Alloy 1.23](https://github.com/grafana/alloy/pull/7808).
- A7: [Alloy 1.23.0 runtime option inventory](https://github.com/grafana/alloy/blob/v1.23.0/docs/sources/reference/cli/run.md).
- A8: [Alloy 1.23.0 HTTP authentication and TLS](https://github.com/grafana/alloy/blob/v1.23.0/docs/sources/reference/config-blocks/http.md), [internal tracing](https://github.com/grafana/alloy/blob/v1.23.0/docs/sources/reference/config-blocks/tracing.md).

### Home Assistant reference

- H1: [Home Assistant Alloy add-on](https://github.com/BroTEK-Solutions/ha-addons/tree/b1bc19aa4c5825d290173f5201aeed0bdddcd745/alloy), [generator](https://github.com/BroTEK-Solutions/ha-addons/blob/b1bc19aa4c5825d290173f5201aeed0bdddcd745/alloy/rootfs/usr/share/alloy/generate-config.sh), [settings model](https://github.com/BroTEK-Solutions/ha-addons/blob/b1bc19aa4c5825d290173f5201aeed0bdddcd745/alloy/ui/config.go). Patterns informed the requirements; no source code was copied.

*Drafted with EGM*
