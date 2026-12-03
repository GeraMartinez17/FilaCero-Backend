<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $page = Notification::query()
            ->where('user_id', (int) $request->user()->sub)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20);
        $data = $page->getCollection()->map(fn (Notification $notification): array => [
            'id' => (int) $notification->id,
            'ticket_id' => (int) $notification->ticket_id,
            'type' => $notification->type,
            'status' => $notification->status,
            'title' => $notification->subject,
            'establishment_name' => $notification->payload['establishment_name'],
            'code' => $notification->payload['code'],
            'created_at' => Carbon::parse($notification->created_at)->toIso8601String(),
        ]);

        return response()->json([
            'data' => $data->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }
}
