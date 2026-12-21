<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve old building links for recovery/audit, then make Property the only active Unit parent. */
    public function up(): void
    {
        // The old uniqueness key included building_id. Check the new Property-level
        // key before any schema or data changes so a conflict cannot leave a partial flatten.
        $hasDuplicateGroups = DB::table('units')
            ->select('property_id', 'unit_number')
            ->groupBy('property_id', 'unit_number')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateGroups) {
            throw new \RuntimeException('Cannot flatten units: Property/unit-number duplicates must be resolved first. No data was changed.');
        }

        Schema::table('units', function (Blueprint $table): void {
            $table->foreignId('legacy_building_id')->nullable()->after('property_id')->constrained('buildings')->nullOnDelete();
        });

        DB::table('units')->whereNotNull('building_id')->update(['legacy_building_id' => DB::raw('building_id')]);
        DB::table('units')->update(['building_id' => null]);

        Schema::table('units', function (Blueprint $table): void {
            $table->unique(['property_id', 'unit_number'], 'units_property_unit_number_unique');
        });
    }

    public function down(): void
    {
        DB::table('units')->whereNotNull('legacy_building_id')->update(['building_id' => DB::raw('legacy_building_id')]);

        Schema::table('units', function (Blueprint $table): void {
            $table->dropUnique('units_property_unit_number_unique');
            $table->dropConstrainedForeignId('legacy_building_id');
        });
    }
};
