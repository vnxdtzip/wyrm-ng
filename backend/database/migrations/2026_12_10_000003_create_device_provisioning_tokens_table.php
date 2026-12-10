<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time enrollment tokens used by agents to auto-join (docs/DEVICE-API.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_provisioning_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique(); // SHA-256; the token is shown only once
            $table->string('token_prefix', 12);          // e.g. "rgp_AbCd", to recognise it in the panel
            $table->foreignId('installation_id')->constrained()->cascadeOnDelete();
            $table->string('expected_device_uid', 32)->nullable(); // optional binding to one device
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('used_by_device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_provisioning_tokens');
    }
};
