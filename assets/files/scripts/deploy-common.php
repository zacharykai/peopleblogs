<?php
/**
 * deploy-common.php
 * Connection code shared by deploy.php and server-install.php: reads .env and
 * opens the SFTP session. Needs the composer install (phpseclib).
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use phpseclib3\Net\SFTP;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\System\SSH\Agent;

function fail(string $message): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}

function loadEnvFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv("{$key}={$value}");
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

/** Opens and logs in an SFTP session from DEPLOY_HOST / DEPLOY_PORT / DEPLOY_USER and the auth keys. */
function connectSftp(): SFTP
{
    $host = env('DEPLOY_HOST');
    $port = (int) env('DEPLOY_PORT', '22');
    $user = env('DEPLOY_USER');
    $pass = env('DEPLOY_PASS');
    $keyPath = env('DEPLOY_KEY_PATH');
    $keyPassphrase = env('DEPLOY_KEY_PASSPHRASE', '');

    $sftp = new SFTP($host, $port);

    $authed = false;
    if ($keyPath) {
        if (!is_file($keyPath)) {
            fail("DEPLOY_KEY_PATH set but file not found: {$keyPath}");
        }
        $key = PublicKeyLoader::load(file_get_contents($keyPath), $keyPassphrase ?: false);
        $authed = $sftp->login($user, $key);
    } elseif ($pass) {
        $authed = $sftp->login($user, $pass);
    } elseif (getenv('SSH_AUTH_SOCK')) {
        // No key or password configured: fall back to the running SSH agent.
        $authed = $sftp->login($user, new Agent());
    } else {
        fail("No credentials configured. Set DEPLOY_PASS or DEPLOY_KEY_PATH, or run an SSH agent.");
    }

    if (!$authed) {
        fail("Authentication failed for {$user}@{$host}:{$port}.");
    }
    return $sftp;
}
