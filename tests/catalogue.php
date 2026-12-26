<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/../tools/repository.php';

// FreeBSD only. Build the candidate pair first. Every pkg client below uses
// empty, private repo, database and cache directories, never the system ones.
function refresh(string $base, string $catalogue, string $trust, bool $expected): void
{
    $repos = newDirectory("$base/repos");
    $db = newDirectory("$base/db");
    $cache = newDirectory("$base/cache");
    file_put_contents("$repos/Alloy.conf", json_encode([
        'Alloy' => [
            'url' => "file://$catalogue", 'enabled' => true, 'signature_type' => 'fingerprints', 'fingerprints' => $trust,
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
}

checkRepository(PHP_OS === 'FreeBSD', 'Run catalogue acceptance in an isolated FreeBSD guest');
umask(0077);
$dir = newDirectory(sys_get_temp_dir() . '/alloy-catalogue-' . bin2hex(random_bytes(12)));
try {
    $key = "$dir/ephemeral.pem";
    repositoryRun([OPENSSL_BIN, 'genrsa', '-out', $key, '2048']);
    bundle(REPO . '/dist', "$dir/bundle");
    require_once "$dir/bundle/migrate.php";
    $migration = new Migration("$dir/bundle", new MigrationHost());
    checkRepository($migration->verifyRelease() === releaseInputs()['packages'], 'Migration receipt did not match the pair');
    signCatalogue("$dir/bundle", "$dir/output", $key, 'packages.example.invalid');
    $catalogue = "$dir/output/www/" . releaseInputs()['track']['path'];
    $trust = "$dir/output/bootstrap";
    refresh("$dir/good", $catalogue, $trust, true);
    file_put_contents("$trust/trusted/Alloy", str_replace('%%SHA256%%', str_repeat('0', 64),
        file_get_contents(TEMPLATES . '/fingerprint.in')));
    refresh("$dir/bad", $catalogue, $trust, false);
    echo "Verified the signed package pair and rejected another trust root\n";
} finally {
    repositoryRun(['/bin/rm', '-rf', $dir]);
}
