<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the BTC "order" system and replaces it with proxy requests. A logged-in
 * client asks for a proxy (how much data, and fixed vs rotating exit); the
 * request shows up in the admin panel, where an operator approves it (by
 * allocating a proxy account) or denies it. No payment is involved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('client_orders');

        Schema::create('proxy_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('requested_bytes');
            $table->string('exit_mode', 16); // FIXED | ROTATING
            $table->string('status', 16)->default('PENDING'); // PENDING | APPROVED | DENIED
            $table->string('reason')->nullable(); // operator note when denied
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_requests');

        Schema::create('client_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('bytes');
            $table->decimal('price_btc', 16, 8);
            $table->string('btc_address');
            $table->string('status', 16)->default('PENDING');
            $table->timestamps();
        });
    }
};
