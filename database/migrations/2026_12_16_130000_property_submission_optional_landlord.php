<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_submissions', function (Blueprint $t) {
            $t->string('landlord_name', 160)->nullable()->after('landlord_id');   // free-text owner name when not a registered landlord
            $t->string('landlord_contact', 190)->nullable()->after('landlord_name');
        });
        Schema::table('property_submissions', fn (Blueprint $t) => $t->dropForeign(['landlord_id']));
        Schema::table('property_submissions', function (Blueprint $t) {
            $t->unsignedBigInteger('landlord_id')->nullable()->change();
            $t->foreign('landlord_id')->references('id')->on('users');
        });
    }

    public function down(): void {}
};
