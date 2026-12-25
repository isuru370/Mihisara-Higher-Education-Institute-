<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline sync problems are not only payments now: attendance marked on
 * a phone without internet that could not be saved waits here too.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('offline_payment_conflicts', function (Blueprint $table) {
            $table->string('type', 20)->default('payment')->after('id')->index();
            $table->unsignedBigInteger('class_schedule_id')->nullable()->after('student_class_enrollment_id');
        });
    }

    public function down(): void
    {
        Schema::table('offline_payment_conflicts', function (Blueprint $table) {
            $table->dropColumn(['type', 'class_schedule_id']);
        });
    }
};
