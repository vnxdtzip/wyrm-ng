<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service clients: a customer registers on the portal and is identified by
 * a random UUID (stored only as a hash) — the single login secret. They pick a
 * data allowance (GB) and an exit mode (fixed IP or rotating pool); an operator
 * then allocates a proxy account. GB purchases are recorded as orders (BTC
 * payment is a placeholder for now).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('public_ref', 32)->nullable()->unique()->after('id');
            $table->string('uuid_hash', 64)->nullable()->unique()->after('public_ref');
            $table->boolean('self_registered')->default(false)->after('status');
            $table->unsignedBigInteger('desired_bytes')->nullable()->after('self_registered');
            $table->string('exit_mode', 16)->nullable()->after('desired_bytes'); // FIXED | ROTATING
        });

        Schema::create('client_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('bytes');
            $table->decimal('price_btc', 16, 8);
            $table->string('btc_address');
            $table->string('status', 16)->default('PENDING'); // PENDING | PAID | ACTIVATED | CANCELLED
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_orders');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['public_ref', 'uuid_hash', 'self_registered', 'desired_bytes', 'exit_mode']);
        });
    }
};
