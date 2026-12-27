<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/tools/migrate.php';

function migrationCli(string ...$args): array
{
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/tools/migrate.php', ...$args];
    $process = proc_open($command, [STDIN, ['pipe', 'w'], ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out, $error];
}

foreach (['--help', '-h'] as $option) {
    [$code, $out, $error] = migrationCli($option);
    insist($code === 0 && $error === '', 'help_failed');
    foreach (['stage', 'preflight', 'handover', 'commit', 'recover', 'rollback'] as $action) {
        insist(str_contains($out, "migrate.php $action"), 'missing_usage');
    }
}
foreach ([
    [], ['unknown-private-value'], ['--help', 'extra'], ['stage'], ['stage', 'one'],
    ['stage', 'one', 'two', 'extra'], ['preflight', 'one', 'extra'], ['handover'],
    ['handover', 'one', 'two', 'three', 'extra'], ['commit'], ['rollback'], ['recover', 'extra'],
] as $args) {
    [$code, $out, $error] = migrationCli(...$args);
    insist($code !== 0 && $out === '' && str_contains($error, 'Usage')
        && !str_contains($error, 'unknown-private-value') && !str_contains($error, 'stopped'), 'bad_usage');
}
// The source directory is not a staged release, even on a FreeBSD test guest.
[$code, $out, $error] = migrationCli('preflight');
insist($code !== 0 && $out === '' && str_contains($error, 'read-only')
    && !str_contains($error, 'recover'), 'misleading_preflight');
foreach ([
    ['stage', 'missing_artifact', false, 'fresh directory'],
    ['handover', 'fleet_acknowledgement_required', false, 'preflight'],
    ['handover', 'concurrent_handover', true, 'lock holder'],
    ['handover', 'install_failed', true, 'recover'],
    ['recover', 'explicit_rollback_required', true, 'rollback'],
    ['commit', 'delivery_confirmation_required', true, 'operation ID'],
    ['rollback', 'wrong_operation', false, 'original staged directory'],
] as [$action, $reason, $journal, $hint]) {
    $message = migrationFailure($action, new DomainException($reason), $journal);
    insist(str_contains($message, "($reason)") && str_contains($message, $hint), 'incorrect_remedy');
    insist($journal || !str_contains($message, 'recover'), 'premature_recovery');
}
insist(!str_contains(migrationFailure('handover', new RuntimeException('sensitive'), true), 'sensitive'), 'detail_leak');
// Like the standalone CLI, load repository helpers for the first time inside stage().
$dir = realpath(sys_get_temp_dir()) . '/alloy-stage-' . bin2hex(random_bytes(10));
insist(mkdir($dir, 0700), 'fixture_directory');
try {
    try {
        Migration::stage("$dir/incomplete", $dir);
        throw new RuntimeException('accepted_empty_package_directory');
    } catch (DomainException $error) {
        insist($error->getMessage() === 'missing_artifact', 'wrong_staging_failure');
    }
    $versions = packageVersions();
    foreach ($versions as $name => $version) {
        file_put_contents("$dir/$name-$version.pkg", "fixture $name $version");
    }
    Migration::stage("$dir/complete", $dir);
    $migration = new Migration("$dir/complete", new MigrationHost(), $dir);
    insist($migration->verifyRelease() === $versions, 'unexpected_staged_versions');
    // Load the staged files in a fresh process without the source tree or OPNsense.
    $exercise = <<<'PHP'
require $argv[1] . '/renderer-bootstrap.php';
loadAlloyRenderer($argv[1]);
try {
    OPNsense\Alloy\Catalogue::seconds('invalid', 'fleet.poll');
} catch (OPNsense\Alloy\ValidationError $error) {
    $source = (new ReflectionClass($error))->getFileName();
    exit($source === $argv[1] . '/ValidationError.php'
        && $error->getMessage() === 'duration' && $error->location === ['field' => 'fleet.poll'] ? 0 : 1);
}
exit(1);
PHP;
    repositoryRun([PHP_BINARY, '-r', $exercise, "$dir/complete"]);
    file_put_contents("$dir/complete/ValidationError.php", 'changed');
    try {
        $migration->verifyRelease();
        throw new RuntimeException('accepted_changed_validation_class');
    } catch (DomainException $error) {
        insist($error->getMessage() === 'release_changed', 'wrong_verification_failure');
    }
} finally {
    foreach (["$dir/incomplete", "$dir/complete", $dir] as $folder) {
        if (is_dir($folder)) {
            foreach (glob("$folder/*") as $file) {
                unlink($file);
            }
            rmdir($folder);
        }
    }
}
echo "Migration CLI help, argument checks, source staging and phase-specific failure guidance passed\n";
