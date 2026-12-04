<?php

namespace Tests\Feature;

use App\Jobs\DispatchTicketNotificationJob;
use App\Models\Establishment;
use App\Models\EstablishmentStaff;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketCounter;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\JwtTestKeyPair;
use Tests\TestCase;

class TurnosApiTest extends TestCase
{
    use DatabaseMigrations;

    private string $keyDirectory;

    private string $publicKeyPath;

    private string $privateKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'filacero-turnos-'.Str::uuid();
        mkdir($this->keyDirectory, 0777, true);
        $keys = JwtTestKeyPair::generate();
        $this->privateKey = $keys['private'];
        $this->publicKeyPath = $this->keyDirectory.DIRECTORY_SEPARATOR.'public.pem';
        file_put_contents($this->publicKeyPath, $keys['public']);

        config([
            'jwt.public_key_path' => $this->publicKeyPath,
            'jwt.kid' => 'turnos-test-kid',
            'jwt.issuer' => 'filacero-usuarios',
            'jwt.audience' => 'filacero-api',
            'services.filacero_users.base_url' => 'http://127.0.0.1:8080',
            'services.filacero_users.internal_key' => 'users-internal-secret',
            'services.filacero_notifications.base_url' => 'http://127.0.0.1:8080',
            'services.filacero_notifications.internal_key' => 'notifications-internal-secret',
            'turnos.default_timezone' => 'America/Mexico_City',
            'turnos.near_turn_position' => 3,
        ]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if (isset($this->publicKeyPath) && is_file($this->publicKeyPath)) {
            unlink($this->publicKeyPath);
        }

        if (isset($this->keyDirectory) && is_dir($this->keyDirectory)) {
            rmdir($this->keyDirectory);
        }

        parent::tearDown();
    }

    public function test_catalog_creation_and_establishment_visibility_are_scoped_by_owner_and_role(): void
    {
        $created = $this->withToken($this->token('admin', 10))
            ->postJson('/api/v1/establishments', [
                'name' => 'Centro Uno',
                'address' => 'Av. Reforma 100',
                'timezone' => 'America/Mexico_City',
            ])->assertCreated()
            ->assertJsonPath('data.establishment.is_active', true);
        $establishmentId = $created->json('data.establishment.id');
        $other = $this->createEstablishment(20, ['name' => 'Centro Dos']);

        $this->withToken($this->token('admin', 10))
            ->getJson('/api/v1/establishments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $establishmentId);

        $this->withToken($this->token('admin', 20))
            ->getJson('/api/v1/establishments/'.$establishmentId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->withToken($this->token('client', 30))
            ->getJson('/api/v1/establishments')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertSame(20, $other->owner_user_id);
    }

    public function test_clients_only_list_active_receiving_establishments_and_active_services(): void
    {
        $open = $this->createEstablishment(1, ['name' => 'Open']);
        $closed = $this->createEstablishment(1, ['name' => 'Closed', 'accepting_tickets' => false]);
        $inactive = $this->createEstablishment(1, ['name' => 'Inactive', 'is_active' => false]);
        $activeService = $this->createService($open->id, ['name' => 'Corte']);
        $this->createService($open->id, ['name' => 'Desactivado', 'is_active' => false]);

        $this->withToken($this->token('client', 90))
            ->getJson('/api/v1/establishments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $open->id);

        $this->withToken($this->token('client', 90))
            ->getJson('/api/v1/establishments/'.$open->id.'/services')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeService->id);

        $this->withToken($this->token('client', 90))
            ->getJson('/api/v1/establishments/'.$inactive->id)
            ->assertNotFound();

        $this->assertFalse($closed->accepting_tickets);
    }

    public function test_employee_assignment_checks_users_service_headers_eligibility_and_duplicates(): void
    {
        $establishment = $this->createEstablishment(7);
        Http::fake([
            '*/internal/users/42' => Http::response([
                'data' => [
                    'id' => 42,
                    'name' => 'Empleado Uno',
                    'role' => 'employee',
                    'is_active' => true,
                    'created_by_user_id' => 7,
                ],
            ], 200),
        ]);

        $this->withToken($this->token('admin', 7))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/staff', ['user_id' => 42])
            ->assertCreated()
            ->assertJsonPath('data.employee_name', 'Empleado Uno');

        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('X-Internal-Key', 'users-internal-secret')
            && $request->hasHeader('X-Service-Name', 'turnos')
            && $request->hasHeader('X-Parent-Request-Id')
            && $request->url() === 'http://127.0.0.1:8080/internal/users/42');

        $this->withToken($this->token('admin', 7))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/staff', ['user_id' => 42])
            ->assertConflict()
            ->assertJsonPath('error.code', 'STAFF_ALREADY_ASSIGNED');

        $this->assertDatabaseHas('establishment_staff', [
            'establishment_id' => $establishment->id,
            'user_id' => 42,
            'employee_name' => 'Empleado Uno',
        ]);
    }

    public function test_unavailable_or_ineligible_employee_service_is_mapped_to_contract_errors(): void
    {
        $establishment = $this->createEstablishment(7);
        Http::fake([
            '*/internal/users/51' => Http::response([
                'data' => [
                    'id' => 51,
                    'name' => 'No es empleado',
                    'role' => 'client',
                    'is_active' => true,
                    'created_by_user_id' => 7,
                ],
            ], 200),
            '*/internal/users/52' => Http::response([], 404),
            '*/internal/users/53' => Http::response([], 503),
        ]);

        $this->withToken($this->token('admin', 7))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/staff', ['user_id' => 51])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'EMPLOYEE_NOT_ELIGIBLE');

        $this->withToken($this->token('admin', 7))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/staff', ['user_id' => 52])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'EMPLOYEE_NOT_FOUND');

        $this->withToken($this->token('admin', 7))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/staff', ['user_id' => 53])
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'USERS_UNAVAILABLE');
    }

    public function test_employee_permissions_follow_establishment_assignments(): void
    {
        $owned = $this->createEstablishment(1);
        $other = $this->createEstablishment(2);
        $this->createStaff($owned->id, 55);

        $this->withToken($this->token('admin', 1))
            ->getJson('/api/v1/establishments/'.$owned->id.'/staff')
            ->assertOk()
            ->assertJsonPath('data.0.user_id', 55);

        $this->withToken($this->token('employee', 55))
            ->getJson('/api/v1/establishments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $owned->id);

        $this->withToken($this->token('employee', 55))
            ->patchJson('/api/v1/establishments/'.$owned->id.'/accepting', ['accepting_tickets' => false])
            ->assertOk()
            ->assertJsonPath('data.establishment.accepting_tickets', false);

        $this->withToken($this->token('employee', 55))
            ->patchJson('/api/v1/establishments/'.$other->id.'/accepting', ['accepting_tickets' => false])
            ->assertNotFound();

        $this->withToken($this->token('admin', 1))
            ->deleteJson('/api/v1/establishments/'.$owned->id.'/staff/55')
            ->assertNoContent();

        $this->withToken($this->token('employee', 55))
            ->getJson('/api/v1/establishments/'.$owned->id)
            ->assertNotFound();
    }

    public function test_services_are_owner_scoped_and_deleted_logically(): void
    {
        $establishment = $this->createEstablishment(1);
        $service = $this->withToken($this->token('admin', 1))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/services', [
                'name' => 'Corte',
                'avg_duration_min' => 25,
            ])->assertCreated()
            ->assertJsonPath('data.service.is_active', true);
        $serviceId = $service->json('data.service.id');

        $this->withToken($this->token('admin', 1))
            ->putJson('/api/v1/services/'.$serviceId, [
                'name' => 'Corte actualizado',
                'description' => 'Servicio actualizado',
                'avg_duration_min' => 30,
                'is_active' => true,
            ])->assertOk()
            ->assertJsonPath('data.service.name', 'Corte actualizado')
            ->assertJsonPath('data.service.avg_duration_min', 30);

        $this->withToken($this->token('admin', 2))
            ->putJson('/api/v1/services/'.$serviceId, [
                'name' => 'No autorizado',
                'description' => null,
                'avg_duration_min' => 25,
                'is_active' => true,
            ])->assertNotFound();

        $this->withToken($this->token('admin', 1))
            ->deleteJson('/api/v1/services/'.$serviceId)
            ->assertNoContent();

        $this->assertDatabaseHas('services', ['id' => $serviceId, 'is_active' => false]);
    }

    public function test_owner_can_include_inactive_services_with_true_query_string(): void
    {
        $establishment = $this->createEstablishment(1);
        $active = $this->createService($establishment->id, ['name' => 'Activo']);
        $inactive = $this->createService($establishment->id, [
            'name' => 'Inactivo',
            'is_active' => false,
        ]);

        $this->withToken($this->token('admin', 1))
            ->getJson('/api/v1/establishments/'.$establishment->id.'/services?include_inactive=true')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $active->id])
            ->assertJsonFragment(['id' => $inactive->id]);
    }

    public function test_ticket_creation_assigns_daily_numbers_and_calculates_positions_and_wait(): void
    {
        $establishment = $this->createEstablishment(1);
        $short = $this->createService($establishment->id, ['avg_duration_min' => 20]);
        $long = $this->createService($establishment->id, ['avg_duration_min' => 35]);

        $first = $this->requestTicket(101, $establishment->id, $short->id)
            ->assertCreated()
            ->assertJsonPath('data.number', 1)
            ->assertJsonPath('data.code', '001')
            ->assertJsonPath('data.position', 1)
            ->assertJsonPath('data.people_ahead', 0)
            ->assertJsonPath('data.estimated_wait_min', 0);
        $second = $this->requestTicket(102, $establishment->id, $long->id)
            ->assertCreated()
            ->assertJsonPath('data.number', 2)
            ->assertJsonPath('data.position', 2)
            ->assertJsonPath('data.estimated_wait_min', 20);
        $third = $this->requestTicket(103, $establishment->id, $short->id)
            ->assertCreated()
            ->assertJsonPath('data.number', 3)
            ->assertJsonPath('data.position', 3)
            ->assertJsonPath('data.people_ahead', 2)
            ->assertJsonPath('data.estimated_wait_min', 55);

        $this->requestTicket(101, $establishment->id, $long->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'ACTIVE_TICKET_EXISTS')
            ->assertJsonPath('error.details.ticket_id', $first->json('data.id'));

        $this->assertSame(1, $second->json('data.people_ahead'));
        $this->assertSame(3, $third->json('data.position'));
    }

    public function test_ticket_created_notification_is_queued_after_creation_without_calling_notifications_synchronously(): void
    {
        Queue::fake();
        Http::fake();
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);

        $response = $this->requestTicket(101, $establishment->id, $service->id)->assertCreated();
        $ticketId = $response->json('data.id');

        Queue::assertPushed(DispatchTicketNotificationJob::class, function (DispatchTicketNotificationJob $job) use ($ticketId): bool {
            return $job->ticketId === $ticketId
                && $job->type === 'ticket_created'
                && $job->queue === 'avisos'
                && Carbon::parse($job->expiresAt)->greaterThanOrEqualTo(now()->addMinutes(119));
        });
        Http::assertNothingSent();
    }

    public function test_generated_ticket_keys_enforce_active_client_and_status_constraints(): void
    {
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $ticket = $this->createTicket($establishment, $service, 101, 1, 'waiting');

        $this->assertDatabaseHas('tickets', [
            'id' => $ticket->id,
            'active_client_key' => 101,
        ]);

        try {
            $this->createTicket($establishment, $service, 101, 2, 'waiting');
            $this->fail('The generated active-client unique key must reject a second active ticket.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('unique', strtolower($exception->getMessage()));
        }

        $this->expectException(QueryException::class);
        $this->createTicket($establishment, $service, 102, 3, 'invalid');
    }

    public function test_ticket_creation_expires_a_previous_local_day_ticket_before_checking_for_active_conflicts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'America/Mexico_City'));
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $oldTicket = $this->createTicket($establishment, $service, 101, 1, 'waiting', [
            'queue_date' => '2026-12-01',
        ]);

        $this->requestTicket(101, $establishment->id, $service->id)
            ->assertCreated()
            ->assertJsonPath('data.queue_date', '2026-12-02')
            ->assertJsonPath('data.number', 1);

        $this->assertDatabaseHas('tickets', [
            'id' => $oldTicket->id,
            'status' => 'expired',
        ]);
    }

    public function test_reception_service_and_soft_deactivation_conflicts_are_enforced(): void
    {
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);

        $this->withToken($this->token('admin', 1))
            ->patchJson('/api/v1/establishments/'.$establishment->id.'/accepting', ['accepting_tickets' => false])
            ->assertOk()
            ->assertJsonPath('data.establishment.accepting_tickets', false);

        $this->requestTicket(101, $establishment->id, $service->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'RECEPTION_CLOSED');

        $this->withToken($this->token('admin', 1))
            ->patchJson('/api/v1/establishments/'.$establishment->id.'/accepting', ['accepting_tickets' => true])
            ->assertOk();
        $ticket = $this->requestTicket(101, $establishment->id, $service->id)->assertCreated();

        $this->withToken($this->token('admin', 1))
            ->deleteJson('/api/v1/establishments/'.$establishment->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'ESTABLISHMENT_HAS_ACTIVE_TICKETS');

        Ticket::query()->whereKey($ticket->json('data.id'))->update(['status' => 'completed']);
        $this->withToken($this->token('admin', 1))
            ->deleteJson('/api/v1/establishments/'.$establishment->id)
            ->assertNoContent();

        $this->assertDatabaseHas('establishments', ['id' => $establishment->id, 'is_active' => false]);
    }

    public function test_ticket_lifecycle_enforces_ownership_assignment_and_conditional_states(): void
    {
        Queue::fake();
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $this->createStaff($establishment->id, 55);
        $first = $this->requestTicket(101, $establishment->id, $service->id)->json('data');
        $second = $this->requestTicket(102, $establishment->id, $service->id)->json('data');
        $third = $this->requestTicket(103, $establishment->id, $service->id)->json('data');
        $fourth = $this->requestTicket(104, $establishment->id, $service->id)->json('data');

        $this->withToken($this->token('employee', 56))
            ->getJson('/api/v1/tickets/'.$first['id'])
            ->assertNotFound();

        $this->withToken($this->token('client', 999))
            ->getJson('/api/v1/tickets/'.$first['id'])
            ->assertNotFound();

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/queue/call-next')
            ->assertOk()
            ->assertJsonPath('data.status', 'called')
            ->assertJsonPath('data.attended_by_user_id', 55);

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->getJson('/api/v1/establishments/'.$establishment->id.'/queue')
            ->assertOk()
            ->assertJsonPath('data.in_attention.0.status', 'called')
            ->assertJsonCount(3, 'data.waiting');

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/tickets/'.$first['id'].'/start')
            ->assertOk()
            ->assertJsonPath('data.status', 'in_service');

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/tickets/'.$first['id'].'/complete')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.position', null);

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/tickets/'.$first['id'].'/start')
            ->assertConflict()
            ->assertJsonPath('error.code', 'INVALID_STATE');

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/queue/call-next')
            ->assertOk()
            ->assertJsonPath('data.id', $second['id']);
        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/tickets/'.$second['id'].'/no-show')
            ->assertOk()
            ->assertJsonPath('data.status', 'no_show');

        $this->withToken($this->token('employee', 55, 'Empleado'))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/queue/call-next')
            ->assertOk()
            ->assertJsonPath('data.id', $third['id']);

        $this->withToken($this->token('client', 103))
            ->patchJson('/api/v1/tickets/'.$third['id'].'/cancel', ['reason' => 'Ya no puedo'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->withToken($this->token('client', 104))
            ->patchJson('/api/v1/tickets/'.$fourth['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_cancelling_a_waiting_ticket_dispatches_near_notice_for_the_new_threshold_position(): void
    {
        Queue::fake();
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $tickets = [];

        for ($clientId = 101; $clientId <= 104; $clientId++) {
            $tickets[] = $this->requestTicket($clientId, $establishment->id, $service->id)->json('data');
        }

        $this->withToken($this->token('client', 101))
            ->patchJson('/api/v1/tickets/'.$tickets[0]['id'].'/cancel')
            ->assertOk();

        Queue::assertPushed(DispatchTicketNotificationJob::class, function (DispatchTicketNotificationJob $job) use ($tickets): bool {
            return $job->ticketId === $tickets[3]['id']
                && $job->type === 'ticket_near'
                && $job->position === 3
                && $job->queue === 'avisos'
                && Carbon::parse($job->expiresAt)->greaterThanOrEqualTo(now()->addMinutes(14));
        });
    }

    public function test_dispatch_job_propagates_internal_headers_and_leaves_server_errors_for_queue_retries(): void
    {
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $ticket = $this->createTicket($establishment, $service, 101, 1, 'called');
        Http::fake([
            '*/internal/notifications' => Http::response(['error' => 'offline'], 503),
        ]);
        $job = new DispatchTicketNotificationJob(
            (int) $ticket->id,
            'ticket_called',
            'parent-request-456',
            now()->addMinutes(15)->toIso8601String(),
            0,
        );

        try {
            $job->handle();
            $this->fail('A failed notification service response should be retried by the queue.');
        } catch (RequestException) {
            Http::assertSent(function (ClientRequest $request): bool {
                return $request->hasHeader('X-Internal-Key', 'notifications-internal-secret')
                    && $request->hasHeader('X-Service-Name', 'turnos')
                    && $request->hasHeader('X-Parent-Request-Id', 'parent-request-456')
                    && $request->url() === 'http://127.0.0.1:8080/internal/notifications'
                    && $request['type'] === 'ticket_called';
            });
        }
    }

    public function test_cross_role_and_cross_owner_requests_are_rejected_by_the_turnos_authorization_matrix(): void
    {
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $ticket = $this->createTicket($establishment, $service, 101, 1, 'waiting');

        $this->withToken($this->token('client', 101))
            ->postJson('/api/v1/establishments', [
                'name' => 'No autorizado',
                'address' => 'Calle 1',
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($this->token('admin', 1))
            ->postJson('/api/v1/tickets', [
                'establishment_id' => $establishment->id,
                'service_id' => $service->id,
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($this->token('employee', 55))
            ->getJson('/api/v1/establishments/'.$establishment->id.'/queue')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->withToken($this->token('client', 202))
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_call_next_dispatches_near_notice_once_and_prevents_double_attendance(): void
    {
        Queue::fake();
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $tickets = [];

        for ($clientId = 101; $clientId <= 104; $clientId++) {
            $tickets[] = $this->requestTicket($clientId, $establishment->id, $service->id)->json('data');
        }

        $this->withToken($this->token('admin', 1, 'Admin Uno'))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/queue/call-next')
            ->assertOk();

        Queue::assertPushed(DispatchTicketNotificationJob::class, function (DispatchTicketNotificationJob $job) use ($tickets): bool {
            return $job->ticketId === $tickets[3]['id']
                && $job->type === 'ticket_near'
                && $job->position === 3
                && $job->queue === 'avisos';
        });
        Queue::assertPushed(DispatchTicketNotificationJob::class, function (DispatchTicketNotificationJob $job) use ($tickets): bool {
            return $job->ticketId === $tickets[0]['id']
                && $job->type === 'ticket_called'
                && $job->queue === 'avisos';
        });

        $this->withToken($this->token('admin', 1, 'Admin Uno'))
            ->postJson('/api/v1/establishments/'.$establishment->id.'/queue/call-next')
            ->assertConflict()
            ->assertJsonPath('error.code', 'STAFF_ALREADY_ATTENDING');
    }

    public function test_ticket_history_and_statistics_follow_the_documented_range_definitions(): void
    {
        $establishment = $this->createEstablishment(1);
        $serviceA = $this->createService($establishment->id, ['name' => 'Corte']);
        $serviceB = $this->createService($establishment->id, ['name' => 'Barba']);
        $today = now()->toDateString();
        $createdAt = now()->subMinutes(40);
        $this->createTicket($establishment, $serviceA, 201, 1, 'completed', [
            'queue_date' => $today,
            'created_at' => $createdAt,
            'called_at' => $createdAt->copy()->addMinutes(10),
            'started_at' => $createdAt->copy()->addMinutes(20),
            'finished_at' => $createdAt->copy()->addMinutes(40),
        ]);
        $this->createTicket($establishment, $serviceB, 202, 2, 'completed', [
            'queue_date' => $today,
            'created_at' => $createdAt,
            'called_at' => $createdAt->copy()->addMinutes(10),
            'started_at' => $createdAt->copy()->addMinutes(20),
            'finished_at' => $createdAt->copy()->addMinutes(30),
        ]);
        $this->createTicket($establishment, $serviceA, 203, 3, 'cancelled', ['queue_date' => $today]);

        $this->withToken($this->token('admin', 1))
            ->getJson('/api/v1/establishments/'.$establishment->id.'/tickets?from='.$today.'&to='.$today.'&status=completed')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        $this->withToken($this->token('admin', 1))
            ->getJson('/api/v1/establishments/'.$establishment->id.'/stats?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.totals.created', 3)
            ->assertJsonPath('data.totals.completed', 2)
            ->assertJsonPath('data.totals.cancelled', 1)
            ->assertJsonPath('data.totals.waiting', 0)
            ->assertJsonPath('data.avg_wait_min', 10)
            ->assertJsonPath('data.avg_service_min', 15)
            ->assertJsonCount(1, 'data.by_day')
            ->assertJsonCount(2, 'data.by_service');

        $this->withToken($this->token('client', 201))
            ->getJson('/api/v1/tickets/me?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($this->token('client', 201))
            ->getJson('/api/v1/tickets/me/active')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_scheduled_commands_expire_local_previous_day_tickets_and_prune_old_data(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'America/Mexico_City'));
        $establishment = $this->createEstablishment(1);
        $service = $this->createService($establishment->id);
        $old = $this->createTicket($establishment, $service, 301, 1, 'waiting', [
            'queue_date' => '2026-12-01',
        ]);
        $today = $this->createTicket($establishment, $service, 302, 2, 'waiting', [
            'queue_date' => '2026-12-02',
        ]);
        TicketCounter::query()->create([
            'establishment_id' => $establishment->id,
            'queue_date' => '2026-08-31',
            'last_number' => 9,
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'avisos',
            'payload' => '{}',
            'exception' => 'test',
            'failed_at' => '2026-10-31 00:00:00',
        ]);

        Artisan::call('tickets:expire-daily');
        Artisan::call('tickets:prune-counters');

        $this->assertDatabaseHas('tickets', ['id' => $old->id, 'status' => 'expired']);
        $this->assertDatabaseHas('tickets', ['id' => $today->id, 'status' => 'waiting']);
        $this->assertDatabaseMissing('ticket_counters', [
            'establishment_id' => $establishment->id,
            'queue_date' => '2026-08-31',
        ]);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    private function requestTicket(int $clientId, int $establishmentId, int $serviceId)
    {
        return $this->withToken($this->token('client', $clientId, 'Cliente '.$clientId, 'client'.$clientId.'@example.test'))
            ->postJson('/api/v1/tickets', [
                'establishment_id' => $establishmentId,
                'service_id' => $serviceId,
            ]);
    }

    private function createEstablishment(int $ownerId, array $attributes = []): Establishment
    {
        return Establishment::query()->create(array_merge([
            'owner_user_id' => $ownerId,
            'name' => 'Establecimiento '.$ownerId,
            'address' => 'Calle Uno 123',
            'timezone' => 'America/Mexico_City',
            'accepting_tickets' => true,
            'is_active' => true,
        ], $attributes));
    }

    private function createService(int $establishmentId, array $attributes = []): Service
    {
        return Service::query()->create(array_merge([
            'establishment_id' => $establishmentId,
            'name' => 'Servicio',
            'avg_duration_min' => 20,
            'is_active' => true,
        ], $attributes));
    }

    private function createStaff(int $establishmentId, int $userId): EstablishmentStaff
    {
        return EstablishmentStaff::query()->create([
            'establishment_id' => $establishmentId,
            'user_id' => $userId,
            'employee_name' => 'Empleado '.$userId,
            'assigned_by_user_id' => 1,
            'created_at' => now(),
        ]);
    }

    private function createTicket(
        Establishment $establishment,
        Service $service,
        int $clientId,
        int $number,
        string $status,
        array $attributes = [],
    ): Ticket {
        return Ticket::query()->create(array_merge([
            'establishment_id' => $establishment->id,
            'service_id' => $service->id,
            'client_user_id' => $clientId,
            'client_name' => 'Cliente '.$clientId,
            'client_email' => 'client'.$clientId.'@example.test',
            'queue_date' => now($establishment->timezone)->toDateString(),
            'number' => $number,
            'status' => $status,
            'created_at' => now()->subMinutes(10),
        ], $attributes));
    }

    private function token(string $role, int $userId, string $name = 'Usuario', string $email = 'user@example.test'): string
    {
        $now = time();

        return JWT::encode([
            'sub' => (string) $userId,
            'role' => $role,
            'name' => $name,
            'email' => $email,
            'iss' => 'filacero-usuarios',
            'aud' => 'filacero-api',
            'iat' => $now - 5,
            'exp' => $now + 3600,
            'jti' => (string) Str::uuid(),
        ], $this->privateKey, 'RS256', 'turnos-test-kid');
    }
}
