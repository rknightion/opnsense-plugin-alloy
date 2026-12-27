---
description: Upgrade the OPNsense service and Alloy runtime together, preserve the active collector and restore the previous package pair after an interruption.
kind: guide
reader: operator
---

# Upgrade and recover the Alloy packages

Use one `pkg` transaction for the plugin and its matching runtime. Retain the
installed pair before upgrading. The procedure below was tested from
revision 4 to revision 5 with Alloy running and with it disabled.

## Prepare for a pause in collection

The first package hook stops Alloy to snapshot its settings and mutable state.
Plan for a gap in scrapes. Pause configuration changes, other package jobs and
automated restarts until you have checked the result.

1. Check the [supported platform](distribution.md#check-the-appliance).
   In **Services → Grafana Alloy → Status**, record the running state, active
   revision, saved revision and delivery counters. Resolve any outstanding
   maintenance or recovery first.
2. Keep an independent [stopped collector backup](operations.md#restoring-a-stopped-collector-backup)
   and the signed release files. If you stopped a running collector to take
   the backup, use **Start** to resume its active configuration before upgrading.
   The upgrade preserves the running state it finds.
3. Open a root `sh` shell. Check installed versions, file integrity and free
   space. Allow for both package pairs, working copies, a snapshot of the
   stopped queue and spare capacity on the storage volume.

```sh
pkg query '%n %v' alloy-runtime os-alloy
pkg check -s alloy-runtime
pkg check -s os-alloy
df -h
```

Stop on checksum failures or a mismatched pair. If both packages already
match the [target release](distribution.md#check-the-signed-catalogue),
there is no upgrade to plan.

## Retain the installed pair

The pre-upgrade hook needs a verified rollback pair **before** `pkg` starts.
Use the procedure for your installed plugin version while `pkg` is idle.

From revision 5, run `php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php --help`
to list the recovery commands. Help works without root access. The `retain`
command needs an existing directory with the matching archives. Use
`retain-current` to retain the installed pair.

If the tool names `pkg` or `pkg-static`, wait for that transaction to finish.
If it names Alloy or its supervisor during recovery, check that both have
stopped before retrying. A process check failure means the tool could
not confirm the stopped state. Resolve the reported error first. Keep
diagnostics on stderr separate from the JSON that `plan` writes to stdout.

### Version 1.0.0_2 or later

Installation and successful upgrades retain the pair automatically. Run this
check to reuse valid archives or rebuild missing ones from installed files.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php retain-current
```

Expect `Retained verified package pair`. If a retention worker is still
running, wait for it to finish before retrying. Investigate changed files
before attempting an upgrade.

### Versions 1.0.0 and 1.0.0_1

Run this one-time step with archives for the **currently installed** versions.
Use your retained originals or the matching [GitHub release](https://github.com/rknightion/opnsense-plugin-alloy/releases).
Verify their origin and SHA-256 digests against a trusted release manifest.
Keep both files named `<package>-<version>.pkg`, including any revision, in a
root-owned directory with mode `0700`. This example uses `/root/verified-packages`.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php retain /root/verified-packages
```

Expect `Retained verified package pair`. The helper compares each archive
with the installed file list and checksums. It writes a local receipt in
`/var/db/alloy-plugin/private/packages/`. If verification fails, check both
version suffixes and the installed files before continuing.

## Plan and install the upgrade

### Fetch the target pair

If you installed from local files, [set up trust for the feed](distribution.md#verify-and-install-the-trust-files)
first. [Refresh and check the signed catalogue](distribution.md#check-the-signed-catalogue)
before every upgrade. Stop if either version differs from the release you
intend to install. The commands below use
[v1.0.0_5](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_5).
For another release, change the tag, both filenames and the independently
verified manifest digest together.

Run the blocks in order in the same root `sh` shell. The first fetches both
packages through the signed catalogue and places the release manifest beside
them. Keep the printed working directory private.

```sh
work=$(mktemp -d /root/alloy-upgrade.XXXXXX)
(
    set -eu
    umask 077
    cd "${work:?}"
    repos=/usr/local/etc/pkg/alloy-repos
    release=https://github.com/rknightion/opnsense-plugin-alloy/releases/download/v1.0.0_5
    mkdir cache
    pkg -R "$repos" -o PKG_CACHEDIR="$work/cache" fetch -U -y -r Alloy \
        -o "$work/target" alloy-runtime os-alloy
    cd target/All
    fetch "$release/manifest.json"
    digest=6a2e2544783ad544106d958288d12d3466583c11f6e2782214d9f234910ef563
    test "$(sha256 -q manifest.json)" = "$digest"
    sha256 alloy-runtime-1.23.0_5.pkg os-alloy-1.0.0_5.pkg
    echo "Staged in $work/target/All"
)
```

### Review the plan

Continue only after the staging confirmation. The installed helper checks
the release digests, package metadata and runtime dependency. It creates
private copies and leaves the collector running if it was running. The current
helper also checks both packages against the installed model schema.

```sh
(
    set -eu
    umask 077
    cd "${work:?}"
    php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php plan "$work/target/All" > plan.json
    cat plan.json
)
```

Compare `previous` with the installed versions. Under `packages`, check both
versions and both `sha256` values against the staged files. Record the
32-character hexadecimal `id`. If you abandon the plan before installation,
substitute that ID for `<plan-id>` in this command.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php cancel-plan '<plan-id>'
```

### Install the approved plan

Start within 15 minutes of planning. If it expires, create and review a fresh
plan. The planner clears expired plans. The command below passes the reviewed
ID as `ALLOY_PLAN_ID` and both private paths to one `pkg install -U -y` process.
It installs without a further prompt. Using the private copies keeps a later
feed update from changing the selected files.

Run this command directly. On FreeBSD, the default
[`timeout` command](https://man.freebsd.org/cgi/man.cgi?query=timeout&sektion=1)
can keep waiting for services started by the package hooks and stop them
when its timer expires, even after `pkg` has finished. If you lose the shell,
[check the result](#check-the-result) before retrying.

```sh
php -d log_errors=0 -d display_errors=stderr -r '
$plan = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($plan["expires"] < time()) {
    fwrite(STDERR, "Plan expired\n");
    exit(1);
}
putenv("ALLOY_PLAN_ID=" . $plan["id"]);
pcntl_exec("/usr/local/sbin/pkg", ["install", "-U", "-y",
    $plan["packages"]["alloy-runtime"]["path"],
    $plan["packages"]["os-alloy"]["path"]]);
exit(1);
' "${work:?}/plan.json"
```

## Check the result

After `pkg` exits, the maintenance worker verifies the packages and the active
configuration. Wait for maintenance to clear before using service controls.
If it reports `rollback-required`, [recover the interrupted upgrade](#recover-an-interrupted-upgrade).

```sh
pkg query '%n %v' alloy-runtime os-alloy
pkg check -s alloy-runtime
pkg check -s os-alloy
```

- Confirm both expected versions and clean checksums. A successful upgrade
  retains the installed pair for the next update.
- Compare the active and saved revisions with your baseline. Pending edits
  should still be pending. Applying now would activate those edits.
- A stopped collector should stay stopped. For a running collector,
  [verify readiness, queue progress and new data at the destinations](operations.md#monitor-alloy).

The worker removes the private plan copies. A later plan or retention check
retries interrupted cleanup. Keep your release files and stopped backup
separate from the temporary download directory.

## Recover an interrupted upgrade

Use this procedure for an interrupted **package** transaction. For an
interrupted settings change, follow [service troubleshooting](troubleshooting.md).
A legacy handover has its own [migration recovery procedure](migration.md).

If only one package changed, the worker can leave Alloy stopped with
`rollback-required`. Wait for `pkg` and any maintenance worker to finish.
Check the maintenance record privately, even if the WebGUI is unavailable.
The PHP options send command errors to your terminal and keep one-off
diagnostics out of OPNsense crash reports. They apply only to this invocation.

```sh
php -d log_errors=0 -d display_errors=stderr -r '
if (!is_file($argv[1])) {
    fwrite(STDERR, "No maintenance record found. Check the upgrade result first.\n");
    exit(1);
}
$m = json_decode(file_get_contents($argv[1]), true);
if (!in_array($m["phase"] ?? null, ["upgrading", "rollback-required", "restoring"], true)
    || !is_string($m["id"] ?? null) || !preg_match("/^[0-9a-f]{32}$/D", $m["id"])
    || ($m["backup"] ?? null) !== "/var/db/alloy-plugin/private/recovery/" . $m["id"]
    || (array_key_exists("started", $m) && !is_array($m["started"]))) {
    fwrite(STDERR, "Incomplete maintenance record. Preserve it and check the backup.\n");
    exit(1);
}
printf("%s %s %s started=%d\n", $m["phase"], $m["id"], $m["backup"], count($m["started"] ?? []));
' /var/db/alloy-plugin/private/maintenance.json
```

If the marker is absent, [check the result](#check-the-result) first.
Successful reconciliation removes it. If the marker exists, confirm the ID
matches the final directory name under
`/var/db/alloy-plugin/private/recovery/`. If the phase is `upgrading` or
`restoring`, establish whether the work is still in progress. If the first
hook failed or was interrupted with `upgrading` and `started=0`, follow
[Release an unstarted upgrade](#release-an-unstarted-upgrade). If you need
rollback and the record or matching snapshot is missing, preserve the files and use your
[independent stopped backup](operations.md#restoring-a-stopped-collector-backup).

!!! warning "Preserve later changes"
    Rollback restores both packages, the previous settings and the stopped
    queue. This can replay telemetry or lose writes made after the snapshot.
    Preserve intervening edits and queued data separately before restoring.

With Alloy stopped and `pkg` idle, run the helper retained **inside the
matching snapshot**. Enter the verified maintenance ID at the prompt.

```sh
(
    set -eu
    printf 'Verified maintenance ID: '
    read -r operation
    test "${#operation}" -eq 32
    case "$operation" in *[!0-9a-f]*) exit 1 ;; esac
    php "/var/db/alloy-plugin/private/recovery/$operation/recover.php" restore "$operation"
)
```

Expect `Restored package pair, state and configuration`. [Check the result](#check-the-result)
against the old versions and confirm delivery where applicable. If recovery
refuses a damaged snapshot or a different operation ID, preserve the marker,
receipt and recovery directory. Never delete a maintenance marker to force
a restart.

### Release an unstarted upgrade

Use this only when the first package hook failed or was interrupted before
authorising either replacement. A retry cannot continue this operation, even
if the backup completed. Wait for `pkg` to exit.
Keep the original maintenance record and recovery files. Check the installed
versions against your baseline, then stop Alloy with `service alloy stop` if
necessary. Do not interrupt an active package transaction.

Run the following as root with the verified ID from the maintenance record.
The installed helper supports this command from `os-alloy 1.0.0_5`. If the
previous version is still installed, use `recover.php` from the verified
revision 5 [release archive](migration.md#stage-and-inspect) in place of the
installed helper.

```sh
php /usr/local/opnsense/scripts/OPNsense/Alloy/recover.php abort-backup VERIFIED_ID
```

The helper checks the operation, locks, processes, installed versions and
package checksums. It refuses if replacement may have started. Success
removes the maintenance marker and that plan’s staged files. Alloy stays
stopped. Its queue, saved settings and backup files remain in place.
Correct the original failure, such as insufficient space, and restart Alloy
if it was running. Confirm delivery before preparing a fresh upgrade plan.
On refusal, preserve the records and follow the recovery procedure above.

## Before changing OPNsense series

Check the [supported platform](distribution.md#check-the-appliance) before
a firmware upgrade. A matching FreeBSD version alone does not establish
compatibility. If the target series is unsupported, stop Alloy and take a
stopped backup. Before rebooting, review pending edits, clear **Enable Alloy**,
save and apply. **Stop** alone only lasts until the next start or reboot.

Keep the feed out of firmware updates. The separate
`alloy-repos` directory does this by default. Disable any copy you enabled
in the system repositories. Wait for a compatible package pair before
resuming collection. Keep the appliance's reported architecture unchanged.
