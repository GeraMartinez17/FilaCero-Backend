<?php

namespace Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;

class InfrastructureTest extends TestCase
{
    public function test_mysql_connections_use_read_committed_isolation(): void
    {
        $this->assertSame('READ COMMITTED', config('database.connections.mysql.isolation_level'));
    }

    public function test_request_id_is_propagated_and_errors_are_json(): void
    {
        $requestId = 'c3d6c3ef-3f67-4a2d-b3c8-0cb3409ff3a8';

        $response = $this->withHeader('X-Filacero-Request-Id', $requestId)
            ->getJson('/route-that-does-not-exist');

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND')
            ->assertJsonPath('request_id', $requestId)
            ->assertHeader('X-Request-Id', $requestId);

    }

    public function test_missing_request_id_is_generated_as_a_uuid(): void
    {
        $response = $this->getJson('/another-missing-route');

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND')
            ->assertJsonStructure(['error' => ['code', 'message', 'details'], 'request_id']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $response->json('request_id')
        );
    }

    public function test_validation_exceptions_use_the_contract_error_shape(): void
    {
        $requestId = 'f14b6e4a-53ba-4f71-8dd1-1b9ad652a6a8';

        Route::post('/_test/validation', function () {
            throw ValidationException::withMessages(['email' => ['Correo inválido.']]);
        });

        $this->withHeader('X-Filacero-Request-Id', $requestId)
            ->postJson('/_test/validation')
            ->assertUnprocessable()
            ->assertExactJson([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Los datos enviados no son válidos.',
                    'details' => ['email' => ['Correo inválido.']],
                ],
                'request_id' => $requestId,
            ]);
    }

    public function test_health_endpoint_checks_the_database_connection(): void
    {
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('select')->once()->with('select 1')->andReturn([]);
        DB::shouldReceive('connection')->once()->andReturn($connection);

        $this->getJson('/internal/health/turnos')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_health_endpoint_returns_503_when_mysql_is_unavailable(): void
    {
        $exception = new QueryException('mysql', 'select 1', [], new PDOException('offline'));
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('select')->once()->with('select 1')->andThrow($exception);
        DB::shouldReceive('connection')->once()->andReturn($connection);

        $this->getJson('/internal/health/turnos')
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'SERVICE_UNAVAILABLE')
            ->assertJsonStructure(['error' => ['code', 'message', 'details'], 'request_id']);
    }

    public function test_health_endpoint_returns_503_when_mysql_connection_cannot_be_opened(): void
    {
        DB::shouldReceive('connection')->once()->andThrow(new PDOException('offline'));

        $this->getJson('/internal/health/turnos')
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'SERVICE_UNAVAILABLE');
    }

    public function test_health_endpoint_only_accepts_its_own_service_name(): void
    {
        $this->getJson('/internal/health/usuarios')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_authentication_and_authorization_exceptions_are_mapped(): void
    {
        Route::get('/_test/unauthenticated', function () {
            throw new AuthenticationException;
        });
        Route::get('/_test/forbidden', function () {
            throw new AuthorizationException;
        });
        Route::get('/_test/internal-error', function () {
            throw new \RuntimeException('Sensitive exception details');
        });

        $this->getJson('/_test/unauthenticated')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->getJson('/_test/forbidden')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $requestId = '85268199-1508-498d-ac8e-731e7f6a98a4';
        $this->withHeader('X-Filacero-Request-Id', $requestId)
            ->getJson('/_test/internal-error')
            ->assertInternalServerError()
            ->assertExactJson([
                'error' => [
                    'code' => 'SERVER_ERROR',
                    'message' => 'Ocurrió un error interno.',
                    'details' => null,
                ],
                'request_id' => $requestId,
            ])
            ->assertDontSee('Sensitive exception details');
    }
}
