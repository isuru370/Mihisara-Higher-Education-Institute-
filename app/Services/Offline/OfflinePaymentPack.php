<?php

namespace App\Services\Offline;

use App\Models\Student;
use App\Services\NewPayment\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The offline copy of the payment screen: for every active student the
 * same data the screen reads online (classes, fees, fee options, paid
 * months, attendance), without phone numbers.
 *
 * Built in the background (scheduler, every 10 minutes) into one gzip
 * file; every payment computer downloads it when it changes. Payments
 * made after the build come with changes().
 */
class OfflinePaymentPack
{
    /** Left out of the copy: it is kept on the computers. */
    private const PRIVATE_FIELDS = ['mobile', 'guardian_mobile', 'guardian_name'];

    public function __construct(protected PaymentService $payments)
    {
    }

    public function path(): string
    {
        return storage_path('app/offline/payment-pack.json.gz');
    }

    /** {version, built_at, students} of the last build, or null. */
    public function meta(): ?array
    {
        $file = storage_path('app/offline/payment-pack.meta.json');

        if (!File::exists($file)) {
            return null;
        }

        return json_decode(File::get($file), true) ?: null;
    }

    /**
     * Build the copy. Returns its meta. A student whose data cannot be
     * read is left out (logged); the rest is still built.
     */
    public function build(): array
    {
        $startedAt = now();
        $students = [];
        $aliases = [];

        Student::query()
            ->where('is_active', true)
            ->with('grade')
            ->orderBy('id')
            ->chunkById(200, function ($chunk) use (&$students, &$aliases) {
                foreach ($chunk as $student) {
                    try {
                        $data = $this->payments->readStudent($student);
                    } catch (\Throwable $e) {
                        Log::warning('Offline pack: student left out', ['student_id' => $student->id, 'error' => $e->getMessage()]);
                        continue;
                    }

                    foreach (self::PRIVATE_FIELDS as $field) {
                        unset($data['student'][$field]);
                    }

                    $key = $this->key($student->custom_id);
                    $students[$key] = $data;

                    if ($student->temporary_qr_code) {
                        $aliases[$this->key($student->temporary_qr_code)] = $key;
                    }
                }
            });

        $meta = [
            // payments after this time come with changes()
            'version' => $startedAt->format('Y-m-d\TH:i:s.uP'),
            'built_at' => $startedAt->toIso8601String(),
            'students' => count($students),
        ];

        $json = json_encode([
            'meta' => $meta,
            'students' => (object) $students,
            'aliases' => (object) $aliases,
            // offline attendance: the classes of today and tomorrow, and who
            // is marked already (both also come with changes())
            'schedules' => $this->schedules(),
            'attended' => (object) $this->attended(),
            // offline registration: what the register and add-class screens
            // read online, and the cards not given yet
            'register' => $this->registerData(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        File::ensureDirectoryExists(dirname($this->path()));

        // write next to it, then swap: a computer never gets half a file
        $tmp = $this->path() . '.tmp';
        File::put($tmp, gzencode($json, 6));
        File::move($tmp, $this->path());
        File::put(storage_path('app/offline/payment-pack.meta.json'), json_encode($meta));

        return $meta;
    }

    /**
     * What changed since a time: months paid (any computer, online or
     * synced) and payments deleted. The computer applies them to its copy.
     */
    public function changes(string $since): array
    {
        $since = \Illuminate\Support\Carbon::parse($since);

        $paid = DB::table('payments')
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->limit(5000)
            ->get(['student_class_enrollment_id', 'payment_month', 'receipt_number', 'paid_at'])
            ->map(fn ($row) => [
                'enrollment_id' => (int) $row->student_class_enrollment_id,
                'month' => substr((string) $row->payment_month, 0, 7),
                'receipt' => $row->receipt_number,
                'date' => substr((string) $row->paid_at, 0, 10),
            ])
            ->all();

        $deleted = DB::table('payment_deletions')
            ->where('deleted_at', '>=', $since)
            ->get(['student_class_enrollment_id', 'payment_month'])
            ->map(fn ($row) => [
                'enrollment_id' => (int) $row->student_class_enrollment_id,
                'month' => substr((string) $row->payment_month, 0, 7),
            ])
            ->all();

        return [
            'paid' => $paid,
            'deleted' => $deleted,
            // the whole list each time (small): a class cancelled or moved
            // is seen at once
            'schedules' => $this->schedules(),
            // cards given since (on another device): not offered offline
            'cards_used' => DB::table('student_cards')
                ->where('status', '!=', 'available')
                ->where('updated_at', '>=', $since)
                ->limit(5000)
                ->pluck('qr_code')
                ->map(fn ($q) => strtoupper((string) $q))
                ->all(),
            'attended' => DB::table('student_attendances')
                ->whereNull('deleted_at')
                ->where('created_at', '>=', $since)
                ->limit(5000)
                ->get(['student_id', 'class_schedule_id'])
                ->map(fn ($row) => ['student_id' => (int) $row->student_id, 'class_schedule_id' => (int) $row->class_schedule_id])
                ->all(),
        ];
    }

    /**
     * The classes of today and tomorrow that take attendance (scheduled
     * or ongoing, active), as the attendance scan shows them.
     */
    public function schedules(): array
    {
        return DB::table('class_schedules as s')
            ->leftJoin('student_classes as c', 'c.id', '=', 's.student_class_id')
            ->leftJoin('teachers as t', 't.id', '=', 'c.teacher_id')
            ->leftJoin('subjects as sub', 'sub.id', '=', 'c.subject_id')
            ->leftJoin('grades as g', 'g.id', '=', 'c.grade_id')
            ->leftJoin('class_category_fees as f', 'f.id', '=', 's.class_category_fee_id')
            ->leftJoin('class_categories as cat', 'cat.id', '=', 'f.class_category_id')
            ->leftJoin('class_halls as h', 'h.id', '=', 's.class_hall_id')
            ->whereBetween('s.class_date', [today()->toDateString(), today()->addDay()->toDateString()])
            ->whereIn('s.status', ['scheduled', 'ongoing'])
            ->where('s.is_active', true)
            ->orderBy('s.class_date')
            ->orderBy('s.start_time')
            ->get([
                's.id', 's.student_class_id', 's.class_category_fee_id', 's.class_date', 's.start_time', 's.end_time',
                'h.hall_name', 'c.class_name', 't.full_name as teacher', 'sub.subject_name', 'g.grade_name', 'cat.category_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'student_class_id' => (int) $row->student_class_id,
                'class_category_fee_id' => (int) $row->class_category_fee_id,
                'class_date' => substr((string) $row->class_date, 0, 10),
                'start_time' => $row->start_time,
                'end_time' => $row->end_time,
                'hall' => $row->hall_name,
                'class' => [
                    'id' => (int) $row->student_class_id,
                    'class_name' => $row->class_name,
                    'teacher' => $row->teacher,
                    'subject' => $row->subject_name,
                    'grade' => $row->grade_name,
                    'category' => $row->category_name,
                ],
            ])
            ->all();
    }

    /**
     * For registering without internet: grades, admissions, the classes
     * of each grade (the add-class screen's data), and the cards not
     * given yet.
     */
    public function registerData(): array
    {
        $grades = \App\Models\Grade::query()->where('is_active', true)->orderBy('id', 'desc')->get(['id', 'grade_name']);

        $classes = [];
        foreach ($grades as $grade) {
            try {
                $classes[(string) $grade->id] = app(\App\Http\Controllers\API\StudentClassController::class)
                    ->fetchStudentClass((int) $grade->id)
                    ->getData(true);
            } catch (\Throwable $e) {
                Log::warning('Offline pack: classes of a grade left out', ['grade_id' => $grade->id, 'error' => $e->getMessage()]);
            }
        }

        return [
            'grades' => $grades->map(fn ($g) => ['id' => $g->id, 'grade_name' => $g->grade_name])->all(),
            'admissions' => DB::table('admissions')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'amount'])
                ->map(fn ($a) => ['id' => (int) $a->id, 'name' => $a->name, 'amount' => (float) $a->amount])->all(),
            'classes_by_grade' => (object) $classes,
            'cards' => DB::table('student_cards')->where('status', 'available')->whereNull('student_id')
                ->orderBy('qr_code')->pluck('qr_code')->map(fn ($q) => strtoupper((string) $q))->all(),
        ];
    }

    /** student_id => [class_schedule_id, ...] marked today. */
    private function attended(): array
    {
        $marked = [];

        DB::table('student_attendances as a')
            ->join('class_schedules as s', 's.id', '=', 'a.class_schedule_id')
            ->whereNull('a.deleted_at')
            ->whereBetween('s.class_date', [today()->toDateString(), today()->addDay()->toDateString()])
            ->get(['a.student_id', 'a.class_schedule_id'])
            ->each(function ($row) use (&$marked) {
                $marked[(int) $row->student_id][] = (int) $row->class_schedule_id;
            });

        return $marked;
    }

    /** IDs are looked up without case or spaces (as the scanner types them). */
    public function key(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }
}
