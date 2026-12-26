# Testing the plugin

Run `just lab-telemetry` on the isolated guest with the packaged runtime. It starts its own short-lived collector and synthetic Fleet, metrics and log receivers on loopback. It verifies both writers and a successful Fleet fetch, then returns HTTP 503 and checks the failure counter and retained fetch timestamp. The authenticated API check exercises a separate status-only principal.

Run `just check` with PHP 8.5, Node.js and just. The tests exercise Fleet suppression, local pipelines, credential handling, the trust acknowledgement and block additions. The FreeBSD guest checks the CLI inventory and both renderers against the installed release. The foundation checks cover task formatting, configuration syntax and the machine-readable task list. Pull requests also run workflow linting, secret scanning and metadata checks on GitHub-hosted runners.

## Required checks

`ci-success` requires the portable suite, both secret scanners and the FreeBSD package job. `pr-metadata-success` requires PR hygiene and acceptance evidence. Editing a PR description reruns only the metadata workflow. Keep both check names stable for the repository ruleset.

## Native qualification

The [qualification log](qualification.md) records the observed results and package digests for the published pair and development builds.

Use `just verify-runtime /path/to/alloy-freebsd-amd64.zip` to check both upstream
digests locally. In a **clean disposable FreeBSD 15.1 amd64 guest** with bash,
just, PHP 8.5, pkg and root certificates, run `just package-runtime` as root.
Run `just package-plugin` to build the matching OPNsense service package. Pass the archive path to the runtime task to build offline. Build a throwaway upgrade using
`just package-next-runtime` with the same source. Then run `just native-test`. This
installs the package, checks file ownership and version, tests successful and
failed validation, queries the embedded UI through a loopback socket and removes the package.
The VM job upgrades the runtime to the next revision after the one in
`packaging/revision.json` and recovers the retained original. It repeats the
ownership, digest and HTTP checks after each transaction. The throwaway build
stays out of the candidate and published catalogue.

Run `just catalogue-test` on the same FreeBSD builder with PHP filter, ctype and OpenSSL installed. This makes a lab bundle from the base packages, signs its catalogue with a disposable key, queries the pair through pkg and rejects a different fingerprint with a fresh database. It uses local file transport. See the [distribution guide](distribution.md) for the separate HTTPS and installation checks.

Use a disposable OPNsense 26.7 guest with FreeBSD 15 amd64. Record the exact firmware, runtime and package digests with each result. Keep workstation paths, guest identifiers and credentials out of reports.

Before release, demonstrate fresh installation, UI and API parity, collector enrolment, metrics and log delivery, bad settings rejection, restart recovery, upgrade, reboot, restore and removal. Rehearse importing and rolling back an unmanaged installation with synthetic inputs. Include cold Fleet startup with a warm cache and an unavailable server. The [design](design.md) defines the failure cases and limits.

Use the [offline appliance acceptance procedure](operations.md) to exercise configuration, delivery and journal recovery. Passing CI alone does not qualify a release.

## Migration and rollback

On a separate clean, disconnected guest build both base packages, then run `just lab-migration`. Revert to a clean snapshot before `just lab-migration daemon`. The daemon fixture reproduces a wildcard listener and refuses active links. Both tests require PHP pcntl and OpenSSL. Each starts a temporary Fleet server and receivers on loopback, checks labelled telemetry before and after the handover, rolls back and checks delivery again. Keep fixture logs private. Revert the guest after each test. The [migration procedure](migration.md) describes the two separate confirmations.

## Settings page

On the disposable guest, run `just lab-page > /tmp/alloy-ui.html` and transfer only the resulting synthetic page to your development machine. For a portable form check pass the matching core tree's `src/opnsense` directory to `just lab-page`. Open the result in a browser. Require the passed result and record whether the form was native Volt or portable XML. This first exercise substitutes API responses. It checks multiline labels and Fleet attribute names containing equals signs. These maps use a JSON object in the editor to preserve their values. It also loads targets with inherited intervals and block additions with an implicit order of zero.

To check a real save, stop Alloy after the isolated acceptance exercise. Use the native page and the same commit in the guest. Run `just lab-browser /path/to/chrome /path/to/alloy-ui.html /path/to/transport`. The executable transport accepts one argument and must run `php -d allow_url_fopen=1 tests/lab/browser.php --disposable-guest "$1"` in the guest checkout. Pass the argument literally. Return the guest's JSON stdout and exit status. Keep all NICs disconnected and use a hypervisor guest channel. Do not log the request or response.

The browser changes stability and live debugging, then checks the new revision and masked fields. A temporary guest account calls the authenticated WebGUI API over verified loopback HTTPS. The test restores the original synthetic settings and removes temporary accounts. This tests the form, validation, save and readback. It does not test the interactive WebGUI sign-in flow.
