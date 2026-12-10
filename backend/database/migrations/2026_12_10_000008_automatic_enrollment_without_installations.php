<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scope change (2026-12-10): no installations and no provisioning tokens.
 * A device enrolls on its own with the fleet enrollment key and shows up in
 * the panel, with nothing registered beforehand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('device_provisioning_tokens');

        Schema::table('devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('installation_id');
        });

        Schema::dropIfExists('installations');
    }

    public function down(): void
    {
        Schema::create('installations', function (Blueprint $table) {
            $table->id();
            $table->string('site_code', 32)->nullable()->unique();
            $table->string('name');
            $table->string('status', 16)->default('ACTIVE')->index();
            $table->string('host_name');
            $table->string('host_contact')->nullable();
            $table->timestamp('consent_signed_at')->nullable();
            $table->string('consent_reference')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city', 120)->nullable();
            $table->string('state', 64)->nullable();
            $table->char('country', 2)->default('BR');
            $table->string('postal_code', 16)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('isp', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->foreignId('installation_id')->nullable()->after('device_uid')->constrained()->nullOnDelete();
        });

        Schema::create('device_provisioning_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->foreignId('installation_id')->constrained()->cascadeOnDelete();
            $table->string('expected_device_uid', 32)->nullable();
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->foreignId('used_by_device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }
};
