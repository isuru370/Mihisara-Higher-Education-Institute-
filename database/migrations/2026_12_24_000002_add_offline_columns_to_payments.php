<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline payments: the receipt number printed without internet
 * (PC1-000045) is kept next to the normal one (REC-...), which the
 * payment gets when it reaches the server. Payments that could not be
 * saved then (the month was paid on another computer, ...) wait for the
 * admin in offline_payment_conflicts.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('offline_receipt_no', 30)->nullable()->unique()->after('receipt_number');
        });

        Schema::create('offline_payment_conflicts', function (Blueprint $table) {
            $table->id();
            $table->uuid('local_uuid')->unique();
            $table->string('offline_receipt_no', 30)->nullable()->index();
            $table->string('device', 12)->nullable();
            $table->unsignedBigInteger('student_id')->nullable()->index();
            $table->string('student_custom_id', 100)->nullable();
            $table->string('student_name')->nullable();
            $table->unsignedBigInteger('student_class_enrollment_id')->nullable();
            $table->string('class_name')->nullable();
            $table->date('payment_month')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('payment_method', 30)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            // why it was not saved, and the receipt that paid the month first
            $table->string('reason', 500);
            $table->string('existing_receipt_number', 100)->nullable();
            $table->json('payload');
            // open -> resolved (moved to another month / refunded / ...)
            $table->string('status', 20)->default('open')->index();
            $table->string('resolution', 30)->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->unsignedBigInteger('resolved_payment_id')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_payment_conflicts');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['offline_receipt_no']);
            $table->dropColumn('offline_receipt_no');
        });
    }
};
