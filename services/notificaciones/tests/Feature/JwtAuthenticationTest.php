<?php

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\JwtTestKeyPair;
use Tests\TestCase;

class JwtAuthenticationTest extends TestCase
{
    private string $keyDirectory;

    private string $privateKey;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'filacero-jwt-'.Str::uuid();
        mkdir($this->keyDirectory, 0777, true);
        $keys = JwtTestKeyPair::generate();
        $this->privateKey = $keys['private'];
        $this->publicKey = $keys['public'];
        $publicPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'public.pem';
        file_put_contents($publicPath, $this->publicKey);

        config([
            'jwt.public_key_path' => $publicPath,
            'jwt.kid' => 'test-kid',
            'jwt.issuer' => 'filacero-usuarios',
            'jwt.audience' => 'filacero-api',
        ]);

        Route::get('/_test/jwt', function (Request $request) {
            return response()->json([
                'sub' => $request->attributes->get('auth_user')->sub,
                'role' => $request->attributes->get('auth_user')->role,
            ]);
        })->middleware(['auth.jwt', 'role:client']);
    }

    protected function tearDown(): void
    {
        $publicPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'public.pem';

        if (is_file($publicPath)) {
            unlink($publicPath);
        }

        if (is_dir($this->keyDirectory)) {
            rmdir($this->keyDirectory);
        }

        parent::tearDown();
    }

    public function test_locally_validates_rs256_claims_and_requires_the_expected_role(): void
    {
        $token = JWT::encode([
            'sub' => '15',
            'role' => 'client',
            'name' => 'Mobile User',
            'email' => 'mobile@example.test',
            'iss' => 'filacero-usuarios',
            'aud' => 'filacero-api',
            'iat' => time() - 5,
            'exp' => time() + 3600,
            'jti' => (string) Str::uuid(),
        ], $this->privateKey, 'RS256', 'test-kid');

        $this->withToken($token)
            ->getJson('/_test/jwt')
            ->assertOk()
            ->assertExactJson(['sub' => '15', 'role' => 'client']);
    }

    public function test_public_key_can_be_loaded_from_base64_without_a_pem_file(): void
    {
        config([
            'jwt.public_key_base64' => base64_encode($this->publicKey),
            'jwt.public_key_path' => $this->keyDirectory.DIRECTORY_SEPARATOR.'missing-public.pem',
        ]);

        $token = JWT::encode([
            'sub' => '15',
            'role' => 'client',
            'name' => 'Mobile User',
            'email' => 'mobile@example.test',
            'iss' => 'filacero-usuarios',
            'aud' => 'filacero-api',
            'iat' => time() - 5,
            'exp' => time() + 3600,
            'jti' => (string) Str::uuid(),
        ], $this->privateKey, 'RS256', 'test-kid');

        $this->withToken($token)
            ->getJson('/_test/jwt')
            ->assertOk()
            ->assertExactJson(['sub' => '15', 'role' => 'client']);
    }
}
