# Testing the plugin

For the same PHP style check as CI, install PHP_CodeSniffer at the version
printed by `just --evaluate phpcs_version`. Run `just style-php /path/to/core`
with an OPNsense core checkout. CI uses the rules from 26.7.11 for the plugin
directories `src/etc/inc` and `src/opnsense`. This check needs the external
checkout and runs separately from `just check`.

Run `just check-editor /path/to/core` to exercise the editor in headless Chrome.
The second argument can specify a different Chrome executable. CI supplies
the same core version for both checks. The page uses synthetic data and the
core browser libraries with network requests disabled. It checks keyboard
focus, validation, service actions and translated text with reordered values
and literal markup. It uses portable XML controls. The native guest exercise
below also tests the Volt templates and authenticated API.

Run `just lab-telemetry` on the isolated guest with the packaged runtime. It starts its own short-lived collector and synthetic Fleet, metrics and log receivers on loopback. It verifies both writers and a successful Fleet fetch, then returns HTTP 503 and checks the failure counter and retained fetch timestamp. The authenticated API check exercises a separate status-only principal.

Run `just check` with PHP 8.5, Node.js, just, ShellCheck and GNU tar. On macOS and FreeBSD, install GNU tar as `gtar`. The portable checks cover committed whitespace, conflict markers, every tracked XML and JSON file, shell scripts, package hooks, access rules, service defaults and secret updates. They also build the three release archives from synthetic packages, inspect their contents and checksums, and reject a changed package.

The tests exercise Fleet suppression, local pipelines, the trust acknowledgement and block additions. The FreeBSD guest checks the rendered package hooks, CLI inventory and both renderers against the installed release. Pull requests also run secret scanning and metadata checks on GitHub-hosted runners.

## Required checks

`ci-success` requires the portable suite, both secret scanners and the FreeBSD package job. `pr-metadata-success` requires PR hygiene and acceptance evidence. Editing a PR description reruns only the metadata workflow. Keep both check names stable for the repository ruleset.

## Native qualification

The [qualification log](qualification.md) records the observed results and package digests for the published pair and development builds.

Use `just verify-runtime /path/to/alloy-freebsd-amd64.zip` to check both upstream
digests locally. In a **clean disposable FreeBSD 15.1 amd64 guest** with bash,
just, PHP 8.5, pkg and root certificates, run `just package-runtimes` as root.
It downloads one archive and verifies it for both builds. For an offline test,
pass the same local archive path to `just package-runtime` and `just package-next-runtime`.
Run `just package-plugin` to build the matching OPNsense service package. Then run `just native-test`. This
installs the package, checks file ownership and version, tests successful and
failed validation, queries the embedded UI through a loopback socket and removes the package.
The VM job upgrades the runtime to the next revision after the one in
`packaging/revision.json` and recovers the retained original. It repeats the
ownership, digest and HTTP checks after each transaction. The throwaway build
stays out of the candidate and published catalogue.

Run `just catalogue-test` on the same FreeBSD builder with PHP filter, ctype and OpenSSL installed. This makes a lab bundle from the base packages, signs its catalogue with a disposable key, queries the pair through pkg and rejects a different fingerprint with a fresh database. It uses local file transport. See the [distribution guide](distribution.md) for the separate HTTPS and installation checks.

Use a disposable OPNsense 26.7 guest with FreeBSD 15 amd64. Record the exact firmware, runtime and package digests with each result. Keep workstation paths, guest identifiers and credentials out of reports.

Before release, demonstrate fresh installation, UI and API parity, collector enrolment, metrics and log delivery, bad settings rejection, restart recovery, upgrade, reboot, restore and removal. Rehearse importing and rolling back an unmanaged installation with synthetic inputs. Include cold Fleet startup with a warm cache and an unavailable server. The [design](design.md) defines the failure cases and limits.

## Offline acceptance

The lifecycle test checks that a fresh CLI status process can identify the running collector without loading the legacy configuration. To compare timings, alternate the old and new control scripts on the same isolated guest with the same installed libraries. Check the exit code and process state each time. Discard warm-up runs and report the median and 95th percentile separately for running and stopped collectors.

Use a disconnected, disposable OPNsense 26.7 amd64 guest. The checks change settings and start a collector.

1. Start from a cold clone with inherited identities removed, external interfaces disconnected and loopback available. Disable automatic start and backup of the clone on the host. Keep a clean snapshot. Check the installed release with `opnsense-version -a`, `freebsd-version -ku` and `php -v`. The target is FreeBSD 15.1 amd64 with PHP 8.5 and pcntl.
2. Stage the reviewed `alloy-runtime` and `os-alloy` packages and the matching source tree. Record the commit, package versions and SHA-256 digests. Install both local packages together as root with `pkg add`, runtime first. Use a fresh guest without a legacy collector. Check `pkg info alloy-runtime os-alloy`, `service configd status`, `id alloy` and `service alloy status`. The last command should report stopped. Keep TCP port 12345 free on loopback. The guest needs bash, just and writable space under `/var/db`.
3. As root, from the staged source directory, run the commands below in order. No external receiver, network access, compiler or additional PHP extension for decompression is needed.

```sh
just lab-acceptance
just lab-lifecycle
```

**Acceptance** requires the initial disabled model at revision `0`. It validates a synthetic Fleet bootstrap without saving or enrolling it, then saves a local model and checks that Save left the process stopped. It queues Apply through configd. One ephemeral loopback port serves a synthetic Prometheus target and receives both writes. The check decodes the Snappy-compressed protobuf messages and requires the expected credentials, a sample of `alloy_lab_value` equal to `17.25`, a matching file-log line and the same unique `lab_run` label on both. It compares the active file with the saved render, checks secret masking and rejects bad syntax and duplicate blocks. A repeated Apply must preserve the PID and generation.

**Lifecycle** needs the ready local collector left by acceptance. It saves a logging change and recreates the durable prepared, stopping, stopped, promoted and starting states. Each recovery must restore the old generation, start a new child, keep the saved edit pending and report the rejected revision. The final cases check another boot, a newer save and committed cleanup without a restart. This tests recovery from recorded states. It does not simulate a torn filesystem write or an actual power cut.

The receiver exits after the first command. The synthetic collector keeps running for the second command and can queue retries. Run both promptly, then stop Alloy with `service alloy stop`. If you plan to run the authenticated API or reboot checks below, keep the guest isolated for those checks. Discard it or revert its clean snapshot afterwards. Revert before repeating acceptance. Never point this fixture at another tenant. Record pass or failure and the stage reached. Do not publish the private store, payloads or raw logs. Qualify browser and API access, real reboot, package replacement, restore, uninstallation, Fleet outage and end-to-end cloud delivery separately.

## Authenticated API check

On the disposable guest after the lifecycle test, stop the collector. Run `just lab-api`. Only this PHP CLI invocation enables the HTTP wrapper. The script uses temporary accounts and verifies HTTPS against the configured WebGUI certificate over loopback. It restores the synthetic settings under a new pending revision and removes the accounts. Only use this on an isolated guest with an HTTPS WebGUI and synthetic settings.

## Reboot and restore

Reboot the disconnected acceptance guest after saving the fixture. Confirm the Alloy account and group still resolve, the service is ready and the active revision matches the saved revision. OPNsense synchronises local accounts at boot. A service ID in its managed range can disappear. Run `just lab-restore` on that guest alone. The test changes the synthetic log level and token, restores only the old Alloy model, checks for a stale generation, then exercises boot reconciliation and verifies state continuity. It does not import a whole appliance backup.

If you interrupt an operation on the isolated guest, run `/usr/local/opnsense/scripts/OPNsense/Alloy/control.php recover` to reconcile an uncommitted journal. A restored prior process reports `failed-restored` and a non-zero exit because the proposed operation failed. Verify the active revision, readiness and destination.

## Migration and rollback

On a separate clean, disconnected guest build both base packages, then run `just lab-migration`. Revert to a clean snapshot before `just lab-migration daemon`. The daemon fixture reproduces a wildcard listener and refuses active links. Both tests require PHP pcntl and OpenSSL. Each starts a temporary Fleet server and receivers on loopback, checks labelled telemetry before and after the handover, rolls back and checks delivery again. Keep fixture logs private. Revert the guest after each test. The [migration procedure](migration.md) describes the two separate confirmations.

To test the custom destination, mount the guest's dedicated storage at `/alloy-queue` and set `ALLOY_LAB_STORAGE=/alloy-queue/collector` for `just lab-migration daemon`. The original and restored launchers briefly bind the wildcard listener, so disconnect all guest NICs before starting. The fixture serves a separate remote pipeline for each phase and checks labelled metrics and log lines before accepting the writer change, after Apply and after rollback. The supervised exercise also restarts Alloy with a warm cache while the simulated Fleet service returns HTTP 503. It requires a fresh scrape and matching remote write. Both exercises model an interruption of the inner Apply journal before rollback. Revert the guest snapshot after the run.

To test a locally built migration kit, use `just migration-stage /root/alloy-handover` with the verified pair in `dist`. The receipt binds the local tools to those packages. It does not authenticate the inputs. Run `just migration /root/alloy-handover preflight` before following the [handover procedure](migration.md#handover-and-delivery) in the staged directory.

## Settings page

On the disposable guest, run `just lab-page > /tmp/alloy-ui.html` and transfer only the resulting synthetic page to your development machine. For a portable form check pass the matching core tree's `src/opnsense` directory to `just lab-page`. Open the result in a browser. Require the passed result and record whether the form was native Volt or portable XML. This first exercise substitutes API responses. It checks multiline labels and Fleet attribute names containing equals signs. These maps use a JSON object in the editor to preserve their values. It also loads targets with inherited intervals and block additions with an implicit order of zero.

To check a real save, stop Alloy after the isolated acceptance exercise. Use the native page and the same commit in the guest. Run `just lab-browser /path/to/chrome /path/to/alloy-ui.html /path/to/transport`. The executable transport accepts one argument and must run `php -d allow_url_fopen=1 tests/lab/browser.php --disposable-guest "$1"` in the guest checkout. Pass the argument literally. Return the guest's JSON stdout and exit status. Keep all NICs disconnected and use a hypervisor guest channel. Do not log the request or response.

The editor can unlock while the status panel is still loading. The test waits for the status read to finish before checking the stopped state. It compares the saved block list with an independent API request and rejects a redundant block request from the browser.

The browser changes stability and live debugging, then checks the new revision and masked fields. A temporary guest account calls the authenticated WebGUI API over verified loopback HTTPS. The test restores the original synthetic settings and removes temporary accounts. This tests the form, validation, save and readback. It does not test the interactive WebGUI sign-in flow.
