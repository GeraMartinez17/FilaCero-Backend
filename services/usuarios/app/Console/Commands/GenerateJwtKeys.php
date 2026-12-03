<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class GenerateJwtKeys extends Command
{
    protected $signature = 'jwt:generate-keys {--force : Replace any existing key files}';

    protected $description = 'Generate and distribute the FilaCero RS256 key pair';

    public function handle(): int
    {
        $root = dirname(base_path(), 2);
        $privatePath = storage_path('keys/private.pem');
        $publicPaths = [
            storage_path('keys/public.pem'),
            $root.DIRECTORY_SEPARATOR.'services'.DIRECTORY_SEPARATOR.'turnos'.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'keys'.DIRECTORY_SEPARATOR.'public.pem',
            $root.DIRECTORY_SEPARATOR.'services'.DIRECTORY_SEPARATOR.'notificaciones'.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'keys'.DIRECTORY_SEPARATOR.'public.pem',
        ];
        $paths = [$privatePath, ...$publicPaths];
        $existing = array_filter($paths, 'file_exists');

        if ($existing !== [] && ! $this->option('force')) {
            $this->error('Key files already exist. Use --force to replace them.');

            return self::FAILURE;
        }

        $opensslConfig = getenv('OPENSSL_CONF');

        if (! is_string($opensslConfig) || ! is_file($opensslConfig)) {
            $opensslConfig = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
        }

        if (! is_file($opensslConfig)) {
            throw new RuntimeException('Set OPENSSL_CONF to a valid OpenSSL configuration file.');
        }

        $generator = <<<'PHP'
$key = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048,
]);

if ($key === false || ! openssl_pkey_export($key, $privateKey)) {
    fwrite(STDERR, 'OpenSSL could not generate the private key.');
    exit(1);
}

$details = openssl_pkey_get_details($key);

if ($details === false || ! isset($details['key'])) {
    fwrite(STDERR, 'OpenSSL could not export the public key.');
    exit(1);
}

echo json_encode([
    'private' => base64_encode($privateKey),
    'public' => base64_encode($details['key']),
], JSON_THROW_ON_ERROR);
PHP;
        $process = new Process(
            [PHP_BINARY, '-r', $generator],
            base_path(),
            ['OPENSSL_CONF' => $opensslConfig]
        );
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException($process->getErrorOutput() ?: 'OpenSSL could not generate the key pair.');
        }

        $keys = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $privatePem = base64_decode($keys['private'], true);
        $publicPem = base64_decode($keys['public'], true);

        if ($privatePem === false || $publicPem === false) {
            throw new RuntimeException('OpenSSL returned an invalid key pair.');
        }

        $this->writeKey($privatePath, $privatePem);

        foreach ($publicPaths as $path) {
            $this->writeKey($path, $publicPem);
        }

        $this->info('RS256 keys generated and public keys distributed to all services.');

        return self::SUCCESS;
    }

    private function writeKey(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create key directory: '.$directory);
        }

        $temporaryPath = $path.'.'.Str::uuid().'.tmp';

        if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write key file: '.$path);
        }

        if (file_exists($path) && ! unlink($path)) {
            unlink($temporaryPath);
            throw new RuntimeException('Unable to replace key file: '.$path);
        }

        if (! rename($temporaryPath, $path)) {
            unlink($temporaryPath);
            throw new RuntimeException('Unable to finalize key file: '.$path);
        }
    }
}
