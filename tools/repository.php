<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/recover.php';

const REPO = __DIR__ . '/..';
const TEMPLATES = REPO . '/packaging/repository';
const OPENSSL_BIN = '/usr/bin/openssl';
const PKG_BIN = '/usr/local/sbin/pkg';

function checkRepository(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function repositoryJson(string $file): array
{
    return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

function selectTrack(string $family, string $abi): array
{
    $policy = repositoryJson(TEMPLATES . '/tracks.json');
    checkRepository($policy['retain_qualified_pairs'] >= 2, 'Keep the previous qualified pair');
    foreach ($policy['tracks'] as $track) {
        if ($track['opnsense'] === $family && $track['abi'] === $abi) {
            return $track;
        }
    }
    throw new RuntimeException('Unsupported OPNsense family or ABI. Do not override ABI or remove settings and state.');
}

function repositoryRun(array $command, string $input = ''): string
{
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if ($input !== '') {
        fwrite($pipes[0], $input);
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    checkRepository(proc_close($process) === 0, basename($command[0]) . ' failed');
    return $output;
}

function newDirectory(string $path): string
{
    checkRepository(!file_exists($path) && !is_link($path), 'Output already exists. Choose a new release directory.');
    mkdir($path, 0755, true);
    return realpath($path);
}

function packageRevision(): int
{
    $revision = repositoryJson(REPO . '/packaging/revision.json')['revision'] ?? null;
    checkRepository(is_int($revision) && $revision >= 0, 'Invalid release package revision');
    return $revision;
}

function packageVersions(?string $revision = null): array
{
    $revision ??= (string)packageRevision();
    checkRepository(preg_match('/^(0|[1-9][0-9]*)$/D', $revision) === 1, 'Invalid package revision');
    $suffix = $revision === '0' ? '' : "_$revision";
    return [
        'alloy-runtime' => repositoryJson(REPO . '/packaging/upstream.json')['version'] . $suffix,
        'os-alloy' => repositoryJson(REPO . '/packaging/os-alloy/manifest.json')['version'] . $suffix,
    ];
}

function releaseInputs(): array
{
    $release = repositoryJson(REPO . '/packaging/upstream.json');
    return [
        'track' => selectTrack('26.7', $release['abi']),
        'upstream' => $release,
        'packages' => packageVersions(),
    ];
}

function copyPair(string $source, string $target, array $inputs): array
{
    $hashes = [];
    $manifests = [];
    foreach ($inputs['packages'] as $name => $version) {
        $base = "$name-$version.pkg";
        $file = "$target/$base";
        checkRepository(is_file("$source/$base") && !is_link("$source/$base"), "Missing $base");
        checkRepository(copy("$source/$base", $file), "Cannot stage $base");
        $manifest = json_decode(repositoryRun(['/usr/bin/tar', '-xOf', $file, '+MANIFEST']), true, flags: JSON_THROW_ON_ERROR);
        $manifests[$name] = $manifest;
        $annotations = $manifest['annotations'];
        checkRepository(($annotations['alloy_source_commit'] ?? null) === $inputs['source_commit'],
            "Source commit mismatch for $base");
        checkRepository($manifest['abi'] === $inputs['track']['abi']
            && $annotations['alloy_binary_sha256'] === $inputs['upstream']['binary_sha256']
            && $annotations['alloy_schema_min'] === $inputs['upstream']['schema_min']
            && $annotations['alloy_schema_max'] === $inputs['upstream']['schema_max'], 'Incompatible release metadata');
        if ($name === 'os-alloy') {
            checkRepository($annotations['product_abi'] === $inputs['track']['opnsense']
                && $annotations['product_tier'] === '4', 'Mismatched plugin and runtime');
        }
        $hashes[$base] = hash_file('sha256', $file);
    }
    checkRepository(validateTargets($manifests) === $inputs['packages'], 'Unexpected package versions');
    return $hashes;
}

function sourceRevision(): string
{
    // Actions stages a checkout in a FreeBSD VM without Git. A source archive
    // likewise needs its reviewed commit supplied by the staging host.
    $revision = getenv('GITHUB_SHA') ?: '';
    if (file_exists(REPO . '/.git') && getenv('GITHUB_ACTIONS') !== 'true') {
        $git = ['git', '-C', REPO];
        $head = trim(repositoryRun([...$git, 'rev-parse', 'HEAD']));
        checkRepository($revision === '' || $revision === $head, 'GITHUB_SHA does not match HEAD');
        checkRepository(repositoryRun([...$git, 'status', '--porcelain', '--untracked-files=no']) === ''
            && repositoryRun([...$git, 'ls-files', '--others', '--', 'src']) === '', 'Use a clean source checkout');
        $revision = $head;
    }
    checkRepository(preg_match('/^[a-f0-9]{40}$/D', $revision) === 1, 'Missing source commit');
    return $revision;
}

function migrationSources(): array
{
    $library = REPO . '/src/opnsense/mvc/app/library/OPNsense/Alloy';
    return [
        __DIR__ . '/migrate.php',
        __DIR__ . '/recover.php',
        __DIR__ . '/renderer-bootstrap.php',
        "$library/Renderer.php",
        "$library/Fragments.php",
        "$library/Catalogue.php",
        "$library/ValidationError.php",
    ];
}

function bundle(string $dist, string $destination): void
{
    $report = releaseInputs();
    $report['source_commit'] = sourceRevision();
    $dir = newDirectory($destination);
    $report['sha256'] = copyPair($dist, $dir, $report);
    foreach (migrationSources() as $source) {
        $base = basename($source);
        checkRepository(is_file($source) && !is_link($source) && copy($source, "$dir/$base"), "Cannot stage $base");
        $report['sha256'][$base] = hash_file('sha256', "$dir/$base");
    }
    // The migration tool can consume this directory directly after the bundle
    // is copied into a private location and independently verified.
    file_put_contents("$dir/release.json", json_encode([
        'versions' => $report['packages'], 'files' => $report['sha256'],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    $report['sha256']['release.json'] = hash_file('sha256', "$dir/release.json");
    file_put_contents("$dir/manifest.json", json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    echo "Lab bundle manifest SHA256 ", hash_file('sha256', "$dir/manifest.json"), "\n";
}

// The external signing protocol in pkg-repo(8) signs the ASCII digest without
// the trailing newline. Only the signature and public key go back to pkg.
function signDigest(): void
{
    $key = getenv('ALLOY_CATALOGUE_KEY');
    $digest = trim(fgets(STDIN));
    checkRepository(is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $digest) === 1, 'Invalid catalogue digest');
    $signature = repositoryRun([OPENSSL_BIN, 'dgst', '-sign', $key, '-sha256', '-binary'], $digest);
    $public = repositoryRun([OPENSSL_BIN, 'rsa', '-in', $key, '-pubout']);
    echo "SIGNATURE\n", $signature, "\nCERT\n", $public, "END\n";
}

function catalogueBootstrap(string $location, string $track): string
{
    [$host, $project] = array_pad(explode('/', $location, 2), 2, null);
    checkRepository(filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        && str_contains($host, '.') && ($project === null || (
            preg_match('/\A[A-Za-z0-9._-]+\z/', $project) === 1 && !in_array($project, ['.', '..'], true)
        )), 'Expected a hostname with an optional project path and without a scheme or port');
    return strtr(file_get_contents(TEMPLATES . '/Alloy.conf.in'), ['%%HOST%%' => $location, '%%TRACK%%' => $track]);
}

function signCatalogue(string $source, string $destination, string $pem, string $location): void
{
    $inputs = releaseInputs();
    $track = $inputs['track']['path'];
    $bootstrap = catalogueBootstrap($location, $track);
    $key = realpath($pem);
    checkRepository($key !== false && is_file($key) && !is_link($pem) && !(fileperms($key) & 0077)
        && !str_starts_with($key, realpath(REPO) . '/')
        && !str_starts_with($key, realpath($source) . '/'), 'Use a private key outside the workspace and release bundle');
    $report = repositoryJson("$source/manifest.json");
    $inputs['source_commit'] = sourceRevision();
    foreach ($inputs as $field => $value) {
        checkRepository($report[$field] === $value, 'Bundle does not match the reviewed release');
    }
    $base = newDirectory($destination);
    $dir = "$base/www/$track";
    $target = newDirectory("$dir/All");
    foreach (copyPair($source, $target, $inputs) as $file => $digest) {
        checkRepository(hash_equals($report['sha256'][$file], $digest), 'Package digest changed');
    }
    $public = repositoryRun([OPENSSL_BIN, 'rsa', '-in', $key, '-pubout']);
    checkRepository(preg_match('~^/[a-zA-Z0-9_./-]+$~D', __FILE__) === 1, 'Use a simple absolute signing tool path');
    putenv("ALLOY_CATALOGUE_KEY=$key");
    try {
        repositoryRun([PKG_BIN, 'repo', $dir, 'signing_command:', '/usr/local/bin/php', __FILE__, 'sign-digest']);
    } finally {
        putenv('ALLOY_CATALOGUE_KEY');
    }
    checkRepository(is_file("$dir/meta.conf") && is_file("$dir/packagesite.pkg"), 'Missing signed catalogue');
    $trust = newDirectory("$base/bootstrap/trusted");
    newDirectory("$base/bootstrap/revoked");
    file_put_contents("$trust/Alloy", str_replace('%%SHA256%%', hash('sha256', $public),
        file_get_contents(TEMPLATES . '/fingerprint.in')));
    file_put_contents("$base/bootstrap/Alloy.conf", $bootstrap);
    echo "Signed offline catalogue. Provision bootstrap separately. Public key SHA256 ", hash('sha256', $public), "\n";
}

if (realpath($argv[0] ?? '') === __FILE__) {
    set_error_handler(static function (int $severity, string $message): never {
        throw new RuntimeException($message);
    });
    try {
        match ($argv[1] ?? '') {
            'track' => print(json_encode(selectTrack($argv[2], $argv[3]), JSON_THROW_ON_ERROR) . "\n"),
            'bundle' => bundle($argv[2], $argv[3]),
            'sign' => signCatalogue($argv[2], $argv[3], $argv[4], $argv[5]),
            'sign-digest' => signDigest(),
            default => throw new RuntimeException('Use track FAMILY ABI, bundle DIST OUTPUT or sign BUNDLE OUTPUT PEM HOST[/PROJECT]'),
        };
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
}
