<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once __DIR__ . '/../tools/recover.php';

function rejectPlan(Closure $check): void
{
    try {
        $check();
    } catch (RuntimeException) {
        return;
    }
    throw new LogicException('Accepted an inconsistent package plan');
}

function upgradeManifests(array $versions): array
{
    $manifests = [];
    foreach ($versions as $name => $version) {
        $manifests[$name] = compact('name', 'version') + [
            'abi' => 'FreeBSD:15:amd64', 'prefix' => '/usr/local',
            'origin' => $name === 'os-alloy' ? 'opnsense/os-alloy' : 'sysutils/alloy-runtime',
            'files' => ["/usr/local/share/$name/upstream.json" => '-'],
            'scripts' => ['pre-install' => 'true', 'post-install' => 'true'],
            'annotations' => [
                'product_abi' => '26.7', 'alloy_binary_sha256' => str_repeat('a', 64),
                'alloy_schema_min' => '1.0.0', 'alloy_schema_max' => '1.1.0',
            ],
        ];
    }
    $manifests['alloy-runtime']['files']['/usr/local/bin/alloy'] = '-';
    $manifests['os-alloy']['files']['/usr/local/etc/rc.d/alloy'] = '-';
    $manifests['os-alloy']['deps']['alloy-runtime']['version'] = $versions['alloy-runtime'];
    return $manifests;
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}

$versions = ['alloy-runtime' => '1.23.0_1', 'os-alloy' => '1.0.0_1'];
$dir = sys_get_temp_dir() . '/alloy-plan-check-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    $plan = [];
    foreach ($versions as $name => $version) {
        $path = "$dir/$name-$version.pkg";
        file_put_contents($path, random_bytes(64));
        $sha256 = hash_file('sha256', $path);
        $plan['packages'][$name] = compact('version', 'path', 'sha256');
    }
    $manifests = upgradeManifests($versions);
    foreach (['1.0.0', '1.0.1', '1.1.0'] as $model) {
        requireRecovery(validateTargets($manifests, $model) === $versions, 'Did not accept the compatible target pair');
    }
    foreach (PACKAGES as $name) {
        foreach (['alloy_schema_min' => '1.0.2', 'alloy_schema_max' => '1.0.0'] as $key => $value) {
            $wrong = $manifests;
            $wrong[$name]['annotations'][$key] = $value;
            rejectPlan(fn() => validateTargets($wrong, '1.0.1'));
            $wrong[$name]['annotations'][$key] = '1.*';
            rejectPlan(fn() => validateTargets($wrong, '1.0.1'));
            unset($wrong[$name]['annotations'][$key]);
            rejectPlan(fn() => validateTargets($wrong, '1.0.1'));
        }
    }
    $wrong = $manifests;
    $wrong['os-alloy']['deps']['alloy-runtime']['version'] = '1.23.0';
    rejectPlan(fn() => validateTargets($wrong));
    $wrong = $manifests;
    $wrong['alloy-runtime']['annotations']['alloy_binary_sha256'] = str_repeat('b', 64);
    rejectPlan(fn() => validateTargets($wrong));
    $wrong = $manifests;
    $wrong['os-alloy']['files']['/usr/local/bin/alloy'] = '-';
    rejectPlan(fn() => validateTargets($wrong));
    checkTargets($plan, $versions);
    rejectPlan(fn() => checkTargets($plan, ['os-alloy' => '1.0.0'] + $versions));
    file_put_contents($plan['packages']['alloy-runtime']['path'], 'changed');
    rejectPlan(fn() => checkTargets($plan, $versions));
    echo "Checked planned versions, schema bounds, owners, executable identity and archive substitution\n";
} finally {
    foreach (glob("$dir/*.pkg") as $path) {
        unlink($path);
    }
    rmdir($dir);
}
