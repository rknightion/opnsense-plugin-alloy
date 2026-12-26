# Appliance qualification log

The following tests ran on 26 December 2026. Each result applies to the precise package pair listed.

The disposable guests ran OPNsense 26.7.11p3, FreeBSD 15.1-RELEASE-p8 amd64 and PHP 8.5.14. Offline tests used synthetic identities, loopback HTTPS and local receivers. The connected guest could reach only the test endpoints and signed package feed. The 1.23.0 runtime was Grafana's FreeBSD amd64 release. The [runtime pin](../packaging/upstream.json) records the upstream commit, archive, binary and licence digests.

## Public release v1.0.0_1

[Candidate build](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51959996972) · [Publication](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51960982240) · [Release files](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_1)

| Item | Commit or SHA-256 |
| --- | --- |
| Source | `eb9c09bf18acbec127cfa9ad9f47c30dba7c388f` |
| Approved manifest | `fcff316406ea139c8393b1f691f0c7a2d8ff11b8450d494e63c17d843c590362` |
| alloy-runtime 1.23.0_1 | `eb0aa7c9dffb4f0bbf2c8edb21147c80a1459f3a5f954a5c464ec3d5891d0027` |
| os-alloy 1.0.0_1 | `f5df0fe81690c03a5b81647b96f28280f69ed80e1778746e8d6fff0f220a0a82` |

- A clean installation from a test-signed copy of this candidate delivered a labelled Prometheus sample and matching Loki entry. Fleet mode suppressed local inputs. Invalid syntax and duplicate blocks were rejected. Reapplying preserved the child PID and generation. Five interrupted phases recovered and committed cleanup preserved the ready process. The API credential checks passed.
- On a separate guest, installing only the new runtime over the [previous pair](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0) produced a rollback hold. The retained recovery helper restored the old pair, configuration and queue. The planned two-package transaction then installed both approved versions. Maintenance cleared, the active and saved revisions matched and the stopped collector remained stopped.
- The publisher verified the approved digest and fetched the signed packages with native FreeBSD pkg. All six HTTPS repository files matched the archived catalogue byte for byte. The release checksums, bootstrap and migration files matched the approved inputs.
- With the published bootstrap on a clean appliance, an unrelated fingerprint produced a trust error and exposed zero packages. The trusted fingerprint exposed exactly two packages. Both fetched hashes matched the table. Installing `os-alloy` from GitHub Pages pulled in its runtime dependency. Installed file checks passed and the recovery helper retained both packages.

The release changes the package revision. The Grafana Alloy executable remains at 1.23.0. The live feed test covers fresh installation. The planned upgrade used verified local copies of the same package files.

## Development builds

| Build | Exercise | Observed result |
| --- | --- | --- |
| A | Fresh installation from a signed local repository | With an empty catalogue database the trusted fingerprint exposed exactly two packages. An unrelated fingerprint produced a trust error and exposed neither. Installing `os-alloy` through pkg pulled in the runtime. Retaining the pair succeeded. |
| A | `php tests/lab/acceptance.php --disposable-guest` | Fleet suppressed local inputs. A local Apply produced a labelled Prometheus sample and matching Loki entry. Malformed and duplicate blocks were rejected. Reapplying preserved the active generation and PID. |
| A | `php tests/lab/lifecycle.php --disposable-guest` | Recovered from five interrupted phases. A newer revision became ready. Replaying committed cleanup preserved the running child. |
| B | Paired package upgrade and actual appliance reboot | A stopped service stayed stopped through the upgrade. There was no maintenance hold. On reboot the service account survived, Alloy was ready and healthy and the active revision matched the saved revision. |
| C | `php tests/lab/migration.php --disposable-guest --daemon` | The legacy, imported and restored collectors authenticated to the simulated Fleet service. The receiver checked labelled metrics and logs in all three phases. The plugin narrowed the legacy listener to loopback. |
| C | Fleet unavailable, interrupted Apply and rollback | With the old process stopped and Fleet returning HTTP 503, a fresh start produced a new scrape and matching write from the cached configuration. Rollback cleared the service journal and restored the legacy files, original queue and launch state. Newer data remained separate. |
| D | Native catalogue and bundle tests | Both packages carried the reviewed source revision. Bundling rejected an incorrect revision on either package. The emitted repository definition, with local transport and trust paths, passed pkg verification and rejected an unrelated fingerprint. |
| E | Signed HTTPS catalogue | In a clean catalogue database an unrelated fingerprint produced `No trusted public keys found` and exposed zero packages even though `pkg update` exited successfully. The trusted fingerprint exposed exactly two packages. Both downloaded hashes matched the CI bundle. |
| E | `opnsense-update -pt opnsense` | The restricted feed offered only the two Alloy updates. The updater advanced the fixture from Alloy 1.22.1 with plugin 0.99.0 to Alloy 1.23.0 with plugin 1.0.0 in 25 seconds. The separate Fleet test collector delivered metrics and labelled Loki markers before and after the update. |
| E | Package reinstall and whole configuration restore | On the existing OPNsense installation, the guest imported its complete configuration backup and restored the stopped queue after uninstalling both packages and removing generated state from the active paths. Boot and Apply left the collector stopped while the queue lacked its matching marker. After restoring the saved marker and explicitly applying the model, the service was ready and healthy with matching saved and active revisions. Grafana Cloud received fresh metrics and the restore marker in Loki. An authenticated WebGUI session opened the editor and read the settings. |
| E | Offline native acceptance, lifecycle, restore and supervised migration | On a separate offline guest the acceptance, interrupted lifecycle and Alloy model restore tests passed. The supervised handover used a dedicated storage volume. A cold start delivered from cache with Fleet returning HTTP 503. Rollback restored the legacy writer and original queue and kept the intervening state separate. |

The [offline acceptance procedure](operations.md), [browser and API tests](testing.md), [handover procedure](migration.md) and [catalogue instructions](distribution.md) describe how to repeat each exercise. A wrapper that waits for all descendants can remain open after a successful check because configd and Alloy are long-running daemons. Verify service state and stop the fixture cleanly before discarding the guest.

### Build identities

Each entry lists the source commit, runtime SHA-256 and plugin SHA-256 in order. A, C, D and E used `alloy-runtime-1.23.0` and `os-alloy-1.0.0`. B used revision 4 of each. These are hashes of the exact test packages. Rebuilding a package can change its digest.

```text
A  69dc53c21f74293d57296c1c985e72ca9cc3e65f
   a5ffee235fc25a59d11fa9218f0d942bf650c1785d98cc6f3ec477c7ca593eec
   a2e2d604ea895ad8d0261dcdb0a2a547ce9ff43cdbbcc6e03ecdf69d27adf7aa
B  7d48d748c654e0cc8937247902c0087d82a6e203
   808f334825ec9970a05dcc6c4b09d296726edc8fe81abe95e1216a5ffc79b033
   b33e3fe71a1a88993c899968a907447084f338b5f4e8b4bb63ade46809e595e0
C  8bf29cef54127001c1ea596f6d83add89b0e87f5
   7e3af844be7a2b7d22afb2b1aa393b53644959aa09762e288f718637c8e19279
   a1f9bc3599dd4a47c4690bf396d4bb6ce386b48d61d6b7bc11d278e4130a9a8a
D  82cf06ad20648f74da6d7c63ce3ca6289e1ca3b3
   521cb10d31b1cbc1b84e6e3b4d585ba83370a46c380f6d8c9f057c4735d0be32
   45330b80361a53d45d163fa700baa1103c784f028b995b9cf0fd471d8e25ad01
E  c666da096042932d5902b21e85dde4d6066b7b5b
   39f08417bc5b9e72afbb31ad17574e7aed26115ab406bdf2c0df02a16a1c2339
   9d942bfa74de28e5c18d3c82f5fe0c5ec0d962bbb219f3eee811e7ca8d42d6e6
```

## Additional development checks

- Chrome exercised the native form and saved public preview and live debugging through the authenticated guest API. It checked the new revision and masked values. Separate browser fixtures exercised Fleet trust, guided local fields, optional target intervals, block order and complex labels.
- Temporary API accounts exercised blank credential retention, explicit clear, stale edits and read-only denial. Restoring an older plugin configuration on the same storage blocked a stale process and recovered the saved settings.
- An earlier upgrade reached a rollback hold. The retained recovery tool restored the previous package pair. Reapplying returned the service to health. The corrected reconciliation path then passed the paired upgrade in B.
- Removing the packages stopped the collector and retained settings and data. The direct-launch migration fixture also verified labelled metrics before handover, after import and after rollback.
- The track selector accepted OPNsense 26.7 on FreeBSD 15 amd64 and rejected the unqualified 27.1 series.

## Before a live handover

Repeat the complete matrix on one retained release pair. Verify the signed HTTPS feed, an actual upstream version transition through Firmware, the interactive WebGUI login and a complete appliance rebuild from backup. Measure CPU, memory, disk reserve, queue growth, interruption and replay under the intended load.

Use a dedicated Grafana Cloud test identity to verify enrolment and both writers independently. Obtain explicit approval for the endpoint, privileges, exported variables, listener change, downtime and rollback window. Keep the old writer authoritative until the [handover steps](migration.md) start. A live migration, signing root and hosted feed have separate approval decisions.
