<?php
// Child process used by ConcurrencyTest: applies for a unit at an agreed instant so several processes race for the same row.
// usage: php concurrent_apply.php <tenantId> <unitId> <startMicrotime>
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$self, $tenantId, $unitId, $at] = $argv;
while (microtime(true) < (float) $at) usleep(200);
try {
    $tenant = App\Models\User::findOrFail($tenantId);
    $app = app(App\Services\RentalApplicationService::class)->submit($tenant, (int) $unitId, [
        'desired_start_date' => now()->addWeeks(2)->toDateString(), 'duration_months' => 12, 'instalment_count' => 2, 'occupants_count' => 1,
    ]);
    echo json_encode(['ok' => true, 'application' => $app->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => class_basename($e).': '.$e->getMessage()]);
}
