---
description: Build and qualify a matching runtime and plugin, publish signed packages to GitHub Pages or sign a FreeBSD catalogue offline.
kind: guide
reader: contributor
---

# Publish the Alloy packages

Use the same reviewed commit and package archives throughout qualification and publication.
To install an existing release, follow the [installation guide](distribution.md).

## Publish a release

1. Increment the [shared package revision](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/packaging/revision.json)
   so both packages advance. Check the resulting versions with `pkg version -t`.
   Dispatch the [candidate workflow](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/.github/workflows/release.yml)
   on `main`. The build runs FreeBSD package and
   catalogue checks and produces `alloy-candidate-<commit>` with the
   `release/` bundle and signing inputs under `index/`. The source commit
   and the upstream and package digests are recorded in `release/manifest.json`.
2. Qualify those exact packages. Record the source commit, manifest SHA-256,
   package sizes, signed repository checks, install, paired upgrade, rollback,
   and telemetry and capacity results on an appliance. Use the
   [appliance tests](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/testing.md)
   and [qualification log](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/docs/qualification.md)
   to record the proof. Check the [upgrade and recovery procedure](upgrade.md).
3. Dispatch the [publication workflow](https://github.com/rknightion/opnsense-plugin-alloy/blob/main/.github/workflows/publish.yml)
   on the same `main` commit. Pass the qualifying run
   ID as `candidate_run` and the approved SHA-256 of `release/manifest.json`
   as `manifest_sha256`. Use the protected `alloy-signing` environment to
   authorise the job. It uses GitHub OIDC to authenticate to OpenBao.
   The workflow verifies the signed catalogue with native `pkg` before deploying
   the Pages site.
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

Starting with `v1.0.0_5`, the archive job creates a GitHub attestation for
all seven files after the native catalogue check and package hash checks.
It ties the published bytes to the publication workflow and source commit.
The FreeBSD build runs separately. Keep the candidate run, tested manifest
digest and appliance results as evidence of that build. The signed catalogue
and pinned fingerprint still govern installation through `pkg`.

Before announcing a release, [verify the migration downloads](migration.md#verify-the-downloads).
Apply the same check to the other four assets. A failed check blocks the handover.

### Correct a published release

The repository protects version tags against deletion and updates. Revision 5
was the pilot for publication attestations. We enabled [immutable releases](https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases)
after verifying that pilot. The setting applies to new releases. Keep the
revision 5 checksums and attestations for verifying those earlier files.

The workflow passes all seven files to [GitHub CLI](https://cli.github.com/manual/gh_release_create).
It creates a draft, uploads the files and publishes it. If an upload fails,
check for a partial draft and compare each file against the approved archives
before publishing. Never point an existing version at different bytes.

To correct a published package, issue a new matching package pair and run
qualification again. For a documentation correction, edit the release notes
and link the corrected instructions.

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
`GITHUB_SHA`. Keep it set through building, bundling and signing. Put the pinned
upstream archive outside the checkout and pass its path to both runtime builds.

```sh
archive=/path/to/alloy-freebsd-amd64.zip
just package-runtime "$archive"
just package-plugin
just package-next-runtime "$archive"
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
