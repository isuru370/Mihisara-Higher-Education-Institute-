<?php

namespace App\Http\Controllers\Admin\Payment;

use App\Http\Controllers\Controller;
use App\Services\NewPayment\DuplicateLocalPayment;
use App\Services\NewPayment\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Payment Sync Problems: payments taken without internet that could not
 * be saved when they reached the server (the month was paid on another
 * computer, the class is not active, ...). The money was taken, so the
 * admin decides: pay another month with it, or mark it refunded / done.
 */
class OfflineSyncProblemController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status') === 'resolved' ? 'resolved' : 'open';

        $rows = DB::table('offline_payment_conflicts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('users as r', 'r.id', '=', 'c.resolved_by')
            ->leftJoin('payments as p', 'p.id', '=', 'c.resolved_payment_id')
            ->where('c.status', $status)
            ->orderByDesc('c.paid_at')
            ->select('c.*', 'u.name as cashier', 'r.name as resolved_by_name', 'p.receipt_number as resolved_receipt', 'p.payment_month as resolved_month')
            ->paginate(50)
            ->withQueryString();

        return view('admin.payment.sync-problems', [
            'rows' => $rows,
            'status' => $status,
            'openCount' => DB::table('offline_payment_conflicts')->where('status', 'open')->count(),
            'isAdmin' => $this->isAdmin(),
        ]);
    }

    /**
     * Use the money for another month of the same class: the payment is
     * saved for that month (its time, cashier and offline receipt kept).
     */
    public function payMonth(Request $request, int $id, PaymentService $payments): JsonResponse
    {
        abort_unless($this->isAdmin(), 403, 'Only an admin can fix a sync problem.');

        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $conflict = $this->open($id);
        abort_if(($conflict->type ?? 'payment') !== 'payment', 422, 'This is attendance, not a payment.');
        $row = json_decode($conflict->payload, true) ?: [];
        $row['payment_month'] = $validated['month'] . '-01';
        // a new id: the first one was never saved
        $row['local_uuid'] = (string) Str::uuid();
        $row['note'] = trim(($row['note'] ?? '') . ' (offline ' . $conflict->offline_receipt_no . ', moved from '
            . Carbon::parse($conflict->payment_month)->format('M Y') . ')');

        try {
            $payment = $payments->saveOffline($row, Carbon::parse($conflict->paid_at), $conflict->user_id);
        } catch (DuplicateLocalPayment $e) {
            return response()->json(['status' => 'error', 'message' => 'This payment was already saved.'], 409);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $this->resolve($conflict->id, 'moved', 'Paid for ' . Carbon::parse($row['payment_month'])->format('M Y') . ' instead.', $payment->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Saved for ' . Carbon::parse($row['payment_month'])->format('M Y') . ': receipt ' . $payment->receipt_number . '.',
        ]);
    }

    /** The money was given back, or the problem was handled another way. */
    public function close(Request $request, int $id): JsonResponse
    {
        abort_unless($this->isAdmin(), 403, 'Only an admin can fix a sync problem.');

        $validated = $request->validate([
            'resolution' => ['required', 'in:refunded,other'],
            'note' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'note.required' => 'Write what was done (for example: Rs. 2,500 given back to the parent).',
        ]);

        $conflict = $this->open($id);
        $this->resolve($conflict->id, $validated['resolution'], $validated['note']);

        return response()->json(['status' => 'success', 'message' => 'Marked as done.']);
    }

    private function open(int $id): object
    {
        $conflict = DB::table('offline_payment_conflicts')->where('id', $id)->first();

        abort_unless($conflict, 404, 'Sync problem not found.');
        abort_if($conflict->status !== 'open', 409, 'This problem is already fixed.');

        return $conflict;
    }

    private function resolve(int $id, string $resolution, string $note, ?int $paymentId = null): void
    {
        DB::table('offline_payment_conflicts')->where('id', $id)->update([
            'status' => 'resolved',
            'resolution' => $resolution,
            'resolution_note' => mb_substr($note, 0, 500),
            'resolved_payment_id' => $paymentId,
            'resolved_by' => auth()->id(),
            'resolved_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function isAdmin(): bool
    {
        $role = strtoupper((string) optional(optional(auth()->user())->userType)->code);

        return in_array($role, ['SUPER_ADMIN', 'ADMIN'], true);
    }
}
