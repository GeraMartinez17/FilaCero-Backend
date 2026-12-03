<?php

namespace Tests\Feature;

use App\Exceptions\ResendDeliveryException;
use App\Jobs\SendNotificationEmailJob;
use App\Models\Notification;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\JwtTestKeyPair;
use Tests\TestCase;

class NotificationsApiTest extends TestCase
{
    use DatabaseMigrations;

    private string $keyDirectory;

    private string $privateKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'filacero-notificaciones-'.Str::uuid();
        mkdir($this->keyDirectory, 0777, true);
        $keys = JwtTestKeyPair::generate();
        $this->privateKey = $keys['private'];
        $publicPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'public.pem';
        file_put_contents($publicPath, $keys['public']);

        config([
            'jwt.public_key_path' => $publicPath,
            'jwt.kid' => 'notificaciones-test-kid',
            'jwt.issuer' => 'filacero-usuarios',
            'jwt.audience' => 'filacero-api',
            'services.filacero_notifications.internal_key' => 'turnos-notificaciones-test-key',
            'mail.default' => 'array',
        ]);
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

    public function test_internal_endpoint_is_idempotent_and_dispatches_only_after_the_record_is_created(): void
    {
        Queue::fake();
        $payload = $this->internalPayload();

        $this->withHeader('X-Internal-Key', 'turnos-notificaciones-test-key')
            ->withHeader('X-Service-Name', 'turnos')
            ->withHeader('X-Parent-Request-Id', 'parent-request-123')
            ->postJson('/internal/notifications', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(
            Carbon::parse($payload['expires_at'])->utc()->format('Y-m-d H:i:s'),
            Notification::query()->firstOrFail()->expires_at->format('Y-m-d H:i:s')
        );
        Queue::assertPushed(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job): bool {
            return $job->queue === 'correos' && $job->notificationId === 1;
        });

        $this->withHeader('X-Internal-Key', 'turnos-notificaciones-test-key')
            ->postJson('/internal/notifications', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', 1);

        $this->assertDatabaseCount('notifications', 1);
        Queue::assertPushed(SendNotificationEmailJob::class, 1);
    }

    public function test_internal_endpoint_rejects_missing_or_invalid_keys_and_invalid_payloads(): void
    {
        $payload = $this->internalPayload();

        $this->postJson('/internal/notifications', $payload)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INTERNAL_KEY_INVALID');

        $this->withHeader('X-Internal-Key', 'wrong-key')
            ->postJson('/internal/notifications', $payload)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INTERNAL_KEY_INVALID');

        $this->withHeader('X-Internal-Key', 'turnos-notificaciones-test-key')
            ->postJson('/internal/notifications', array_merge($payload, ['type' => 'password_reset']))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_clients_only_list_their_own_notifications_and_other_roles_are_denied(): void
    {
        $own = $this->createNotification(['user_id' => 15]);
        $this->createNotification(['user_id' => 99, 'ticket_id' => 9002]);

        $this->withToken($this->token('client', 15))
            ->getJson('/api/v1/notifications/me?page=1&per_page=10')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.title', 'Tu turno está cerca')
            ->assertJsonPath('data.0.establishment_name', 'Barbería El Corte')
            ->assertJsonPath('data.0.code', '012')
            ->assertJsonPath('meta.total', 1)
            ->assertDontSee('recipient_email');

        $this->withToken($this->token('admin', 15))
            ->getJson('/api/v1/notifications/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withoutHeader('Authorization')
            ->getJson('/api/v1/notifications/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->withToken($this->token('client', 15, expired: true))
            ->getJson('/api/v1/notifications/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'TOKEN_EXPIRED');
    }

    public function test_expired_notifications_are_marked_without_contacting_the_mailer(): void
    {
        $notification = $this->createNotification(['expires_at' => now()->subSecond()]);
        Mail::fake();

        (new SendNotificationEmailJob((int) $notification->id))->handle();

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'status' => 'expired',
            'attempts' => 0,
        ]);
        Mail::assertNothingOutgoing();
    }

    public function test_resend_success_marks_sent_and_uses_a_stable_idempotency_key(): void
    {
        $notification = $this->createNotification();
        $this->configureResend();
        Http::fake([
            'https://api.resend.com/emails' => Http::response(['id' => 'resend-message-1'], 200),
        ]);

        (new SendNotificationEmailJob((int) $notification->id))->handle();

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'status' => 'sent',
            'attempts' => 1,
            'provider_message_id' => 'resend-message-1',
        ]);
        Http::assertSent(function (ClientRequest $request) use ($notification): bool {
            return $request->hasHeader('Idempotency-Key', 'filacero-notification-'.$notification->id)
                && $request->url() === 'https://api.resend.com/emails'
                && $request['subject'] === $notification->subject
                && str_contains($request['text'], 'turno 012');
        });
    }

    public function test_resend_validation_errors_fail_without_retry_but_transient_errors_remain_retryable(): void
    {
        $rejected = $this->createNotification();
        $this->configureResend();
        $responses = Http::sequence()
            ->push(['name' => 'validation_error'], 422);

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $responses->push(['name' => 'rate_limit'], 429);
        }

        $responses->push(['name' => 'server_error'], 503);
        Http::fake([
            'https://api.resend.com/emails' => $responses,
        ]);

        (new SendNotificationEmailJob((int) $rejected->id))->handle();

        $this->assertDatabaseHas('notifications', [
            'id' => $rejected->id,
            'status' => 'failed',
            'attempts' => 1,
            'error_code' => 'validation_error',
        ]);

        $transient = $this->createNotification(['ticket_id' => 9003]);
        $transientJob = new SendNotificationEmailJob((int) $transient->id);
        $lastException = null;

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $transientJob->handle();
                $this->fail('A transient Resend response should be thrown for queue retry.');
            } catch (ResendDeliveryException $exception) {
                $this->assertSame($attempt < 5 ? 429 : 503, $exception->httpStatus);
                $lastException = $exception;
            }
        }

        $this->assertSame(5, $transientJob->tries);
        $this->assertSame([30, 120, 600, 1800], $transientJob->backoff);
        $transientJob->failed($lastException);
        $this->assertDatabaseHas('notifications', [
            'id' => $transient->id,
            'status' => 'failed',
            'attempts' => 5,
            'error_code' => 'DELIVERY_FAILED',
        ]);
    }

    public function test_prune_command_deletes_only_failed_jobs_older_than_thirty_days(): void
    {
        $oldUuid = (string) Str::uuid();
        $recentUuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            [
                'uuid' => $oldUuid,
                'connection' => 'database',
                'queue' => 'correos',
                'payload' => '{}',
                'exception' => 'old',
                'failed_at' => now()->subDays(31),
            ],
            [
                'uuid' => $recentUuid,
                'connection' => 'database',
                'queue' => 'correos',
                'payload' => '{}',
                'exception' => 'recent',
                'failed_at' => now()->subDays(29),
            ],
        ]);

        Artisan::call('notifications:prune-failed');

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $oldUuid]);
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $recentUuid]);
    }

    private function configureResend(): void
    {
        config([
            'mail.default' => 'resend',
            'mail.mailers.resend.api_key' => 'resend-test-key',
            'mail.mailers.resend.endpoint' => 'https://api.resend.com',
            'mail.mailers.resend.timeout' => 10,
        ]);
        Mail::purge('resend');
    }

    private function internalPayload(array $overrides = []): array
    {
        return array_merge([
            'ticket_id' => 1203,
            'user_id' => 15,
            'type' => 'ticket_near',
            'recipient_email' => 'ana@example.test',
            'recipient_name' => 'Ana López',
            'data' => [
                'establishment_name' => 'Barbería El Corte',
                'code' => '012',
                'position' => 3,
            ],
            'expires_at' => now()->addMinutes(15)->toIso8601String(),
        ], $overrides);
    }

    private function createNotification(array $attributes = []): Notification
    {
        return Notification::query()->create(array_merge([
            'ticket_id' => 9001,
            'user_id' => 15,
            'type' => 'ticket_near',
            'recipient_email' => 'ana@example.test',
            'recipient_name' => 'Ana López',
            'subject' => 'Tu turno está cerca',
            'payload' => ['establishment_name' => 'Barbería El Corte', 'code' => '012', 'position' => 3],
            'status' => 'pending',
            'attempts' => 0,
            'expires_at' => now()->addMinutes(15),
        ], $attributes));
    }

    private function token(string $role, int $userId, bool $expired = false): string
    {
        $now = time();

        return JWT::encode([
            'sub' => (string) $userId,
            'role' => $role,
            'name' => 'Usuario de prueba',
            'email' => 'usuario@example.test',
            'iss' => 'filacero-usuarios',
            'aud' => 'filacero-api',
            'iat' => $now - 5,
            'exp' => $expired ? $now - 1 : $now + 3600,
            'jti' => (string) Str::uuid(),
        ], $this->privateKey, 'RS256', 'notificaciones-test-kid');
    }
}
