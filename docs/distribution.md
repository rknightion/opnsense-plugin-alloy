# Distribution and qualification

The supported track is OPNsense 26.7 on FreeBSD 15 amd64 with PHP 8.5 and pcntl.
This is an independent Tier 4 plugin. The catalogue is a project site on
[GitHub Pages](https://rknightion.github.io/opnsense-plugin-alloy/26.7/FreeBSD-15-amd64/).
Use the [GitHub Releases page](https://github.com/rknightion/opnsense-plugin-alloy/releases)
for versioned package archives, the trust bootstrap and offline recovery files.
The first public release tag is `v1.0.0_1`, with `os-alloy` 1.0.0_1 and
`alloy-runtime` 1.23.0_1.

## Install from GitHub Pages

Use these steps on a fresh appliance. Rehearse the
[legacy handover](migration.md) before replacing an unmanaged Alloy collector.
If both packages are already installed, follow the [upgrade procedure](#planned-upgrades)
and keep your current installer and trust configuration available until the
new feed is verified.

Check the actual appliance version and architecture with `opnsense-version -a`,
`freebsd-version -ku`, `uname -m` and `php -v`. Use only the supported track.
Qualify a new OPNsense release family separately, even when the FreeBSD ABI is
the same. Before upgrading to an unsupported track, stop Alloy, back up its
configuration and stopped state, and disable the Alloy repository. Wait for
compatible packages and keep the appliance ABI as reported.

Download `alloy-bootstrap.tar.gz` and `SHA256SUMS` from the selected GitHub
release. Compare the result of `sha256 -q alloy-bootstrap.tar.gz` with its entry
in `SHA256SUMS` before extracting. Verify the signing fingerprint independently
against this value before installing the trust files.

```text
795a9670a861675cc7fa8639b4af1f35cb46706f3f9d9e8e2e79710eca3e811f
```

From a private staging directory containing the verified bootstrap archive,
run the following as root in `sh`. Keep the repository definition in a
separate directory so upgrades use this feed explicitly.

```sh
set -eu
tar -xzf alloy-bootstrap.tar.gz
printf '%s\n' 'function: sha256' \
    'fingerprint: "795a9670a861675cc7fa8639b4af1f35cb46706f3f9d9e8e2e79710eca3e811f"' > Alloy.expected
cmp Alloy.expected bootstrap/trusted/Alloy
cat > Alloy.conf.expected <<'EOF'
Alloy: {
    url: "https://rknightion.github.io/opnsense-plugin-alloy/26.7/FreeBSD-15-amd64",
    enabled: true,
    signature_type: "fingerprints",
    fingerprints: "/usr/local/etc/pkg/fingerprints/Alloy"
}
EOF
cmp Alloy.conf.expected bootstrap/Alloy.conf
trust=/usr/local/etc/pkg/fingerprints/Alloy
repos=/usr/local/etc/pkg/alloy-repos
test ! -e "$trust"
test ! -L "$trust"
test ! -e "$repos"
test ! -L "$repos"
install -d -m 0755 "$trust/trusted" "$trust/revoked" "$repos"
install -m 0644 bootstrap/trusted/Alloy "$trust/trusted/Alloy"
install -m 0644 bootstrap/Alloy.conf "$repos/Alloy.conf"
pkg -R "$repos" update -f -r Alloy
pkg -R "$repos" rquery -U -r Alloy '%n %v'
```

Check for any signature or fetch error and confirm the query lists the exact
approved pair. pkg can report a trust failure even when `pkg update` exits
zero. Keep fingerprint verification enabled. Once the package versions match
the release you chose, install the plugin. pkg installs its runtime dependency
from the same signed repository.

```sh
pkg -R /usr/local/etc/pkg/alloy-repos install -U -r Alloy os-alloy
pkg info alloy-runtime os-alloy
```

The package refreshes the OPNsense menu and privilege caches on installation,
upgrade and removal. Reload the WebGUI to see the new pages. Open
**Services → Grafana Alloy → Settings**. Review the settings, validate,
save and explicitly Apply. Verify readiness and data arriving at the receivers.

## Recovery packages

After installation, a worker waits for pkg to exit and retains the installed
pair in `/var/db/alloy-plugin/private/packages/`. It checks the installed
files, uses `pkg create` if an archive is missing and verifies the package
names, versions, ABI and file checksums before writing `receipt.json`.
These local archives are for recovery on this appliance. Keep the signed
release and its manifest separately.

Before a direct Firmware update, make sure the worker has finished. If
installation was interrupted, rerun the following command with pkg idle.
It reuses valid archives and reports an error if installed files have changed.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php retain-current
```

For an older installation without `retain-current`, follow the
[manual retention procedure](operations.md#package-replacement-rehearsal)
once before the first upgrade. A running package transaction cannot create
its own rollback pair. The pre-upgrade hook needs the receipt on disk.

## Planned upgrades

Refresh and query the repository explicitly. Review the exact target pair,
check available space and keep the current and target archives with their
manifest digests. Back up the configuration and matching stopped queue.

For a planned update, use a new root-owned private directory containing the two
verified target packages and their release manifest. Run the installed helper
with `php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php plan /root/verified-target`.
The planner verifies or retains the installed pair, then checks that both
target packages support the installed model schema before stopping Alloy.
Direct Firmware updates check each package as its pre-upgrade hook runs.
Check both names, versions and SHA-256 values returned in the JSON plan.
Pass the returned `id` as `ALLOY_PLAN_ID` in the environment of a single
`pkg install -U -y` process. Pass both private `packages[NAME].path` values from
the plan as separate arguments. Use the exact copies in the plan to keep a
concurrent publication from changing the transaction. Start within 15 minutes.
To abandon a pending plan, run
`php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php cancel-plan ID`
with its returned ID. The next plan clears an expired pending plan.

After pkg exits, wait for maintenance to clear. Successful reconciliation
retains the new pair for the next upgrade. A completed rollback retains the
restored pair instead. Both paths remove the temporary plan directory.
The next plan or retention command retries interrupted cleanup and preserves
the separate recovery snapshots. Confirm the previous active revision,
pending edits, queue, running state and receiver delivery. Rehearse rollback
with the matching retained pair, model and stopped-state snapshot.

For a legacy handover, verify `alloy-migration.tar.gz` against the release
checksums and check the manifest and package digests independently. Extract it
into a new root-owned directory with mode 0700 on persistent storage. Set the
same permissions on the extracted `release/` directory. Run
`php migrate.php preflight` there before the
[handover](migration.md#stage-and-inspect). The importer records private
recovery material there during the handover. Keep it protected and archive the
original release separately.

## Publish a release

1. For a new build, increment the shared package revision in `packaging/revision.json` so both packages advance. Check the resulting versions with `pkg version -t`. Dispatch `release.yml` on `main`. The build runs FreeBSD package and
   catalogue checks and produces `alloy-candidate-<commit>` with the
   `release/` bundle and signing inputs under `index/`. The source commit
   and the upstream and package digests are recorded in `release/manifest.json`.
2. Qualify those exact packages. Record the source commit, manifest SHA-256,
   package sizes, signed repository checks, install, paired upgrade, rollback,
   and telemetry and capacity results on an appliance. Use the
   [qualification log](qualification.md) and [operations guide](operations.md)
   to record the proof.
3. Dispatch `publish.yml` on the same `main` commit. Pass the qualifying run
   ID as `candidate_run` and the approved SHA-256 of `release/manifest.json`
   as `manifest_sha256`. Use the protected `alloy-signing` environment to
   authorise the job. It uses GitHub OIDC to authenticate to OpenBao and verifies
   the signed catalogue with native pkg before deploying the Pages site.
4. Check the live HTTPS catalogue from a disposable OPNsense guest. Confirm the
   intended pair installs with the pinned fingerprint and that a fresh client
   given an unrelated fingerprint reports a trust failure and sees no
   packages. Confirm a new package upgrade whenever the track advances.

GitHub Releases records the complete `os-alloy` package version, including pkg
revision, in the tag. A release archives these files.

| File | Contents |
| --- | --- |
| `alloy-bootstrap.tar.gz` | `bootstrap/Alloy.conf`, `bootstrap/trusted/Alloy` and `bootstrap/revoked/` |
| `alloy-repository.tar.gz` | The signed `www/` tree with the compatible package pair |
| `alloy-migration.tar.gz` | `release/` with the packaged importer and matching package pair |
| Both `.pkg` files | The exact runtime and plugin packages |
| `manifest.json` and `SHA256SUMS` | Build provenance and file digests |

Keep the current and previous qualified pairs with their signed catalogues,
public trust files and qualification records. Use a fresh output directory
for each version and keep each published archive fixed. GitHub Actions
candidates have limited retention. Keep release files in GitHub Releases and
retain the deployed appliance's stopped-state snapshot separately.

## Build and sign offline

Use a clean checkout of the reviewed commit on FreeBSD 15.1 amd64, with PHP
8.5, its filter and ctype extensions, pkg, OpenSSL, git, bash and just. Both
packages record the source commit in `alloy_source_commit`. For a verified
source archive without Git metadata, export its full 40-character commit as
`GITHUB_SHA`. Keep it set through building, bundling and signing.

```sh
just package-runtime
just package-plugin
just package-next-runtime
just native-test
just catalogue-test
just release-bundle
```

The extra runtime revision in this local sequence exercises package replacement.
Check the selected track with `just release-track 26.7 FreeBSD:15:amd64`. Verify
the manifest's origin and the exact file digests before signing. Use a
protected RSA key on a trusted FreeBSD signing host. Keep it outside the
workspace, bundle and output directories. Pass the hostname or hostname and
single project name as the last argument.

```sh
just sign-catalogue release signed-output "$KEY_PATH" "$CATALOGUE_HOST"
```

The tool checks provenance and copies the matching pair. Its signatures use
the [FreeBSD pkg external signing protocol](https://man.freebsd.org/cgi/man.cgi?query=pkg-repo&sektion=8).
The output separates the signed `www/` tree from the `bootstrap/` trust
material. Publish only the files intended for distribution and deliver the
expected public-key fingerprint independently. The native catalogue check
uses isolated databases and a local file transport. Use a disposable guest to
verify HTTPS, trust and package transitions before changing a live collector.
