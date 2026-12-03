<?php

namespace App\Mail;

use App\Models\Notification;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

class NotificationMail extends Mailable
{
    public function __construct(private readonly Notification $notification) {}

    public function build(): self
    {
        $payload = $this->notification->payload;
        $code = (string) $payload['code'];
        $establishment = (string) $payload['establishment_name'];
        $position = $payload['position'] ?? null;

        $bodyText = match ($this->notification->type) {
            'ticket_created' => "Tu turno {$code} en {$establishment} está confirmado.",
            'ticket_near' => "Tu turno {$code} en {$establishment} está cerca."
                .($position === null ? '' : " Tu posición es {$position}."),
            'ticket_called' => "Es tu turno {$code} en {$establishment}. Acércate para recibir atención.",
        };

        return $this->from(config('mail.from.address'), config('mail.from.name'))
            ->to($this->notification->recipient_email, $this->notification->recipient_name)
            ->subject($this->notification->subject)
            ->view('emails.notification', ['bodyText' => $bodyText])
            ->text('emails.notification-text', ['bodyText' => $bodyText])
            ->withSymfonyMessage(function (Email $message): void {
                $message->getHeaders()->addTextHeader(
                    'X-Resend-Idempotency-Key',
                    'filacero-notification-'.$this->notification->id
                );
            });
    }
}
