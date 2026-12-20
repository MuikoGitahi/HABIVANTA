<?php

use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "This test must run against PostgreSQL.\n");
    exit(1);
}

$owner = User::factory()->create();

$organization = Organization::create([
    'name' => 'Concurrency Test ' . Str::random(8),
    'slug' => 'concurrency-' . Str::lower(Str::random(12)),
    'created_by' => $owner->id,
    'status' => 'active',
]);

OrganizationMembership::create([
    'organization_id' => $organization->id,
    'user_id' => $owner->id,
    'role' => 'owner',
    'status' => 'active',
    'joined_at' => now(),
]);

$property = $organization->properties()->create([
    'name' => 'Concurrency Test Property',
    'property_type' => 'residential',
    'country' => 'Kenya',
    'status' => 'active',
]);

$unit = $property->units()->create([
    'unit_number' => 'RACE-01',
    'unit_type' => 'one_bedroom',
    'market_rent' => 15000,
    'deposit_required' => 15000,
    'status' => 'available',
]);

$tenants = [];

for ($i = 1; $i <= 2; $i++) {
    $tenants[] = $organization->tenants()->create([
        'tenant_type' => 'individual',
        'first_name' => 'Race',
        'last_name' => 'Tenant ' . $i,
        'phone' => '+25470000000' . $i,
        'status' => 'active',
    ]);
}

$leases = [];

foreach ($tenants as $tenant) {
    $lease = app(CreateLease::class)->handle($organization, [
        'tenant_id' => $tenant->id,
        'unit_id' => $unit->id,
        'lease_type' => Lease::TYPE_RESIDENTIAL,
        'lease_term' => Lease::TERM_FIXED,
        'start_date' => '2028-01-01',
        'end_date' => '2028-12-31',
        'rent_amount' => 15000,
        'currency' => 'KES',
        'billing_frequency' => Lease::BILLING_MONTHLY,
        'rent_due_day' => 1,
        'deposit_required' => 15000,
    ]);

    $leases[] = app(SubmitLeaseForApproval::class)->handle(
        $organization,
        $lease,
        $owner
    );
}

$worker = __DIR__ . DIRECTORY_SEPARATOR . 'approve-lease-worker.php';
$gateFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR
    . 'habivanta-lease-race-' . Str::random(16) . '.gate';

$processes = [];

try {
    foreach ($leases as $lease) {
        $command = implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($worker),
            escapeshellarg((string) $organization->id),
            escapeshellarg((string) $lease->id),
            escapeshellarg((string) $owner->id),
            escapeshellarg($gateFile),
        ]);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start approval worker.');
        }

        fclose($pipes[0]);

        $processes[] = [
            'process' => $process,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
        ];
    }

    // Release both workers after both processes have started.
    touch($gateFile);

    $results = [];

    foreach ($processes as $entry) {
        $stdout = stream_get_contents($entry['stdout']);
        $stderr = stream_get_contents($entry['stderr']);

        fclose($entry['stdout']);
        fclose($entry['stderr']);

        $exitCode = proc_close($entry['process']);

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Approval worker failed with exit code {$exitCode}: {$stderr}"
            );
        }

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $results[] = $decoded;
    }

    $approvedCount = $organization->leases()
        ->whereIn('id', array_map(
            fn (Lease $lease) => $lease->id,
            $leases
        ))
        ->where('status', Lease::STATUS_APPROVED)
        ->count();

    $rejectedCount = count(array_filter(
        $results,
        fn (array $result) => $result['result'] === 'rejected'
    ));

    echo json_encode([
        'database' => config('database.default'),
        'organization_id' => $organization->id,
        'unit_id' => $unit->id,
        'lease_ids' => array_map(
            fn (Lease $lease) => $lease->id,
            $leases
        ),
        'worker_results' => $results,
        'approved_lease_count' => $approvedCount,
        'rejected_worker_count' => $rejectedCount,
        'concurrency_test_passed' =>
            $approvedCount === 1 &&
            $rejectedCount === 1,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

    echo PHP_EOL;

    if ($approvedCount !== 1 || $rejectedCount !== 1) {
        exit(1);
    }
} finally {
    if (is_file($gateFile)) {
        unlink($gateFile);
    }

    foreach ($processes as $entry) {
        if (is_resource($entry['process'])) {
            proc_terminate($entry['process']);
            proc_close($entry['process']);
        }
    }
}