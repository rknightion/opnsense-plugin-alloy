<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/../tools/archive.php';

function syntheticCandidate(array $inputs): void
{
    newDirectory('release');
    newDirectory('index');
    $rows = [];
    $report = $inputs;
    foreach ($inputs['packages'] as $name => $version) {
        $plugin = $name === 'os-alloy';
        $file = "$name-$version.pkg";
        $row = [
            'name' => $name, 'version' => $version, 'abi' => $inputs['track']['abi'],
            'path' => "All/$file", 'repopath' => "All/$file",
            'annotations' => [
                'alloy_source_commit' => $inputs['source_commit'],
                'alloy_binary_sha256' => $inputs['upstream']['binary_sha256'],
                'alloy_schema_min' => $inputs['upstream']['schema_min'],
                'alloy_schema_max' => $inputs['upstream']['schema_max'],
                'product_abi' => $inputs['track']['opnsense'], 'product_tier' => '4',
            ],
        ];
        $manifest = $row + [
            'prefix' => '/usr/local', 'origin' => $plugin ? 'opnsense/os-alloy' : 'sysutils/alloy-runtime',
            'deps' => $plugin ? ['alloy-runtime' => ['version' => $inputs['packages']['alloy-runtime']]] : [],
            'scripts' => ['pre-install' => 'true', 'post-install' => 'true'],
            'files' => ["/usr/local/share/$name/upstream.json" => '-',
                ($plugin ? '/usr/local/etc/rc.d/alloy' : '/usr/local/bin/alloy') => '-'],
        ];
        file_put_contents('+MANIFEST', json_encode($manifest, JSON_THROW_ON_ERROR));
        repositoryRun(['/usr/bin/tar', '-cf', "release/$file", '+MANIFEST']);
        $report['sha256'][$file] = hash_file('sha256', "release/$file");
        $rows[] = $row + ['pkgsize' => filesize("release/$file")];
    }
    foreach ([
        'release.json', 'migrate.php', 'recover.php', 'renderer-bootstrap.php',
        'Renderer.php', 'Fragments.php', 'Catalogue.php', 'ValidationError.php',
    ] as $file) {
        file_put_contents("release/$file", 'fixture');
        $report['sha256'][$file] = hash_file('sha256', "release/$file");
    }
    file_put_contents('index/meta.conf', "version = 2;\n");
    file_put_contents('index/data', json_encode(['packages' => $rows], JSON_THROW_ON_ERROR));
    file_put_contents('index/packagesite.yaml', implode("\n", array_map('json_encode', $rows)) . "\n");
    foreach (['data', 'meta.conf', 'packagesite.yaml'] as $entry) {
        $report['index'][$entry] = hash_file('sha256', "index/$entry");
    }
    file_put_contents('release/manifest.json', json_encode($report, JSON_THROW_ON_ERROR));
}

function rejectCandidate(array $inputs, OpenSSLAsymmetricKey $key, string $expected): void
{
    try {
        signCandidate($inputs, $key);
    } catch (RuntimeException $error) {
        checkRepository($error->getMessage() === $expected && !file_exists('signed'), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected rejection: $expected");
}

function verifyArchives(array $inputs, string $repo): void
{
    $packages = array_map('basename', glob('release/*.pkg'));
    $package = "$repo/All/{$packages[0]}";
    $original = file_get_contents($package);
    file_put_contents($package, 'changed');
    try {
        writeReleaseAssets($inputs);
        throw new RuntimeException('Accepted a changed package');
    } catch (RuntimeException $error) {
        checkRepository($error->getMessage() === "Signed package differs from the approved bundle: {$packages[0]}"
            && !file_exists('assets'), $error->getMessage());
    }
    file_put_contents($package, $original);
    // Empty directories can disappear between the signing and publication jobs.
    rmdir('signed/bootstrap/revoked');
    writeReleaseAssets($inputs);
    $sums = '';
    $files = [...$packages, 'manifest.json', 'alloy-bootstrap.tar.gz', 'alloy-migration.tar.gz', 'alloy-repository.tar.gz'];
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        $sums .= hash_file('sha256', "assets/$file") . "  $file\n";
    }
    checkRepository(file_get_contents('assets/SHA256SUMS') === $sums, 'Incorrect release checksums');
    foreach ([...$packages, 'manifest.json'] as $file) {
        checkRepository(file_get_contents("assets/$file") === file_get_contents("release/$file"), "Changed $file");
    }
    foreach (['bootstrap' => 'signed/bootstrap', 'repository' => 'signed/www', 'migration' => 'release'] as $name => $source) {
        $archive = "assets/alloy-$name.tar.gz";
        $members = explode("\n", rtrim(repositoryRun(['/usr/bin/tar', '-tzf', $archive]), "\n"));
        $expected = [basename($source) . '/'];
        $tree = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            $path = $entry->getPathname();
            $member = $name === 'migration' ? $path : substr($path, strlen('signed/'));
            $expected[] = $member . ($entry->isDir() ? '/' : '');
            if ($entry->isFile()) {
                checkRepository(repositoryRun(['/usr/bin/tar', '-xzOf', $archive, $member]) === file_get_contents($path),
                    "Archive payload mismatch in $member");
            }
        }
        sort($expected, SORT_STRING);
        checkRepository($members === $expected, "Unexpected archive members in $name");
    }
    checkRepository(is_dir('signed/bootstrap/revoked'), 'Missing empty revocation directory');
    echo "Release archives, exact members, payloads, checksums and tamper rejection passed\n";
}

umask(0077);
$dir = newDirectory(sys_get_temp_dir() . '/alloy-publish-' . bin2hex(random_bytes(12)));
$cwd = getcwd();
try {
    chdir($dir);
    $inputs = releaseInputs() + ['source_commit' => str_repeat('a', 40)];
    syntheticCandidate($inputs);
    $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    checkRepository(openssl_pkey_export($private, $pem), 'Cannot generate fixture key');
    putenv('ALLOY_SIGNING_KEY=' . base64_encode($pem));
    $key = publicationKey();
    checkRepository(getenv('ALLOY_SIGNING_KEY') === false, 'Signing key still in environment');
    $public = openssl_pkey_get_details($private)['key'];
    $fingerprint = hash('sha256', $public);
    putenv('ALLOY_PUBLIC_SHA256=' . str_repeat('0', 64));
    rejectCandidate($inputs, $key, 'Unexpected signing key');
    putenv("ALLOY_PUBLIC_SHA256=$fingerprint");
    putenv('MANIFEST_SHA256=' . str_repeat('0', 64));
    rejectCandidate($inputs, $key, 'Unapproved manifest');
    putenv('MANIFEST_SHA256=' . hash_file('sha256', 'release/manifest.json'));
    rejectCandidate(array_replace($inputs, ['source_commit' => str_repeat('b', 40)]), $key, 'Release inputs or hashes changed');
    foreach (['release/migrate.php', 'release/ValidationError.php', ...glob('release/*.pkg'),
        'index/data', 'index/packagesite.yaml', 'index/meta.conf'] as $file) {
        $original = file_get_contents($file);
        file_put_contents($file, 'changed');
        rejectCandidate($inputs, $key, 'Release inputs or hashes changed');
        file_put_contents($file, $original);
    }
    rename('index/data', 'original');
    symlink('../original', 'index/data');
    rejectCandidate($inputs, $key, 'Expected a regular non-empty file in index');
    unlink('index/data');
    rename('original', 'index/data');
    // Even a matching approval digest must not authorise an unrelated package path.
    $manifest = file_get_contents('release/manifest.json');
    $candidate = repositoryJson('release/manifest.json');
    $rows = repositoryJson('index/data')['packages'];
    $rows[0]['path'] = 'All/unrelated.pkg';
    $data = file_get_contents('index/data');
    $site = file_get_contents('index/packagesite.yaml');
    file_put_contents('index/data', json_encode(['packages' => $rows], JSON_THROW_ON_ERROR));
    file_put_contents('index/packagesite.yaml', implode("\n", array_map('json_encode', $rows)) . "\n");
    foreach (['data', 'packagesite.yaml'] as $entry) {
        $candidate['index'][$entry] = hash_file('sha256', "index/$entry");
    }
    file_put_contents('release/manifest.json', json_encode($candidate, JSON_THROW_ON_ERROR));
    putenv('MANIFEST_SHA256=' . hash_file('sha256', 'release/manifest.json'));
    rejectCandidate($inputs, $key, 'Unexpected catalogue entry');
    file_put_contents('index/data', $data);
    file_put_contents('index/packagesite.yaml', $site);
    file_put_contents('release/manifest.json', $manifest);
    putenv('MANIFEST_SHA256=' . hash_file('sha256', 'release/manifest.json'));
    signCandidate($inputs, $key);
    $track = $inputs['track']['path'];
    $repo = "signed/www/$track";
    foreach (['data' => 'data.pkg', 'packagesite.yaml' => 'packagesite.pkg'] as $entry => $archive) {
        $members = repositoryRun(['/usr/bin/tar', '-tf', "$repo/$archive"]);
        checkRepository($members === "$entry.sig\n$entry.pub\n$entry\n", 'Unexpected signature archive');
        $read = static fn(string $name): string => repositoryRun(['/usr/bin/tar', '-xOf', "$repo/$archive", $name]);
        checkRepository($read("$entry.pub") === $public && $read($entry) === file_get_contents("index/$entry")
            && openssl_verify(hash_file('sha256', "index/$entry"), $read("$entry.sig"), $public, OPENSSL_ALGO_SHA256) === 1,
            'Signature or archive payload changed');
    }
    checkRepository(file_get_contents("$repo/meta") === file_get_contents('index/meta.conf')
        && file_get_contents("$repo/meta.conf") === file_get_contents('index/meta.conf')
        && str_contains(file_get_contents('signed/bootstrap/trusted/Alloy'), $fingerprint)
        && is_dir('signed/bootstrap/revoked')
        && str_contains(file_get_contents('signed/bootstrap/Alloy.conf'), "https://rknightion.github.io/opnsense-plugin-alloy/$track"),
        'Unexpected bootstrap or metadata');
    echo "Verified both catalogue signatures, bootstrap, key pinning and candidate tamper rejection\n";
    verifyArchives($inputs, $repo);
} finally {
    chdir($cwd);
    repositoryRun(['/bin/rm', '-rf', $dir]);
}
