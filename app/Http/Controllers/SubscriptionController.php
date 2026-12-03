<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SubscriptionController extends Controller
{
    public function __construct(
        protected SubscriptionService $subscriptionService
    ) {}

    public function index(Request $request): View
    {
        $query = Subscription::with(['customer', 'product', 'bundle'])->latest();

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->whereHas('customer', function ($q) use ($s) {
                $q->where('name', 'LIKE', "%{$s}%")
                  ->orWhere('email', 'LIKE', "%{$s}%");
            });
        }

        $subscriptions = $query->paginate(15)->withQueryString();

        $counts = \Illuminate\Support\Facades\Cache::remember('subscription_summary_counts', 120, function () {
            $row = Subscription::selectRaw("
                COUNT(*) as all_count,
                COUNT(CASE WHEN status = '" . Subscription::STATUS_ACTIVE . "' THEN 1 END) as active_count,
                COUNT(CASE WHEN status = '" . Subscription::STATUS_PAUSED . "' THEN 1 END) as paused_count,
                COUNT(CASE WHEN status = '" . Subscription::STATUS_CANCELLED . "' THEN 1 END) as cancelled_count
            ")->first();

            return [
                'all' => (int) ($row->all_count ?? 0),
                'active' => (int) ($row->active_count ?? 0),
                'paused' => (int) ($row->paused_count ?? 0),
                'cancelled' => (int) ($row->cancelled_count ?? 0),
            ];
        });

        return view('subscriptions.index', compact('subscriptions', 'counts'));
    }

    public function show(Subscription $subscription): View
    {
        $subscription->load(['customer', 'product', 'bundle', 'sales' => fn($q) => $q->latest()->limit(10)]);
        return view('subscriptions.show', compact('subscription'));
    }

    public function pause(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->pause($subscription);
        \Illuminate\Support\Facades\Cache::forget('subscription_summary_counts');
        return back()->with('success', "Subscription #{$subscription->id} has been paused.");
    }

    public function resume(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->resume($subscription);
        \Illuminate\Support\Facades\Cache::forget('subscription_summary_counts');
        return back()->with('success', "Subscription #{$subscription->id} has been resumed.");
    }

    public function cancel(Request $request, Subscription $subscription): RedirectResponse
    {
        $reason = $request->input('reason', 'Cancelled by administrator');
        $this->subscriptionService->cancel($subscription, $reason);
        \Illuminate\Support\Facades\Cache::forget('subscription_summary_counts');
        return back()->with('success', "Subscription #{$subscription->id} has been cancelled.");
    }

    public function triggerRenewals(): RedirectResponse
    {
        $results = $this->subscriptionService->processRenewals();
        return back()->with(
            'success',
            "Renewal batch completed: {$results['succeeded']} renewed, {$results['failed']} failed."
        );
    }
}

