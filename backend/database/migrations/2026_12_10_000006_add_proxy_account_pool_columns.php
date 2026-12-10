<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 additions to proxy_accounts (spec §5.5, §9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_accounts', function (Blueprint $table) {
            // RANDOM_POOL: RANDOM (any eligible device per new session), ROTATE
            // (a different device than the previous session), STICKY (same
            // device for sticky_session_seconds, per client IP).
            $table->string('rotation_mode', 16)->default('RANDOM')->after('pool_scope');
            $table->unsignedSmallInteger('max_sessions_per_device')->nullable()->after('rotation_mode');

            // Why the account is SUSPENDED: MANUAL (operator) or DEVICE (FIXED
            // account with offline_policy SUSPEND whose device is unavailable;
            // lifted automatically when the device is back).
            $table->string('suspension_source', 16)->nullable()->after('status_reason');
            $table->timestamp('status_changed_at')->nullable()->after('suspension_source');

            $table->timestamp('credentials_rotated_at')->nullable()->after('revoked_at');
            $table->timestamp('last_used_at')->nullable()->after('credentials_rotated_at'); // written by the gateway
        });
    }

    public function down(): void
    {
        Schema::table('proxy_accounts', function (Blueprint $table) {
            $table->dropColumn([
                'rotation_mode', 'max_sessions_per_device', 'suspension_source',
                'status_changed_at', 'credentials_rotated_at', 'last_used_at',
            ]);
        });
    }
};
