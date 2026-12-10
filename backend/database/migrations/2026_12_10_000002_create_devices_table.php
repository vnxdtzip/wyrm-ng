<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ESP32-S3 agents (spec §4). Telemetry columns hold the latest heartbeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('device_uid', 32)->unique(); // "ESP32-" + Wi-Fi STA MAC
            $table->foreignId('installation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('status', 16)->default('PROVISIONING')->index(); // App\Enums\DeviceStatus

            // Individual credential (SHA-256 of the secret; the secret itself is never stored).
            $table->string('auth_state', 16)->default('PENDING'); // App\Enums\DeviceAuthState
            $table->string('secret_hash', 64)->nullable();
            $table->timestamp('secret_issued_at')->nullable();
            $table->timestamp('enrolled_at')->nullable();

            // Hardware
            $table->string('mac_address', 17)->nullable();
            $table->string('chip_model', 32)->nullable();
            $table->unsignedSmallInteger('chip_revision')->nullable();
            $table->string('firmware_version', 32)->nullable();

            // Wi-Fi (as reported by the agent)
            $table->string('ssid', 64)->nullable();
            $table->string('bssid', 17)->nullable();
            $table->unsignedSmallInteger('wifi_channel')->nullable();
            $table->smallInteger('rssi')->nullable();
            $table->string('local_ip', 45)->nullable();
            $table->string('gateway_ip', 45)->nullable();
            $table->string('subnet_mask', 45)->nullable();

            // Public IP (as seen by the VPS) and approximate location
            $table->string('public_ip', 45)->nullable();
            $table->char('geo_country', 2)->nullable();
            $table->string('geo_region', 120)->nullable();
            $table->string('geo_city', 120)->nullable();
            $table->decimal('geo_latitude', 10, 7)->nullable();
            $table->decimal('geo_longitude', 10, 7)->nullable();
            $table->string('geo_asn_org', 160)->nullable();

            // System
            $table->unsignedBigInteger('uptime_seconds')->nullable();
            $table->unsignedInteger('free_heap')->nullable();
            $table->unsignedInteger('min_free_heap')->nullable();
            $table->unsignedInteger('max_alloc_heap')->nullable();
            $table->unsignedInteger('free_psram')->nullable();
            $table->unsignedSmallInteger('cpu_freq_mhz')->nullable();
            $table->decimal('temperature_c', 5, 1)->nullable();
            $table->string('reset_reason', 32)->nullable();

            // Heartbeat
            $table->string('boot_id', 32)->nullable();
            $table->unsignedInteger('heartbeat_seq')->nullable();
            $table->unsignedSmallInteger('heartbeat_interval')->default(30);
            $table->timestamp('last_heartbeat_at')->nullable()->index();
            $table->timestamp('last_boot_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();

            // Proxy service (Phase 5)
            $table->unsignedSmallInteger('max_sessions')->default(8);
            $table->boolean('pool_enabled')->default(true);

            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
