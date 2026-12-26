<?php

declare(strict_types=1);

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
            $context = stream_context_create(['http' => ['timeout' => 2, 'follow_location' => 0]]);
            do {
                expect(proc_get_status($process)['running'], 'Alloy exited before readiness');
                $ready = @file_get_contents("http://$address/-/ready", false, $context);
                if (trim((string)$ready) === 'Alloy is ready.') {
                    $html = file_get_contents("http://$address/", false, $context);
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

if ($argc === 1) {
    exit(0);
}
expect($argv[1] === '--native' && PHP_OS === 'FreeBSD', 'Use --native on a clean disposable FreeBSD host');
$pkg = '/usr/local/sbin/pkg';
$binary = '/usr/local/bin/alloy';
$revision = getenv('PKG_REVISION') ?: '0';
expect(preg_match('/^(0|[1-9][0-9]*)$/D', $revision) === 1, 'Invalid package revision');
$version = $release['version'] . ($revision === '0' ? '' : "_$revision");
$archive = "dist/alloy-runtime-$version.pkg";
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
    exercise($binary);
} finally {
    run([$pkg, 'delete', '-y', 'alloy-runtime']);
}
expect(!file_exists($binary), 'Runtime executable survived package removal');
