<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public IP history (Phase 2) and device event log.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per continuous period on the same public IP.
        Schema::create('device_ip_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('public_ip', 45);
            $table->char('geo_country', 2)->nullable();
            $table->string('geo_region', 120)->nullable();
            $table->string('geo_city', 120)->nullable();
            $table->decimal('geo_latitude', 10, 7)->nullable();
            $table->decimal('geo_longitude', 10, 7)->nullable();
            $table->string('geo_asn_org', 160)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->unsignedInteger('heartbeat_count')->default(1);
            $table->index(['device_id', 'last_seen_at']);
        });

        Schema::create('device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32)->index(); // App\Enums\DeviceEventType
            $table->json('data')->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['device_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_events');
        Schema::dropIfExists('device_ip_history');
    }
};
