<?php

namespace App\Mail\Transports;

use App\Exceptions\ResendDeliveryException;
use App\Exceptions\ResendRejectedException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\LogicException;

class ResendTransport extends AbstractTransport
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $endpoint,
        private readonly int $timeout = 15,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();

        if (! $email instanceof Email) {
            throw new LogicException('Resend requires an HTML or text email message.');
        }

        $from = $email->getFrom()[0] ?? null;

        if (! $from instanceof Address || $email->getTo() === []) {
            throw new LogicException('Resend requires at least one sender and recipient.');
        }

        $payload = [
            'from' => $from->toString(),
            'to' => array_map(static fn (Address $address): string => $address->toString(), $email->getTo()),
            'subject' => $email->getSubject(),
        ];

        if (is_string($html = $email->getHtmlBody())) {
            $payload['html'] = $html;
        }

        if (is_string($text = $email->getTextBody())) {
            $payload['text'] = $text;
        }

        $headers = [];
        $idempotencyHeader = $email->getHeaders()->get('X-Resend-Idempotency-Key');

        if ($idempotencyHeader !== null) {
            $headers['Idempotency-Key'] = (string) $idempotencyHeader->getBody();
        }

        $response = Http::acceptJson()
            ->asJson()
            ->withToken($this->apiKey)
            ->withHeaders($headers)
            ->connectTimeout(3)
            ->timeout($this->timeout)
            ->post(rtrim($this->endpoint, '/').'/emails', $payload);

        if (! $response->successful()) {
            $status = $response->status();
            $providerCode = (string) ($response->json('name') ?? $response->json('code') ?? 'RESEND_HTTP_'.$status);

            if ($status >= 400 && $status < 500 && $status !== 429) {
                throw new ResendRejectedException(substr($providerCode, 0, 50), $status);
            }

            throw new ResendDeliveryException(substr($providerCode, 0, 50), $status);
        }

        $providerMessageId = $response->json('id');

        if (is_string($providerMessageId) && $providerMessageId !== '') {
            $message->setMessageId($providerMessageId);
        }
    }

    public function __toString(): string
    {
        return 'resend';
    }
}
