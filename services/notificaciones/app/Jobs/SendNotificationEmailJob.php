<?php

namespace App\Jobs;

use App\Exceptions\ResendRejectedException;
use App\Mail\NotificationMail;
use App\Models\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendNotificationEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 120, 600, 1800];

    public int $timeout = 20;

    public function __construct(public readonly int $notificationId)
    {
        $this->onQueue('correos');
    }

    public function handle(): void
    {
        $notification = Notification::query()->findOrFail($this->notificationId);

        if ($notification->status === 'sent' || $notification->status !== 'pending') {
            return;
        }

        if (now()->greaterThan($notification->expires_at)) {
            $notification->update(['status' => 'expired']);

            return;
        }

        $notification->update([
            'attempts' => $notification->attempts + 1,
            'last_attempt_at' => now(),
            'error_code' => null,
            'error_message' => null,
        ]);

        try {
            $sentMessage = Mail::mailer()->send(new NotificationMail($notification));
        } catch (ResendRejectedException $exception) {
            $notification->update([
                'status' => 'failed',
                'error_code' => $exception->providerCode,
                'error_message' => $exception->getMessage(),
            ]);
            $this->fail($exception);

            return;
        }

        $notification->update([
            'status' => 'sent',
            'sent_at' => now(),
            'provider_message_id' => config('mail.default') === 'resend'
                ? $sentMessage?->getMessageId()
                : null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Notification::query()
            ->whereKey($this->notificationId)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'error_code' => $exception instanceof ResendRejectedException
                    ? $exception->providerCode
                    : 'DELIVERY_FAILED',
                'error_message' => 'No se pudo enviar el aviso después de varios intentos.',
            ]);
    }
}
