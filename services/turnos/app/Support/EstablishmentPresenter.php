<?php

namespace App\Support;

use App\Models\Establishment;

class EstablishmentPresenter
{
    public function present(Establishment $establishment, bool $withServices = false, bool $activeServicesOnly = true): array
    {
        $data = [
            'id' => (int) $establishment->id,
            'name' => $establishment->name,
            'description' => $establishment->description,
            'address' => $establishment->address,
            'phone' => $establishment->phone,
            'timezone' => $establishment->timezone,
            'accepting_tickets' => (bool) $establishment->accepting_tickets,
            'is_active' => (bool) $establishment->is_active,
        ];

        if ($withServices) {
            $services = $establishment->services();

            if ($activeServicesOnly) {
                $services->where('is_active', true);
            }

            $data['services'] = $services->orderBy('name')->get()
                ->map(fn ($service): array => [
                    'id' => (int) $service->id,
                    'name' => $service->name,
                    'avg_duration_min' => (int) $service->avg_duration_min,
                ])->all();
        }

        return $data;
    }
}
