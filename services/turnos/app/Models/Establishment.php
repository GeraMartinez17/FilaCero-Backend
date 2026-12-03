<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Establishment extends Model
{
    protected $fillable = [
        'owner_user_id',
        'name',
        'description',
        'address',
        'phone',
        'timezone',
        'accepting_tickets',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'accepting_tickets' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function staff(): HasMany
    {
        return $this->hasMany(EstablishmentStaff::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function ticketCounters(): HasMany
    {
        return $this->hasMany(TicketCounter::class);
    }
}
