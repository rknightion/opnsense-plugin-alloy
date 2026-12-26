# Rehearsing a legacy handover

Use a disposable OPNsense 26.7 amd64 guest with synthetic Fleet credentials and a separate telemetry receiver. Keep production automation paused. A live handover needs separate approval, retained backups, a disk reserve and measured delivery evidence.

## Recognised input

The fixtures in `tests/migration/legacy.php` define two reviewed launcher and bootstrap pairs. The direct launcher runs a single root-run collector on IPv4 loopback, working in `/var/db`, with storage named `alloy` or `alloy-<suffix>` directly there. The running process must match its command line, executable, working directory and user. A stopped instance uses the literal working directory in the reviewed launcher. Unsupported paths, launchers, extra components and external listeners require a reviewed mapping first.

| Legacy file | Purpose |
| --- | --- |
| `/usr/local/sbin/alloy` | Trusted legacy executable, invoked for its version |
| `/usr/local/etc/rc.d/alloy` | Literal run arguments |
| `/usr/local/etc/alloy/config.alloy` | Logging, live debugging and Fleet enrolment |
| `/usr/local/etc/alloy/alloy.env` | Root-only, one assignment per line |

The parser accepts blank lines, whole-line comments, optional `export` and literal unquoted, single-quoted or double-quoted values. It rejects substitutions, escapes, duplicate names and commands. It maps `GCLOUD_FM_COLLECTOR_ID`, `GCLOUD_FM_TOKEN` and optional `GCLOUD_RW_API_KEY` to Fleet fields. It checks every resulting environment name and value against the renderer. It never runs the old startup script or sources the environment file.

## Supervised launcher

The second layout uses rc.subr and a root-owned daemon supervisor. It requires a running collector. The importer checks the child arguments, parent PID, supervisor PID file, executables and working directory. A working directory of `/` establishes that the default relative storage resolves to `/data-alloy`. The plugin copies the stopped tree into a new UUID directory below `/var/db/alloy` by default. The collector directory must be absent before handover. The original stays protected on its own filesystem.

For quota isolation, mount an existing dataset at a protected parent and choose an absent child, such as `/alloy-queue/collector`. The parent cannot be the filesystem root, which holds the original queue reservation. Use an absolute path with components starting with a letter, digit, underscore or hyphen and containing only those characters and dots. All existing parent directories must be root-owned, free of symlinks and unwritable by group or other users. Keep the dataset mounted at the same parent for handover and recovery. Handover and rollback move the collector directory within that filesystem. Platform storage provisioning is a separate step. The direct launcher keeps its detected storage path.

Review the change from `0.0.0.0:12345` to `127.0.0.1:12345`. The importer preserves experimental stability, live debugging, root operation, the collector ID and the original `ALLOY_LOCAL_TOKEN` variable. The new Fleet credential uses its initial value. A separate `GCLOUD_RW_API_KEY` stays independent. Without it the plugin shares the Fleet credential for writes. A supplied `GCLOUD_FM_COLLECTOR_ID` must match the bootstrap. When rotating credentials, update the legacy variable too while remote components still use it.

The bootstrap includes a Prometheus and a Loki writer. Fleet mode omits both local blocks. Check the reported labels, endpoints and accounts against the remote configuration. Independently verify that remote pipelines supply both writers and deliver both signals. Stop if either remote writer is missing. For the default destination, use `just migration /root/alloy-handover handover TRUST_DIGEST WRITERS_DIGEST`. For a custom destination, first run `just migration /root/alloy-handover preflight /alloy-queue/collector`. Review the reported `plugin_storage`, then pass both new digests and the exact path with `just migration /root/alloy-handover handover TRUST_DIGEST WRITERS_DIGEST /alloy-queue/collector`. Both digests cover the reviewed mapping, legacy files, running state, original storage identity and staged receipt. With a custom destination they also cover the selected path and the identity of its parent. Re-run preflight after any change. The second digest records operator acknowledgement of this exact mapping. It does not prove delivery.

On a fresh disconnected guest use `php tests/lab/migration.php --disposable-guest --daemon`. To test the custom destination, mount the guest's dedicated storage at `/alloy-queue` and set `ALLOY_LAB_STORAGE=/alloy-queue/collector` for that command. The original and restored launchers briefly bind the wildcard listener, so disconnect all guest NICs before starting. The fixture serves a separate remote pipeline for each phase and checks labelled metrics and log lines before accepting the writer change, after Apply and after rollback. The supervised exercise also restarts Alloy with a warm cache while the simulated Fleet service returns HTTP 503. It requires a fresh scrape and matching remote write. Both exercises model an interruption of the inner Apply journal before rollback. Revert the guest snapshot after the run.

## Stage and inspect

1. Independently verify the release and the legacy executable. Use the matching source tree and both packages in `dist`. Choose a fresh directory on persistent storage outside package and collector paths. Run `just migration-stage /root/alloy-handover` as root. The generated receipt binds the local tools, renderer dependencies and package digests. It assumes trusted staging inputs and supplies no independent signature.
2. Run `just migration /root/alloy-handover preflight`. Review the endpoint, account, collector, exported names, storage, listener, root privilege, live debugging and package versions. Account for pprof and support bundles being disabled. The space estimate includes legacy copies, copied state and installed packages. Allow additional space for growing queues and an operating reserve. Resolve any conflict before stopping.
3. Check the Fleet publishers are trusted with root access and all exposed variables. Confirm the enrolment still owns these queues. Pause any automation that ignores the ownership file. Both adapters must refuse writes during handover, even if the plugin API answers.

## Handover and delivery

Record and temporarily disable legacy autostart without stopping the running service. Check for additional boot hooks and avoid a reboot throughout the handover. The old launcher has no ownership check and can recreate a moved queue. Restore its original boot setting only after a verified rollback. The plugin starts through its own boot hook.

Pass the displayed trust digest only after checking the exact details above. Run `just migration /root/alloy-handover handover TRUST_DIGEST`. This claims `/var/db/alloy-plugin/private/ownership.json`, copies the legacy files, stops the writer, reserves the originals in protected sibling directories, installs the pair and saves through the plugin settings service. It adopts a copy of the stopped queue in a UUID child beneath the selected plugin storage path. The original snapshot stays offline. A previously stopped collector imports disabled.

The command returns an operation ID. While ownership is `handover`, verify readiness and the actual synthetic Fleet identity, metrics and log delivery at the receiver. For a previously stopped collector verify that it remains stopped and arrange a separate delivery rehearsal before live use. Record the final legacy sample, first new sample, duplicates, gaps and peak space. The tool cannot attest remote delivery. Commit checks the active and saved revisions, service state and, for a running collector, readiness and health. Only after checking the result, run `just migration /root/alloy-handover commit OPERATION_ID` to attest acceptance and release plugin ownership.

## Interruption and rollback

Each mutating command holds an exclusive lock on the staged `release.json` until it exits. The original collector started by handover must still be running when you check that the lock has been released. A restart can hide an inherited lock. If a command reports `concurrent_handover`, check for a running migration and use `fstat release.json` in the staged directory to identify any remaining holders. Keep the receipt and journal intact while investigating.

Keep the staged directory, journal, original files and state until sign-off. The directory contains private material. Never upload it as CI evidence. Wait for package operations to exit. From the staged directory run `php migrate.php recover` for interrupted handover. After commitment use `php migrate.php rollback OPERATION_ID`. Recovery checks package versions, stops the plugin, removes the imported model only at its recorded revision, removes the new packages in reverse order and restores the original files, modes, owners, environment and stopped state. It starts the legacy executable directly only if it was running before. It checks the original storage directory identity, waits for any pending shutdown and requires a ready restored process before releasing ownership. If a confirmed commit was interrupted, repeat `commit` with the same operation ID to finish recording the transfer.

If the settings revision changed or an interruption occurred between model persistence and journalling its revision, recovery refuses to overwrite the model. Keep ownership locked and reconcile the exact saved revision privately before proceeding. The same applies to changed packages, missing originals and failed stop or restart. Never clear ownership just to unblock a writer.

Rollback retains the newer queue as `.alloy-OPERATION_ID/intervening` under the selected storage directory's parent, on the same filesystem as that queue. An interrupted copy can leave a partial copy in `.alloy-OPERATION_ID/staged`. The original queue is restored from its own protected snapshot. Replaying the stopped snapshot can duplicate earlier entries or lose later ones. Measure the replay and loss windows at the receiver after rollback. Keep the newer queue isolated from other destinations.

The portable migration checks exercise synthetic filesystem transitions and process stand-ins. Native package hooks, reboot, actual delivery and timing require the isolated guest.
