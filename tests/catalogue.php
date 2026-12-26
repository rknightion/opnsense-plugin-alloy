<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/../tools/repository.php';

// FreeBSD only. Build the candidate pair first. Every pkg client below uses
// empty, private repo, database and cache directories, never the system ones.
function refresh(string $base, string $catalogue, string $trust, string $url, bool $expected): void
{
    $repos = newDirectory("$base/repos");
    $db = newDirectory("$base/db");
    $cache = newDirectory("$base/cache");
    $config = file_get_contents("$trust/Alloy.conf");
    $fingerprints = '/usr/local/etc/pkg/fingerprints/Alloy';
    checkRepository(str_contains($config, '"' . $url . '"') && str_contains($config, '"' . $fingerprints . '"'),
        'Unexpected bootstrap URL or trust path');
    file_put_contents("$repos/Alloy.conf", strtr($config, [$url => "file://$catalogue", $fingerprints => $trust]));
    $pkg = [PKG_BIN, '-R', $repos, '-o', "PKG_DBDIR=$db", '-o', "PKG_CACHEDIR=$cache"];
    $process = proc_open([...$pkg, 'update', '-f'], [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    if (!$expected) {
        // pkg can report a trust error and still exit zero. Check the actual
        // catalogue exposed to a client using this fresh database as well.
        checkRepository(preg_match('/no trusted public keys|no trusted fingerprints|invalid signature|signature.*(?:failed|invalid)|(?:fingerprint|certificate).*not trusted/i', $output) === 1,
            'Wrong trust root did not cause a signature rejection: ' . $output);
        $query = proc_open([...$pkg, 'rquery', '-U', '-r', 'Alloy', '%n %v'],
            [STDIN, ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $visible = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $result = proc_close($query);
        checkRepository($visible === '' && (($result === 1 && $error === '') || preg_match('/repository|catalogue|database/i', $error)),
            'Untrusted catalogue query did not prove rejection: ' . $visible . $error);
        return;
    }
    checkRepository($code === 0, 'Correctly signed repository rejected: ' . $output);
    $packages = explode("\n", trim(repositoryRun([...$pkg, 'rquery', '-U', '-r', 'Alloy', '%n %v'])));
    sort($packages);
    $expectedPackages = [];
    foreach (releaseInputs()['packages'] as $name => $version) {
        $expectedPackages[] = "$name $version";
    }
    checkRepository($packages === $expectedPackages, 'The signed catalogue must contain exactly the reviewed pair');
    repositoryRun([...$pkg, 'fetch', '-U', '-y', '-r', 'Alloy', '-o', "$base/fetched", '-a']);
    foreach (releaseInputs()['packages'] as $name => $version) {
        $file = "All/$name-$version.pkg";
        $fetched = "$base/fetched/$file";
        checkRepository(is_file($fetched) && hash_file('sha256', $fetched) === hash_file('sha256', "$catalogue/$file"),
            "Fetched package differs from signed source: $file");
    }
}

function rejectStalePair(string $dir): void
{
    $packages = releaseInputs()['packages'];
    foreach ($packages as $stale => $version) {
        $dist = newDirectory("$dir/stale-$stale");
        foreach ($packages as $name => $candidate) {
            $file = "$name-$candidate.pkg";
            $manifest = json_decode(repositoryRun(['/usr/bin/tar', '-xOf', REPO . "/dist/$file", '+MANIFEST']),
                true, flags: JSON_THROW_ON_ERROR);
            if ($name === $stale) {
                $manifest['annotations']['alloy_source_commit'] = str_repeat('0', 40);
            }
            file_put_contents("$dist/+MANIFEST", json_encode($manifest, JSON_THROW_ON_ERROR));
            repositoryRun(['/usr/bin/tar', '-cf', "$dist/$file", '-C', $dist, '+MANIFEST']);
        }
        try {
            bundle($dist, "$dir/reject-$stale");
        } catch (RuntimeException $error) {
            checkRepository($error->getMessage() === "Source commit mismatch for $stale-$version.pkg", $error->getMessage());
            continue;
        }
        throw new RuntimeException("Accepted a stale $stale archive");
    }
}

checkRepository(PHP_OS === 'FreeBSD', 'Run catalogue acceptance in an isolated FreeBSD guest');
umask(0077);
$dir = newDirectory(sys_get_temp_dir() . '/alloy-catalogue-' . bin2hex(random_bytes(12)));
try {
    if (($argv[1] ?? '') === '--published') {
        require_once REPO . '/tools/publish.php';
        $track = releaseInputs()['track']['path'];
        $catalogue = REPO . "/signed/www/$track";
        $trust = newDirectory("$dir/bootstrap");
        newDirectory("$trust/revoked");
        newDirectory("$trust/trusted");
        foreach (['Alloy.conf', 'trusted/Alloy'] as $file) {
            checkRepository(copy(REPO . "/signed/bootstrap/$file", "$trust/$file"), 'Missing bootstrap file');
        }
        $url = 'https://' . PAGES_LOCATION . "/$track";
        checkRepository(file_get_contents("$trust/trusted/Alloy") === str_replace('%%SHA256%%',
            '795a9670a861675cc7fa8639b4af1f35cb46706f3f9d9e8e2e79710eca3e811f', file_get_contents(TEMPLATES . '/fingerprint.in')),
            'Unexpected public fingerprint');
    } else {
        $key = "$dir/ephemeral.pem";
        repositoryRun([OPENSSL_BIN, 'genrsa', '-out', $key, '2048']);
        bundle(REPO . '/dist', "$dir/bundle");
        rejectStalePair($dir);
        require_once "$dir/bundle/migrate.php";
        $migration = new Migration("$dir/bundle", new MigrationHost());
        checkRepository($migration->verifyRelease() === releaseInputs()['packages'], 'Migration receipt did not match the pair');
        $location = 'example.github.io/example-alloy';
        repositoryRun([PHP_BINARY, REPO . '/tools/repository.php', 'sign', "$dir/bundle", "$dir/output", $key, $location]);
        $track = releaseInputs()['track']['path'];
        $catalogue = "$dir/output/www/$track";
        $trust = "$dir/output/bootstrap";
        $url = "https://$location/$track";
    }
    refresh("$dir/good", $catalogue, $trust, $url, true);
    file_put_contents("$trust/trusted/Alloy", str_replace('%%SHA256%%', str_repeat('0', 64),
        file_get_contents(TEMPLATES . '/fingerprint.in')));
    refresh("$dir/bad", $catalogue, $trust, $url, false);
    echo "Verified the project-site bootstrap, fetched the signed pair and rejected another trust root\n";
} finally {
    repositoryRun(['/bin/rm', '-rf', $dir]);
}
