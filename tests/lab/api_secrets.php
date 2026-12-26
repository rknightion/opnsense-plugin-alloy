<?php

// SPDX-License-Identifier: BSD-2-Clause
// On an isolated, disposable OPNsense VM with synthetic settings and no concurrent writers:
// php -d allow_url_fopen=1 tests/lab/api_secrets.php --disposable-guest [WebGUI-DNS-name public-CA-file [port]]
// Defaults use the configured WebGUI hostname, port and public certificate. For a CA-signed
// installation supply the CA chain. The script never follows redirects or leaves loopback.
// Use a fresh model or local settings with both Fleet secret slots empty. No Apply or user sync.
// Restores settings with a new saved revision. Discard the VM after testing, including backups.

declare(strict_types=1);

use OPNsense\Alloy\Config;
use OPNsense\Auth\User;
use OPNsense\Core\Config as Core;
use OPNsense\Trust\Cert;

if (PHP_SAPI !== 'cli' || PHP_OS !== 'FreeBSD' || ($argv[1] ?? '') !== '--disposable-guest'
    || (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__ && !in_array($argc, [2, 4, 5], true))) {
    fwrite(STDERR, "Requires --disposable-guest on an isolated OPNsense guest\n");
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
require_once '/usr/local/etc/inc/config.inc';
require_once dirname(__DIR__) . '/api_secrets.php';

function fixtureAccounts(array &$accounts): void
{
    Config::locked(function () use (&$accounts) {
        $users = new User();
        foreach (['admin' => 'page-all', 'reader' => 'page-all,user-config-readonly',
            'status' => 'page-status-alloy'] as $role => $privileges) {
            $name = 'alloytest' . bin2hex(random_bytes(8));
            verifyApi(!$users->getUserByName($name), 'Fixture name collision');
            $user = $users->user->add();
            $user->name = $name;
            $user->priv = $privileges;
            $user->expires = '+1 day';
            $hash = $users->generatePasswordHash(bin2hex(random_bytes(32)));
            verifyApi(is_string($hash) && str_starts_with($hash, '$'), 'Password generation failed');
            $user->password = $hash;
            $accounts[$role] = $user->apikeys->add() + ['name' => $name, 'uuid' => $user->getAttribute('uuid')];
        }
        verifyApi((bool)$users->serializeToConfig(), 'Fixture user validation failed');
        Core::getInstance()->save(['description' => 'Add disposable Alloy API test principals']);
    });
}

function removeFixtureAccounts(array $accounts): void
{
    if (!$accounts) {
        return;
    }
    Config::locked(function () use ($accounts) {
        $users = new User();
        $removed = false;
        foreach ($accounts as $account) {
            $user = $users->getUserByName($account['name']);
            if ($user === null) {
                continue;
            }
            verifyApi($user->getAttribute('uuid') === $account['uuid']
                && $user->apikeys->get($account['key']) !== null, 'Fixture account identity changed');
            verifyApi($users->user->del($account['uuid']), 'Fixture account deletion failed');
            $removed = true;
        }
        if ($removed) {
            verifyApi((bool)$users->serializeToConfig(), 'Fixture removal validation failed');
            Core::getInstance()->save(['description' => 'Remove disposable Alloy API test principals']);
        }
    });
    Config::locked(function () use ($accounts) {
        $users = new User();
        foreach ($accounts as $account) {
            verifyApi(!$users->getUserByName($account['name']), 'Fixture account still present');
        }
    });
}

function withFixtureAccounts(array $argv, callable $exercise): mixed
{
    $accounts = [];
    $temp = null;
    try {
        try {
            $system = Core::getInstance()->object()->system;
            $host = $argv[2] ?? ((string)$system->hostname . '.' . (string)$system->domain);
            $port = (int)($argv[4] ?? ((string)$system->webgui->port ?: '443'));
            verifyApi(filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && $port > 0 && $port <= 65535,
                'Invalid WebGUI endpoint');
            if (isset($argv[3])) {
                $ca = $argv[3];
                verifyApi(str_starts_with($ca, '/') && is_file($ca) && is_readable($ca), 'Public CA file unavailable');
            } else {
                $ref = (string)$system->webgui->{'ssl-certref'};
                $pem = '';
                foreach ((new Cert())->cert->iterateItems() as $cert) {
                    if ($ref !== '' && (string)$cert->refid === $ref) {
                        $pem = base64_decode((string)$cert->crt, true);
                        break;
                    }
                }
                verifyApi($pem && openssl_x509_read($pem), 'WebGUI certificate unavailable');
                // A clone may have been renamed without reissuing its self-signed certificate.
                // Always connect to loopback and validate against the configured certificate.
                $certInfo = openssl_x509_parse($pem);
                $dns = array_values(preg_grep('/^DNS:/', explode(', ', $certInfo['extensions']['subjectAltName'] ?? '')));
                if ($dns && !in_array("DNS:$host", $dns, true)) {
                    $host = substr($dns[0], 4);
                    verifyApi((bool)filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME), 'Invalid certificate DNS name');
                }
                $temp = tmpfile();
                verifyApi($temp && fwrite($temp, $pem) === strlen($pem) && fflush($temp), 'CA staging failed');
                $ca = stream_get_meta_data($temp)['uri'];
            }
            fixtureAccounts($accounts);
            if ($exercise === 'exerciseSecrets') {
                $reader = $accounts['status'];
                $call = fixtureTransport($host, $port, $ca, $accounts['admin'], $reader, [$reader['key'], $reader['secret']]);
                $status = $call('status', null, 200, true);
                verifyApi(isset($status['process'], $status['fleet'], $status['delivery'])
                    && !isset($status['alloy']), 'Status-only role received the wrong payload');
                $call('get', null, 403, true);
                echo "Status-only principal read diagnostics and was denied settings\n";
            }
            return $exercise($host, $port, $ca, $accounts['admin'], $accounts['reader']);
        } finally {
            if (is_resource($temp)) {
                fclose($temp);
            }
            removeFixtureAccounts($accounts);
        }
    } catch (Throwable $error) {
        fwrite(STDERR, ($error instanceof FixtureError ? $error->getMessage() : 'Native API fixture failed') . "\n");
        exit(1);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    withFixtureAccounts($argv, 'exerciseSecrets');
    echo "Loopback settings API verified masking, retention, clearing, stale rejection and read-only denial. Fixture users removed.\n";
}
