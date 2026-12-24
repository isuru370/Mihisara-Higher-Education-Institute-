<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Computers that take payments offline. Each has its own short name
 * ("PC1"): receipts printed without internet are numbered with it
 * (PC1-000045), so two computers never print the same number.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('offline_devices', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();
            // a random key the computer keeps: it can register its name again
            $table->string('claim_key', 64)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_devices');
    }
};
