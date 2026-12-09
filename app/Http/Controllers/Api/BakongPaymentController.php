<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bakong\CreateKhqrPaymentRequest;
use App\Http\Requests\Bakong\VerifyBakongPaymentRequest;
use App\Http\Resources\BakongPaymentResource;
use App\Http\Resources\OrderResource;
use App\Models\PaymentTransaction;
use App\Models\Sale;
use App\Services\BakongKhqrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class BakongPaymentController extends Controller
{
    public function __construct(
        protected BakongKhqrService $bakongService
    ) {}

    /**
     * Create (or return existing unexpired) dynamic Bakong KHQR payment for an order.
     */
    public function createKhqr(CreateKhqrPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sale = $this->resolveOrder(
            $validated['order_id'] ?? null,
            $validated['invoice_number'] ?? null
        );

        if (!$sale) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found.',
            ], 404);
        }

        if (!$this->authorizeOrderAccess($request, $sale, $validated['invoice_number'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you do not have permission to create a payment for this order.',
            ], 403);
        }

        try {
            $payment = $this->bakongService->createForSale($sale, (bool) ($validated['refresh'] ?? false));
            $payment->setRelation('sale', $sale);

            return response()->json([
                'success' => true,
                'message' => 'Bakong KHQR generated successfully.',
                'payment' => new BakongPaymentResource($payment),
            ], $payment->wasRecentlyCreated ? 201 : 200);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error_code' => 'bakong_not_configured',
            ], 503);
        }
    }

    /**
     * Retrieve current payment details without triggering external verification.
     */
    public function show(Request $request, PaymentTransaction $payment): JsonResponse
    {
        $payment->loadMissing('sale');
        if (!$payment->sale || !$this->authorizeOrderAccess($request, $payment->sale, $request->query('invoice_number'))) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to payment record.',
            ], 403);
        }

        if ($payment->isExpired() && $payment->status === PaymentTransaction::STATUS_PENDING) {
            $payment->status = PaymentTransaction::STATUS_EXPIRED;
            $payment->save();
        }

        return response()->json([
            'success' => true,
            'payment' => new BakongPaymentResource($payment),
        ]);
    }

    /**
     * Poll Bakong Open API and return authoritative server-verified payment status.
     */
    public function status(Request $request, PaymentTransaction $payment): JsonResponse
    {
        $payment->loadMissing('sale');
        if (!$payment->sale || !$this->authorizeOrderAccess($request, $payment->sale, $request->query('invoice_number'))) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to payment record.',
            ], 403);
        }

        $result = $this->bakongService->checkAndVerifyPayment($payment);
        $paymentResource = (new BakongPaymentResource($result['payment']))->resolve($request);

        return response()->json([
            'success' => $result['verified'],
            'verified' => $result['verified'],
            'status' => $result['status'],
            'message' => $result['message'],
            'error_code' => $result['error_code'] ?? null,
            'network_error' => $result['network_error'] ?? false,
            'payment' => $paymentResource,
            'order' => $result['verified'] ? new OrderResource($result['order']) : null,
        ]);
    }

    /**
     * Explicit verification endpoint (by payment_id or md5, with optional transaction_hash).
     */
    public function verify(VerifyBakongPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $payment = !empty($validated['payment_id'])
            ? PaymentTransaction::with('sale')->find($validated['payment_id'])
            : PaymentTransaction::with('sale')->where('md5', strtolower($validated['md5']))->first();

        if (!$payment || !$payment->sale) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'message' => 'KHQR payment record not found.',
            ], 404);
        }

        if (!$this->authorizeOrderAccess($request, $payment->sale, $validated['invoice_number'] ?? $request->query('invoice_number'))) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'message' => 'Unauthorized access to payment verification.',
            ], 403);
        }

        $result = $this->bakongService->checkAndVerifyPayment($payment, $validated['transaction_hash'] ?? null);
        $httpStatus = $result['verified'] ? 200 : ($result['status'] === PaymentTransaction::STATUS_PENDING ? 202 : 422);

        return response()->json([
            'success' => $result['verified'],
            'verified' => $result['verified'],
            'status' => $result['status'],
            'message' => $result['message'],
            'error_code' => $result['error_code'] ?? null,
            'network_error' => $result['network_error'] ?? false,
            'payment' => new BakongPaymentResource($result['payment']),
            'order' => $result['verified'] ? new OrderResource($result['order']) : null,
        ], $httpStatus);
    }

    /**
     * Expire the current pending QR and issue a fresh KHQR code for the unpaid order.
     */
    public function refresh(Request $request, PaymentTransaction $payment): JsonResponse
    {
        $payment->loadMissing('sale');
        if (!$payment->sale || !$this->authorizeOrderAccess($request, $payment->sale, $request->input('invoice_number') ?? $request->query('invoice_number'))) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you cannot refresh this payment.',
            ], 403);
        }

        try {
            $fresh = $this->bakongService->createForSale($payment->sale, true);
            $fresh->setRelation('sale', $payment->sale);

            return response()->json([
                'success' => true,
                'message' => 'New Bakong KHQR generated successfully.',
                'payment' => new BakongPaymentResource($fresh),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error_code' => 'bakong_not_configured',
            ], 503);
        }
    }

    /**
     * Cancel an unpaid pending KHQR payment session.
     */
    public function cancel(Request $request, PaymentTransaction $payment): JsonResponse
    {
        $payment->loadMissing('sale');
        if (!$payment->sale || !$this->authorizeOrderAccess($request, $payment->sale, $request->input('invoice_number') ?? $request->query('invoice_number'))) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: you cannot cancel this payment.',
            ], 403);
        }

        try {
            $cancelled = $this->bakongService->cancelPayment($payment);
            $cancelled->setRelation('sale', $payment->sale);

            return response()->json([
                'success' => true,
                'message' => 'Payment cancelled.',
                'payment' => new BakongPaymentResource($cancelled),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Authenticated customer's payment history.
     */
    public function history(Request $request): JsonResponse
    {
        $customer = $request->user();

        $payments = PaymentTransaction::with('sale')
            ->whereHas('sale', fn ($q) => $q->where('customer_id', $customer->id))
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => BakongPaymentResource::collection($payments->items()),
            'pagination' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
            ],
        ]);
    }

    protected function resolveOrder(?int $orderId, ?string $invoiceNumber): ?Sale
    {
        if ($orderId) {
            return Sale::find($orderId);
        }

        if ($invoiceNumber) {
            return Sale::where('invoice_number', trim($invoiceNumber))->first();
        }

        return null;
    }

    /**
     * Protect customer-owned orders via Sanctum identity and guest orders via invoice reference.
     */
    protected function authorizeOrderAccess(Request $request, Sale $sale, ?string $providedInvoice): bool
    {
        $customer = auth('sanctum')->user() ?? $request->user();

        if ($sale->customer_id !== null) {
            return $customer !== null && (int) $customer->id === (int) $sale->customer_id;
        }

        if ($providedInvoice !== null && trim($providedInvoice) !== '') {
            return hash_equals((string) $sale->invoice_number, trim($providedInvoice));
        }

        return false;
    }
}
