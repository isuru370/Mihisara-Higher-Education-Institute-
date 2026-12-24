<?php

namespace App\Http\Controllers\Admin\NewPayment;

use App\Http\Controllers\Controller;
use App\Services\NewPayment\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService
    ) {
    }

    /**
     * Show New Payment page.
     *
     * GET /admin/new-payment
     */
    /** Step 1: scan / type the student ID. */
    public function index()
    {
        return view('admin.new-payment.index');
    }

    /** Step 2: the student's classes and months to pay. */
    public function student(Request $request, string $code)
    {
        return view('admin.new-payment.student', [
            'code' => trim($code),
            'markMethod' => $request->query('m') === 'qr_web' ? 'qr_web' : 'manual_web',
        ]);
    }

    /**
     * Read student payment information.
     *
     * POST /admin/new-payment/read
     */
    public function read(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:100',
            ],
        ]);

        try {
            $data = $this->paymentService->read(
                $validated['code']
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Student payment information loaded successfully.',
                'data' => $data,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 404);
        } catch (\Throwable $e) {
            Log::error(
                'Admin new payment read failed.',
                [
                    'code' => $validated['code'] ?? null,
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => 'error',
                'message' => 'Unable to load student payment information.',
            ], 500);
        }
    }

    /**
     * Store one payment.
     *
     * POST /admin/new-payment/pay
     */
    public function pay(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:100',
            ],

            'enrollment_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'amount' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'payment_month' => [
                'required',
                'date',
            ],

            'mark_method' => [
                'required',
                'in:qr_mobile,qr_web,manual_mobile,manual_web',
            ],

            'payment_method' => [
                'nullable',
                'in:cash,card,bank_transfer,online,cheque,other',
            ],

            'discount_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'reference_number' => [
                'nullable',
                'string',
                'max:100',
            ],

            'note' => [
                'nullable',
                'string',
            ],

            // the fee option picked in the popup (kept for the class)
            'fee_option_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        try {
            $data = $this->paymentService->pay(
                $validated
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Payment completed successfully.',
                'data' => $data,
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 409);
        } catch (\Throwable $e) {
            Log::error(
                'Admin new payment failed.',
                [
                    'code' =>
                        $validated['code'] ?? null,

                    'enrollment_id' =>
                        $validated['enrollment_id'] ?? null,

                    'error' =>
                        $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => 'error',
                'message' => 'Payment could not be completed.',
            ], 500);
        }
    }

    /**
     * Store multiple payments.
     *
     * POST /admin/new-payment/bulk-pay
     */
    public function bulkPay(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payments' => [
                'required',
                'array',
                'min:1',
            ],

            'payments.*.code' => [
                'required',
                'string',
                'max:100',
            ],

            'payments.*.enrollment_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'payments.*.amount' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'payments.*.payment_month' => [
                'required',
                'date',
            ],

            'payments.*.mark_method' => [
                'required',
                'in:qr_mobile,qr_web,manual_mobile,manual_web',
            ],

            'payments.*.payment_method' => [
                'nullable',
                'in:cash,card,bank_transfer,online,cheque,other',
            ],

            'payments.*.discount_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'payments.*.reference_number' => [
                'nullable',
                'string',
                'max:100',
            ],

            'payments.*.note' => [
                'nullable',
                'string',
            ],

            // the browser's id for the payment: sent twice, saved once
            'payments.*.local_uuid' => [
                'nullable',
                'uuid',
            ],

            // the fee option picked in the popup (kept for the class)
            'payments.*.fee_option_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        try {
            $data = $this->paymentService->bulkPay(
                $validated['payments']
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Bulk payment completed successfully.',
                'data' => $data,
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 409);
        } catch (\Throwable $e) {
            Log::error(
                'Admin new bulk payment failed.',
                [
                    'payment_count' =>
                        count($validated['payments'] ?? []),

                    'error' =>
                        $e->getMessage(),
                ]
            );

            return response()->json([
                'status' => 'error',
                'message' => 'Bulk payment could not be completed.',
            ], 500);
        }
    }
}