<?php

namespace App\Actions\Properties;

use App\Models\Organization;
use App\Models\Property;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateProperty
{
    public function handle(
        Organization $organization,
        array $data
    ): Property {
        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'property_type' => [
                'required',
                'string',
                Rule::in(['residential', 'commercial', 'mixed_use']),
            ],
            'description' => ['nullable', 'string'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'town' => ['nullable', 'string', 'max:255'],
            'county' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
        ])->validate();

        $validated['status'] = 'active';
        $validated['country'] = $validated['country'] ?? 'Kenya';

        return $organization->properties()->create($validated);
    }
}
