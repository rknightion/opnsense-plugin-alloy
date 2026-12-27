<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Core;

use OPNsense\Alloy\Candidates;

final class Config
{
    private static self $instance;
    private object $config;
    private bool $locked = false;
    public int $saves = 0;

    public function __construct()
    {
        $this->config = (object)['OPNsense' => (object)['Alloy' => new \stdClass()], 'ca' => [], 'cert' => []];
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function object(): object
    {
        return $this->config;
    }

    public function lock(): void
    {
        Candidates::check(!$this->locked);
        $this->locked = true;
    }

    public function unlock(): void
    {
        Candidates::check($this->locked);
        $this->locked = false;
    }

    public function save(string $description): void
    {
        Candidates::check($this->locked);
        $this->saves++;
    }
}

final class Backend
{
    public static int $hashes = 0;
    public static int $validations = 0;
    public static ?\Closure $after = null;

    public function configdpRun(string $command, array $args): string
    {
        Candidates::check($command === 'alloy validate');
        $result = Candidates::consume($args[0]);
        if (self::$after) {
            (self::$after)();
            self::$after = null;
        }
        return $result;
    }
}

namespace OPNsense\Alloy;

use DomainException;
use InvalidArgumentException;
use LogicException;
use OPNsense\Core\Backend;
use OPNsense\Core\Config as Core;

// The in-memory fields stand in for OPNsense's model. Exercise the real
// settings merge, validator handoff, candidate files, writer and state plans.
final class Alloy
{
    public function __get(string $name): Field
    {
        return new Field(Core::getInstance()->object()->OPNsense->Alloy, $name);
    }

    public function serializeToConfig(): bool
    {
        return true;
    }
}

final class Field
{
    public function __construct(private object $node, private string $name) {}
    public function getValue(): string { return $this->node->{$this->name} ?? ''; }
    public function setValue(string $value): void { $this->node->{$this->name} = $value; }
    public function isEmpty(): bool { return $this->getValue() === ''; }
    public function __toString(): string { return $this->getValue(); }

    public function serialize(array $values): bool
    {
        $this->setValue(base64_encode(json_encode($values, JSON_THROW_ON_ERROR)));
        return true;
    }
}

function fileowner(string $file): int
{
    return \fileowner($file) - posix_geteuid();
}

function chgrp(string $file, string $group): bool
{
    $GLOBALS['groups'][$file] = ['wheel' => 0, 'alloy' => 1123][$group];
    $GLOBALS['metadata'][] = ['group', $file];
    return is_file($file) || is_dir($file);
}

function filegroup(string $file): int
{
    return $GLOBALS['groups'][$file] ?? 0;
}

function chmod(string $file, int $mode): bool
{
    $GLOBALS['metadata'][] = ['mode', $file];
    return \chmod($file, $mode);
}

function fsync($stream): bool
{
    $GLOBALS['flushes'][] = stream_get_meta_data($stream)['uri'];
    return empty($GLOBALS['failSync']) && \fsync($stream);
}

function hash_file(string $algorithm, string $file): string
{
    Candidates::check($file === Candidates::BINARY);
    Backend::$hashes++;
    return \hash_file($algorithm, $file);
}

function proc_open(array $command, array $descriptors, &$pipes)
{
    Candidates::check(str_ends_with(end($command), '/launcher.php validate'));
    Backend::$validations++;
    return \proc_open(['/bin/cat'], $descriptors, $pipes);
}

function expectSubmission(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (DomainException | InvalidArgumentException $e) {
        if ($e->getMessage() === "invalid_configuration" && $reason !== "invalid_configuration") {
            throw new LogicException("Expected $reason, received invalid_configuration");
        }
        Candidates::check($e->getMessage() === $reason);
        return;
    }
    throw new LogicException("Expected $reason");
}

function checkSavedBlocks(string $target): void
{
    $before = Config::snapshot();
    $read = Config::read();
    $review = Config::submit('blocks', ['expected_revision' => $read['revision'], 'alloy' => []]);
    if (($read['blocks'] ?? null) !== $review['blocks'] || !in_array($target, $read['blocks'], true)) {
        throw new LogicException("Saved blocks differ from draft review for $target");
    }
    Candidates::check(!isset($read['preview']) && !isset($read['config']) && $before === Config::snapshot());
    $json = json_encode($read, JSON_THROW_ON_ERROR);
    foreach (['METRICS_CANARY', 'LOGS_CANARY', 'ENROL_CANARY', 'WRITE_CANARY', 'LOCAL_CANARY'] as $secret) {
        Candidates::check(!str_contains($json, $secret));
    }
}

function countWork(string $name, int $validations, int $hashes): void
{
    printf("%s: validator runs %d, binary hashes %d\n", $name, Backend::$validations, Backend::$hashes);
    if (Backend::$validations !== $validations || Backend::$hashes !== $hashes) {
        throw new LogicException("Expected $validations validator runs and $hashes hashes for $name");
    }
    Backend::$validations = Backend::$hashes = 0;
}

$library = __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy';
require_once __DIR__ . '/../tools/renderer-bootstrap.php';
loadAlloyRenderer($library);
require_once "$library/Settings.php";
require_once "$library/Config.php";
require_once "$library/Runtime.php";
$dir = realpath(sys_get_temp_dir()) . '/alloy-submit-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    // Relocate only the fixed appliance paths. No runtime override is exposed.
    file_put_contents("$dir/Candidates.php", strtr(file_get_contents("$library/Candidates.php"), [
        '/var/db/alloy-plugin' => "$dir/plugin", '/usr/local/bin/alloy' => "$dir/binary",
        '/etc/group' => "$dir/group",
    ]));
    file_put_contents("$dir/group", "wheel:*:0:root\nalloy:*:1123:\n");
    require "$dir/Candidates.php";
    file_put_contents(Candidates::BINARY, 'binary-A');
    Candidates::init();
    $metadata = $flushes = [];
    Candidates::init();
    if ($metadata || $flushes) {
        throw new LogicException('Unchanged directories were rewritten');
    }
    $groups[Candidates::PRIVATE_DIR] = 1123;
    \chmod(Candidates::PUBLIC_DIR, 0700);
    Candidates::init();
    Candidates::check($metadata === [['mode', Candidates::PUBLIC_DIR], ['group', Candidates::PRIVATE_DIR]]
        && $groups[Candidates::PRIVATE_DIR] === 0 && (fileperms(Candidates::PUBLIC_DIR) & 07777) === 0750);
    \chmod(Candidates::PRIVATE_DIR, 0770);
    try {
        Candidates::init();
        throw new LogicException('Unsafe group-writable directory accepted');
    } catch (\RuntimeException $error) {
        Candidates::check($error->getMessage() === 'alloy_backend');
    }
    \chmod(Candidates::PRIVATE_DIR, 0700);
    echo "Unchanged directory metadata left alone. Safe drift repaired and unsafe permissions refused\n";
    $marker = Candidates::PRIVATE_DIR . '/fixture.json';
    Candidates::write($marker, ['state' => 'original']);
    $failSync = true;
    try {
        Candidates::write($marker, ['state' => 'updated']);
        throw new LogicException('A failed durable write replaced the original state');
    } catch (\RuntimeException $error) {
        Candidates::check($error->getMessage() === 'alloy_backend');
    } finally {
        $failSync = false;
    }
    Candidates::check(Candidates::read($marker) === ['state' => 'original'] && glob("$marker.*") === []);
    $core = Core::getInstance();
    $local = json_decode(file_get_contents(__DIR__ . '/fixtures/local.json'), true, flags: JSON_THROW_ON_ERROR);
    $initial = ['expected_revision' => '0', 'alloy' => $local];
    $flushes = [];
    $review = Config::submit('validate', $initial);
    Candidates::check($review['validated'] && !isset($review['state_plan']) && !$core->saves);
    if ($flushes) {
        throw new LogicException('Transient validation forced ' . count($flushes) . ' disk flushes');
    }
    $saved = Config::submit('set', $initial);
    Candidates::check($saved['result'] === 'saved' && $core->saves === 1);
    checkSavedBlocks('metrics.host.relabel');
    countWork('Explicit validate then set', 2, 2);

    $opt = ['plan_if_required' => true];
    $edit = ['expected_revision' => $saved['revision'], 'alloy' => ['general' => ['log_level' => 'debug']]];
    foreach (['validate', 'blocks', 'preview'] as $action) {
        expectSubmission(fn() => Config::submit($action, $edit + $opt), 'request');
    }
    foreach (['true', null, 1] as $value) {
        expectSubmission(fn() => Config::submit('set', $edit + ['plan_if_required' => $value]), 'request');
    }
    foreach (['state_plan', 'state_action'] as $key) {
        expectSubmission(fn() => Config::submit('set', $edit + $opt + [$key => 'abc']), 'request');
    }
    $saved = Config::submit('set', $edit + $opt);
    Candidates::check($saved['result'] === 'saved' && $core->saves === 2);
    countWork('Ordinary save', 1, 2);
    expectSubmission(fn() => Config::submit('set', $edit + $opt), 'stale_revision');
    countWork('Stale save', 0, 0);

    $before = Config::snapshot();
    $change = ['expected_revision' => $saved['revision'], 'alloy' => ['metrics' => ['username' => 'changed']]];
    expectSubmission(fn() => Config::submit('set', $change), 'state_conflict');
    $plan = Config::submit('set', $change + $opt);
    Candidates::check($plan['result'] === 'state_required' && $plan['validated'] && $plan['state_actions'] === ['fresh']
        && $plan['revision'] === $saved['revision'] && $before === Config::snapshot() && $core->saves === 2);
    countWork('Legacy conflict and opted-in plan', 2, 4);
    $decision = ['state_plan' => $plan['state_plan'], 'state_action' => 'fresh'];
    $other = $change;
    $other['alloy']['metrics']['username'] = 'different';
    expectSubmission(fn() => Config::submit('set', $other + $decision), 'state_conflict');
    $saved = Config::submit('set', $change + $decision);
    Candidates::check($core->saves === 3 && Config::snapshot()['state'] !== $before['state']
        && !file_exists(Candidates::PRIVATE_DIR . '/plan-' . $plan['state_plan'] . '.json'));
    countWork('Changed draft rejection and confirmed plan', 2, 4);

    // Equal length, same path, different contents. The commit must not reuse
    // the binary fingerprint from before validation.
    $edit['expected_revision'] = $saved['revision'];
    Backend::$after = fn() => file_put_contents(Candidates::BINARY, 'binary-B');
    expectSubmission(fn() => Config::submit('set', $edit + $opt), 'stale_revision');
    Candidates::check($core->saves === 3);
    countWork('Binary changed during validation', 1, 2);

    // A Fleet CA can rotate independently of the plugin settings revision.
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => 'example.invalid'], $key);
    foreach ([1, 2] as $serial) {
        $cert = openssl_csr_sign($csr, null, $key, 1, [], $serial);
        Candidates::check(openssl_x509_export($cert, $pem));
        $certificates[$serial] = base64_encode($pem);
    }
    $ca = (object)['refid' => 'fleet-ca', 'descr' => 'Fleet CA', 'crt' => $certificates[1]];
    $core->object()->ca = [$ca];
    $fleet = json_decode(file_get_contents(__DIR__ . '/fixtures/fleet.json'), true, flags: JSON_THROW_ON_ERROR);
    $fleet['general']['mode'] = 'fleet';
    $fleet['fleet']['ca_ref'] = $ca->refid;
    // Trigger each failure during staging, after the draft has passed renderer checks.
    Candidates::check(openssl_pkey_export($key, $private));
    $server = (object)['refid' => 'server', 'crt' => $certificates[1], 'prv' => base64_encode($private), 'descr' => 'Server'];
    $core->object()->cert = [$server];
    $tls = ['cert_ref' => 'server', 'ca_ref' => 'fleet-ca', 'probe_cert_ref' => 'fleet-ca'];
    foreach ([
        'certificate' => ['cert_ref' => 'missing'],
        'general.cert_ref' => ['cert_ref' => 'fleet-ca'],
        'general.ca_ref' => ['ca_ref' => 'server'] + $tls,
        'general.probe_cert_ref' => $tls,
    ] as $reason => $fields) {
        $request = ['expected_revision' => $saved['revision'], 'alloy' => ['general' => $fields]];
        expectSubmission(fn() => Config::submit('validate', $request), $reason);
    }
    $check = new \ReflectionMethod(Candidates::class, 'checkValidation');
    foreach (['general.cert_ref:private', 'general.http_password', 'certificate.extra'] as $unexpected) {
        try {
            $check->invoke(null, $unexpected, []);
            throw new LogicException('Unexpected certificate reply accepted');
        } catch (\RuntimeException $error) {
            Candidates::check($error->getMessage() === 'alloy_backend');
        }
    }
    $enrol = ['expected_revision' => $saved['revision'], 'alloy' => $fleet];
    expectSubmission(fn() => Config::submit('set', $enrol + $opt), 'fleet.acknowledgement_required');
    Backend::$after = fn() => $ca->crt = $certificates[2];
    expectSubmission(fn() => Config::submit('set', $enrol + $opt + ['acknowledge_fleet' => true]), 'stale_revision');
    Candidates::check($core->saves === 3);
    countWork('Fleet trust and CA rotation', 1, 2);

    $row = array_key_first($local['customisations']);
    $opaque = ['expected_revision' => $saved['revision'], 'alloy' => ['customisations' => [$row => ['order' => 8]]]];
    $state = Config::snapshot()['state'];
    $plan = Config::submit('set', $opaque + $opt);
    Candidates::check($plan['state_actions'] === ['fresh', 'retain'] && $core->saves === 3);
    $saved = Config::submit('set', $opaque + ['state_plan' => $plan['state_plan'], 'state_action' => 'retain']);
    Candidates::check(Config::snapshot()['state'] === $state && $core->saves === 4);
    countWork('Retain decision', 2, 4);

    $generation = Candidates::nonce();
    $flushes = [];
    $prepared = Candidates::prepare(Config::snapshot(), $generation, '/var/db/alloy/test');
    foreach (['config.alloy', 'runtime.json', 'environment.json', 'snapshot.json'] as $name) {
        Candidates::check(count(array_filter($flushes, fn($file) => str_contains($file, "/$generation/$name."))) === 1);
    }
    Candidates::check(in_array(Candidates::PRIVATE_DIR . "/$generation", $flushes, true)
        && in_array(Candidates::PUBLIC_DIR . "/$generation", $flushes, true));
    echo "Transient validation used no flushes. Apply flushed both files and directories\n";
    Candidates::check($prepared['binary'] === hash('sha256', 'binary-B')
        && $prepared['dependencies'] === Candidates::dependencies(Config::snapshot()));
    Candidates::discard($generation);
    countWork('Apply preparation and dependency recheck', 1, 2);

    $disabled = ['expected_revision' => $saved['revision'], 'alloy' => ['general' => ['enabled' => false]]];
    Candidates::check(Config::submit('set', $disabled + $opt)['result'] === 'saved');
    // An incomplete Fleet draft must still open without full validation.
    $fleet['general']['enabled'] = false;
    $fleet['fleet']['token'] = '';
    $draft = ['expected_revision' => Config::snapshot()['revision'], 'alloy' => $fleet];
    Candidates::check(Config::submit('set', $draft + $opt)['result'] === 'saved');
    checkSavedBlocks('fleet.remotecfg');
    countWork('Disabled save', 0, 0);
} finally {
    $items = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
    foreach (new \RecursiveIteratorIterator($items, \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
