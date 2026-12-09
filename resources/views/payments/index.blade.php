@extends('layouts.app')

@section('title', 'Bakong KHQR & Payment History')

@section('content')
<x-page-header
    title="Bakong KHQR & Payment History"
    description="Real-time Bakong KHQR settlement ledger, transaction hashes, and verification audit trail."
    :breadcrumbs="['Sales History' => route('sales.index'), 'Payments' => '']">
    <x-slot:actions>
        <span class="badge {{ $bakongConfigured ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-warning-subtle text-warning border border-warning-subtle' }} px-3 py-2 d-inline-flex align-items-center gap-1.5">
            <i class="bi bi-qr-code-scan"></i>
            <span>Bakong {{ strtoupper($bakongEnv) }} {{ $bakongConfigured ? 'Connected' : 'Credentials Needed' }}</span>
        </span>
        <a href="{{ route('sales.index') }}" class="btn btn-sm btn-skincare-outline">
            <i class="bi bi-receipt me-1"></i> Sales Ledger
        </a>
    </x-slot:actions>
</x-page-header>

<!-- Status KPI Summary Pills -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index') }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ empty($filters['status']) ? 'border-success shadow-sm' : '' }}">
                <div class="text-muted small">All Payments</div>
                <div class="fs-4 fw-bold text-dark">{{ number_format($kpis['all']) }}</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index', ['status' => 'paid']) }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ ($filters['status'] ?? '') === 'paid' ? 'border-success shadow-sm' : '' }}">
                <div class="text-success small fw-semibold">Successful</div>
                <div class="fs-4 fw-bold text-success">{{ number_format($kpis['paid']) }}</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index', ['status' => 'pending']) }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ ($filters['status'] ?? '') === 'pending' ? 'border-warning shadow-sm' : '' }}">
                <div class="text-warning small fw-semibold">Pending</div>
                <div class="fs-4 fw-bold text-warning">{{ number_format($kpis['pending']) }}</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index', ['status' => 'failed']) }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ ($filters['status'] ?? '') === 'failed' ? 'border-danger shadow-sm' : '' }}">
                <div class="text-danger small fw-semibold">Failed</div>
                <div class="fs-4 fw-bold text-danger">{{ number_format($kpis['failed']) }}</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index', ['status' => 'expired']) }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ ($filters['status'] ?? '') === 'expired' ? 'border-secondary shadow-sm' : '' }}">
                <div class="text-secondary small fw-semibold">Expired</div>
                <div class="fs-4 fw-bold text-secondary">{{ number_format($kpis['expired']) }}</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-2">
        <a href="{{ route('payments.index', ['status' => 'cancelled']) }}" class="text-decoration-none">
            <div class="card-skincare p-3 h-100 {{ ($filters['status'] ?? '') === 'cancelled' ? 'border-secondary shadow-sm' : '' }}">
                <div class="text-muted small fw-semibold">Cancelled</div>
                <div class="fs-4 fw-bold text-muted">{{ number_format($kpis['cancelled']) }}</div>
            </div>
        </a>
    </div>
</div>

<!-- Filter Panel -->
<div class="card-skincare p-3 mb-4">
    <form action="{{ route('payments.index') }}" method="GET">
        <div class="row g-2 align-items-center">
            <div class="col-12 col-md-4">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-white border-end-0 text-muted">
                        <i class="bi bi-search"></i>
                    </span>
                    <input type="text"
                           name="search"
                           class="form-control border-start-0"
                           placeholder="Search invoice, customer, ref, MD5, or tx hash..."
                           value="{{ $filters['search'] ?? '' }}">
                </div>
            </div>

            <div class="col-6 col-md-2">
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="paid" {{ ($filters['status'] ?? '') === 'paid' ? 'selected' : '' }}>Successful (Paid)</option>
                    <option value="pending" {{ ($filters['status'] ?? '') === 'pending' ? 'selected' : '' }}>Pending</option>
                    <option value="failed" {{ ($filters['status'] ?? '') === 'failed' ? 'selected' : '' }}>Failed</option>
                    <option value="expired" {{ ($filters['status'] ?? '') === 'expired' ? 'selected' : '' }}>Expired</option>
                    <option value="cancelled" {{ ($filters['status'] ?? '') === 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                </select>
            </div>

            <div class="col-6 col-md-2">
                <select name="currency" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Currencies</option>
                    <option value="USD" {{ ($filters['currency'] ?? '') === 'USD' ? 'selected' : '' }}>USD ($)</option>
                    <option value="KHR" {{ ($filters['currency'] ?? '') === 'KHR' ? 'selected' : '' }}>KHR (៛)</option>
                </select>
            </div>

            <div class="col-6 col-md-2">
                <select name="date_preset" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Dates</option>
                    <option value="today" {{ ($filters['date_preset'] ?? '') === 'today' ? 'selected' : '' }}>Today</option>
                    <option value="7days" {{ ($filters['date_preset'] ?? '') === '7days' ? 'selected' : '' }}>Last 7 Days</option>
                    <option value="this_month" {{ ($filters['date_preset'] ?? '') === 'this_month' ? 'selected' : '' }}>This Month</option>
                </select>
            </div>

            <div class="col-12 col-md-auto ms-auto d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-skincare-primary">
                    <i class="bi bi-funnel"></i> Filter
                </button>
                @if(request()->hasAny(['search', 'status', 'payment_method', 'currency', 'date_preset']))
                    <a href="{{ route('payments.index') }}" class="btn btn-sm btn-skincare-outline">
                        <i class="bi bi-arrow-counterclockwise"></i> Reset
                    </a>
                @endif
            </div>
        </div>
    </form>
</div>

<!-- Payment Ledger Table -->
<x-card :noPadding="true" title="Payment Transactions" badge="{{ $payments->total() }} records">
    <div class="table-responsive">
        <table class="table table-skincare align-middle mb-0">
            <thead>
                <tr>
                    <th class="ps-4">Payment ID</th>
                    <th>Order ID</th>
                    <th>Customer</th>
                    <th>Method</th>
                    <th>Amount</th>
                    <th>Currency</th>
                    <th>Tx Reference</th>
                    <th>Tx Hash</th>
                    <th>Status</th>
                    <th>Date</th>
                    <th class="pe-4 text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payments as $payment)
                <tr>
                    <td class="ps-4 fw-bold font-monospace small">#PAY-{{ $payment->id }}</td>
                    <td>
                        @if($payment->sale)
                            <a href="{{ route('sales.show', $payment->sale_id) }}" class="fw-bold font-monospace text-decoration-none text-dark">
                                {{ $payment->sale->invoice_number }}
                            </a>
                        @else
                            <span class="text-muted small">Order #{{ $payment->sale_id }}</span>
                        @endif
                    </td>
                    <td>
                        @if($payment->sale && $payment->sale->customer)
                            <div class="fw-semibold small text-dark">{{ $payment->sale->customer->name }}</div>
                            <div class="text-muted" style="font-size: 0.72rem;">{{ $payment->sale->customer->phone ?? $payment->sale->customer->email }}</div>
                        @else
                            <span class="text-muted small">Guest Customer</span>
                        @endif
                    </td>
                    <td>
                        <span class="badge bg-light text-dark border text-uppercase" style="font-size: 0.72rem;">
                            <i class="bi bi-qr-code me-1 text-danger"></i>{{ str_replace('_', ' ', $payment->payment_method) }}
                        </span>
                    </td>
                    <td class="fw-bold font-monospace">{{ $payment->getDisplayAmount() }}</td>
                    <td><span class="badge bg-light text-dark border">{{ strtoupper($payment->currency) }}</span></td>
                    <td>
                        <div class="font-monospace small text-dark">{{ $payment->transaction_reference ?? '—' }}</div>
                        @if($payment->md5)
                            <div class="font-monospace text-muted" style="font-size: 0.68rem;" title="{{ $payment->md5 }}">
                                MD5: {{ substr($payment->md5, 0, 12) }}...
                            </div>
                        @endif
                    </td>
                    <td>
                        @if($payment->transaction_hash)
                            <span class="font-monospace small text-success" title="{{ $payment->transaction_hash }}">
                                {{ substr($payment->transaction_hash, 0, 14) }}...
                            </span>
                        @else
                            <span class="text-muted small">—</span>
                        @endif
                    </td>
                    <td><x-status-badge :status="$payment->status" /></td>
                    <td class="text-muted small">
                        @if($payment->paid_at)
                            <div class="fw-semibold text-dark">{{ $payment->paid_at->format('M j, Y') }}</div>
                            <div style="font-size: 0.72rem;">{{ $payment->paid_at->format('h:i A') }} (Paid)</div>
                        @else
                            <div>{{ $payment->created_at?->format('M j, Y') }}</div>
                            <div style="font-size: 0.72rem;">{{ $payment->created_at?->format('h:i A') }}</div>
                        @endif
                    </td>
                    <td class="pe-4 text-end">
                        <div class="d-inline-flex gap-1">
                            @if($payment->payment_gateway === 'bakong_khqr' && in_array($payment->status, ['pending', 'processing', 'expired'], true))
                                <form action="{{ route('payments.verify', $payment) }}" method="POST" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-success" title="Verify via Bakong Open API">
                                        <i class="bi bi-arrow-repeat"></i> Verify
                                    </button>
                                </form>
                            @endif
                            @if($payment->sale)
                                <a href="{{ route('sales.show', $payment->sale_id) }}" class="btn btn-sm btn-skincare-outline" title="View Order">
                                    <i class="bi bi-eye"></i>
                                </a>
                            @endif
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="11" class="text-center py-5 text-muted">
                        <i class="bi bi-qr-code fs-2 d-block mb-2 opacity-50"></i>
                        No Bakong payment transactions match your filters yet.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($payments->hasPages())
    <div class="p-3 border-top">
        {{ $payments->links() }}
    </div>
    @endif
</x-card>
@endsection
