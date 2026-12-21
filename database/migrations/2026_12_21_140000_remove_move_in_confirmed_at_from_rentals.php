<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('rentals', 'move_in_confirmed_at')) {
            Schema::table('rentals', function (Blueprint $table) {
                $table->dropColumn('move_in_confirmed_at');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('rentals', 'move_in_confirmed_at')) {
            Schema::table('rentals', function (Blueprint $table) {
                $table->timestamp('move_in_confirmed_at')->nullable();
            });
        }
    }
};
