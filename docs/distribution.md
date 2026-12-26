# Distribution and qualification

The initial track is a **lab candidate** for OPNsense 26.7, FreeBSD 15 amd64 and PHP 8.5. Neither a production hostname nor a trust root has been provisioned. The plugin is a third-party Tier 4 package.

## Build once

Use a clean FreeBSD 15.1 amd64 builder with PHP 8.5, its filter and ctype extensions, pkg, OpenSSL, git, bash and just. Check out the reviewed commit. Local builds, bundling and signing require a clean checkout. Both packages record the checkout commit in `alloy_source_commit`. Bundling and signing reject a missing or different commit even when versions match.

The Actions VM trusts the commit supplied by the workflow in `GITHUB_SHA`. For an offline source archive without Git metadata, verify the archive independently and export its full 40-character commit as `GITHUB_SHA` before building either package. Keep it set for every step that uses the archive. Run these recipes in order.

```sh
just package-runtime
just package-plugin
PKG_REVISION=1 just package-runtime
just native-test
just catalogue-test
just release-bundle
```

The workflow also accepts manual dispatch and version tags. It serialises builds and uploads a lab bundle to Actions for 30 days. It has read-only repository access. It neither publishes a GitHub Release nor deploys a catalogue. The test key is disposable and stays outside the workspace.

The two base packages, migration and recovery tools, renderer dependencies, release receipt and digest manifest are in `release/`. The extra runtime revision exercises pkg replacement only. Record the source commit, upstream digests, release manifest digest, package sizes and test results. Independently verify the provenance of the release manifest and every listed digest before using the files. A checksum supplied beside a package alone provides no independent provenance.

For offline migration, copy the verified bundle to a new persistent root-owned directory with mode 0700 outside package paths. Set file modes to 0600. From there run `php migrate.php preflight`. Keep this directory private once migration starts. Never put a used staging directory back into release storage.

## Sign offline

On a trusted FreeBSD signing host check out the same reviewed source and verify the bundle against the independent release record. Choose an approved DNS name and provision a private RSA signing key separately. Keep the key outside the repository, bundle and output trees, accessible only to its owner. Keep its reference in private operations records. Run the following with the path to that key and a fresh output directory.

```sh
just sign-catalogue release signed-output "$KEY_PATH" "$CATALOGUE_HOST"
```

The tool checks package metadata and digests and copies only the matching pair into the selected track. It uses the [FreeBSD pkg external signing protocol](https://man.freebsd.org/cgi/man.cgi?query=pkg-repo&sektion=8), so clients can verify separately distributed fingerprints. It never sends files to a server. Inspect the output and retain the public-key digest separately.

- `signed-output/www/` contains only the catalogue and public packages. Publish this tree over HTTPS only after qualification and explicit publication approval.
- `signed-output/bootstrap/` contains the repository definition and trust material. Distribute these over an independently authenticated channel. Confirm the public-key SHA-256 fingerprint with the maintainer before installing it. Keep the signing key private.

## Select and qualify a track

Run `just release-track 26.7 FreeBSD:15:amd64` using the actual series and ABI. Check PHP and pcntl separately. An unknown pair fails closed. Before a major OPNsense change, stop the collector, back up settings and stopped state, disable this repository and wait for a qualified matching track. Never override the ABI. Qualify each new series independently, even where the underlying FreeBSD ABI is unchanged.

On a disposable guest only, install the verified trust directories as `/usr/local/etc/pkg/fingerprints/Alloy/trusted` and `/usr/local/etc/pkg/fingerprints/Alloy/revoked`. Install the checked definition at `/usr/local/etc/pkg/repos/Alloy.conf`. Use `pkg update -f -r Alloy` and `pkg rquery -r Alloy '%n %v'`. Expect only the approved pair. Repeat with a wrong fingerprint in a clean guest and require a signature error. Never disable signature checking. The native catalogue check uses isolated databases and a local file transport to test trust independently of HTTPS.

Qualify fresh install with `pkg install -r Alloy os-alloy`. Before updating, retain both installed packages using `php tools/recover.php retain dist` against the verified old pair. Check the active revision, pending settings, queues, running state and delivery before and after Firmware and adapter updates. Rehearse rollback with the staged recovery tool after pkg exits. Verify the previous pair, schema, stopped-state snapshot and delivery together. Never infer WAL downgrade compatibility from the binary version.

## Retention and release gate

Archive every qualified bundle and its signed catalogue under immutable, versioned storage. Retain at least the current and previous qualified pairs with their manifests, public trust evidence and qualification ledgers. Build into a new directory and switch the HTTPS track atomically only after that archive exists. Actions retention cannot serve as the archive.

Production publication remains gated on signed HTTPS bootstrap, wrong-signature rejection, a real version transition, rollback, telemetry evidence, sizing, upgrade coverage and explicit hostname and signing decisions. A live cutover has a separate approval gate.
