<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scope change (2026-12-10):
 *  - a proxy account is a data package (max_total_bytes, upload + download)
 *    with no time validity or time limits; used up = ended for good;
 *  - provisioning tokens no longer expire (single use, revocable).
 */
return new class extends Migration
{
    private const PROXY_COLUMNS = [
        'valid_from', 'expires_at', 'terminate_on_expiry', 'max_session_seconds', 'max_total_seconds',
        'max_upload_bytes', 'max_download_bytes', 'terminate_on_limit', 'usage_reset_at',
    ];

    public function up(): void
    {
        Schema::table('proxy_accounts', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
        });
        Schema::table('proxy_accounts', function (Blueprint $table) {
            $table->dropColumn(self::PROXY_COLUMNS);
        });

        Schema::table('device_provisioning_tokens', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('device_provisioning_tokens', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
        });

        Schema::table('proxy_accounts', function (Blueprint $table) {
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->boolean('terminate_on_expiry')->default(true);
            $table->unsignedInteger('max_session_seconds')->nullable();
            $table->unsignedBigInteger('max_total_seconds')->nullable();
            $table->unsignedBigInteger('max_upload_bytes')->nullable();
            $table->unsignedBigInteger('max_download_bytes')->nullable();
            $table->boolean('terminate_on_limit')->default(true);
            $table->timestamp('usage_reset_at')->nullable();
        });
    }
};
