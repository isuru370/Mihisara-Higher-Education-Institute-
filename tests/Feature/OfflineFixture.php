<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** A cashier, one class (Rs. 2,000) and student SA10001 with October paid. */
trait OfflineFixture
{
    private User $cashier;
    private int $enrollment;
    private int $student;

    protected function setUpOffline(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        File::deleteDirectory(storage_path('app/offline'));
        $at = ['created_at' => now(), 'updated_at' => now()];

        $type = DB::table('user_types')->insertGetId(['name' => 'Admin', 'code' => 'ADMIN', 'is_active' => true] + $at);
        $this->cashier = new User();
        $this->cashier->forceFill(['name' => 'Cashier', 'email' => 'cashier@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

        $grade = DB::table('grades')->insertGetId(['grade_name' => '10', 'is_active' => true] + $at);
        $subject = DB::table('subjects')->insertGetId(['subject_name' => 'Maths', 'is_active' => true] + $at);
        $bank = DB::table('banks')->insertGetId(['bank_name' => 'Bank', 'bank_code' => 'B1', 'is_active' => true] + $at);
        $branch = DB::table('bank_branches')->insertGetId(['bank_id' => $bank, 'branch_name' => 'Main', 'branch_code' => '001'] + $at);
        $teacher = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC001', 'email' => 't@example.com', 'mobile' => '0700000001', 'nic' => '900000000V',
            'full_name' => 'Teacher One', 'initials' => 'T', 'bday' => '1990-01-01', 'gender' => 'male',
            'address1' => 'Negombo', 'bank_branch_id' => $branch, 'is_active' => true,
        ] + $at);
        $category = DB::table('class_categories')->insertGetId(['category_name' => 'Theory', 'code' => 'THEORY', 'is_active' => true] + $at);
        $class = DB::table('student_classes')->insertGetId([
            'class_name' => 'Maths 10', 'class_type' => 'offline', 'medium' => 'Sinhala', 'is_active' => true,
            'teacher_id' => $teacher, 'subject_id' => $subject, 'grade_id' => $grade,
        ] + $at);
        $fee = DB::table('class_category_fees')->insertGetId(['student_class_id' => $class, 'class_category_id' => $category, 'fee' => 2000, 'is_active' => true] + $at);
        $this->student = DB::table('students')->insertGetId([
            'custom_id' => 'SA10001', 'full_name' => 'Amal Silva', 'initial_name' => 'A. Silva', 'gender' => 'male',
            'mobile' => '0722222222', 'guardian_mobile' => '0711111111', 'grade_id' => $grade,
            'img_url' => 'x.png', 'temporary_qr_code' => 'tmp-77', 'is_active' => true, 'student_disable' => false, 'permanent_qr_active' => true,
        ] + $at);
        DB::table('students')->insert([
            'custom_id' => 'SA10002', 'full_name' => 'Left School', 'initial_name' => 'L. School', 'gender' => 'male',
            'guardian_mobile' => '0733333333', 'grade_id' => $grade, 'img_url' => 'y.png', 'is_active' => false, 'student_disable' => true, 'permanent_qr_active' => false,
        ] + $at);
        $this->enrollment = DB::table('student_class_enrollments')->insertGetId([
            'student_id' => $this->student, 'student_class_id' => $class, 'class_category_fee_id' => $fee,
            'is_active' => true, 'enrolled_at' => '2026-09-05',
        ] + $at);

        $this->payment('2026-10-01', 'OLD-1');
    }


    private function payment(string $month, string $receipt): void
    {
        DB::table('payments')->insert([
            'student_id' => $this->student, 'student_class_enrollment_id' => $this->enrollment, 'user_id' => $this->cashier->id,
            'mark_method' => 'manual_web', 'amount' => 2000, 'discount_amount' => 0, 'paid_at' => now(),
            'payment_month' => $month, 'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => $receipt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

}
