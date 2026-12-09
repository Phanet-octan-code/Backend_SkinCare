<?php

namespace App\Http\Controllers;

use App\Models\PaymentTransaction;
use App\Services\BakongKhqrService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PaymentTransactionController extends Controller
{
    public function __construct(
        protected BakongKhqrService $bakongService
    ) {}

    /**
     * Display Bakong KHQR & order payment history ledger in the admin portal.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $isCashier = $user->role === 'cashier';

        $baseQuery = PaymentTransaction::query();
        if ($isCashier) {
            $baseQuery->whereHas('sale', fn ($q) => $q->where('user_id', $user->id));
        }

        // KPI counts across scoped payments (single grouped query)
        $statusCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $kpis = [
            'all' => (int) $statusCounts->sum(),
            'paid' => (int) (($statusCounts['paid'] ?? 0) + ($statusCounts['completed'] ?? 0)),
            'pending' => (int) (($statusCounts['pending'] ?? 0) + ($statusCounts['processing'] ?? 0)),
            'failed' => (int) ($statusCounts['failed'] ?? 0),
            'expired' => (int) ($statusCounts['expired'] ?? 0),
            'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
        ];

        $query = PaymentTransaction::with(['sale.customer'])
            ->latest();

        if ($isCashier) {
            $query->whereHas('sale', fn ($q) => $q->where('user_id', $user->id));
        }

        // Status filter
        if ($request->filled('status')) {
            $status = strtolower(trim((string) $request->input('status')));
            if ($status === 'paid' || $status === 'successful') {
                $query->whereIn('status', [PaymentTransaction::STATUS_PAID, PaymentTransaction::STATUS_COMPLETED]);
            } elseif ($status === 'pending') {
                $query->whereIn('status', [PaymentTransaction::STATUS_PENDING, PaymentTransaction::STATUS_PROCESSING]);
            } else {
                $query->where('status', $status);
            }
        }

        // Payment method / currency filter
        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->input('payment_method'));
        }

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper((string) $request->input('currency')));
        }

        // Date preset filter
        if ($request->filled('date_preset')) {
            $preset = $request->input('date_preset');
            if ($preset === 'today') {
                $query->whereDate('created_at', Carbon::today());
            } elseif ($preset === '7days') {
                $query->whereBetween('created_at', [Carbon::now()->subDays(6)->startOfDay(), Carbon::now()->endOfDay()]);
            } elseif ($preset === 'this_month') {
                $query->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()]);
            }
        }

        // Search across invoice #, customer, transaction reference, md5, transaction_hash
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('transaction_reference', 'LIKE', "%{$search}%")
                    ->orWhere('md5', 'LIKE', "%{$search}%")
                    ->orWhere('transaction_hash', 'LIKE', "%{$search}%")
                    ->orWhere('external_ref', 'LIKE', "%{$search}%")
                    ->orWhereHas('sale', function ($sq) use ($search) {
                        $sq->where('invoice_number', 'LIKE', "%{$search}%")
                            ->orWhereHas('customer', function ($cq) use ($search) {
                                $cq->where('name', 'LIKE', "%{$search}%")
                                    ->orWhere('phone', 'LIKE', "%{$search}%")
                                    ->orWhere('email', 'LIKE', "%{$search}%");
                            });
                    });
            });
        }

        $payments = $query->paginate(15)->withQueryString();

        return view('payments.index', [
            'payments' => $payments,
            'kpis' => $kpis,
            'bakongConfigured' => $this->bakongService->isMerchantConfigured() && $this->bakongService->hasApiToken(),
            'bakongEnv' => config('bakong.env', 'sit'),
            'filters' => $request->only(['search', 'status', 'payment_method', 'currency', 'date_preset']),
        ]);
    }

    /**
     * Trigger manual server-side verification against Bakong Open API from admin ledger.
     */
    public function verify(PaymentTransaction $payment): RedirectResponse
    {
        $user = Auth::user();
        $payment->loadMissing('sale');

        if ($user->role === 'cashier' && $payment->sale && $payment->sale->user_id !== $user->id) {
            abort(403, 'Unauthorized access to verify another cashier payment.');
        }

        $result = $this->bakongService->checkAndVerifyPayment($payment);

        if ($result['verified']) {
            return redirect()->back()->with('success', "Payment #{$payment->id} verified & order confirmed via Bakong.");
        }

        return redirect()->back()->with('warning', $result['message'] ?? 'Payment could not be verified yet.');
    }
}
