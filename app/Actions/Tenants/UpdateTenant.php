<?php

namespace App\Actions\Tenants;

use App\Models\Organization;
use App\Models\Tenant;
use Illuminate\Support\Facades\Validator;

class UpdateTenant
{
    public function handle(
        Organization $organization,
        Tenant $tenant,
        array $data
    ): Tenant {
        // Always retrieve the tenant through the supplied organization.
        $tenant = $organization->tenants()
            ->whereKey($tenant->getKey())
            ->firstOrFail();

        $stringFields = [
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

        $rules = [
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
        ];

        if ($tenant->tenant_type === 'individual') {
            $rules['first_name'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['last_name'] = [
                'required',
                'string',
                'max:255',
            ];
        } else {
            $rules['business_name'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['contact_person'] = [
                'nullable',
                'string',
                'max:255',
            ];
        }

        $validated = Validator::make($data, $rules)->validate();

        if ($tenant->tenant_type === 'individual') {
            $validated['business_name'] = null;
            $validated['contact_person'] = null;
        } else {
            $validated['first_name'] = null;
            $validated['last_name'] = null;
        }

        // Only explicitly permitted profile fields are updated.
        // tenant_type and status are deliberately excluded.
        $tenant->fill($validated);
        $tenant->save();

        return $tenant->refresh();
    }
}
