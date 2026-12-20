<?php

namespace App\Actions\Tenants;

use App\Models\Organization;
use App\Models\Tenant;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateTenant
{
    public function handle(
        Organization $organization,
        array $data
    ): Tenant {
        $stringFields = [
            'tenant_type',
            'first_name',
            'last_name',
            'business_name',
            'contact_person',
            'email',
            'phone',
            'alternate_phone',
            'address',
            'notes',
        ];

        foreach ($stringFields as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);

                if ($data[$field] === '') {
                    $data[$field] = null;
                }
            }
        }

        if (! empty($data['email'])) {
            $data['email'] = mb_strtolower($data['email']);
        }

        $validated = Validator::make($data, [
            'tenant_type' => [
                'required',
                'string',
                Rule::in(['individual', 'business']),
            ],

            'first_name' => [
                'required_if:tenant_type,individual',
                'nullable',
                'string',
                'max:255',
            ],

            'last_name' => [
                'required_if:tenant_type,individual',
                'nullable',
                'string',
                'max:255',
            ],

            'business_name' => [
                'required_if:tenant_type,business',
                'nullable',
                'string',
                'max:255',
            ],

            'contact_person' => [
                'nullable',
                'string',
                'max:255',
            ],

            'email' => [
                'nullable',
                'email',
                'max:255',
            ],

            'phone' => [
                'required',
                'string',
                'max:30',
            ],

            'alternate_phone' => [
                'nullable',
                'string',
                'max:30',
            ],

            'address' => [
                'nullable',
                'string',
            ],

            'notes' => [
                'nullable',
                'string',
            ],
        ])->validate();

        if ($validated['tenant_type'] === 'individual') {
            $validated['business_name'] = null;
            $validated['contact_person'] = null;
        } else {
            $validated['first_name'] = null;
            $validated['last_name'] = null;
        }

        $tenant = $organization->tenants()->make($validated);

        $tenant->status = 'active';
        $tenant->save();

        return $tenant;
    }
}