<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A tenant proposes a property (and one unit) on behalf of a landlord; the landlord decides.
        Schema::create('property_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('users');
            $t->foreignId('landlord_id')->constrained('users');
            $t->foreignId('property_id')->nullable()->constrained()->nullOnDelete(); // set once approved
            $t->string('name', 160);
            $t->string('type', 30);
            $t->text('description')->nullable();
            $t->string('address_line', 255);
            $t->string('area', 120)->nullable();
            $t->string('city', 80);
            $t->string('emirate', 80)->nullable();
            $t->string('postal_code', 20)->nullable();
            $t->string('title_deed_number', 80);
            $t->string('relationship', 40);                 // e.g. managing for the owner / tenant of the unit / other
            $t->string('unit_number', 30);
            $t->unsignedTinyInteger('bedrooms')->default(0);
            $t->unsignedTinyInteger('bathrooms')->default(1);
            $t->decimal('area_sqm', 9, 2)->nullable();
            $t->string('furnishing', 20)->default('unfurnished');
            $t->decimal('annual_rent', 12, 2);
            $t->decimal('security_deposit', 12, 2)->default(0);
            $t->text('message')->nullable();
            $t->string('status', 20)->default('submitted')->index(); // submitted | approved | rejected | info_requested
            $t->text('decision_notes')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void { Schema::dropIfExists('property_submissions'); }
};
