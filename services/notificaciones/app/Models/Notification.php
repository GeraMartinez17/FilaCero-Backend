<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    protected $fillable = [
        'ticket_id',
        'user_id',
        'type',
        'recipient_email',
        'recipient_name',
        'subject',
        'payload',
        'status',
        'attempts',
        'last_attempt_at',
        'provider_message_id',
        'error_code',
        'error_message',
        'expires_at',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'expires_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
