<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/repository.php';

const INDEX_ARCHIVES = ['packagesite.yaml' => 'packagesite.pkg', 'data' => 'data.pkg'];
const PAGES_LOCATION = 'rknightion.github.io/opnsense-plugin-alloy';

function publicationFiles(string $dir, array $files): array
{
    sort($files, SORT_STRING);
    checkRepository(is_dir($dir) && !is_link($dir) && scandir($dir) === ['.', '..', ...$files],
        "Unexpected files in $dir");
    $hashes = [];
    foreach ($files as $file) {
        checkRepository(is_file("$dir/$file") && !is_link("$dir/$file") && filesize("$dir/$file") > 0,
            "Expected a regular non-empty file in $dir");
        $hashes[$file] = hash_file('sha256', "$dir/$file");
    }
    return $hashes;
}

function candidate(array $inputs, ?string $approved): array
{
    $files = ['manifest.json', 'release.json', 'migrate.php', 'recover.php', 'Renderer.php', 'Fragments.php', 'Catalogue.php'];
    foreach ($inputs['packages'] as $name => $version) {
        $files[] = "$name-$version.pkg";
    }
    $hashes = publicationFiles('release', $files);
    if ($approved !== null) {
        checkRepository(hash_equals($hashes['manifest.json'], $approved), 'Unapproved manifest');
    }
    unset($hashes['manifest.json']);
    $report = repositoryJson('release/manifest.json');
    $expected = $inputs + ['sha256' => $hashes];
    if ($approved !== null) {
        $expected['index'] = publicationFiles('index', ['meta.conf', ...array_keys(INDEX_ARCHIVES)]);
    }
    // Ignore only the order of the file hashes written by bundle().
    $actual = $report;
    ksort($actual['sha256']);
    checkRepository($actual === $expected, 'Release inputs or hashes changed');
    return $report;
}

function validateIndex(array $report): void
{
    $rows = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file('index/packagesite.yaml', FILE_IGNORE_NEW_LINES));
    checkRepository(repositoryJson('index/data')['packages'] === $rows, 'Catalogue indexes disagree');
    $remaining = $report['packages'];
    foreach ($rows as $row) {
        $name = $row['name'];
        $file = "$name-{$row['version']}.pkg";
        checkRepository(isset($remaining[$name]) && $remaining[$name] === $row['version']
            && $row['abi'] === $report['track']['abi']
            && $row['path'] === "All/$file" && $row['repopath'] === "All/$file"
            && $row['pkgsize'] === filesize("release/$file")
            && $row['annotations']['alloy_source_commit'] === $report['source_commit'], 'Unexpected catalogue entry');
        unset($remaining[$name]);
    }
    checkRepository($remaining === [], 'Incomplete catalogue');
}

function writePublication(string $file, string $contents): void
{
    checkRepository($contents !== '' && file_put_contents($file, $contents) === strlen($contents),
        'Cannot write publication file');
}

function prepareCandidate(array $inputs): void
{
    $report = candidate($inputs, null);
    $repo = newDirectory('.build/publication');
    copyPair('release', newDirectory("$repo/All"), $inputs);
    repositoryRun([PKG_BIN, 'repo', $repo]);
    newDirectory('index');
    writePublication('index/meta.conf', file_get_contents("$repo/meta.conf"));
    foreach (INDEX_ARCHIVES as $entry => $archive) {
        writePublication("index/$entry", repositoryRun(['/usr/bin/tar', '-xOf', "$repo/$archive", $entry]));
    }
    validateIndex($report);
    $report['index'] = publicationFiles('index', ['meta.conf', ...array_keys(INDEX_ARCHIVES)]);
    writePublication('release/manifest.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    echo 'Candidate manifest SHA256 ', hash_file('sha256', 'release/manifest.json'), "\n";
}

function publicationKey(): OpenSSLAsymmetricKey
{
    $encoded = getenv('ALLOY_SIGNING_KEY');
    // Neither git nor tar should inherit the secret.
    checkRepository(putenv('ALLOY_SIGNING_KEY'), 'Cannot clear signing environment');
    unset($_ENV['ALLOY_SIGNING_KEY'], $_SERVER['ALLOY_SIGNING_KEY']);
    $pem = base64_decode($encoded ?: '', true);
    checkRepository(is_string($pem) && preg_match('/\A-{5}BEGIN (RSA )?PRIVATE KEY-{5}\r?\n/', $pem) === 1,
        'Invalid signing key');
    $key = openssl_pkey_get_private($pem);
    checkRepository($key !== false, 'Cannot load signing key');
    return $key;
}

function signCandidate(array $inputs, OpenSSLAsymmetricKey $key): void
{
    $details = openssl_pkey_get_details($key);
    $public = $details['key'];
    $fingerprint = hash('sha256', $public);
    checkRepository($details['type'] === OPENSSL_KEYTYPE_RSA
        && hash_equals($fingerprint, getenv('ALLOY_PUBLIC_SHA256') ?: ''), 'Unexpected signing key');
    $report = candidate($inputs, getenv('MANIFEST_SHA256') ?: '');
    validateIndex($report);
    $track = $inputs['track']['path'];
    $base = newDirectory('signed');
    $dir = "$base/www/$track";
    foreach (copyPair('release', newDirectory("$dir/All"), $inputs) as $file => $hash) {
        checkRepository($report['sha256'][$file] === $hash, 'Staged package changed');
    }
    foreach (['meta.conf', 'meta'] as $name) {
        writePublication("$dir/$name", file_get_contents('index/meta.conf'));
    }
    foreach (INDEX_ARCHIVES as $entry => $archive) {
        $body = file_get_contents("index/$entry");
        // pkg signing_command signs the ASCII digest without a newline.
        $digest = hash('sha256', $body);
        checkRepository($digest === $report['index'][$entry]
            && openssl_sign($digest, $signature, $key, OPENSSL_ALGO_SHA256)
            && openssl_verify($digest, $signature, $public, OPENSSL_ALGO_SHA256) === 1, 'Signing failed');
        writePublication("$base/$entry.sig", $signature);
        writePublication("$base/$entry.pub", $public);
        writePublication("$base/$entry", $body);
        // Keep a retry of the same release byte-identical, including tar headers.
        foreach (["$entry.sig", "$entry.pub", $entry] as $member) {
            checkRepository(touch("$base/$member", 0), 'Cannot normalise index timestamps');
        }
        repositoryRun(['/usr/bin/tar', '--format=ustar', '--zstd', '-cf', "$dir/$archive",
            '-C', $base, "$entry.sig", "$entry.pub", $entry]);
        foreach (["$entry.sig", "$entry.pub", $entry] as $member) {
            unlink("$base/$member");
        }
    }
    $trust = newDirectory("$base/bootstrap/trusted");
    newDirectory("$base/bootstrap/revoked");
    writePublication("$trust/Alloy", str_replace('%%SHA256%%', $fingerprint, file_get_contents(TEMPLATES . '/fingerprint.in')));
    writePublication("$base/bootstrap/Alloy.conf", catalogueBootstrap(PAGES_LOCATION, $track));
}

if (realpath($argv[0]) === __FILE__) {
    set_error_handler(static function (): never {
        throw new RuntimeException('Publication failed');
    });
    try {
        $action = $argv[1] ?? '';
        $key = $action === 'sign' ? publicationKey() : null;
        $inputs = releaseInputs() + ['source_commit' => sourceRevision()];
        match ($action) {
            'prepare' => prepareCandidate($inputs),
            'sign' => signCandidate($inputs, $key),
            default => throw new RuntimeException('Use prepare or sign'),
        };
    } catch (Throwable $error) {
        // Never emit exception details or a stack trace from the key-bearing job.
        fwrite(STDERR, $action === 'sign' ? "Signing rejected\n" : $error->getMessage() . "\n");
        exit(1);
    }
}
