<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deleted payment is removed from payments (the same month can then be
 * paid again: payments has one row per enrollment and month), so a copy is
 * kept here for the Payment History page: what it was, who deleted it, when
 * and why.
 */
class CreatePaymentDeletionsTable extends Migration
{
    public function up()
    {
        Schema::create('payment_deletions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->index();
            $table->string('receipt_number', 100)->nullable()->index();
            $table->unsignedBigInteger('student_id')->nullable()->index();
            $table->string('student_custom_id', 100)->nullable();
            $table->string('student_name')->nullable();
            $table->unsignedBigInteger('student_class_enrollment_id')->nullable();
            $table->string('class_name')->nullable();
            $table->string('category_name')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->date('payment_month')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->string('paid_by_name')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->string('deleted_by_name')->nullable();
            $table->string('reason', 500);
            $table->json('payment')->nullable();
            $table->timestamp('deleted_at')->useCurrent()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('payment_deletions');
    }
}
