<?php

namespace Tests\Feature\Workflows;

use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Models\RentalApplication;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

/**
 * Real multi-process race: N PHP processes apply for the same unit at the same instant against the real MySQL test database.
 * Uses DatabaseMigrations (committed data) instead of a wrapping transaction so the child processes can see the rows.
 */
class ConcurrencyTest extends TestCase
{
    use DatabaseMigrations, BuildsDomain;

    public function test_only_one_of_several_simultaneous_applicants_reserves_the_unit(): void
    {
        $this->seedBase();
        [, , $unit] = $this->marketplace();
        $tenants = collect(range(1, 4))->map(fn () => $this->makeUser(Role::Tenant));

        $at = microtime(true) + 3.0; // barrier: everybody fires at the same moment
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.mysql.database'), 'DB_HOST' => config('database.connections.mysql.host'),
            'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => config('database.connections.mysql.password'),
            'MAIL_MAILER' => 'array', 'SMS_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array']);
        $procs = [];
        foreach ($tenants as $t) {
            $cmd = [PHP_BINARY, base_path('tests/Support/concurrent_apply.php'), (string) $t->id, (string) $unit->id, sprintf('%.6f', $at)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $procs[] = [$p, $pipes];
        }
        $results = [];
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
            proc_close($p);
            $json = json_decode(trim($out), true);
            $this->assertNotNull($json, "child output was not JSON: $out $err");
            $results[] = $json;
        }

        $winners = collect($results)->where('ok', true);
        $this->assertCount(1, $winners, 'exactly one applicant may win: '.json_encode($results));
        $this->assertSame(1, RentalApplication::count());
        $this->assertSame(UnitStatus::Reserved, $unit->refresh()->status);
        foreach (collect($results)->where('ok', false) as $loser) $this->assertStringContainsString('no longer available', $loser['error']);
    }
}
