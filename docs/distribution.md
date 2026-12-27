---
description: Check your OPNsense appliance, verify the signing fingerprint and install the Grafana Alloy plugin and runtime from the signed package feed.
kind: guide
reader: operator
---

# Install Grafana Alloy on OPNsense

Install the independent Tier 4 plugin from its [signed GitHub Pages feed](https://rknightion.github.io/opnsense-plugin-alloy/26.7/FreeBSD-15-amd64/).
The `os-alloy` package provides the OPNsense service and WebGUI. Its dependency
`alloy-runtime` provides Grafana's FreeBSD executable.

## Install from GitHub Pages

Use this procedure on a fresh appliance. If you already run Alloy outside
the plugin, [check the migration requirements](migration.md#stage-and-inspect)
before installing either package. If you already have the plugin,
[upgrade both packages together](upgrade.md).

### Check the appliance

Open a root shell and run `sh`. Run each command block separately and stop
if a check fails. You need HTTPS access to GitHub Releases and the package feed.

```sh
opnsense-version -a
freebsd-version -ku
uname -m
php -v
php -m | grep -x pcntl
```

| Check | Supported value |
| --- | --- |
| OPNsense series | `26.7` |
| FreeBSD kernel and userland | `15` |
| Architecture | `amd64` |
| PHP | `8.5` with `pcntl` |

Wait for a compatible release if any check differs. Forcing a different
package architecture bypasses a compatibility check.

### Verify and install the trust files

Check the signing key fingerprint against a trusted copy held separately from
the download. The SHA-256 fingerprint for this feed is

```text
795a9670a861675cc7fa8639b4af1f35cb46706f3f9d9e8e2e79710eca3e811f
```

The following block checks the archive against the release checksums, then
compares both trust files with the expected contents before installing them.
It refuses to replace an existing trust directory or repository definition.
If either exists, inspect it before proceeding. The commands below use
[release v1.0.0_5](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_5).
For another release, use its tag and check the matching catalogue entries.

```sh
(
    set -eu
    umask 077
    work=$(mktemp -d /root/alloy-bootstrap.XXXXXX)
    cd "$work"
    release=https://github.com/rknightion/opnsense-plugin-alloy/releases/download/v1.0.0_5
    fetch "$release/SHA256SUMS"
    fetch "$release/alloy-bootstrap.tar.gz"
    digest=$(awk '$2 == "alloy-bootstrap.tar.gz" {print $1}' SHA256SUMS)
    test -n "$digest"
    test "$(sha256 -q alloy-bootstrap.tar.gz)" = "$digest"

    tar -xOf alloy-bootstrap.tar.gz bootstrap/trusted/Alloy > Alloy
    tar -xOf alloy-bootstrap.tar.gz bootstrap/Alloy.conf > Alloy.conf
    printf '%s\n' 'function: sha256' \
        'fingerprint: "795a9670a861675cc7fa8639b4af1f35cb46706f3f9d9e8e2e79710eca3e811f"' > Alloy.expected
    cmp Alloy.expected Alloy
    cat > Alloy.conf.expected <<'REPO'
Alloy: {
    url: "https://rknightion.github.io/opnsense-plugin-alloy/26.7/FreeBSD-15-amd64",
    enabled: true,
    signature_type: "fingerprints",
    fingerprints: "/usr/local/etc/pkg/fingerprints/Alloy"
}
REPO
    cmp Alloy.conf.expected Alloy.conf
    trust=/usr/local/etc/pkg/fingerprints/Alloy
    repos=/usr/local/etc/pkg/alloy-repos
    for dir in "$trust" "$repos"; do
        test ! -e "$dir"
        test ! -L "$dir"
    done
    install -d -m 0755 "$trust/trusted" "$trust/revoked" "$repos"
    install -m 0644 Alloy "$trust/trusted/Alloy"
    install -m 0644 Alloy.conf "$repos/Alloy.conf"
    echo "Installed the verified Alloy trust files"
)
```

Continue only after `Installed the verified Alloy trust files`. Keeping
`Alloy.conf` in a separate directory means you select it explicitly with
`pkg -R`. Routine firmware updates do not use this feed.

### Check the signed catalogue

```sh
repos=/usr/local/etc/pkg/alloy-repos
pkg -R "$repos" update -f -r Alloy
pkg -R "$repos" rquery -U -r Alloy '%n %v' | sort
```

Check the update output for signature or download errors even if `pkg` exits
successfully. Match both versions to the published release you selected.
For example, [v1.0.0_5](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_5)
has these two entries.

```text
alloy-runtime 1.23.0_5
os-alloy 1.0.0_5
```

If you see a trust error, check the URL and fingerprint against the verified
files above. Keep signature checks enabled. If the feed lists a different
pair, check the [release files](https://github.com/rknightion/opnsense-plugin-alloy/releases)
before proceeding. A cached query alone cannot prove that the refresh succeeded.

### Install and check both packages

Review the proposed package names and versions before confirming the install.

```sh
pkg -R /usr/local/etc/pkg/alloy-repos install -U -r Alloy os-alloy
pkg query '%n %v' alloy-runtime os-alloy
pkg check -s alloy-runtime
pkg check -s os-alloy
```

Both versions should match the catalogue and both checksum checks should pass.
If installation reports an existing Alloy service or conflicting package, keep
the old files intact and [check the existing installation](migration.md).

## Recovery packages

After `pkg` exits, a worker keeps a verified copy of each installed package
for rollback. Wait for it to write
`/var/db/alloy-plugin/private/packages/receipt.json` before the next update.
If the worker was interrupted, [retain the installed pair](upgrade.md#retain-the-installed-pair).
Keep the signed release and manifest separately for a rebuild.

## Configure the collector

Reload the WebGUI as a full administrator and open **Services → Grafana Alloy → Settings**.
Choose [Fleet Management](fleet.md) for centrally managed pipelines or
[Local](local.md) for pipelines configured on the firewall. Follow the
[first configuration steps](operations.md#first-configuration) to validate,
save and apply. Check readiness and confirm new data at each destination.

## Planned upgrades

Use the [upgrade and recovery guide](upgrade.md) for package updates, including
the checks to make before changing OPNsense series. For instructions on
producing the signed feed, see [publishing the packages](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/publishing.md).
