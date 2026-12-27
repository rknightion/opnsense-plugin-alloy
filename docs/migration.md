---
description: Transfer an unmanaged Fleet collector to the OPNsense plugin, check that its metrics and logs still arrive and restore the old writer if needed.
kind: guide
reader: operator
---

# Migrate an unmanaged Alloy collector

The migration tool can import two specific Fleet layouts and a copy of their stopped queues. Check your layout before installing either package. If you already use the plugin, follow the [upgrade guide](upgrade.md).

Run `php tools/migrate.php --help` from the release source or `php migrate.php -h` in the staged directory to see the arguments. Help works before installation and without root access. An unknown action or wrong argument count prints usage and exits before opening the release.

## Recognised input

The importer expects a single collector running as root and the following unmanaged, root-owned files. It checks the entire launcher and bootstrap against [the supported layouts](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/tests/migration/legacy.php). Extra components or a different startup command require a separate migration plan.

| Legacy file | Purpose |
| --- | --- |
| `/usr/local/sbin/alloy` | Legacy executable. Verify its origin first because preflight runs it to read the version. |
| `/usr/local/etc/rc.d/alloy` | Startup script with literal run arguments. |
| `/usr/local/etc/alloy/config.alloy` | Fleet bootstrap for the matching launcher. |
| `/usr/local/etc/alloy/alloy.env` | Root-only environment file, one assignment per line. |

The importer reads the launcher and environment as data. It accepts blank lines, whole-line comments, optional `export` and literal unquoted, single-quoted or double-quoted values. Substitutions, escapes, duplicate names and commands fail preflight. Keep the old files, storage and boot settings intact if the layout is unsupported.

### Direct launcher

This launcher runs Alloy directly from `/var/db`, bound to `127.0.0.1`. Storage is `/var/db/alloy` or `/var/db/alloy-<suffix>`. The bootstrap contains logging, live debugging and Fleet enrolment. The importer maps `GCLOUD_FM_COLLECTOR_ID`, `GCLOUD_FM_TOKEN` and optional `GCLOUD_RW_API_KEY` to Fleet fields.

Preflight checks the executable, user, arguments and working directory for a running process. It can also recognise a stopped direct launcher. In that case, the importer uses the literal working directory and saves a disabled configuration. This layout keeps its detected storage root.

### Supervised launcher

The `rc.subr` launcher uses `/usr/sbin/daemon`. Leave the collector running for preflight and handover. The importer checks the supervisor, its process ID file, the child and the working directory. A working directory of `/` places the original state in `/data-alloy`.

Review these changes before you proceed.

- The listener moves from `0.0.0.0:12345` to `127.0.0.1:12345`. Remote clients lose direct access. Experimental stability, live debugging and root operation remain enabled.
- [Fleet owns the pipelines](fleet.md). The importer omits the old local Prometheus and Loki writers. Compare `removed_writers` with your remote configuration. Verify both remote writers independently by checking labels, accounts, endpoints and actual delivery. Stop if either signal depends on the local writer.
- The importer uses the initial `ALLOY_LOCAL_TOKEN` value as the Fleet credential and preserves the original variable. If remote components still use that variable, rotate it separately. An existing `GCLOUD_RW_API_KEY` stays independent. Without it, the plugin shares the Fleet credential for writes. A supplied `GCLOUD_FM_COLLECTOR_ID` must match the bootstrap.
- The plugin copies the stopped queue under `/var/db/alloy` by default. The destination must be absent. To use another filesystem, see [custom storage](#custom-storage).

## Stage and inspect

The published migration archive is already staged. If you build from the matching release source on OPNsense, put the verified package pair in `dist/` and run `just migration-stage /root/alloy-handover/release` as root with a private parent directory and a new destination. After it verifies the receipt, continue with preflight in that directory. Staging leaves the running collector in place.

Arrange a maintenance window and a rollback window. Back up the firewall and legacy files privately. Pause competing automation. Record the current listener, boot settings, collector identity, last received metrics and last received log entry. Keep the original writer authoritative during preflight.

### Verify the downloads

Check [appliance compatibility](distribution.md#check-the-appliance). On a trusted workstation with an authenticated [GitHub CLI](https://cli.github.com/manual/gh_attestation_verify), choose the [release](https://github.com/rknightion/opnsense-plugin-alloy/releases) you intend to install. Start in an empty directory and replace the example tag with that version. Attestations start at `v1.0.0_5`. The migration archive includes both packages.

```sh
(
    set -eu
    repo=rknightion/opnsense-plugin-alloy
    tag=v1.0.0_5
    commit=$(gh api "repos/$repo/commits/$tag" --jq .sha)
    test "${#commit}" -eq 40
    gh release download "$tag" --repo "$repo" \
        --pattern alloy-migration.tar.gz --pattern manifest.json --pattern SHA256SUMS
    for file in alloy-migration.tar.gz manifest.json SHA256SUMS; do
        gh attestation verify "$file" --repo "$repo" \
            --signer-workflow "$repo/.github/workflows/publish.yml" \
            --source-ref refs/heads/main --source-digest "$commit" \
            --deny-self-hosted-runners
    done
)
```

Stop if any check fails or the release lacks an attestation. A checksum downloaded alongside an archive cannot establish who published it. The [publication guide](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/publishing.md) explains what the attestation covers.

### Extract on the firewall

Transfer all three verified files over a trusted connection. Open a root `sh` shell in the directory with the downloads. Use a fresh directory on persistent storage outside the collector and package paths. This example stops on a checksum mismatch or an existing staging directory.

```sh
(
    set -eu
    umask 077
    sums="$PWD/SHA256SUMS"
    for file in alloy-migration.tar.gz manifest.json; do
        expected=$(awk -v file="$file" '$2 == file {print $1}' "$sums")
        test "$(sha256 -q "$file")" = "$expected"
    done
    mkdir -m 0700 /root/alloy-handover
    tar -xzf alloy-migration.tar.gz -C /root/alloy-handover
    chmod 0700 /root/alloy-handover/release
    cmp manifest.json /root/alloy-handover/release/manifest.json
    cd /root/alloy-handover/release
    for file in *.pkg; do
        expected=$(awk -v file="$file" '$2 == file {print $1}' "$sums")
        test "$(sha256 -q "$file")" = "$expected"
    done
)
```

Run the remaining commands from the extracted directory only after the checks pass. Keep this directory private and available throughout migration and rollback. It will contain copies of credentials and a recovery journal.

```sh
cd /root/alloy-handover/release && php migrate.php preflight
```

Preflight checks the staged files against `release.json`. This receipt checks consistency. It cannot authenticate the release. Review the reported versions, endpoint, account, collector, environment names, listener, storage and running state. Check that profiling and support bundles can stay disabled. Leave room above `required_free_bytes` for queue growth and normal firewall operation.

Confirm you trust the Fleet publishers with root access and the listed variables. Check that the same destinations still own this queue. Repeat preflight after any change. The `trust` digest binds the mapping to the source files, running state, original storage identity and release receipt.

### Custom storage

Only the supervised layout accepts a custom destination. Provision a protected parent such as `/alloy-queue` first. Keep that filesystem mounted in the same place for handover and recovery. Choose an absent child directory, such as `/alloy-queue/collector`. Its immediate parent cannot be `/`.

Use an absolute path. Each component starts with a letter, digit, underscore or hyphen and can also contain dots after the first character. Parent directories must be root-owned, free of symbolic links and unwritable by group or others.

```sh
php migrate.php preflight /alloy-queue/collector
```

Check `plugin_storage` and use the resulting digests. They cover this destination and its parent directory identity. If the default path conflicts, run preflight with the intended custom path directly.

## Handover and delivery

Record and disable legacy autostart without stopping a running collector. Check for additional boot hooks. Keep automation paused and avoid rebooting. An old launcher could recreate a moved queue and start a second writer.

Choose **one** command for the reviewed layout. Replace `TRUST_DIGEST` with `trust`. For the supervised launcher, replace `WRITERS_DIGEST` with `confirm_remote_writers` only after verifying the remote writers. This second value records your confirmation. The tool cannot check receiver delivery for you.

Use this command for a direct launcher.

```sh
php migrate.php handover TRUST_DIGEST
```

Use this command for a supervised launcher with default storage.

```sh
php migrate.php handover TRUST_DIGEST WRITERS_DIGEST
```

For the supervised launcher with custom storage, pass the exact preflight path.

```sh
php migrate.php handover TRUST_DIGEST WRITERS_DIGEST /alloy-queue/collector
```

The tool claims ownership, copies the legacy files, stops the writer and reserves the originals in protected sibling directories. It installs both packages, imports the settings and adopts a copy of the stopped queue in a UUID directory. Keep the original snapshot offline.

1. Record the returned `operation` value. While `owner` is `handover`, leave settings unchanged. The plugin blocks other writers.
2. [Check status](operations.md#monitor-alloy). Confirm matching active and saved revisions. For a running collector, verify readiness, health and the intended Fleet identity. Compare the final legacy sample and log line with the first new data at each receiver. Check for gaps and duplicates. For a previously stopped collector, verify that it remains stopped. Check delivery separately when you enable it.
3. Once you accept the result, replace `OPERATION_ID` with the returned value and commit the transfer.

```sh
php migrate.php commit OPERATION_ID
```

Expect `owner` to be `plugin`. Leave legacy autostart disabled. For future [upgrades](upgrade.md), [configure the signed feed](distribution.md#verify-and-install-the-trust-files) if needed. Only resume automation that uses the plugin. Keep the original files, staged directory, queue and journal for your rollback window. Changing the imported revision or packages can prevent automatic rollback.

## Interruption and rollback

If staging fails, check the packages and choose a fresh directory. A failed preflight is read-only. Correct the reported problem and repeat preflight. If handover refuses to start and there is no journal, verify the staged release and obtain fresh preflight digests. None of these steps calls for recovery.

Wait for package operations to exit. Use the original staged directory. For `concurrent_handover`, check for an active migration and use `fstat release.json` to identify lock holders. Leave the receipt and journal intact. If you lost the response to an intended commit, repeat `commit` with the same operation ID to finish recording the transfer.

Use the recovery command to undo an interrupted or uncommitted handover.

```sh
php migrate.php recover
```

To undo a committed transfer, supply the original operation ID.

```sh
php migrate.php rollback OPERATION_ID
```

Recovery checks package versions, stops the plugin, removes the imported model at its recorded revision and removes the installed packages in reverse order. It restores the original files, permissions, environment and queue. If the old process was running, the tool restarts it and checks readiness before returning ownership. On the supervised layout this restores the wildcard listener too.

If the saved revision changed, a write reached disk before its revision was recorded, or an original is missing, recovery can refuse to proceed. Preserve the journal and reconcile the recorded state privately. Never remove `/var/db/alloy-plugin/private/ownership.json` to force a writer to start.

Confirm `owner` is `legacy` and verify the original service and delivery before restoring the original boot setting. Rollback retains newer state under `.alloy-OPERATION_ID/intervening` in the destination's parent. A partial copy can remain under `.alloy-OPERATION_ID/staged`. Keep both isolated. Replaying the original snapshot can duplicate earlier entries or lose later ones. Measure the affected window at the receiver.
