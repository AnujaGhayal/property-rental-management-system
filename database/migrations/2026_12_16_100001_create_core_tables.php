<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('identifier');                 // email address or normalised phone
            $t->string('channel', 10);                // email | sms
            $t->string('purpose', 20);                // register | login | approval
            $t->string('code_hash');                  // bcrypt hash — never the plain OTP
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedTinyInteger('max_attempts')->default(5);
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->timestamp('last_sent_at')->nullable();
            $t->unsignedTinyInteger('send_count')->default(1);
            $t->unsignedBigInteger('approval_id')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamps();
            $t->index(['identifier', 'purpose']);
        });

        Schema::create('user_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->date('date_of_birth')->nullable();
            $t->string('gender', 20)->nullable();
            $t->string('nationality', 80)->nullable();
            $t->string('id_type', 30)->nullable();      // emirates_id | passport | visa
            $t->string('id_number', 60)->nullable();
            $t->date('id_expiry_date')->nullable();
            $t->string('address_line', 255)->nullable();
            $t->string('city', 80)->nullable();
            $t->string('country', 80)->nullable()->default('United Arab Emirates');
            $t->string('emergency_contact_name', 120)->nullable();
            $t->string('emergency_contact_phone', 32)->nullable();
            $t->timestamps();
        });

        Schema::create('landlord_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('ownership_type', 20)->default('individual'); // individual | company
            $t->string('company_name', 160)->nullable();
            $t->string('trade_license_number', 80)->nullable();
            $t->date('trade_license_expiry')->nullable();
            $t->string('tax_registration_number', 80)->nullable();
            $t->string('iban', 40)->nullable();
            $t->string('bank_name', 120)->nullable();
            $t->unsignedInteger('properties_owned_estimate')->nullable();
            $t->text('about')->nullable();
            $t->string('verification_status', 20)->default('pending')->index();
            $t->text('verification_notes')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tenant_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('occupation', 120)->nullable();
            $t->string('employer', 160)->nullable();
            $t->decimal('monthly_income', 12, 2)->nullable();
            $t->unsignedTinyInteger('household_size')->default(1);
            $t->string('current_address', 255)->nullable();
            $t->boolean('has_pets')->default(false);
            $t->text('rental_history_notes')->nullable();
            $t->timestamps();
        });

        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('owner_id')->constrained('users')->cascadeOnDelete(); // landlord
            $t->string('name', 160);
            $t->string('type', 30);
            $t->text('description')->nullable();
            $t->string('address_line', 255);
            $t->string('area', 120)->nullable();
            $t->string('city', 80);
            $t->string('emirate', 80)->nullable();
            $t->string('country', 80)->default('United Arab Emirates');
            $t->string('postal_code', 20)->nullable();
            $t->decimal('latitude', 10, 7)->nullable();
            $t->decimal('longitude', 10, 7)->nullable();
            $t->unsignedSmallInteger('year_built')->nullable();
            $t->json('amenities')->nullable();
            $t->string('status', 24)->default('draft')->index();
            $t->text('verification_notes')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['city', 'status']);
        });

        Schema::create('property_ownerships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id')->constrained()->cascadeOnDelete();
            $t->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $t->string('ownership_type', 24)->default('freehold'); // freehold | leasehold | co_owned | company
            $t->string('title_deed_number', 80);
            $t->decimal('ownership_share', 5, 2)->default(100);
            $t->date('acquired_on')->nullable();
            $t->string('authorised_signatory', 120)->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['property_id', 'owner_id']);
        });

        Schema::create('buildings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->string('code', 30)->nullable();
            $t->unsignedSmallInteger('floors')->default(1);
            $t->unsignedSmallInteger('total_units')->nullable();
            $t->boolean('has_parking')->default(false);
            $t->boolean('has_elevator')->default(false);
            $t->text('description')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['property_id', 'name']);
        });

        Schema::create('units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('property_id')->constrained()->cascadeOnDelete();
            $t->foreignId('building_id')->nullable()->constrained()->nullOnDelete();
            $t->string('unit_number', 30);
            $t->smallInteger('floor')->nullable();
            $t->unsignedTinyInteger('bedrooms')->default(0);
            $t->unsignedTinyInteger('bathrooms')->default(1);
            $t->decimal('area_sqm', 9, 2)->nullable();
            $t->string('furnishing', 20)->default('unfurnished');
            $t->decimal('annual_rent', 12, 2);
            $t->decimal('security_deposit', 12, 2)->default(0);
            $t->date('available_from')->nullable();
            $t->string('status', 20)->default('available')->index(); // available|reserved|occupied|unavailable
            $t->text('description')->nullable();
            $t->json('amenities')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['property_id', 'building_id', 'unit_number']);
        });

        Schema::create('attachments', function (Blueprint $t) {
            $t->id();
            $t->morphs('attachable');
            $t->string('collection', 40);               // images | documents | agreement | request_documents ...
            $t->string('title', 160)->nullable();
            $t->string('path');
            $t->string('original_name');
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('rental_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unit_id')->constrained();
            $t->foreignId('tenant_id')->constrained('users');
            $t->foreignId('landlord_id')->constrained('users');
            $t->date('desired_start_date');
            $t->unsignedTinyInteger('duration_months')->default(12);
            $t->unsignedTinyInteger('instalment_count')->default(1);
            $t->unsignedTinyInteger('occupants_count')->default(1);
            $t->boolean('has_pets')->default(false);
            $t->string('employment_status', 30)->nullable();
            $t->string('employer', 160)->nullable();
            $t->decimal('monthly_income', 12, 2)->nullable();
            $t->text('message')->nullable();
            $t->string('status', 24)->default('submitted')->index();
            $t->timestamp('reservation_expires_at')->nullable()->index();
            $t->text('info_request')->nullable();
            $t->text('info_response')->nullable();
            $t->text('decision_notes')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('rental_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['unit_id', 'status']);
        });

        Schema::create('rentals', function (Blueprint $t) {
            $t->id();
            $t->string('type', 20)->index();                  // Midterm | New Rental | Renewal
            $t->foreignId('unit_id')->constrained();
            $t->foreignId('property_id')->constrained();
            $t->foreignId('landlord_id')->constrained('users');
            $t->foreignId('tenant_id')->constrained('users');
            $t->foreignId('previous_rental_id')->nullable()->constrained('rentals')->nullOnDelete();
            $t->foreignId('application_id')->nullable()->constrained('rental_applications')->nullOnDelete();
            $t->string('status', 24)->default('pending_agreement')->index();
            $t->date('original_start_date');                  // actual start of the (first) tenancy
            $t->date('start_date');                           // start of this rental record
            $t->date('end_date');
            $t->unsignedSmallInteger('duration_months');
            $t->decimal('annual_rent', 12, 2);
            $t->decimal('security_deposit', 12, 2)->default(0);
            $t->unsignedTinyInteger('instalment_count')->default(1);
            $t->boolean('agreement_document_missing')->default(false);
            $t->timestamp('deposit_received_at')->nullable();
            $t->timestamp('move_in_confirmed_at')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('terminated_at')->nullable();
            $t->date('termination_effective_date')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['unit_id', 'start_date', 'end_date']);
            $t->index(['tenant_id', 'status']);
            $t->index(['landlord_id', 'status']);
        });
        Schema::table('rental_applications', fn (Blueprint $t) => $t->foreign('rental_id')->references('id')->on('rentals')->nullOnDelete());

        Schema::create('agreement_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('type', 20)->default('standard'); // standard | renewal | amendment
            $t->longText('body');
            $t->boolean('is_default')->default(false);
            $t->timestamps();
        });

        Schema::create('agreements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rental_id')->constrained();
            $t->foreignId('parent_agreement_id')->nullable()->constrained('agreements')->nullOnDelete(); // previous version / previous rental's agreement
            $t->foreignId('template_id')->nullable()->constrained('agreement_templates')->nullOnDelete();
            $t->string('reference', 40)->unique();
            $t->string('kind', 20)->default('original');    // original | renewal | amendment
            $t->unsignedSmallInteger('version')->default(1);
            $t->string('status', 24)->default('draft')->index(); // draft|pending_signatures|signed|superseded|void
            $t->string('title', 200);
            $t->longText('body');
            $t->json('terms');                                // snapshot of dates / rent / instalments
            $t->date('start_date');
            $t->date('end_date');
            $t->timestamp('tenant_signed_at')->nullable();
            $t->string('tenant_signed_ip', 45)->nullable();
            $t->string('tenant_signature_name', 160)->nullable();
            $t->timestamp('landlord_signed_at')->nullable();
            $t->string('landlord_signed_ip', 45)->nullable();
            $t->string('landlord_signature_name', 160)->nullable();
            $t->string('content_hash', 64)->nullable();       // sha256 of body+terms at signing
            $t->timestamp('locked_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('renewal_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rental_id')->constrained();
            $t->foreignId('tenant_id')->constrained('users');
            $t->foreignId('landlord_id')->constrained('users');
            $t->date('proposed_start_date');
            $t->date('proposed_end_date');
            $t->decimal('proposed_annual_rent', 12, 2);
            $t->decimal('proposed_security_deposit', 12, 2)->default(0);
            $t->unsignedTinyInteger('proposed_instalment_count')->default(1);
            $t->date('counter_start_date')->nullable();
            $t->date('counter_end_date')->nullable();
            $t->decimal('counter_annual_rent', 12, 2)->nullable();
            $t->decimal('counter_security_deposit', 12, 2)->nullable();
            $t->unsignedTinyInteger('counter_instalment_count')->nullable();
            $t->text('message')->nullable();
            $t->string('status', 24)->default('submitted')->index();
            $t->text('info_request')->nullable();
            $t->text('decision_notes')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('new_rental_id')->nullable()->constrained('rentals')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('mid_term_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rental_id')->constrained();
            $t->foreignId('tenant_id')->constrained('users');
            $t->foreignId('landlord_id')->constrained('users');
            $t->string('type', 30);
            $t->date('effective_date');
            $t->string('title', 160);
            $t->text('details');
            $t->json('payload')->nullable();   // type-specific data (occupant, new rent, new instalment count, ...)
            $t->string('status', 24)->default('submitted')->index();
            $t->text('info_request')->nullable();
            $t->text('decision_notes')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('amendment_agreement_id')->nullable()->constrained('agreements')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('agreement_amendments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agreement_id')->constrained();                       // agreement being amended
            $t->foreignId('amended_agreement_id')->nullable()->constrained('agreements')->nullOnDelete(); // resulting version
            $t->foreignId('mid_term_request_id')->nullable()->constrained('mid_term_requests')->nullOnDelete();
            $t->string('type', 30);
            $t->date('effective_date');
            $t->text('summary');
            $t->json('changes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('occupants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $t->string('full_name', 160);
            $t->string('relationship', 40);
            $t->date('date_of_birth')->nullable();
            $t->string('nationality', 80)->nullable();
            $t->string('id_number', 60)->nullable();
            $t->string('phone', 32)->nullable();
            $t->string('email')->nullable();
            $t->date('moved_in_on')->nullable();
            $t->date('moved_out_on')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('instalments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $t->foreignId('agreement_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedTinyInteger('sequence');
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->date('due_date')->index();
            $t->decimal('amount', 12, 2);
            $t->decimal('paid_amount', 12, 2)->default(0);
            $t->string('status', 20)->default('scheduled')->index(); // scheduled|partially_paid|paid|waived|cancelled
            $t->timestamp('paid_at')->nullable();
            $t->string('label', 80)->nullable();
            $t->timestamp('reminder_sent_at')->nullable();
            $t->unsignedTinyInteger('last_reminder_days')->nullable();
            $t->timestamps();
            $t->index(['rental_id', 'status']);
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instalment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('rental_id')->constrained();
            $t->foreignId('payer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('reference', 40)->unique();
            $t->string('idempotency_key', 80)->nullable()->unique();
            $t->decimal('amount', 12, 2);
            $t->string('currency', 3)->default('AED');
            $t->string('method', 24)->default('dummy_card');   // dummy_card | dummy_bank | manual
            $t->string('status', 16)->default('pending')->index();
            $t->string('failure_reason', 200)->nullable();
            $t->string('receipt_number', 40)->nullable()->unique();
            $t->timestamp('paid_at')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('approval_requests', function (Blueprint $t) {
            $t->id();
            $t->string('type', 30)->index();
            $t->morphs('subject');
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approver_id')->constrained('users');
            $t->string('status', 20)->default('pending')->index();
            $t->string('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->text('request_message')->nullable();
            $t->string('decision', 20)->nullable();
            $t->text('comment')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('intervention_reason')->nullable();  // set when an admin acts on behalf of the workflow
            $t->timestamps();
        });

        Schema::create('notification_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('approval_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $t->string('type', 40)->index();
            $t->string('channel', 10);                  // email | sms | in_app
            $t->string('destination')->nullable();
            $t->string('subject', 200);
            $t->text('body');
            $t->string('url', 500)->nullable();
            $t->string('status', 12)->default('queued'); // queued | sent | failed
            $t->text('error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'channel', 'read_at']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 60)->index();
            $t->nullableMorphs('subject');
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->text('reason')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 80)->unique();
            $t->json('value')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['settings','audit_logs','notification_logs','approval_requests','payments','instalments','occupants','agreement_amendments','mid_term_requests','renewal_requests','agreements','agreement_templates'] as $t) Schema::dropIfExists($t);
        Schema::table('rental_applications', fn (Blueprint $t) => $t->dropForeign(['rental_id']));
        foreach (['rentals','rental_applications','attachments','units','buildings','property_ownerships','properties','tenant_details','landlord_details','user_profiles','otp_codes'] as $t) Schema::dropIfExists($t);
    }
};
