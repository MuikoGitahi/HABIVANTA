<?php

namespace App\Actions\Units;

use App\Models\Property;
use App\Models\Unit;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateUnit
{
    public function handle(
        Property $property,
        array $data
    ): Unit {
        $validated = Validator::make($data, [
            'unit_number' => [
                'required',
                'string',
                'max:100',
                Rule::unique('units', 'unit_number')
                    ->where('property_id', $property->id),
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

            'bedrooms' => [
                'nullable',
                'integer',
                'min:0',
                'max:255',
            ],

            'bathrooms' => [
                'nullable',
                'integer',
                'min:0',
                'max:255',
            ],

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
                'nullable',
                'string',
                Rule::in([
                    'available',
                    'occupied',
                    'maintenance',
                    'inactive',
                ]),
            ],

            'description' => ['nullable', 'string'],
        ])->validate();

        $validated['status'] = $validated['status'] ?? 'available';

        return $property->units()->create($validated);
    }
}
