<?php

namespace App\Services\NewPayment;

use App\Models\Payment;
use App\Models\StudentClassEnrollment;
use App\Services\Notification\PaymentNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    public function __construct(
        protected PaymentStudentFinder $studentFinder,
        protected PaymentDataBuilder $dataBuilder,
        protected PaymentMarker $paymentMarker,
        protected PaymentNotificationService $notificationService,
        protected ReceiptService $receiptService
    ) {
    }

    /**
     * Read student payment information.
     *
     * Used by:
     * - Web
     * - Mobile
     *
     * Returns:
     * - Student details
     * - Active classes
     * - Class-wise fee
     * - Class-wise payment status
     * - Class-wise last payment
     */
    public function read(string $code): array
    {
        $student = $this->studentFinder->findStudent($code);

        if (!$student) {
            throw new \RuntimeException(
                'Student not found.'
            );
        }

        return $this->readStudent($student);
    }

    /**
     * The same as read(), for a student already found (the offline copy
     * of the payment screen builds it for every active student).
     */
    public function readStudent(\App\Models\Student $student): array
    {
        $enrollments = $this->studentFinder
            ->getActiveEnrollments($student);

        return [
            'student' => $this->dataBuilder
                ->student($student),

            'classes' => $this->withPaidMonths(
                $this->dataBuilder->classes($enrollments)
            ),
        ];
    }

    /**
     * Each class's paid months ("2026-10", ...) and the month the student
     * joined: the payment screen shows which months are still to pay.
     */
    private function withPaidMonths(array $classes): array
    {
        $ids = array_filter(array_column($classes, 'enrollment_id'));

        if (empty($ids)) {
            return $classes;
        }

        $paid = DB::table('payments')
            ->whereIn('student_class_enrollment_id', $ids)
            ->where('status', 'completed')
            ->whereNotNull('payment_month')
            ->get(['student_class_enrollment_id', 'payment_month'])
            ->groupBy('student_class_enrollment_id')
            ->map(fn ($rows) => $rows
                ->map(fn ($row) => substr((string) $row->payment_month, 0, 7))
                ->unique()->sort()->values()->all());

        // month -> {receipt, date}: the popup tells which receipt paid a month
        $receipts = DB::table('payments')
            ->whereIn('student_class_enrollment_id', $ids)
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->get(['student_class_enrollment_id', 'payment_month', 'receipt_number', 'paid_at'])
            ->groupBy('student_class_enrollment_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [
                substr((string) $row->payment_month, 0, 7) => [
                    'receipt' => $row->receipt_number,
                    'date' => substr((string) $row->paid_at, 0, 10),
                ],
            ])->all());

        $joined = DB::table('student_class_enrollments')
            ->whereIn('id', $ids)
            ->pluck('enrolled_at', 'id');

        $attendance = $this->attendanceByMonth($ids);

        return array_map(function (array $class) use ($paid, $joined, $attendance, $receipts) {
            $id = $class['enrollment_id'] ?? null;
            $class['paid_months'] = $paid[$id] ?? [];
            $class['paid_receipts'] = (object) ($receipts[$id] ?? []);
            $class['enrolled_month'] = !empty($joined[$id]) ? substr((string) $joined[$id], 0, 7) : null;
            $class['attendance_months'] = (object) ($attendance[$id] ?? []);

            return $class;
        }, $classes);
    }

    /**
     * Per enrollment and month (last 12 months to 2 ahead): the class days
     * of its class and category ("days", cancelled ones left out) and the days
     * the student came ("attended"). {"2026-10": {"days": 4, "attended": 3}}
     */
    private function attendanceByMonth(array $enrollmentIds): array
    {
        $from = now()->startOfMonth()->subMonths(12)->toDateString();
        $to = now()->startOfMonth()->addMonths(3)->toDateString();

        $enrollments = DB::table('student_class_enrollments')
            ->whereIn('id', $enrollmentIds)
            ->get(['id', 'student_class_id', 'class_category_fee_id']);

        $result = [];

        foreach ($enrollments as $e) {
            $days = DB::table('class_schedules')
                ->where('student_class_id', $e->student_class_id)
                ->when($e->class_category_fee_id, fn ($q) => $q->where('class_category_fee_id', $e->class_category_fee_id))
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->where('class_date', '>=', $from)
                ->where('class_date', '<', $to)
                ->pluck('class_date')
                ->countBy(fn ($date) => substr((string) $date, 0, 7));

            $attended = DB::table('student_attendances as a')
                ->join('class_schedules as s', 's.id', '=', 'a.class_schedule_id')
                ->where('a.student_class_enrollment_id', $e->id)
                ->whereNull('a.deleted_at')
                ->where('s.class_date', '>=', $from)
                ->where('s.class_date', '<', $to)
                ->distinct()
                ->pluck('s.class_date')
                ->countBy(fn ($date) => substr((string) $date, 0, 7));

            foreach ($days->keys()->merge($attended->keys())->unique() as $month) {
                $result[$e->id][$month] = [
                    'days' => (int) ($days[$month] ?? 0),
                    'attended' => (int) ($attended[$month] ?? 0),
                ];
            }
        }

        return $result;
    }

    /**
     * Store ONE payment.
     *
     * Flow:
     *
     * Controller
     *     ↓
     * PaymentService
     *     ↓
     * StudentFinder
     *     ↓
     * PaymentMarker
     *     ↓
     * Payment
     *     ↓
     * Notification
     *     ↓
     * Receipt
     */
    public function pay(array $data): array
    {
        /*
        |--------------------------------------------------------------------------
        | Create Payment
        |--------------------------------------------------------------------------
        */

        $payment = DB::transaction(function () use ($data) {

            /*
            |--------------------------------------------------------------------------
            | Find Student
            |--------------------------------------------------------------------------
            */

            $student = $this->studentFinder
                ->findStudent($data['code']);

            if (!$student) {
                throw new \RuntimeException(
                    'Student not found.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Find Enrollment
            |--------------------------------------------------------------------------
            */

            $enrollment = $this->studentFinder
                ->findEnrollment(
                    $student,
                    (int) $data['enrollment_id']
                );

            if (!$enrollment) {
                throw new \RuntimeException(
                    'Student class enrollment not found.'
                );
            }

            // fee option picked in the payment popup: kept for the class
            $this->applyFeeOption($enrollment, $data['fee_option_id'] ?? null);

            /*
            |--------------------------------------------------------------------------
            | Create Payment
            |--------------------------------------------------------------------------
            */

            return $this->paymentMarker->mark(
                $student,
                $enrollment,
                $data
            );
        });

        /*
        |--------------------------------------------------------------------------
        | Transaction Committed
        |--------------------------------------------------------------------------
        |
        | Only after successful DB commit:
        |
        | FCM → active student devices
        | SMS → guardian
        |
        */

        $this->queueNotification($payment);

        /*
        |--------------------------------------------------------------------------
        | Payment Response
        |--------------------------------------------------------------------------
        */

        $paymentData = $this->dataBuilder
            ->payment($payment);

        /*
        |--------------------------------------------------------------------------
        | Single Receipt
        |--------------------------------------------------------------------------
        */

        $receipt = $this->receiptService
            ->single($payment);

        return [
            'payment' => $paymentData,

            'receipt' => $receipt,
        ];
    }

    /**
     * Store MULTIPLE payments in one bulk operation.
     *
     * IMPORTANT REQUIREMENTS:
     *
     * 1. All payments must belong to ONE student.
     * 2. All payments must use ONE payment month.
     * 3. All payments get the SAME paid_at.
     * 4. Each Payment gets its OWN receipt number.
     * 5. One combined 58mm receipt is generated.
     */
    public function bulkPay(array $payments): array
    {
        /*
        |--------------------------------------------------------------------------
        | Empty Validation
        |--------------------------------------------------------------------------
        */

        if (empty($payments)) {
            throw new \InvalidArgumentException(
                'No payments provided.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Resolve Student + Month Before Creating Payments
        |--------------------------------------------------------------------------
        |
        | This is important because the frontend should send:
        |
        | Student: ST001
        |
        | Mathematics
        | Physics
        | Chemistry
        |
        | Payment Month: August 2026
        |
        */

        /*
        |--------------------------------------------------------------------------
        | Sent Again (the answer was lost, e.g. the internet went)
        |--------------------------------------------------------------------------
        |
        | Every payment carries the browser's id (local_uuid). When they are
        | all saved already, the same receipt is given again: nothing is
        | paid twice.
        |
        */

        $uuids = array_values(array_filter(array_column($payments, 'local_uuid')));

        if ($uuids && count($uuids) === count($payments)) {
            $existing = Payment::query()->whereIn('local_uuid', $uuids)->orderBy('id')->get();

            if ($existing->count() === count($uuids)) {
                return $this->bulkResult($existing->all(), $existing->first()->paid_at);
            }
        }

        $firstCode = trim(
            (string) ($payments[0]['code'] ?? '')
        );

        if ($firstCode === '') {
            throw new \InvalidArgumentException(
                'Student code is required.'
            );
        }

        $firstStudent = $this->studentFinder
            ->findStudent($firstCode);

        if (!$firstStudent) {
            throw new \RuntimeException(
                'Student not found.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | First Payment Month
        |--------------------------------------------------------------------------
        */

        $firstMonth = trim(
            (string) ($payments[0]['payment_month'] ?? '')
        );

        if ($firstMonth === '') {
            throw new \InvalidArgumentException(
                'Payment month is required.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | One Timestamp For Entire Bulk Operation
        |--------------------------------------------------------------------------
        */

        $paidAt = now();

        /*
        |--------------------------------------------------------------------------
        | Create All Payments In ONE Transaction
        |--------------------------------------------------------------------------
        */

        $createdPayments = DB::transaction(
            function () use (
                $payments,
                $paidAt,
                $firstStudent,
                $firstMonth
            ) {

                $results = [];

                foreach ($payments as $data) {

                    /*
                    |--------------------------------------------------------------------------
                    | Validate Student Code
                    |--------------------------------------------------------------------------
                    */

                    $code = trim(
                        (string) ($data['code'] ?? '')
                    );

                    if ($code === '') {
                        throw new \InvalidArgumentException(
                            'Student code is required.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Every Bulk Payment Must Belong To Same Student
                    |--------------------------------------------------------------------------
                    */

                    $student = $this->studentFinder
                        ->findStudent($code);

                    if (!$student) {
                        throw new \RuntimeException(
                            'Student not found.'
                        );
                    }

                    if (
                        (int) $student->id !==
                        (int) $firstStudent->id
                    ) {
                        throw new \InvalidArgumentException(
                            'All bulk payments must belong to the same student.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Every Bulk Payment Must Use Same Month
                    |--------------------------------------------------------------------------
                    */

                    $paymentMonth = trim(
                        (string) ($data['payment_month'] ?? '')
                    );

                    if ($paymentMonth === '') {
                        throw new \InvalidArgumentException(
                            'Payment month is required.'
                        );
                    }

                    /*
                    | Compare month only.
                    |
                    | Example:
                    |
                    | 2026-08-01
                    | 2026-08-15
                    |
                    | Both represent August.
                    |
                    */

                    try {
                        $firstMonthDate = \Illuminate\Support\Carbon::parse(
                            $firstMonth
                        )->startOfMonth();

                        $currentMonthDate = \Illuminate\Support\Carbon::parse(
                            $paymentMonth
                        )->startOfMonth();
                    } catch (\Throwable $e) {
                        throw new \InvalidArgumentException(
                            'Invalid payment month.'
                        );
                    }

                    if (
                        !$firstMonthDate->equalTo(
                            $currentMonthDate
                        )
                    ) {
                        throw new \InvalidArgumentException(
                            'All bulk payments must use the same payment month.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Force Same Paid At
                    |--------------------------------------------------------------------------
                    */

                    $data['paid_at'] = $paidAt;

                    /*
                    |--------------------------------------------------------------------------
                    | Find Enrollment
                    |--------------------------------------------------------------------------
                    */

                    $enrollment = $this->studentFinder
                        ->findEnrollment(
                            $student,
                            (int) $data['enrollment_id']
                        );

                    if (!$enrollment) {
                        throw new \RuntimeException(
                            'Student class enrollment not found.'
                        );
                    }

                    // fee option picked in the payment popup: kept for the class
                    $this->applyFeeOption($enrollment, $data['fee_option_id'] ?? null);

                    /*
                    |--------------------------------------------------------------------------
                    | Create Payment
                    |--------------------------------------------------------------------------
                    */

                    $payment = $this->paymentMarker
                        ->mark(
                            $student,
                            $enrollment,
                            $data
                        );

                    $results[] = $payment;
                }

                return $results;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Transaction Successfully Committed
        |--------------------------------------------------------------------------
        |
        | Send notifications ONLY after all payments are created.
        |
        */

        foreach ($createdPayments as $payment) {
            $this->queueNotification($payment);
        }

        return $this->bulkResult($createdPayments, $paidAt);
    }

    /**
     * The answer to a bulk payment: the payments, ONE receipt for them,
     * the totals.
     *
     * @param Payment[] $createdPayments
     */
    private function bulkResult(array $createdPayments, $paidAt): array
    {
        /*
        |--------------------------------------------------------------------------
        | Build Payment Data
        |--------------------------------------------------------------------------
        */

        $paymentData = [];

        foreach ($createdPayments as $payment) {
            $paymentData[] = $this->dataBuilder
                ->payment($payment);
        }

        /*
        |--------------------------------------------------------------------------
        | ONE Bulk Receipt
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | ReceiptService::bulk() calls ->load() internally, so it requires
        | an Eloquent Collection (NOT a base Support Collection).
        |
        | collect($array) creates Illuminate\Support\Collection which does
        | NOT have ->load() → "Method Illuminate\Support\Collection::load
        | does not exist."
        |
        | Using Eloquent\Collection here fixes that.
        |
        */

        $receipt = $this->receiptService
            ->bulk(
                new \Illuminate\Database\Eloquent\Collection(
                    $createdPayments
                )
            );

        /*
        |--------------------------------------------------------------------------
        | Calculate Summary
        |--------------------------------------------------------------------------
        */

        $totalFinalFee = 0;
        $totalDiscount = 0;
        $totalPaid = 0;

        foreach ($createdPayments as $payment) {

            $totalFinalFee +=
                (float) $payment
                    ->enrollment
                    ->final_fee;

            $totalDiscount +=
                (float) $payment
                    ->discount_amount;

            $totalPaid +=
                (float) $payment
                    ->amount;
        }

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return [
            'payments' => $paymentData,

            'receipt' => $receipt,

            'count' => count(
                $createdPayments
            ),

            'total_final_fee' => round(
                $totalFinalFee,
                2
            ),

            'total_discount' => round(
                $totalDiscount,
                2
            ),

            'total_paid' => round(
                $totalPaid,
                2
            ),

            'paid_at' => $paidAt->format(
                'Y-m-d H:i:s'
            ),
        ];
    }

    /**
     * Save ONE payment taken without internet (offline payments), with the
     * time the money was taken and the cashier who took it. The same
     * checks as a payment taken online (enrollment, fee, month not paid).
     * No SMS is sent for it.
     *
     * Throws DuplicateLocalPayment when it is saved already, and
     * RuntimeException / InvalidArgumentException when it cannot be saved
     * (it then waits for the admin as a sync problem).
     */
    public function saveOffline(array $data, \Illuminate\Support\Carbon $paidAt, ?int $userId): Payment
    {
        $existing = Payment::query()->where('local_uuid', $data['local_uuid'])->first();
        if ($existing) {
            throw new DuplicateLocalPayment('This payment was already saved.');
        }

        // the student may have been made inactive since: the money was
        // taken, so the payment is still saved
        $student = \App\Models\Student::query()
            ->where(fn ($q) => $q->where('custom_id', trim((string) $data['code']))->orWhere('temporary_qr_code', trim((string) $data['code'])))
            ->first();

        if (!$student) {
            throw new \RuntimeException('Student ' . $data['code'] . ' was not found.');
        }

        // a class added offline (no enrollment id on the phone): found by
        // the class and category, after the enrollment was saved
        if ((int) $data['enrollment_id'] <= 0 && !empty($data['student_class_id']) && !empty($data['class_category_fee_id'])) {
            $data['enrollment_id'] = (int) \App\Models\StudentClassEnrollment::query()
                ->where('student_id', $student->id)
                ->where('student_class_id', $data['student_class_id'])
                ->where('class_category_fee_id', $data['class_category_fee_id'])
                ->value('id');
        }

        $payment = DB::transaction(function () use ($data, $paidAt, $userId, $student) {
            $enrollment = $this->studentFinder->findEnrollment($student, (int) $data['enrollment_id']);

            if (!$enrollment) {
                throw new \RuntimeException('The class of this payment is not active for the student any more.');
            }

            $this->applyFeeOption($enrollment, $data['fee_option_id'] ?? null);

            return $this->paymentMarker->mark($student, $enrollment, [
                'paid_at' => $paidAt,
                'user_id' => $userId,
            ] + $data);
        });

        // no SMS for payments taken without internet (they arrive late)
        return $payment;
    }

    /**
     * Send payment notifications.
     *
     * PaymentNotificationService handles:
     *
     * FCM:
     *     Active student devices only.
     *
     * SMS:
     *     Guardian mobile.
     */
    private function queueNotification(
        Payment $payment
    ): void {
        /*
        |--------------------------------------------------------------------------
        | Load Required Relationships
        |--------------------------------------------------------------------------
        */

        $payment->load([
            'student',
            'enrollment.studentClass.teacher',
            'enrollment.studentClass.subject',
            'enrollment.studentClass.grade',
            'enrollment.classCategoryFee.category',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Send Notifications
        |--------------------------------------------------------------------------
        */

        $this->notificationService
            ->sendSuccess($payment);
    }

    /**
     * The fee option the cashier picked in the payment popup becomes the
     * student's option for this class (from now on), when it is another one.
     * Runs inside the payment's transaction: no payment, no change.
     */
    private function applyFeeOption(StudentClassEnrollment $enrollment, $optionId): void
    {
        if ($optionId === null || $optionId === '') {
            return;
        }

        $optionId = (int) $optionId;

        if ($optionId === (int) $enrollment->class_category_fee_option_id && is_null($enrollment->custom_fee)) {
            return;
        }

        $option = DB::table('class_category_fee_options')
            ->where('id', $optionId)
            ->where('class_category_fee_id', $enrollment->class_category_fee_id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->first(['id', 'label']);

        if (!$option) {
            throw new \InvalidArgumentException('This fee option is not one of this class\'s fee options.');
        }

        $from = optional($enrollment->classCategoryFeeOption)->label;

        $enrollment->forceFill([
            'class_category_fee_option_id' => $option->id,
            'custom_fee' => null,
        ])->save();

        $enrollment->unsetRelation('classCategoryFeeOption');
        $enrollment->load('classCategoryFeeOption');

        Log::info('Fee option changed at payment.', [
            'enrollment_id' => $enrollment->id,
            'from' => $from,
            'to' => $option->label,
            'user_id' => auth()->id(),
        ]);
    }
}
