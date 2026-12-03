<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Jobs\SendNotificationEmailJob;
use App\Models\Notification;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InternalNotificationController extends Controller
{
    private const TYPES = ['ticket_created', 'ticket_near', 'ticket_called'];

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ticket_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'type' => ['required', 'string', Rule::in(self::TYPES)],
            'recipient_email' => ['required', 'email:rfc', 'max:190'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'data' => ['required', 'array'],
            'data.establishment_name' => ['required', 'string', 'max:120'],
            'data.code' => ['required', 'string', 'max:30'],
            'data.position' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'expires_at' => ['required', 'date'],
        ]);

        $existing = $this->findExisting($validated);

        if ($existing !== null) {
            return $this->response($existing, 200);
        }

        try {
            $notification = DB::transaction(function () use ($validated): Notification {
                $notification = Notification::query()->create([
                    'ticket_id' => $validated['ticket_id'],
                    'user_id' => $validated['user_id'],
                    'type' => $validated['type'],
                    'recipient_email' => $validated['recipient_email'],
                    'recipient_name' => $validated['recipient_name'],
                    'subject' => $this->subjectFor($validated['type']),
                    'payload' => $validated['data'],
                    'status' => 'pending',
                    'expires_at' => Carbon::parse($validated['expires_at'])->utc()->format('Y-m-d H:i:s'),
                ]);

                SendNotificationEmailJob::dispatch((int) $notification->id)->afterCommit();

                return $notification;
            });
        } catch (QueryException $exception) {
            $notification = $this->findExisting($validated);

            if ($notification === null) {
                throw $exception;
            }

            return $this->response($notification, 200);
        }

        return $this->response($notification, 202);
    }

    private function findExisting(array $validated): ?Notification
    {
        return Notification::query()
            ->where('ticket_id', $validated['ticket_id'])
            ->where('type', $validated['type'])
            ->first();
    }

    private function response(Notification $notification, int $status): JsonResponse
    {
        return response()->json([
            'data' => [
                'id' => (int) $notification->id,
                'status' => $notification->status,
            ],
        ], $status);
    }

    private function subjectFor(string $type): string
    {
        return match ($type) {
            'ticket_created' => 'Confirmación de tu turno',
            'ticket_near' => 'Tu turno está cerca',
            'ticket_called' => 'Es tu turno',
            default => throw new ApiException(422, 'VALIDATION_ERROR', 'El tipo de aviso no es válido.'),
        };
    }
}
