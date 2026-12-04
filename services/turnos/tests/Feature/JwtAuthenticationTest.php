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
            $claims = $request->attributes->get('auth_user');

            return response()->json([
                'sub' => $claims->sub,
                'role' => $claims->role,
                'name' => $claims->name,
                'email' => $claims->email,
            ]);
        })->middleware(['auth.jwt', 'role:admin']);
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

    public function test_jwt_claims_are_verified_and_loaded_for_authorization(): void
    {
        $response = $this->withToken($this->token('admin'))
            ->getJson('/_test/jwt')
            ->assertOk()
            ->assertExactJson([
                'sub' => '42',
                'role' => 'admin',
                'name' => 'Test User',
                'email' => 'test@example.test',
            ]);

        $this->assertSame('42', $response->json('sub'));
    }

    public function test_invalid_signature_expired_token_and_wrong_role_are_rejected(): void
    {
        $this->withToken($this->token('client'))
            ->getJson('/_test/jwt')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($this->token('admin', time() - 10))
            ->getJson('/_test/jwt')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'TOKEN_EXPIRED');

        $otherKeys = JwtTestKeyPair::generate();
        $badToken = JWT::encode($this->claims('admin'), $otherKeys['private'], 'RS256', 'test-kid');

        $this->withToken($badToken)
            ->getJson('/_test/jwt')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_public_key_can_be_loaded_from_base64_without_a_pem_file(): void
    {
        config([
            'jwt.public_key_base64' => base64_encode($this->publicKey),
            'jwt.public_key_path' => $this->keyDirectory.DIRECTORY_SEPARATOR.'missing-public.pem',
        ]);

        $this->withToken($this->token('admin'))
            ->getJson('/_test/jwt')
            ->assertOk()
            ->assertExactJson([
                'sub' => '42',
                'role' => 'admin',
                'name' => 'Test User',
                'email' => 'test@example.test',
            ]);
    }

    private function token(string $role, ?int $expiresAt = null): string
    {
        return JWT::encode($this->claims($role, $expiresAt), $this->privateKey, 'RS256', 'test-kid');
    }

    private function claims(string $role, ?int $expiresAt = null): array
    {
        return [
            'sub' => '42',
            'role' => $role,
            'name' => 'Test User',
            'email' => 'test@example.test',
            'iss' => 'filacero-usuarios',
            'aud' => 'filacero-api',
            'iat' => time() - 5,
            'exp' => $expiresAt ?? time() + 3600,
            'jti' => (string) Str::uuid(),
        ];
    }
}
