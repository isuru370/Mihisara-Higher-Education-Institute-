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

        return ['paid' => $paid, 'deleted' => $deleted];
    }

    /** IDs are looked up without case or spaces (as the scanner types them). */
    public function key(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }
}
