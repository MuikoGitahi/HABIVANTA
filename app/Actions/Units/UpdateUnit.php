<?php

namespace App\Actions\Units;

use App\Models\Organization;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateUnit
{
    public function handle(
        Organization $organization,
        Unit $unit,
        array $data
    ): Unit {
        abort_unless(
            $organization->status === 'active',
            404
        );

        $user = auth()->user();

        abort_unless($user, 401);

        $membership = $organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        abort_unless(
            $membership && $membership->hasRole([
                'owner',
                'admin',
                'manager',
            ]),
            403,
            'You are not authorized to edit units in this organization.'
        );

        return DB::transaction(function () use (
            $organization,
            $unit,
            $data
        ) {
            $lockedUnit = Unit::query()
                ->whereKey($unit->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $lockedUnit->property()
                    ->where('organization_id', $organization->id)
                    ->exists(),
                404
            );

            $allowedStatuses = $lockedUnit->status === 'occupied'
                ? ['occupied']
                : ['available', 'maintenance', 'inactive'];

            $validated = Validator::make($data, [
                'unit_number' => [
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('units', 'unit_number')
                        ->where('property_id', $lockedUnit->property_id)
                        ->ignore($lockedUnit->id),
                ],

                'unit_type' => [
                    'required',
                    'string',
                    Rule::in([
                        'studio',
                        'bedsitter',
                        'one_bedroom',
                        'two_bedroom',
                        'three_bedroom',
                        'four_plus_bedroom',
                        'house',
                        'office',
                        'shop',
                        'warehouse',
                        'other',
                    ]),
                ],

                'floor' => ['nullable', 'string', 'max:100'],
                'bedrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
                'bathrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
                'area_sqm' => [
                    'nullable',
                    'numeric',
                    'gt:0',
                    'max:99999999.99',
                ],
                'market_rent' => [
                    'nullable',
                    'numeric',
                    'min:0',
                    'max:9999999999.99',
                ],
                'deposit_required' => [
                    'nullable',
                    'numeric',
                    'min:0',
                    'max:9999999999.99',
                ],
                'status' => [
                    'required',
                    'string',
                    Rule::in($allowedStatuses),
                ],
                'description' => ['nullable', 'string'],
            ])->validate();

            if (in_array($validated['status'], ['maintenance', 'inactive'], true)) {
                $today = now()->toDateString();

                $hasReservation = $lockedUnit->leases()
                    ->whereIn('status', [
                        'approved',
                        'active',
                        'expired',
                        'terminated',
                    ])
                    ->where(function ($query) use ($today) {
                        $query
                            ->whereRaw(
                                'COALESCE(actual_end_date, end_date) >= ?',
                                [$today]
                            )
                            ->orWhere(function ($query) {
                                $query
                                    ->whereNull('actual_end_date')
                                    ->whereNull('end_date');
                            });
                    })
                    ->exists();

                if ($hasReservation) {
                    throw ValidationException::withMessages([
                        'status' => 'This unit cannot be marked as maintenance or inactive because it has a current or future lease reservation.',
                    ]);
                }
            }

            $lockedUnit->update($validated);

            return $lockedUnit->refresh();
        }, 5);
    }
}