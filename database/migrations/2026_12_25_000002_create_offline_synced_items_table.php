<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline registrations and class enrollments already saved, by the
 * phone's id for them: one sent twice is saved once.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('offline_synced_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('local_uuid')->unique();
            $table->string('type', 20);
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_synced_items');
    }
};
