<?php

namespace Tests\Feature;

use App\Models\RefreshToken;
use App\Models\User;
use App\Services\RefreshTokenService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\JwtTestKeyPair;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    private string $keyDirectory;

    private string $privateKeyPath;

    private string $publicKeyPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'filacero-test-'.Str::uuid();
        mkdir($this->keyDirectory, 0777, true);
        $keys = JwtTestKeyPair::generate();
        $this->privateKeyPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'private.pem';
        $this->publicKeyPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'public.pem';
        file_put_contents($this->privateKeyPath, $keys['private']);
        file_put_contents($this->publicKeyPath, $keys['public']);

        config([
            'jwt.private_key_path' => $this->privateKeyPath,
            'jwt.public_key_path' => $this->publicKeyPath,
            'jwt.kid' => 'test-key-1',
            'jwt.issuer' => 'filacero-usuarios',
            'jwt.audience' => 'filacero-api',
            'jwt.cookie_secure' => false,
            'jwt.web_origin' => 'http://localhost:5173',
            'jwt.reuse_grace_seconds' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->privateKeyPath) && is_file($this->privateKeyPath)) {
            unlink($this->privateKeyPath);
        }

        if (isset($this->publicKeyPath) && is_file($this->publicKeyPath)) {
            unlink($this->publicKeyPath);
        }

        if (isset($this->keyDirectory) && is_dir($this->keyDirectory)) {
            rmdir($this->keyDirectory);
        }

        parent::tearDown();
    }

    public function test_web_and_mobile_registration_issue_their_expected_session_types(): void
    {
        $web = $this->postJson('/api/v1/auth/web/register', [
            'name' => 'Admin One',
            'email' => 'admin@example.test',
            'password' => 'AdminPass123',
            'password_confirmation' => 'AdminPass123',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'admin')
            ->assertJsonMissingPath('data.refresh_token');

        $refreshCookieName = config('jwt.refresh_cookie_name');
        $refreshCookie = $web->getCookie($refreshCookieName, false);
        $csrfCookie = $web->getCookie('fc_csrf', false);
        $this->assertNotNull($refreshCookie);
        $this->assertNotNull($csrfCookie);
        $this->assertSame('/api/v1/auth/web', $refreshCookie->getPath());
        $this->assertTrue($refreshCookie->isHttpOnly());
        $this->assertFalse($refreshCookie->isSecure());
        $this->assertSame('strict', $refreshCookie->getSameSite());
        $this->assertSame('fc_refresh', $refreshCookieName);

        $token = $web->json('data.access_token');
        $headers = new \stdClass;
        $claims = JWT::decode($token, new Key(file_get_contents($this->publicKeyPath), 'RS256'), $headers);
        $this->assertSame('test-key-1', $headers->kid);
        $this->assertSame('RS256', $headers->alg);
        $this->assertEqualsCanonicalizing(
            ['sub', 'role', 'name', 'email', 'iss', 'aud', 'iat', 'exp', 'jti'],
            array_keys(get_object_vars($claims))
        );

        $mobile = $this->postJson('/api/v1/auth/register', [
            'name' => 'Client One',
            'email' => 'client@example.test',
            'password' => 'ClientPass123',
            'password_confirmation' => 'ClientPass123',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'client')
            ->assertJsonStructure(['data' => ['refresh_token', 'access_token']]);

        $this->postJson('/api/v1/auth/web/login', [
            'email' => 'client@example.test',
            'password' => 'ClientPass123',
        ])->assertForbidden()
            ->assertJsonPath('error.code', 'ROLE_NOT_ALLOWED');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@example.test',
            'password' => 'AdminPass123',
        ])->assertForbidden()
            ->assertJsonPath('error.code', 'ROLE_NOT_ALLOWED');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'client@example.test',
            'password' => 'ClientPass123',
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'client');
    }

    public function test_jwt_keys_can_be_loaded_from_base64_environment_values(): void
    {
        config([
            'jwt.private_key_base64' => base64_encode((string) file_get_contents($this->privateKeyPath)),
            'jwt.public_key_base64' => base64_encode((string) file_get_contents($this->publicKeyPath)),
            'jwt.private_key_path' => $this->keyDirectory.DIRECTORY_SEPARATOR.'missing-private.pem',
            'jwt.public_key_path' => $this->keyDirectory.DIRECTORY_SEPARATOR.'missing-public.pem',
        ]);

        $registration = $this->postJson('/api/v1/auth/web/register', [
            'name' => 'Base64 Admin',
            'email' => 'base64-admin@example.test',
            'password' => 'AdminPass123',
            'password_confirmation' => 'AdminPass123',
        ])->assertCreated();

        $this->withToken($registration->json('data.access_token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_cookie_same_site_can_be_configured_for_cross_origin_https(): void
    {
        config([
            'jwt.cookie_secure' => true,
            'jwt.cookie_same_site' => 'none',
            'jwt.refresh_cookie_name' => '__Secure-fc_refresh',
        ]);

        $registration = $this->postJson('/api/v1/auth/web/register', [
            'name' => 'Cross Origin Admin',
            'email' => 'cross-origin-admin@example.test',
            'password' => 'AdminPass123',
            'password_confirmation' => 'AdminPass123',
        ])->assertCreated();

        $refreshCookie = $registration->getCookie('__Secure-fc_refresh', false);
        $csrfCookie = $registration->getCookie('fc_csrf', false);

        $this->assertNotNull($refreshCookie);
        $this->assertNotNull($csrfCookie);
        $this->assertSame('none', $refreshCookie->getSameSite());
        $this->assertSame('none', $csrfCookie->getSameSite());
        $this->assertTrue($refreshCookie->isSecure());
        $this->assertTrue($csrfCookie->isSecure());
    }

    public function test_mobile_refresh_rotates_tokens_and_reuse_outside_grace_revokes_the_family(): void
    {
        $registration = $this->registerMobile('client@example.test');
        $original = $registration->json('data.refresh_token');

        $rotated = $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $original,
        ])->assertOk();
        $replacement = $rotated->json('data.refresh_token');
        $this->assertNotSame($original, $replacement);

        $withinGrace = $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $original,
        ])->assertOk();
        $this->assertSame($replacement, $withinGrace->json('data.refresh_token'));

        RefreshToken::query()
            ->where('token_hash', hash('sha256', $original))
            ->update(['rotated_at' => now()->subSeconds(11)]);

        $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $original,
        ])->assertUnauthorized()
            ->assertJsonPath('error.code', 'REFRESH_INVALID');

        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => RefreshToken::query()
                ->where('token_hash', hash('sha256', $original))
                ->value('family_id'),
            'revoked_at' => null,
        ]);
    }

    public function test_web_refresh_requires_origin_and_matching_csrf_and_logout_revokes_family(): void
    {
        $registration = $this->registerWeb('admin@example.test');
        $refreshCookieName = config('jwt.refresh_cookie_name');
        $refreshCookie = $registration->getCookie($refreshCookieName, false)->getValue();
        $csrfCookie = $registration->getCookie('fc_csrf', false)->getValue();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $refreshCookieName => $refreshCookie,
                'fc_csrf' => $csrfCookie,
            ])
            ->withHeaders(['Origin' => 'https://attacker.example', 'X-CSRF-Token' => $csrfCookie])
            ->postJson('/api/v1/auth/web/refresh')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CSRF_MISMATCH');

        $refresh = $this->withCredentials()
            ->withUnencryptedCookies([
                $refreshCookieName => $refreshCookie,
                'fc_csrf' => $csrfCookie,
            ])
            ->withHeaders(['Origin' => 'http://localhost:5173', 'X-CSRF-Token' => $csrfCookie])
            ->postJson('/api/v1/auth/web/refresh')
            ->assertOk()
            ->assertJsonMissingPath('data.refresh_token');

        $newRefresh = $refresh->getCookie($refreshCookieName, false)->getValue();
        $newCsrf = $refresh->getCookie('fc_csrf', false)->getValue();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $refreshCookieName => $newRefresh,
                'fc_csrf' => $newCsrf,
            ])
            ->withHeaders(['Origin' => 'http://localhost:5173', 'X-CSRF-Token' => $newCsrf])
            ->postJson('/api/v1/auth/web/logout')
            ->assertNoContent();

        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => RefreshToken::query()
                ->where('token_hash', hash('sha256', $newRefresh))
                ->value('family_id'),
            'revoked_at' => null,
        ]);
    }

    public function test_employee_records_are_isolated_between_administrators_and_reset_revokes_sessions(): void
    {
        $adminA = $this->registerWeb('admin-a@example.test');
        $adminB = $this->registerWeb('admin-b@example.test');

        $employeeResponse = $this->withToken($adminA->json('data.access_token'))
            ->postJson('/api/v1/users', [
                'name' => 'Employee One',
                'email' => 'employee@example.test',
                'password' => 'EmployeePass123',
            ])->assertCreated();
        $employeeId = $employeeResponse->json('data.user.id');

        $this->withToken($adminB->json('data.access_token'))
            ->getJson('/api/v1/users/'.$employeeId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->withToken($adminA->json('data.access_token'))
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $employeeLogin = $this->postJson('/api/v1/auth/web/login', [
            'email' => 'employee@example.test',
            'password' => 'EmployeePass123',
        ])->assertOk();
        $refreshCookieName = config('jwt.refresh_cookie_name');
        $employeeRefresh = $employeeLogin->getCookie($refreshCookieName, false)->getValue();

        Log::spy();
        $this->withToken($adminA->json('data.access_token'))
            ->putJson('/api/v1/users/'.$employeeId.'/password', [
                'new_password' => 'ChangedPass123',
                'new_password_confirmation' => 'ChangedPass123',
            ])->assertNoContent();

        $familyId = RefreshToken::query()
            ->where('token_hash', hash('sha256', $employeeRefresh))
            ->value('family_id');
        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => $familyId,
            'revoked_at' => null,
        ]);

        $this->postJson('/api/v1/auth/web/login', [
            'email' => 'employee@example.test',
            'password' => 'EmployeePass123',
        ])->assertUnauthorized();
        $newEmployeeLogin = $this->postJson('/api/v1/auth/web/login', [
            'email' => 'employee@example.test',
            'password' => 'ChangedPass123',
        ])->assertOk();

        $newRefreshToken = $newEmployeeLogin->getCookie($refreshCookieName, false)->getValue();
        $this->withToken($adminA->json('data.access_token'))
            ->patchJson('/api/v1/users/'.$employeeId, ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.user.is_active', false);

        $deactivatedFamilyId = RefreshToken::query()
            ->where('token_hash', hash('sha256', $newRefreshToken))
            ->value('family_id');
        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => $deactivatedFamilyId,
            'revoked_at' => null,
        ]);

        Log::shouldHaveReceived('info')->once()->withArgs(function ($message, $context) use ($employeeId) {
            return $message === 'Employee password reset by administrator'
                && $context['employee_id'] === $employeeId
                && ! array_key_exists('password', $context);
        });
    }

    public function test_internal_user_endpoint_requires_the_configured_shared_key(): void
    {
        config(['jwt.internal_key_turnos_usuarios' => 'internal-secret']);
        $user = User::create([
            'name' => 'Internal User',
            'email' => 'internal@example.test',
            'password' => Hash::make('InternalPass123'),
            'role' => 'employee',
            'is_active' => true,
        ]);

        $this->getJson('/internal/users/'.$user->getKey())
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INTERNAL_KEY_INVALID');

        $this->withHeader('X-Internal-Key', 'internal-secret')
            ->getJson('/internal/users/'.$user->getKey())
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => (int) $user->getKey(),
                    'name' => 'Internal User',
                    'role' => 'employee',
                    'is_active' => true,
                    'created_by_user_id' => null,
                ],
            ]);
    }

    public function test_employee_password_reset_is_limited_to_five_requests_per_admin_per_minute(): void
    {
        $admin = $this->registerWeb('admin@example.test');
        $employee = $this->withToken($admin->json('data.access_token'))
            ->postJson('/api/v1/users', [
                'name' => 'Employee One',
                'email' => 'employee@example.test',
                'password' => 'EmployeePass123',
            ])->assertCreated();
        $employeeId = $employee->json('data.user.id');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $password = 'ResetPass'.$attempt;
            $this->withToken($admin->json('data.access_token'))
                ->putJson('/api/v1/users/'.$employeeId.'/password', [
                    'new_password' => $password,
                    'new_password_confirmation' => $password,
                ])->assertNoContent();
        }

        $this->withToken($admin->json('data.access_token'))
            ->putJson('/api/v1/users/'.$employeeId.'/password', [
                'new_password' => 'ResetPass6',
                'new_password_confirmation' => 'ResetPass6',
            ])->assertTooManyRequests()
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }

    public function test_mobile_logout_revokes_its_refresh_family(): void
    {
        $session = $this->registerMobile('client@example.test');
        $refreshToken = $session->json('data.refresh_token');
        $familyId = RefreshToken::query()
            ->where('token_hash', hash('sha256', $refreshToken))
            ->value('family_id');

        $this->withToken($session->json('data.access_token'))
            ->postJson('/api/v1/auth/logout', ['refresh_token' => $refreshToken])
            ->assertNoContent();

        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => $familyId,
            'revoked_at' => null,
        ]);
    }

    public function test_password_policy_and_schema_constraints_are_enforced(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Client',
            'email' => 'client@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['password']]]);

        $this->expectException(QueryException::class);
        User::create([
            'name' => 'Invalid Role',
            'email' => 'invalid-role@example.test',
            'password' => Hash::make('ValidPass123'),
            'role' => 'owner',
            'is_active' => true,
        ]);
    }

    public function test_changing_own_password_preserves_the_current_refresh_family_only(): void
    {
        $session = $this->registerMobile('client@example.test');
        $user = User::query()->where('email', 'client@example.test')->firstOrFail();
        $currentFamilyId = RefreshToken::query()
            ->where('token_hash', hash('sha256', $session->json('data.refresh_token')))
            ->value('family_id');

        app(RefreshTokenService::class)->createFamily($user, 'mobile', Request::create('/'));
        $otherFamilyId = RefreshToken::query()
            ->where('user_id', $user->getKey())
            ->where('family_id', '<>', $currentFamilyId)
            ->value('family_id');

        $this->withToken($session->json('data.access_token'))
            ->putJson('/api/v1/users/me/password', [
                'current_password' => 'ClientPass123',
                'new_password' => 'NewClientPass123',
                'new_password_confirmation' => 'NewClientPass123',
            ])->assertNoContent();

        $this->assertDatabaseHas('refresh_tokens', [
            'family_id' => $currentFamilyId,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseMissing('refresh_tokens', [
            'family_id' => $otherFamilyId,
            'revoked_at' => null,
        ]);
    }

    private function registerMobile(string $email): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Client',
            'email' => $email,
            'password' => 'ClientPass123',
            'password_confirmation' => 'ClientPass123',
        ])->assertCreated();
    }

    private function registerWeb(string $email): TestResponse
    {
        return $this->postJson('/api/v1/auth/web/register', [
            'name' => 'Test Admin',
            'email' => $email,
            'password' => 'AdminPass123',
            'password_confirmation' => 'AdminPass123',
        ])->assertCreated();
    }
}
