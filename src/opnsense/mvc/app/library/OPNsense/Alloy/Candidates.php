<?php

// SPDX-License-Identifier: BSD-2-Clause

namespace OPNsense\Alloy;

use InvalidArgumentException;
use OPNsense\Core\Backend;
use RuntimeException;

final class Candidates
{
    public const BASE = '/var/db/alloy-plugin';
    public const PRIVATE_DIR = self::BASE . '/private';
    public const PUBLIC_DIR = self::BASE . '/runtime';
    public const BINARY = '/usr/local/bin/alloy';
    public const SCRIPTS = '/usr/local/opnsense/scripts/OPNsense/Alloy';

    private const CERTIFICATE_ERRORS = [
        'general.cert_ref', 'general.ca_ref', 'general.probe_cert_ref', 'certificate',
    ];

    public static function check(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('alloy_backend');
        }
    }

    public static function init(): void
    {
        self::directory(self::BASE, true);
        self::directory(self::PUBLIC_DIR, true);
        self::directory(self::PRIVATE_DIR);
    }

    private static function localGroup(string $name): ?int
    {
        // Both groups are local on OPNsense, which ships PHP without ext-posix.
        // If the lookup is unavailable, retain chgrp's normal name resolution.
        static $ids = null;
        if ($ids === null) {
            $ids = [];
            foreach (@file('/etc/group', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $fields = explode(':', $line, 4);
                if (in_array($fields[0], ['alloy', 'wheel'], true) && ctype_digit($fields[2] ?? '')) {
                    $ids[$fields[0]] = (int)$fields[2];
                }
            }
        }
        return $ids[$name] ?? null;
    }

    public static function directory(string $dir, bool $shared = false, bool $durable = true): void
    {
        clearstatcache(true, $dir);
        $mode = $shared ? 0750 : 0700;
        $group = $shared ? 'alloy' : 'wheel';
        if (!is_dir($dir)) {
            self::check(@mkdir($dir, 0700) || is_dir($dir));
            if ($durable) {
                self::sync(dirname($dir));
            }
        }
        $permissions = fileperms($dir);
        self::check(realpath($dir) === $dir && fileowner($dir) === 0
            && $permissions !== false && !($permissions & 0022));
        if (filegroup($dir) !== self::localGroup($group)) {
            self::check(chgrp($dir, $group));
        }
        if (($permissions & 07777) !== $mode) {
            self::check(chmod($dir, $mode));
        }
    }

    public static function sync(string $dir): void
    {
        $stream = fopen($dir, 'r');
        self::check($stream && fsync($stream));
        fclose($stream);
    }

    /** Only disposable validation inputs may opt out of file and directory sync. */
    public static function write(string $file, string|array $data, bool $shared = false, bool $durable = true): void
    {
        if (is_array($data)) {
            $data = json_encode($data, JSON_THROW_ON_ERROR);
        }
        $tmp = $file . '.' . self::nonce();
        $mask = umask(0077);
        try {
            $stream = fopen($tmp, 'xb');
        } finally {
            umask($mask);
        }
        self::check($stream !== false);
        try {
            self::check(fwrite($stream, $data) === strlen($data));
            if ($shared) {
                self::check(chgrp($tmp, 'alloy') && chmod($tmp, 0640));
            }
            self::check((!$durable || fsync($stream)) && fclose($stream) && rename($tmp, $file));
        } catch (\Throwable $error) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            unlink($tmp);
            throw $error;
        }
        if ($durable) {
            self::sync(dirname($file));
        }
    }

    public static function read(string $file): array
    {
        self::check(is_file($file) && realpath($file) === $file && fileowner($file) === 0);
        return json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function verify(string $id): void
    {
        self::check(preg_match('/^[a-f0-9]{32}$/D', $id) === 1);
    }

    private static function certificates(array $model): array
    {
        $general = $model['general'];
        $files = [];
        if ($general['cert_ref'] !== '') {
            $pair = Config::certificate($general['cert_ref']);
            Catalogue::check(isset($pair['key']), 'general.cert_ref');
            $files['http.crt'] = $pair['cert'];
            $files['http.key'] = $pair['key'];
        }
        if ($general['ca_ref'] !== '') {
            $ca = Config::certificate($general['ca_ref']);
            Catalogue::check(!isset($ca['key']), 'general.ca_ref');
            $files['client-ca.crt'] = $ca['cert'];
            $files['probe'] = Config::certificate($general['probe_cert_ref']);
        }
        if ($general['mode'] === 'fleet' && $model['fleet']['ca_ref'] !== '') {
            $files['fleet-ca.crt'] = Config::certificate($model['fleet']['ca_ref'])['cert'];
        }
        return $files;
    }

    public static function stageProbe(string $public, string $private, array $client, bool $durable = true): void
    {
        $ca = "$public/client-ca.crt";
        $key = @openssl_pkey_get_private($client['key'] ?? '');
        Catalogue::check(
            $key !== false
            && @openssl_x509_check_private_key($client['cert'], $key)
            && !@openssl_x509_check_private_key(file_get_contents("$public/http.crt"), $key)
            && @openssl_x509_verify($client['cert'], file_get_contents($ca)) === 1
            && @openssl_x509_checkpurpose($client['cert'], X509_PURPOSE_SSL_CLIENT, [$ca]) === true,
            'general.probe_cert_ref'
        );
        self::write("$private/probe.crt", $client['cert'], durable: $durable);
        self::write("$private/probe.key", $client['key'], durable: $durable);
    }

    public static function probeOptions(string $public, string $private): array
    {
        // Pin the exact server certificate, including when probing a wildcard listener.
        $fingerprint = openssl_x509_fingerprint(file_get_contents("$public/http.crt"), 'sha256');
        self::check(is_string($fingerprint));
        $options = [
            'peer_fingerprint' => ['sha256' => $fingerprint], 'verify_peer' => false, 'verify_peer_name' => false,
        ];
        if (is_file("$public/client-ca.crt")) {
            $options['local_cert'] = "$private/probe.crt";
            $options['local_pk'] = "$private/probe.key";
        }
        return $options;
    }

    public static function binary(): string
    {
        $digest = hash_file('sha256', self::BINARY);
        self::check($digest !== false);
        return $digest;
    }

    public static function dependencies(array $snapshot): string
    {
        return hash('sha256', serialize([self::binary(), self::certificates($snapshot['alloy'])]));
    }

    public static function validate(array $snapshot): void
    {
        self::init();
        $id = self::nonce();
        $file = self::PRIVATE_DIR . "/candidate-$id.json";
        self::write($file, $snapshot, durable: false);
        try {
            $result = trim((new Backend())->configdpRun('alloy validate', [$id], false, 35));
            self::checkValidation($result, $snapshot['alloy']);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private static function checkValidation(string $result, array $model): void
    {
        if (preg_match('/^(unmatched_source|unreadable_source):(0|[1-9][0-9]{0,6})$/D', $result, $match)) {
            $ids = array_keys(Renderer::logSources($model));
            $row = $ids[(int)$match[2]] ?? null;
            self::check($row !== null);
            throw new ValidationError($match[1], ['field' => "logs.files.$row.path"]);
        }
        if (preg_match('/^invalid_configuration:([1-9][0-9]{0,6}):([1-9][0-9]{0,6})$/D', $result, $match)) {
            $location = Renderer::locate($model, (int)$match[1], (int)$match[2]);
            throw new ValidationError('invalid_configuration', $location);
        }
        if (in_array($result, ['invalid_configuration', 'unreadable_source', ...self::CERTIFICATE_ERRORS], true)) {
            throw new InvalidArgumentException($result);
        }
        self::check($result === 'valid');
    }

    public static function consume(string $id): string
    {
        self::verify($id);
        $file = self::PRIVATE_DIR . "/candidate-$id.json";
        self::check(!is_link($file) && filemtime($file) >= time() - 60 && rename($file, "$file.claim"));
        try {
            $snapshot = self::read("$file.claim");
            // Validation discards its generation. Only Apply needs a digest
            // for pinning and starting a generation after the validator exits.
            self::stage($snapshot, $id, '', durable: false);
            self::validateGeneration($id, $position);
            return 'valid';
        } catch (InvalidArgumentException $e) {
            if (in_array($e->getMessage(), self::CERTIFICATE_ERRORS, true)) {
                return $e->getMessage();
            }
            $reason = in_array($e->getMessage(), ['unmatched_source', 'unreadable_source'], true)
                ? $e->getMessage() : 'invalid_configuration';
            return $reason . ($position ?? '');
        } finally {
            self::discard($id);
            unlink("$file.claim");
        }
    }

    public static function discard(string $id): void
    {
        self::verify($id);
        foreach ([self::PUBLIC_DIR, self::PRIVATE_DIR] as $dir) {
            $path = "$dir/$id";
            if (is_dir($path)) {
                self::check(realpath($path) === $path);
                foreach (glob("$path/*") as $file) {
                    self::check(unlink($file));
                }
                self::check(rmdir($path));
            }
        }
    }

    /** Stage immutable inputs. Only an Apply transaction may promote them. */
    private static function stage(array $snapshot, string $id, string $storage, bool $durable = true): array
    {
        self::verify($id);
        $model = $snapshot['alloy'];
        $g = $model['general'];
        self::check(in_array($g['user'], ['root', 'alloy'], true));
        $rendered = Renderer::render($model);
        Config::checkTrust($model, array_keys($rendered['environment']));
        $private = self::PRIVATE_DIR . "/$id";
        $public = self::PUBLIC_DIR . "/$id";
        self::check(!file_exists($private) && !file_exists($public));
        self::directory($private, durable: $durable);
        self::directory($public, true, $durable);
        $certs = self::certificates($model);
        $files = ['config.alloy' => $rendered['config']] + $certs;
        foreach (array_diff_key($files, ['probe' => true]) as $name => $data) {
            self::write("$public/$name", $data, true, $durable);
        }
        if (isset($certs['probe'])) {
            self::stageProbe($public, $private, $certs['probe'], $durable);
        }
        $args = $rendered['arguments'];
        if ($storage !== '') {
            $index = array_search('--storage.path=' . $g['storage'], $args, true);
            self::check($index !== false);
            $args[$index] = '--storage.path=' . $storage;
        }
        $runtime = [
            'user' => $g['user'], 'arguments' => $args,
            'delay' => (int)ceil(Catalogue::seconds($g['restart_delay'])),
            'timeout' => (int)ceil(Catalogue::seconds($g['stop_timeout'])),
            'address' => $g['address'], 'port' => $g['port'], 'http_user' => $g['http_user'],
            'tls' => isset($certs['http.crt']), 'mode' => $g['mode'],
            'validate' => ['--stability.level=' . $g['stability'],
                '--feature.community-components.enabled=' . ($g['community'] ? 'true' : 'false')],
            'sources' => array_values(Renderer::logSources($model)),
        ];
        $environment = $rendered['environment'];
        self::write("$private/runtime.json", $runtime, durable: $durable);
        self::write("$private/environment.json", $environment, durable: $durable);
        self::write("$private/snapshot.json", $snapshot, durable: $durable);
        return [$runtime, $files, $environment, $certs];
    }

    public static function prepare(array $snapshot, string $id, string $storage, ?string &$position = null): array
    {
        [$runtime, $files, $environment, $certs] = self::stage($snapshot, $id, $storage);
        $binary = self::binary();
        self::validateGeneration($id, $position);
        return [
            'generation' => $id, 'revision' => $snapshot['revision'], 'storage' => $storage,
            'binary' => $binary, 'user' => $runtime['user'], 'timeout' => $runtime['timeout'],
            'dependencies' => hash('sha256', serialize([$binary, $certs])),
            'digest' => hash('sha256', serialize([$binary, $runtime, $files, $environment])),
        ];
    }

    /** Run in the launcher as the selected service account, before invoking Alloy. */
    public static function sourceFailure(array $paths): ?string
    {
        foreach (array_values($paths) as $index => $pattern) {
            $matches = @glob($pattern, GLOB_ERR);
            if ($matches === []) {
                return "unmatched_source:$index";
            }
            if ($matches === false || array_filter($matches, fn($file) => !is_file($file) || !is_readable($file))) {
                return "unreadable_source:$index";
            }
        }
        return null;
    }

    /** Retain only a fixed launcher code and index, or the position from Alloy's first header. */
    private static function diagnosticPosition($stderr, ?array &$source = null): string
    {
        $header = fgets($stderr, 128);
        // Drain even large diagnostics before waiting for the validator to exit.
        while (!feof($stderr)) {
            if (fread($stderr, 8192) === false) {
                break;
            }
        }
        $source = preg_match('/^(unmatched_source|unreadable_source):(0|[1-9][0-9]{0,6})\n$/D', $header ?: '', $match)
            ? [$match[1], (int)$match[2]] : null;
        return preg_match('/^Error: config\.alloy:([1-9][0-9]{0,6}):([1-9][0-9]{0,6}):/', $header ?: '', $match)
            ? ":$match[1]:$match[2]" : '';
    }

    public static function validateGeneration(string $id, ?string &$position = null): void
    {
        self::verify($id);
        $dir = self::PRIVATE_DIR . "/$id";
        $input = self::read("$dir/runtime.json");
        $input['environment'] = self::read("$dir/environment.json");
        $input['id'] = $id;
        self::check(in_array($input['user'], ['root', 'alloy'], true));
        // The shell sees only a fixed command. Pass all settings through the pipe after su.
        $command = ['/bin/timeout', '-k', '1', '20', '/usr/bin/su', '-m', $input['user'],
            '-c', 'exec /usr/local/bin/php ' . self::SCRIPTS . '/launcher.php validate'];
        $process = proc_open($command, [
            ['pipe', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w'],
        ], $pipes, '/', ['PATH' => '/usr/bin:/bin']);
        self::check(is_resource($process));
        $payload = json_encode($input, JSON_THROW_ON_ERROR);
        $written = fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $position = self::diagnosticPosition($pipes[2], $source);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::check($written === strlen($payload));
        if ($exit === 65) {
            if ($source && isset($input['sources'][$source[1]])) {
                $position = ':' . $source[1];
                throw new InvalidArgumentException($source[0]);
            }
            $position = '';
            throw new InvalidArgumentException('unreadable_source');
        }
        if ($exit === 1) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        self::check($exit === 0);
    }
}
