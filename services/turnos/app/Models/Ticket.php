<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ticket extends Model
{
    protected $fillable = [
        'establishment_id',
        'service_id',
        'client_user_id',
        'client_name',
        'client_email',
        'queue_date',
        'number',
        'status',
        'cancel_reason',
        'attended_by_user_id',
        'attended_by_name',
        'created_at',
        'called_at',
        'started_at',
        'finished_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date:Y-m-d',
            'number' => 'integer',
            'client_user_id' => 'integer',
            'attended_by_user_id' => 'integer',
            'created_at' => 'datetime',
            'called_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function establishment(): BelongsTo
    {
        return $this->belongsTo(Establishment::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
