# Appliance qualification log

The following tests ran on 26 and 27 December 2026. Each result applies to the precise package pair listed.

The disposable guests ran OPNsense 26.7.11p3, FreeBSD 15.1-RELEASE-p8 amd64 and PHP 8.5.14. Offline tests used synthetic identities, loopback HTTPS and local receivers. The connected guest could reach only the test endpoints and signed package feed. The 1.23.0 runtime was Grafana's FreeBSD amd64 release. The [runtime pin](../packaging/upstream.json) records the upstream commit, archive, binary and licence digests.

## Public release [v1.0.0_5](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_5)

[Source](https://github.com/rknightion/opnsense-plugin-alloy/commit/0b4b8fafcc9ec52d619c4823f2e6a6ffd40b941d) · [Version](https://github.com/rknightion/opnsense-plugin-alloy/pull/44) · [Staging fix](https://github.com/rknightion/opnsense-plugin-alloy/pull/46) · [Candidate](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/52085312973) · [Publication](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/52089078344)

Manifest SHA-256 `6a2e2544783ad544106d958288d12d3466583c11f6e2782214d9f234910ef563`

| Package | Bytes | SHA-256 |
| --- | ---: | --- |
| alloy-runtime-1.23.0_5.pkg | 95844880 | 925bd67a253e36170b671e7e8e78e3e4a55a8a91b1ed7c520385e59670acc9c4 |
| os-alloy-1.0.0_5.pkg | 75030 | eecb766a34e4198f86335a5a00edb72ecc4f9949b8be9443d324c579e38d6001 |

The fresh installation left Alloy disabled. Both package checksums and file ownership checks passed. A local receiver decoded the labelled Prometheus sample and matching Loki entry. Fleet mode suppressed the local inputs. A simulated HTTP 503 preserved the last successful Fleet fetch time.

Two checks on the second log row distinguished an unmatched path from a file the service account could not read. Neither check changed saved settings. The authenticated editor saved public preview and live debugging, verified masked fields and restored the fixture. The status-only account could read diagnostics and could not edit settings.

The collector recovered from interruptions at all five activation phases. Guided recovery returned success for an interrupted journal without a request ID. Committed cleanup, orphan recovery and both shutdown paths passed.

Chromium exercised the settings page rendered by OPNsense. Keyboard checks covered all six service actions, both **Customise** buttons, **Refresh status**, validation and deliberate focus changes during a request. The browser exposed persistent, polite status regions for both the pending revision and missing fields. An unchanged refresh did not rewrite the pending text. On the read-only Status page, pause and resume, manual checks and focus preservation passed. These checks covered the browser accessibility tree. They did not measure screen reader speech.

After reboot, the service was ready and the saved and active revisions matched. Restoring earlier settings blocked a stale restart and recovered the expected configuration on the original storage. The direct and supervised migration tests confirmed a labelled metric before handover, after plugin activation and after rollback. The supervised fixture used a separate filesystem, verified independent metrics and log writers and delivered a new scrape after a cold start during a simulated Fleet outage.

Installing only the new runtime over revision 4 held the service stopped for rollback. The retained helper restored the previous pair, configuration and queue. A subsequent full upgrade preserved the running collector’s settings, revisions, user and queue inode. Both package checks passed. The retained recovery copy matched the stopped snapshot.

A move to an 8 MiB volume returned `insufficient_space` during `checking_space` without stopping Alloy. The service log held one corresponding entry. A move to a fresh target succeeded and preserved the old queue separately.

A failed backup in the first package hook left Alloy stopped. Retrying the hook refused replacement and left the maintenance record unchanged. The installed `abort-backup` command released the unstarted upgrade, preserved the partial snapshot and left the collector stopped. A manual start restored the healthy service. Removing both packages preserved the settings and both storage directories.

On a separate fresh installation of revision 4, upgrading both files left Alloy disabled with no active revision. After another boot the service was still stopped, both file checks passed and no maintenance record remained.

The installed recovery commands returned usage and identified a missing directory on stderr. The editor’s saved block list matched an explicit draft review for all 15 choices. A browser check could read the initial status too soon. A delayed response reproduced this, then passed once the test waited for the status to render. Two more normal runs passed with that change. The test rejected any extra draft submission during page load.

All seven release downloads passed GitHub attestation checks against the publication workflow, main branch and tagged source. The migration guide’s workstation commands verified the archive, manifest and checksums. The live feed matched all six files in the signed catalogue archive. A fresh client rejected an unrelated fingerprint and saw no packages. With the pinned fingerprint it found exactly the two expected packages, installed matching bytes and left the service disabled.

## Public release [v1.0.0_4](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_4)


[Source](https://github.com/rknightion/opnsense-plugin-alloy/commit/b2e9996d7a0342168f593e4583ad4d0fccbb22eb) · [Change](https://github.com/rknightion/opnsense-plugin-alloy/pull/23) · [Candidate](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51993423052) · [Publication](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51993933685)

Manifest SHA-256 `7445d83978c6584523d99091f328366576e5a4d35a318497cdc148de779cd974`

| Package | Bytes | SHA-256 |
| --- | ---: | --- |
| alloy-runtime-1.23.0_4.pkg | 95844876 | ef561fe503aff3f3932d02592e281f5224988c27bac9c4690f39527929086ee5 |
| os-alloy-1.0.0_4.pkg | 68225 | 6036be39ce53bdd70c3366c1cfeb5b8d233c60c65df5401e7259a2c440b90dba |

A fresh installation passed the Prometheus and Loki receipt checks. Fleet mode omitted local pipelines. A direct upgrade from v1.0.0 with the original pair retained manually preserved the saved and active revision, storage identity and stopped state. Both package integrity checks passed. The new receipt and rollback snapshot remained after staging cleared. The browser saved and read back public preview and live debugging, then restored the original settings. In a simulated Fleet outage, identical content after a successful retry advanced the fetch time while the load gauge still indicated failure. Changed content restored the load gauge.

## Public release [v1.0.0_3](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_3)


[Source](https://github.com/rknightion/opnsense-plugin-alloy/commit/967b6b17ed6aa2b508f5ed00b52d3bb02e987866) · [Change](https://github.com/rknightion/opnsense-plugin-alloy/pull/22) · [Candidate](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51991346579) · [Publication](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51992689543)

Manifest SHA-256 `4971530602750ccfcd22bd1aba882fda5f83467c043e92a3262a95d75e2db1d9`

| Package | Bytes | SHA-256 |
| --- | ---: | --- |
| alloy-runtime-1.23.0_3.pkg | 95844878 | 9c07d35aaa9d657bb058dc0faf3bdc7099e7adbbf4c671b5e69ae1cb4fe061fa |
| os-alloy-1.0.0_3.pkg | 64004 | c5b67eaf64f1a9fc9b36998c7fcb08bbd9f72ed28b0a06e1d65e5701f89328c2 |

The upgrade from v1.0.0_2 preserved the disabled configuration and the backup. The native dashboard loaded. A status-only account could read diagnostics while settings, recovery and raw logs remained restricted. After the managed child stopped unexpectedly, the supervisor started a ready replacement. A simulated Fleet HTTP 503 preserved the last successful fetch time.

## Public release [v1.0.0_2](https://github.com/rknightion/opnsense-plugin-alloy/releases/tag/v1.0.0_2)


[Source](https://github.com/rknightion/opnsense-plugin-alloy/commit/00924758e00cc3265bd73b2c27385ba26fb19b7b) · [Change](https://github.com/rknightion/opnsense-plugin-alloy/pull/21) · [Candidate](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51989261597) · [Publication](https://github.com/rknightion/opnsense-plugin-alloy/actions/runs/51990679871)

Manifest SHA-256 `c708e0adb898b54d5c89516e19c95ae0e2841923dbc4d01c7f10a8909dc8d293`

| Package | Bytes | SHA-256 |
| --- | ---: | --- |
| alloy-runtime-1.23.0_2.pkg | 95844879 | baba3656a54d6e1ea0bf0978e9f37085ffd9a33dad1ace1ef4c7098badf5a5af |
| os-alloy-1.0.0_2.pkg | 58495 | cd68f48d229ffceb6223db83179251d45db3f607c480261389749eb993736d8c |

The signed pair installed on a clean guest. The Prometheus and Loki receivers saw the expected synthetic data. The upgrade from v1.0.0_1 required manual retention of the old pair, then retained the new pair automatically. The stopped collector stayed stopped. A separate rehearsal that replaced only the runtime entered a recovery hold. Restoring the earlier pair allowed the planned upgrade to succeed.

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
