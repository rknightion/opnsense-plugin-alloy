<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/../tools/repository.php';

chdir(__DIR__ . '/..');

function expect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function metadata(string $name): array
{
    return json_decode(file_get_contents("packaging/$name.json"), true, flags: JSON_THROW_ON_ERROR);
}

function run(array $args, int $expected = 0): string
{
    $process = proc_open($args, [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($process) === $expected, 'Unexpected exit from ' . implode(' ', $args));
    return trim($output);
}

// OPNsense disables PHP URL file wrappers. Probe only our loopback listener.
function probe(string $address, string $path): string
{
    $stream = @stream_socket_client("tcp://$address", $errno, $error, 2);
    if (!$stream) {
        return '';
    }
    try {
        stream_set_timeout($stream, 2);
        fwrite($stream, "GET $path HTTP/1.0\r\nHost: $address\r\nConnection: close\r\n\r\n");
        $response = stream_get_contents($stream, 65536);
        if (!$response || !preg_match('/^HTTP\/1\.[01] 200 /', $response)) {
            return '';
        }
        return explode("\r\n\r\n", $response, 2)[1] ?? '';
    } finally {
        fclose($stream);
    }
}

function exercise(string $binary): void
{
    $dir = sys_get_temp_dir() . '/alloy-smoke-' . bin2hex(random_bytes(10));
    mkdir($dir, 0700);
    try {
        $config = "$dir/config.alloy";
        file_put_contents($config, "logging {\n  level = \"warn\"\n}\n");
        run([$binary, 'validate', $config]);
        file_put_contents("$dir/bad.alloy", "logging {\n");
        run([$binary, 'validate', "$dir/bad.alloy"], 1);
        $address = '127.0.0.1:19584';
        $command = [$binary, 'run', '--disable-reporting', "--storage.path=$dir/data", "--server.http.listen-addr=$address", $config];
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        try {
            $deadline = time() + 30;
            do {
                expect(proc_get_status($process)['running'], 'Alloy exited before readiness');
                $ready = probe($address, '/-/ready');
                if (trim((string)$ready) === 'Alloy is ready.') {
                    $html = probe($address, '/');
                    expect(str_contains($html, '<script') && stripos($html, '<html') !== false, 'Missing embedded UI');
                    expect(proc_get_status($process)['running'], 'Alloy exited during UI probe');
                    echo "Validated configuration and served embedded Alloy UI\n";
                    return;
                }
                usleep(200000);
            } while (time() < $deadline);
            throw new RuntimeException('Alloy readiness timed out');
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    } finally {
        run(['/bin/rm', '-rf', $dir]);
    }
}

$release = metadata('upstream');
$plugin = metadata('os-alloy/manifest');
expect($plugin['origin'] === 'opnsense/os-alloy' && $plugin['licenses'] === ['BSD2CLAUSE'], 'Plugin metadata drift');
expect(version_compare($release['schema_min'], '1.0.0', '<=') && version_compare($release['schema_max'], '1.0.0', '>='),
    'Initial model schema incompatible with release');
$runtime = metadata('alloy-runtime/manifest');
expect($release['abi'] === 'FreeBSD:15:amd64', 'Wrong target ABI');
expect(preg_match('/^\d+\.\d+\.\d+$/D', $release['version']) === 1, 'Require a stable upstream release');
expect(preg_match('/^[0-9a-f]{40}$/D', $release['commit']) === 1, 'Require a full upstream commit');
foreach (['archive_sha256', 'binary_sha256', 'license_sha256'] as $key) {
    expect(preg_match('/^[0-9a-f]{64}$/D', $release[$key]) === 1, "Invalid $key");
}
expect(hash_file('sha256', 'packaging/alloy-runtime/LICENSE') === $release['license_sha256'], 'Licence drift');
$preflight = file_get_contents('packaging/alloy-runtime/+PRE_UPGRADE');
expect($runtime['name'] === 'alloy-runtime' && str_contains($preflight, 'for owner in alloy grafana-alloy')
    && str_contains($preflight, 'pkg info -e "$owner"'), 'Missing package ownership checks');
expect(!isset($runtime['deps']), 'Standalone runtime must not require the plugin');
echo "Runtime manifest and licence checked\n";

$selector = [PHP_BINARY, 'tools/repository.php', 'track'];
$track = json_decode(run([...$selector, '26.7', $release['abi']]), true, flags: JSON_THROW_ON_ERROR);
expect($track['opnsense'] === '26.7' && $track['abi'] === $release['abi'] && $track['php'] === '8.5',
    'Release track and builder target differ');
run([...$selector, 'unknown', $release['abi']], 1);
run([...$selector, '26.7', 'unknown'], 1);
echo "Supported release track selected and unsupported targets refused\n";

foreach (['packages.example.invalid', 'example.github.io/example-alloy'] as $location) {
    $config = catalogueBootstrap($location, '26.7/FreeBSD-15-amd64');
    expect(str_contains($config, "url: \"https://$location/26.7/FreeBSD-15-amd64\""),
        "Incorrect bootstrap URL for $location");
}
foreach (['https://example.github.io/project', 'example.github.io:443/project', 'example.github.io/',
    'example.github.io/.', 'example.github.io/..', 'example.github.io/project/extra', 'example.github.io/%2e%2e',
    'example.github.io/project?query', 'example.github.io/project#fragment', 'example.github.io/a"b'] as $location) {
    try {
        catalogueBootstrap($location, '26.7/FreeBSD-15-amd64');
    } catch (RuntimeException $error) {
        expect(str_starts_with($error->getMessage(), 'Expected a hostname'), $error->getMessage());
        continue;
    }
    throw new RuntimeException("Accepted invalid catalogue location $location");
}
echo "Catalogue URLs preserve the optional project path and reject invalid inputs\n";

$actions = file_get_contents('src/opnsense/service/conf/actions.d/actions_alloy.conf');
preg_match_all('/^\h*\[([^\]\r\n]+)\]\h*\r?$/m', $actions, $sections);
sort($sections[1]);
expect($sections[1] === ['enqueue', 'status', 'validate'], 'Unexpected Alloy configd action list');

if ($argc === 1) {
    exit(0);
}
expect($argv[1] === '--native' && PHP_OS === 'FreeBSD', 'Use --native on a clean disposable FreeBSD host');
$pkg = '/usr/local/sbin/pkg';
$binary = '/usr/local/bin/alloy';
$override = getenv('PKG_REVISION');
$revision = $override === false || $override === '' ? (string)(packageRevision() + 1) : $override;
expect(preg_match('/^[1-9][0-9]*$/D', $revision) === 1 && (int)$revision > packageRevision(),
    'Expected a newer second package revision');
$versions = packageVersions();
$version = $versions['alloy-runtime'];
$upgrade = packageVersions($revision)['alloy-runtime'];
$archive = "dist/alloy-runtime-$version.pkg";
$next = "dist/alloy-runtime-$upgrade.pkg";
expect(is_file($archive) && is_file($next), 'Build both the original and revisioned packages first');
$pluginArchive = "dist/os-alloy-{$versions['os-alloy']}.pkg";
$manifest = json_decode(run(['/usr/bin/tar', '-xOf', $pluginArchive, '+MANIFEST']), true, flags: JSON_THROW_ON_ERROR);
expect($manifest['annotations']['product_tier'] === '4'
    && $manifest['deps']['alloy-runtime']['version'] === $version, 'Wrong plugin tier or runtime dependency');
foreach (['pre-install', 'post-install', 'pre-deinstall', 'post-deinstall'] as $hook) {
    expect(!empty($manifest['scripts'][$hook]), "Missing plugin hook: $hook");
}
$expected = [
    '/usr/local/opnsense/version/alloy',
    '/usr/local/share/os-alloy/upstream.json',
    '/usr/local/share/licenses/os-alloy/LICENSE',
    '/usr/local/opnsense/scripts/OPNsense/Alloy/recover.php',
];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src', FilesystemIterator::SKIP_DOTS)) as $entry) {
    $expected[] = '/usr/local/' . substr($entry->getPathname(), 4);
}
$files = array_keys($manifest['files']);
sort($expected);
sort($files);
expect($files === $expected && in_array('/usr/local/etc/rc.d/alloy', $files, true) && !in_array($binary, $files, true),
    'Unexpected plugin payload');
run([$pkg, 'info', '-e', 'alloy-runtime'], 1);
expect(!file_exists($binary) && !file_exists('/usr/local/etc/rc.d/alloy'), 'Existing Alloy installation');
run([$pkg, 'add', $archive]);
try {
    $info = run([$pkg, 'query', '%n %v %q %sh', 'alloy-runtime']);
    echo "$info\n";
    expect(str_starts_with($info, "alloy-runtime $version FreeBSD:15:amd64 "), 'Wrong installed version or ABI');
    $files = explode("\n", run([$pkg, 'query', '%Fp', 'alloy-runtime']));
    sort($files);
    expect($files === [
        $binary,
        '/usr/local/share/alloy-runtime/upstream.json',
        '/usr/local/share/licenses/alloy-runtime/LICENSE',
    ], 'Unexpected runtime payload');
    expect(hash_file('sha256', $binary) === $release['binary_sha256'], 'Installed executable digest mismatch');
    expect(str_contains(run([$binary, '--version']), $release['version']), 'Wrong executable version');
    run(['pgrep', '-x', 'alloy'], 1);
    putenv("ALLOY_BIN=$binary");
    echo run([PHP_BINARY, 'tests/renderer.php']), "\n";
    exercise($binary);
    foreach ([$upgrade => $next, $version => $archive] as $target => $file) {
        // A local file plus -U keeps recovery independent of the configured repositories.
        run([$pkg, 'install', '-U', '-y', realpath($file)]);
        expect(run([$pkg, 'query', '%v', 'alloy-runtime']) === $target, 'Wrong version after transaction');
        expect(run([$pkg, 'which', '-q', $binary]) === "alloy-runtime-$target", 'Wrong runtime owner');
        expect(hash_file('sha256', $binary) === $release['binary_sha256'], 'Executable changed');
        run(['pgrep', '-x', 'alloy'], 1);
        exercise($binary);
        echo "Verified runtime transaction to $target\n";
    }
} finally {
    run([$pkg, 'delete', '-y', 'alloy-runtime']);
}
expect(!file_exists($binary), 'Runtime executable survived package removal');
