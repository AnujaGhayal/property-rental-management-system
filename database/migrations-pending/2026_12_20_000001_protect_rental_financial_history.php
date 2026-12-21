<?php

/*
 * PENDING REVIEW: NOT YET APPLIED.
 *
 * Kept outside database/migrations so `php artisan migrate` and the test suite (RefreshDatabase) do not pick it up.
 * To apply after review: move this file into database/migrations/, back up the database, then run `php artisan migrate`.
 *
 * What it does (DATABASE_DESIGN.md: "restrict for financial/legal history"):
 *   1. occupants.rental_id, instalments.rental_id and payments.instalment_id: ON DELETE CASCADE becomes ON DELETE RESTRICT.
 *      Hard-deleting a rental or an instalment that still has history now fails instead of silently erasing it.
 *      Normal use is unaffected: Rental and Occupant are soft-deleted, and no code hard-deletes rentals or instalments.
 *   2. Adds UNIQUE (rental_id, sequence) on instalments, so one rental cannot have two instalments with the same number.
 *
 * Data safety: no rows are changed or removed. If duplicate (rental_id, sequence) pairs already exist, the migration
 * stops before changing anything and lists them, so they can be resolved by hand first.
 *
 * Re-runnable: MySQL commits each schema change on its own, so a failure part-way leaves earlier steps applied.
 * Every step checks the current schema first and skips work already done, so running up() or down() again finishes the job.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE = 'instalments_rental_id_sequence_unique';

    public function up(): void
    {
        if (! Schema::hasIndex('instalments', self::UNIQUE)) {
            $dupes = DB::table('instalments')->select('rental_id', 'sequence', DB::raw('COUNT(*) as n'))
                ->groupBy('rental_id', 'sequence')->having('n', '>', 1)->limit(20)->get();
            if ($dupes->isNotEmpty()) {
                throw new RuntimeException('Duplicate instalment sequences found; resolve before applying (rental_id:sequence): '
                    .$dupes->map(fn ($d) => "{$d->rental_id}:{$d->sequence}")->implode(', '));
            }
            Schema::table('instalments', fn (Blueprint $t) => $t->unique(['rental_id', 'sequence'], self::UNIQUE));
        }

        $this->setDeleteRule('occupants', 'rental_id', 'rentals', 'restrict');
        $this->setDeleteRule('instalments', 'rental_id', 'rentals', 'restrict');
        $this->setDeleteRule('payments', 'instalment_id', 'instalments', 'restrict');
    }

    public function down(): void
    {
        $this->setDeleteRule('payments', 'instalment_id', 'instalments', 'cascade');
        // Drop the unique key before the FK is re-added, so the new FK can only attach to (rental_id, status).
        $this->setDeleteRule('instalments', 'rental_id', 'rentals', 'cascade', function () {
            if (Schema::hasIndex('instalments', self::UNIQUE)) Schema::table('instalments', fn (Blueprint $t) => $t->dropUnique(self::UNIQUE));
        });
        if (Schema::hasIndex('instalments', self::UNIQUE)) {   // FK was already cascade, so the step above skipped its callback
            Schema::table('instalments', fn (Blueprint $t) => $t->dropUnique(self::UNIQUE));
        }
        $this->setDeleteRule('occupants', 'rental_id', 'rentals', 'cascade');
    }

    /**
     * Make {$table}_{$column}_foreign reference $on.id with the given ON DELETE rule ('restrict' or 'cascade').
     * Skips if it already has that rule; re-creates it if missing (e.g. dropped by an earlier, interrupted run).
     * $betweenDropAndAdd runs after the old FK is dropped and before the new one is added.
     */
    private function setDeleteRule(string $table, string $column, string $on, string $rule, ?callable $betweenDropAndAdd = null): void
    {
        $name = "{$table}_{$column}_foreign";
        $fk = collect(Schema::getForeignKeys($table))->firstWhere('name', $name);
        if ($fk && $fk['on_delete'] === $rule) return;

        if ($fk) Schema::table($table, fn (Blueprint $t) => $t->dropForeign($name));
        if ($betweenDropAndAdd) $betweenDropAndAdd();
        Schema::table($table, function (Blueprint $t) use ($column, $on, $name, $rule) {
            $fk = $t->foreign($column, $name)->references('id')->on($on);
            $rule === 'restrict' ? $fk->restrictOnDelete() : $fk->cascadeOnDelete();
        });
    }
};
