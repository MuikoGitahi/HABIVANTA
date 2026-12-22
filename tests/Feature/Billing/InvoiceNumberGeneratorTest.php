<?php

namespace Tests\Feature\Billing;

use App\Models\Organization;
use App\Models\User;
use App\Services\Billing\InvoiceNumberGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class InvoiceNumberGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(): Organization
    {
        $user = User::factory()->create();

        return Organization::create([
            'name' => fake()->company(),
            'slug' => fake()->unique()->slug(),
            'created_by' => $user->id,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function it_generates_sequential_invoice_numbers_for_an_organization(): void
    {
        $organization = $this->createOrganization();
        $generator = app(InvoiceNumberGenerator::class);

        $first = $generator->generate($organization, '2026-12-22');
        $second = $generator->generate($organization, '2026-12-22');
        $third = $generator->generate($organization, '2026-12-22');

        $this->assertSame('INV-2026-000001', $first);
        $this->assertSame('INV-2026-000002', $second);
        $this->assertSame('INV-2026-000003', $third);
    }

    #[Test]
    public function each_organization_has_an_independent_invoice_sequence(): void
    {
        $firstOrganization = $this->createOrganization();
        $secondOrganization = $this->createOrganization();

        $generator = app(InvoiceNumberGenerator::class);

        $firstNumber = $generator->generate($firstOrganization, '2026-12-22');
        $secondNumber = $generator->generate($secondOrganization, '2026-12-22');
        $nextFirstNumber = $generator->generate($firstOrganization, '2026-12-22');

        $this->assertSame('INV-2026-000001', $firstNumber);
        $this->assertSame('INV-2026-000001', $secondNumber);
        $this->assertSame('INV-2026-000002', $nextFirstNumber);
    }

    #[Test]
    public function it_resets_numbering_for_a_new_calendar_year(): void
    {
        $organization = $this->createOrganization();
        $generator = app(InvoiceNumberGenerator::class);

        $first2026 = $generator->generate($organization, '2026-12-31');
        $first2027 = $generator->generate($organization, '2027-01-01');
        $second2027 = $generator->generate($organization, '2027-06-15');

        $this->assertSame('INV-2026-000001', $first2026);
        $this->assertSame('INV-2027-000001', $first2027);
        $this->assertSame('INV-2027-000002', $second2027);
    }

    #[Test]
    public function it_uses_the_year_from_the_supplied_invoice_date(): void
    {
        $organization = $this->createOrganization();
        $generator = app(InvoiceNumberGenerator::class);

        $number = $generator->generate($organization, '2030-05-14');

        $this->assertSame('INV-2030-000001', $number);
    }

    #[Test]
    public function sequence_increment_is_rolled_back_when_the_outer_transaction_fails(): void
    {
        $organization = $this->createOrganization();
        $generator = app(InvoiceNumberGenerator::class);

        $generator->generate($organization, '2026-12-22');

        try {
            DB::transaction(function () use ($generator, $organization): void {
                $generator->generate($organization, '2026-12-22');

                throw new RuntimeException('Simulated invoice creation failure.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated invoice creation failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('invoice_sequences', [
            'organization_id' => $organization->id,
            'year' => 2026,
            'last_number' => 1,
        ]);

        $nextNumber = $generator->generate($organization, '2026-12-22');

        $this->assertSame('INV-2026-000002', $nextNumber);
    }

    #[Test]
    public function it_rejects_numbers_beyond_the_six_digit_limit(): void
    {
        $organization = $this->createOrganization();

        DB::table('invoice_sequences')->insert([
            'organization_id' => $organization->id,
            'year' => 2026,
            'last_number' => 999999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'The invoice numbering limit for 2026 has been reached.'
        );

        app(InvoiceNumberGenerator::class)->generate(
            $organization,
            '2026-12-22'
        );
    }
}