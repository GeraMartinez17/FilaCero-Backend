<?php

namespace App\Support;

use App\Exceptions\ApiException;
use App\Models\Establishment;
use Illuminate\Database\Eloquent\Builder;

class EstablishmentAccess
{
    public function visible(int $id, object $claims, bool $clientMustBeAccepting = false): Establishment
    {
        $query = Establishment::query()->whereKey($id);

        if ($claims->role === 'admin') {
            $query->where('owner_user_id', $claims->sub);
        } elseif ($claims->role === 'employee') {
            $query->whereHas('staff', fn (Builder $staff) => $staff->where('user_id', $claims->sub));
        } elseif ($claims->role === 'client') {
            $query->where('is_active', true);

            if ($clientMustBeAccepting) {
                $query->where('accepting_tickets', true);
            }
        } else {
            throw new ApiException(403, 'FORBIDDEN', 'No tienes permiso para realizar esta acción.');
        }

        return $query->first() ?? throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
    }

    public function owned(int $id, object $claims): Establishment
    {
        return Establishment::query()
            ->whereKey($id)
            ->where('owner_user_id', $claims->sub)
            ->first() ?? throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
    }

    public function staffOrOwner(int $id, object $claims): Establishment
    {
        $query = Establishment::query()->whereKey($id);

        if ($claims->role === 'admin') {
            $query->where('owner_user_id', $claims->sub);
        } else {
            $query->whereHas('staff', fn (Builder $staff) => $staff->where('user_id', $claims->sub));
        }

        return $query->first() ?? throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
    }

    public function listFor(object $claims, bool $onlyAcceptingForClient = true): Builder
    {
        $query = Establishment::query();

        if ($claims->role === 'admin') {
            return $query->where('owner_user_id', $claims->sub);
        }

        if ($claims->role === 'employee') {
            return $query->whereHas('staff', fn (Builder $staff) => $staff->where('user_id', $claims->sub));
        }

        $query->where('is_active', true);

        if ($onlyAcceptingForClient) {
            $query->where('accepting_tickets', true);
        }

        return $query;
    }
}
