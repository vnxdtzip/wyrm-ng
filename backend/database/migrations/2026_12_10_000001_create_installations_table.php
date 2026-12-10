<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Installations: the residences that host an agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installations', function (Blueprint $table) {
            $table->id();
            $table->string('site_code', 32)->nullable()->unique(); // "Site ID", generated: SITE-0001
            $table->string('name');
            $table->string('status', 16)->default('ACTIVE')->index(); // App\Enums\InstallationStatus

            // Resident responsible for the installation and their consent to host the equipment.
            $table->string('host_name');
            $table->string('host_contact')->nullable();
            $table->timestamp('consent_signed_at')->nullable();
            $table->string('consent_reference')->nullable(); // term version / document id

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
    }

    public function down(): void
    {
        Schema::dropIfExists('installations');
    }
};
