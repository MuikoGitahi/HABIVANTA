<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPayment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecordPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Payment Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
        ]);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'role' => OrganizationMembership::ROLE_OWNER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $tenant = $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'address' => 'Nakuru, Kenya',
            'status' => 'active',
        ]);

        return compact('owner', 'organization', 'tenant');
    }

    private function validPaymentData(array $scenario): array
    {
        return [
            'tenant_id' => $scenario['tenant']->id,
            'amount' => '15000.00',
            'currency' => 'KES',
            'payment_method' => Payment::METHOD_MPESA,
            'transaction_reference' => 'QWE123456',
            'payer_name' => 'John Kamau',
            'payment_date' => '2026-12-22',
            'notes' => 'December rent payment',
        ];
    }

    private function record(
        array $scenario,
        ?array $data = null,
        ?User $actor = null
    ): Payment {
        return app(RecordPayment::class)->handle(
            $scenario['organization'],
            $data ?? $this->validPaymentData($scenario),
            $actor ?? $scenario['owner']
        );
    }

    public function test_valid_payment_can_be_recorded(): void
    {
        $scenario = $this->createScenario('payment-valid');

        $payment = $this->record($scenario);

        $this->assertSame(
            $scenario['organization']->id,
            $payment->organization_id
        );

        $this->assertSame(
            $scenario['tenant']->id,
            $payment->tenant_id
        );

        $this->assertSame('PAY-2026-000001', $payment->payment_number);
        $this->assertSame('15000.00', $payment->amount);
        $this->assertSame('KES', $payment->currency);
        $this->assertSame(Payment::METHOD_MPESA, $payment->payment_method);
        $this->assertSame('QWE123456', $payment->transaction_reference);
        $this->assertSame('John Kamau', $payment->payer_name);
        $this->assertSame(
            $scenario['owner']->id,
            $payment->recorded_by
        );

        $this->assertSame(
            '2026-12-22',
            $payment->payment_date->toDateString()
        );

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'organization_id' => $scenario['organization']->id,
            'tenant_id' => $scenario['tenant']->id,
            'payment_number' => 'PAY-2026-000001',
            'amount' => '15000.00',
            'recorded_by' => $scenario['owner']->id,
        ]);
    }

    public function test_payment_number_increments_for_each_recorded_payment(): void
    {
        $scenario = $this->createScenario('payment-sequential');

        $first = $this->record($scenario);
        $second = $this->record($scenario);

        $this->assertSame('PAY-2026-000001', $first->payment_number);
        $this->assertSame('PAY-2026-000002', $second->payment_number);
    }

    public function test_payment_number_uses_payment_date_year(): void
    {
        $scenario = $this->createScenario('payment-date-year');

        $data = $this->validPaymentData($scenario);
        $data['payment_date'] = '2027-01-15';

        $payment = $this->record($scenario, $data);

        $this->assertSame('PAY-2027-000001', $payment->payment_number);
    }

    public function test_payment_number_sequences_are_independent_per_organization(): void
    {
        $scenarioA = $this->createScenario('payment-org-a');
        $scenarioB = $this->createScenario('payment-org-b');

        $paymentA = $this->record($scenarioA);
        $paymentB = $this->record($scenarioB);

        $this->assertSame('PAY-2026-000001', $paymentA->payment_number);
        $this->assertSame('PAY-2026-000001', $paymentB->payment_number);
    }

    public function test_optional_payment_fields_can_be_omitted(): void
    {
        $scenario = $this->createScenario('payment-optional-fields');

        $data = $this->validPaymentData($scenario);
        unset(
            $data['currency'],
            $data['transaction_reference'],
            $data['payer_name'],
            $data['notes']
        );

        $payment = $this->record($scenario, $data);

        $this->assertSame('KES', $payment->currency);
        $this->assertNull($payment->transaction_reference);
        $this->assertNull($payment->payer_name);
        $this->assertNull($payment->notes);
    }

    public function test_only_active_owners_administrators_and_managers_can_record_payments(): void
    {
        $scenario = $this->createScenario('payment-authorized-roles');

        foreach ([
            OrganizationMembership::ROLE_ADMIN,
            OrganizationMembership::ROLE_MANAGER,
        ] as $index => $role) {
            $user = User::factory()->create();

            OrganizationMembership::create([
                'organization_id' => $scenario['organization']->id,
                'user_id' => $user->id,
                'role' => $role,
                'status' => OrganizationMembership::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);

            $payment = $this->record(
                $scenario,
                $this->validPaymentData($scenario),
                $user
            );

            $this->assertSame($user->id, $payment->recorded_by);
        }
    }

    public function test_ordinary_members_cannot_record_payments(): void
    {
        $scenario = $this->createScenario('payment-member-denied');

        $member = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $member->id,
            'role' => OrganizationMembership::ROLE_MEMBER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->record($scenario, null, $member);
    }

    public function test_inactive_members_cannot_record_payments(): void
    {
        $scenario = $this->createScenario('payment-inactive-member');

        $manager = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $manager->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => OrganizationMembership::STATUS_INACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->record($scenario, null, $manager);
    }

    public function test_inactive_organization_cannot_record_payments(): void
    {
        $scenario = $this->createScenario('payment-inactive-org');

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->record($scenario);
    }

    public function test_tenant_from_another_organization_cannot_receive_payment(): void
    {
        $scenarioA = $this->createScenario('payment-tenant-org-a');
        $scenarioB = $this->createScenario('payment-tenant-org-b');

        $data = $this->validPaymentData($scenarioA);
        $data['tenant_id'] = $scenarioB['tenant']->id;

        try {
            $this->record($scenarioA, $data);

            $this->fail('A tenant from another organization must not receive a payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tenant_id', $exception->errors());
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_inactive_tenant_cannot_receive_new_payment(): void
    {
        $scenario = $this->createScenario('payment-inactive-tenant');

        $scenario['tenant']->update([
            'status' => 'inactive',
        ]);

        try {
            $this->record($scenario);

            $this->fail('An inactive tenant must not receive a new payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tenant_id', $exception->errors());
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_zero_payment_amount_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-zero');

        $data = $this->validPaymentData($scenario);
        $data['amount'] = '0.00';

        try {
            $this->record($scenario, $data);

            $this->fail('A zero payment amount must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    public function test_negative_payment_amount_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-negative');

        $data = $this->validPaymentData($scenario);
        $data['amount'] = '-100.00';

        try {
            $this->record($scenario, $data);

            $this->fail('A negative payment amount must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    public function test_payment_amount_with_more_than_two_decimal_places_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-precision');

        $data = $this->validPaymentData($scenario);
        $data['amount'] = '100.123';

        try {
            $this->record($scenario, $data);

            $this->fail('An amount with more than two decimal places must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    public function test_non_numeric_payment_amount_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-nonnumeric');

        $data = $this->validPaymentData($scenario);
        $data['amount'] = 'one thousand';

        try {
            $this->record($scenario, $data);

            $this->fail('A non-numeric payment amount must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    public function test_invalid_payment_method_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-invalid-method');

        $data = $this->validPaymentData($scenario);
        $data['payment_method'] = 'cryptocurrency';

        try {
            $this->record($scenario, $data);

            $this->fail('An unsupported payment method must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_method', $exception->errors());
        }
    }

    public function test_invalid_currency_code_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-invalid-currency');

        $data = $this->validPaymentData($scenario);
        $data['currency'] = 'KE';

        try {
            $this->record($scenario, $data);

            $this->fail('An invalid currency code must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }
    }

    public function test_missing_payment_date_is_rejected(): void
    {
        $scenario = $this->createScenario('payment-missing-date');

        $data = $this->validPaymentData($scenario);
        unset($data['payment_date']);

        try {
            $this->record($scenario, $data);

            $this->fail('A payment without a date must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_date', $exception->errors());
        }
    }

    public function test_caller_cannot_override_system_controlled_payment_fields(): void
    {
        $scenario = $this->createScenario('payment-forged-fields');

        $otherUser = User::factory()->create();

        $data = $this->validPaymentData($scenario);
        $data['organization_id'] = 999999;
        $data['payment_number'] = 'FORGED-001';
        $data['recorded_by'] = $otherUser->id;

        $payment = $this->record($scenario, $data);

        $this->assertSame(
            $scenario['organization']->id,
            $payment->organization_id
        );

        $this->assertSame('PAY-2026-000001', $payment->payment_number);

        $this->assertSame(
            $scenario['owner']->id,
            $payment->recorded_by
        );
    }

    public function test_payment_strings_are_normalized(): void
    {
        $scenario = $this->createScenario('payment-normalization');

        $data = $this->validPaymentData($scenario);
        $data['currency'] = ' kes ';
        $data['payment_method'] = ' MPESA ';
        $data['transaction_reference'] = ' QWE123456 ';
        $data['payer_name'] = ' John Kamau ';

        $payment = $this->record($scenario, $data);

        $this->assertSame('KES', $payment->currency);
        $this->assertSame(Payment::METHOD_MPESA, $payment->payment_method);
        $this->assertSame('QWE123456', $payment->transaction_reference);
        $this->assertSame('John Kamau', $payment->payer_name);
    }

    public function test_array_currency_is_rejected_by_validation(): void
    {
        $scenario = $this->createScenario('payment-array-currency');

        $data = $this->validPaymentData($scenario);
        $data['currency'] = ['KES'];

        try {
            $this->record($scenario, $data);

            $this->fail('An array currency must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_array_payment_method_is_rejected_by_validation(): void
    {
        $scenario = $this->createScenario('payment-array-method');

        $data = $this->validPaymentData($scenario);
        $data['payment_method'] = ['mpesa'];

        try {
            $this->record($scenario, $data);

            $this->fail('An array payment method must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_method', $exception->errors());
        }

        $this->assertDatabaseCount('payments', 0);
    }
}
