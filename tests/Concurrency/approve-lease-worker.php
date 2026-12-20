<?php

use App\Actions\Leases\ApproveLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$organizationId = (int) ($argv[1] ?? 0);
$leaseId = (int) ($argv[2] ?? 0);
$userId = (int) ($argv[3] ?? 0);
$gateFile = $argv[4] ?? '';

if ($organizationId < 1 || $leaseId < 1 || $userId < 1 || $gateFile === '') {
    fwrite(STDERR, "Missing worker arguments.\n");
    exit(2);
}

// Wait for the coordinator to release both workers.
$deadline = microtime(true) + 30;

while (! is_file($gateFile)) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Timed out waiting for the start gate.\n");
        exit(3);
    }

    usleep(10000);
}

try {
    $organization = Organization::findOrFail($organizationId);
    $lease = Lease::findOrFail($leaseId);
    $actor = User::findOrFail($userId);

    $approved = app(ApproveLease::class)->handle(
        $organization,
        $lease,
        $actor
    );

    echo json_encode([
        'result' => 'approved',
        'lease_id' => $approved->id,
        'status' => $approved->status,
    ], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode([
        'result' => 'rejected',
        'lease_id' => $leaseId,
        'errors' => $exception->errors(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage());
    exit(1);
}