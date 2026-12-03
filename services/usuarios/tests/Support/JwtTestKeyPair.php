<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

class JwtTestKeyPair
{
    public static function generate(): array
    {
        $opensslConfig = getenv('OPENSSL_CONF');

        if (! is_string($opensslConfig) || ! is_file($opensslConfig)) {
            $opensslConfig = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
        }

        if (! is_file($opensslConfig)) {
            throw new RuntimeException('Unable to locate the OpenSSL configuration for JWT tests.');
        }

        $script = <<<'PHP'
$key = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048,
]);

if ($key === false || ! openssl_pkey_export($key, $privateKey)) {
    fwrite(STDERR, 'Unable to create a test private key.');
    exit(1);
}

$details = openssl_pkey_get_details($key);

if ($details === false || ! isset($details['key'])) {
    fwrite(STDERR, 'Unable to create a test public key.');
    exit(1);
}

echo json_encode([
    'private' => base64_encode($privateKey),
    'public' => base64_encode($details['key']),
], JSON_THROW_ON_ERROR);
PHP;
        $process = new Process(
            [PHP_BINARY, '-r', $script],
            base_path(),
            ['OPENSSL_CONF' => $opensslConfig]
        );
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException($process->getErrorOutput() ?: 'Unable to generate test JWT keys.');
        }

        $keys = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $privateKey = base64_decode($keys['private'], true);
        $publicKey = base64_decode($keys['public'], true);

        if ($privateKey === false || $publicKey === false) {
            throw new RuntimeException('The generated test JWT keys are invalid.');
        }

        return ['private' => $privateKey, 'public' => $publicKey];
    }
}
