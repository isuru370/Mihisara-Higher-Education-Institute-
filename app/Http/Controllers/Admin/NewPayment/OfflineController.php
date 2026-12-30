<?php

namespace App\Http\Controllers\Admin\NewPayment;

use App\Http\Controllers\Controller;
use App\Services\Offline\OfflinePaymentPack;
use App\Services\Offline\OfflineAttendanceSync;
use App\Services\Offline\OfflinePaymentSync;
use App\Services\Offline\OfflineRegistrationSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Offline payments: the browser keeps a copy of the payment screen and
 * of every active student (no phone numbers), so the cashier can go on
 * when the internet is down.
 */
class OfflineController extends Controller
{
    public function __construct(protected OfflinePaymentPack $pack)
    {
    }

    /**
     * The service worker (public: it has no data). It keeps the payment
     * pages and their CSS / JS so they open without internet.
     */
    public function serviceWorker(): Response
    {
        return response()
            ->view('admin.new-payment.offline-sw')
            ->header('Content-Type', 'application/javascript; charset=utf-8')
            ->header('Cache-Control', 'no-cache')
            ->header('Service-Worker-Allowed', rtrim(parse_url(route('admin.new-payment.index'), PHP_URL_PATH), '/'));
    }

    /**
     * Public: is the server reachable, is this browser still logged in,
     * and which copy is the newest.
     */
    public function ping(): JsonResponse
    {
        return response()->json([
            'online' => true,
            'logged_in' => auth()->check(),
            'pack_version' => auth()->check() ? ($this->pack->meta()['version'] ?? null) : null,
            // offline payments the server could not save: the admin fixes them
            'open_problems' => auth()->check() ? DB::table('offline_payment_conflicts')->where('status', 'open')->count() : 0,
            'problems_url' => route('admin.payment-sync-problems.index'),
            'server_time' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * The app's check (logged in with its token): the newest copy, the
     * open sync problems and the server time.
     */
    public function status(): JsonResponse
    {
        return response()->json([
            'online' => true,
            'logged_in' => true,
            'pack_version' => $this->pack->meta()['version'] ?? null,
            'open_problems' => DB::table('offline_payment_conflicts')->where('status', 'open')->count(),
            'server_time' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    /** A fresh CSRF token (the page may have been open for hours). */
    public function token(): JsonResponse
    {
        return response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    /**
     * The copy (gzip). Not built yet: built now (the first time only;
     * after that the scheduler keeps it fresh).
     */
    public function pack(Request $request): Response
    {
        $meta = $this->pack->meta();

        if (!$meta || !File::exists($this->pack->path())) {
            $meta = Cache::lock('offline-payment-pack-build', 300)->block(120, fn () => $this->pack->meta() ?? $this->pack->build());
        }

        $etag = '"' . md5($meta['version']) . '"';

        if ($request->header('If-None-Match') === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        return response(File::get($this->pack->path()), 200, [
            'Content-Type' => 'application/json',
            'Content-Encoding' => 'gzip',
            'Cache-Control' => 'no-store',
            'ETag' => $etag,
            'X-Pack-Version' => $meta['version'],
        ]);
    }

    /** Months paid / payments deleted since a time (applied to the copy). */
    public function changes(Request $request): JsonResponse
    {
        $validated = $request->validate(['since' => ['required', 'date']]);

        return response()->json([
            'status' => 'success',
            'server_time' => now()->format('Y-m-d\TH:i:s.uP'),
            'data' => $this->pack->changes($validated['since']),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Payments taken without internet, sent when it is back. Each one is
     * saved, or (the month was paid on another computer, ...) kept as a
     * sync problem for the admin. The answer says which, per payment.
     */
    public function sync(Request $request, OfflinePaymentSync $sync): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.id' => ['required', 'string', 'max:64'],
            'items.*.device' => ['nullable', 'string', 'max:12'],
            'items.*.paid_at' => ['required', 'date'],
            'items.*.user_id' => ['nullable', 'integer'],
            'items.*.payments' => ['required', 'array', 'min:1'],
            'items.*.payments.*.local_uuid' => ['required', 'uuid'],
            'items.*.payments.*.offline_receipt_no' => ['required', 'string', 'max:30'],
            'items.*.payments.*.code' => ['required', 'string', 'max:100'],
            // a class added offline has no enrollment id yet (0 or less):
            // it is found by the class and category
            'items.*.payments.*.enrollment_id' => ['required', 'integer'],
            'items.*.payments.*.student_class_id' => ['nullable', 'integer', 'min:1'],
            'items.*.payments.*.class_category_fee_id' => ['nullable', 'integer', 'min:1'],
            'items.*.payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'items.*.payments.*.payment_month' => ['required', 'date'],
            'items.*.payments.*.mark_method' => ['required', 'in:qr_mobile,qr_web,manual_mobile,manual_web'],
            'items.*.payments.*.payment_method' => ['nullable', 'in:cash,card,bank_transfer,online,cheque,other'],
            'items.*.payments.*.note' => ['nullable', 'string'],
            'items.*.payments.*.fee_option_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'status' => 'success',
            'results' => $sync->sync($validated['items']),
        ]);
    }

    /**
     * Attendance marked on a phone without internet, sent when it is back.
     * The answer says, per mark, saved / kept for the admin / send again.
     */
    public function syncAttendance(Request $request, OfflineAttendanceSync $sync): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.local_uuid' => ['required', 'uuid'],
            'items.*.code' => ['required', 'string', 'max:100'],
            'items.*.class_schedule_id' => ['required', 'integer', 'min:1'],
            'items.*.attended_at' => ['required', 'date'],
            'items.*.mark_method' => ['nullable', 'in:qr_mobile,qr_web,manual_mobile,manual_web'],
            'items.*.user_id' => ['nullable', 'integer'],
            'items.*.device' => ['nullable', 'string', 'max:12'],
        ]);

        return response()->json([
            'status' => 'success',
            'results' => $sync->sync($validated['items']),
        ]);
    }

    /**
     * A student registered on a phone without internet (with the photo
     * taken offline, multipart "photo"). Saved once; before its classes
     * and payments.
     */
    public function syncRegistration(Request $request, OfflineRegistrationSync $sync): JsonResponse
    {
        $validated = $request->validate([
            'local_uuid' => ['required', 'uuid'],
            'card_qr_code' => ['required', 'string', 'max:150'],
            'initial_name' => ['required', 'string', 'max:100'],
            'guardian_mobile' => ['required', 'string', 'max:20'],
            'grade_id' => ['required', 'integer', 'exists:grades,id'],
            'gender' => ['required', 'in:male,female,other'],
            'admission_id' => ['nullable', 'integer'],
            'admission_receipt_no' => ['nullable', 'string', 'max:30'],
            'registered_at' => ['required', 'date'],
            'user_id' => ['nullable', 'integer'],
            'device' => ['nullable', 'string', 'max:12'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);

        return response()->json([
            'status' => 'success',
            'result' => $sync->register($validated, $request->file('photo')),
        ]);
    }

    /** Students added to classes on a phone without internet. */
    public function syncEnrollments(Request $request, OfflineRegistrationSync $sync): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.local_uuid' => ['required', 'uuid'],
            'items.*.code' => ['required', 'string', 'max:150'],
            'items.*.student_class_id' => ['required', 'integer', 'min:1'],
            'items.*.class_category_fee_id' => ['required', 'integer', 'min:1'],
            'items.*.class_category_fee_option_id' => ['nullable', 'integer', 'min:1'],
            'items.*.is_free_card' => ['nullable', 'boolean'],
            'items.*.custom_fee' => ['nullable', 'numeric', 'min:0'],
            'items.*.custom_fee_reason' => ['nullable', 'string', 'max:255'],
            'items.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.discount_reason' => ['nullable', 'string', 'max:255'],
            'items.*.note' => ['nullable', 'string'],
            'items.*.enrolled_at' => ['required', 'date'],
            'items.*.user_id' => ['nullable', 'integer'],
            'items.*.device' => ['nullable', 'string', 'max:12'],
        ]);

        return response()->json([
            'status' => 'success',
            'results' => $sync->enroll($validated['items']),
        ]);
    }

    /**
     * Give this computer its name for offline receipts ("PC1"). A name
     * another computer has is refused, so receipt numbers never clash.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9]+$/'],
            'claim' => ['nullable', 'string', 'max:64'],
        ], [
            'code.regex' => 'Use only letters and numbers, for example PC1.',
        ]);

        $existing = DB::table('offline_devices')->where('code', $validated['code'])->first();

        // the same computer asking again (it keeps its claim key): fine
        $claim = $validated['claim'] ?? null;
        if ($existing && (!$claim || !hash_equals((string) $existing->claim_key, $claim))) {
            return response()->json([
                'status' => 'error',
                'message' => $validated['code'] . ' is already used by another computer. Choose another name, for example PC2.',
            ], 422);
        }

        $values = [
            'user_id' => auth()->id(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'last_seen_at' => now(),
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('offline_devices')->where('id', $existing->id)->update($values);
        } else {
            DB::table('offline_devices')->insert($values + [
                'code' => $validated['code'],
                'claim_key' => $claim,
                'created_at' => now(),
            ]);
        }

        return response()->json(['status' => 'success', 'code' => $validated['code']]);
    }
}
