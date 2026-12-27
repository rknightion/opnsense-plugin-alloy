<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use InvalidArgumentException;
use LogicException;

$lib = __DIR__ . '/../src/opnsense/mvc/app/library/OPNsense/Alloy';
require_once __DIR__ . '/../tools/renderer-bootstrap.php';
loadAlloyRenderer($lib);
require_once "$lib/Candidates.php";

function rejectProbe(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        if ($error->getMessage() === 'general.probe_cert_ref') {
            return;
        }
        throw $error;
    }
    throw new LogicException($reason);
}

$model = Renderer::defaults();
$model['general']['mode'] = 'local';
$model['general']['cert_ref'] = 'listener';
$model['general']['ca_ref'] = 'clients';
rejectProbe(fn() => Renderer::render($model), 'mTLS accepted without a probe client identity');
Renderer::render($model, false); // An administrator must still be able to edit an old model.
$model['general']['probe_cert_ref'] = 'probe';
$render = Renderer::render($model);
Candidates::check(str_contains($render['config'], 'RequireAndVerifyClientCert'));
Candidates::check(!str_contains($render['config'], 'probe'));

function issue(string $dir, string $name, string $purpose, ?array $issuer = null): array
{
    $options = ['config' => "$dir/openssl.cnf", 'digest_alg' => 'sha256', 'x509_extensions' => $purpose];
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $request = openssl_csr_new(['commonName' => $name], $key, $options);
    $cert = openssl_csr_sign($request, $issuer['cert'] ?? null, $issuer['key'] ?? $key, 1, $options, random_int(1, 9999999));
    Candidates::check(openssl_x509_export($cert, $pem) && openssl_pkey_export($key, $secret));
    return ['cert' => $pem, 'key' => $secret];
}

$dir = sys_get_temp_dir() . '/alloy-probe-' . Candidates::nonce();
Candidates::check(mkdir($dir, 0700) && mkdir("$dir/runtime") && mkdir("$dir/private", 0700));
try {
    file_put_contents("$dir/openssl.cnf", <<<'CONF'
[req]
distinguished_name = dn
[dn]
[ca]
basicConstraints = critical,CA:true
[server]
basicConstraints = critical,CA:false
extendedKeyUsage = serverAuth
[client]
basicConstraints = critical,CA:false
extendedKeyUsage = clientAuth
CONF);
    $authority = issue($dir, 'clients', 'ca');
    $server = issue($dir, 'localhost', 'server', issue($dir, 'servers', 'ca'));
    $client = issue($dir, 'probe', 'client', $authority);
    $wrongUsage = issue($dir, 'wrong', 'server', $authority);
    $untrusted = issue($dir, 'other', 'client', issue($dir, 'other-ca', 'ca'));
    $public = "$dir/runtime";
    $private = "$dir/private";
    file_put_contents("$public/client-ca.crt", $authority['cert']);
    file_put_contents("$public/http.crt", $server['cert']);
    foreach ([$wrongUsage, $untrusted, ['key' => $server['key']] + $client] as $invalid) {
        rejectProbe(fn() => Candidates::stageProbe($public, $private, $invalid), 'Invalid probe identity accepted');
    }
    Candidates::stageProbe($public, $private, $client);
    Candidates::check(count(glob("$public/*")) === 2 && (fileperms("$private/probe.key") & 0777) === 0600);
    $context = stream_context_create(['ssl' => Candidates::probeOptions($public, $private)]);
    $options = stream_context_get_options($context)['ssl'];
    Candidates::check(file_get_contents($options['local_pk']) === $client['key']);
    Candidates::check(file_get_contents($options['local_cert']) === $client['cert']);
    Candidates::check($options['peer_fingerprint']['sha256'] === openssl_x509_fingerprint($server['cert'], 'sha256'));
    echo "Separate client CA, client purpose, key pairing, private staging and server pin verified\n";
} finally {
    foreach (["$dir/private", "$dir/runtime", $dir] as $path) {
        foreach (glob("$path/*") as $file) {
            unlink($file);
        }
        rmdir($path);
    }
}
