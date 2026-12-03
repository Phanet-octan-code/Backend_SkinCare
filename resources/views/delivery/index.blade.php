@extends('layouts.app')

@section('title', 'Cambodia Delivery & Logistics Hub')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 fw-bold text-dark mb-1">Cambodia Delivery & Logistics Hub</h1>
        <p class="text-muted small mb-0">Manage nationwide couriers, delivery rates, COD collections, and real-time package tracking.</p>
    </div>
</div>

<!-- Performance & COD KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-xl-3">
        <x-kpi-card 
            title="Total Deliveries" 
            :value="number_format($totalDeliveries)" 
            subtitle="All recorded shipments"
            icon="bi-truck" 
            color="sage" />
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <x-kpi-card 
            title="Delivered Successfully" 
            :value="number_format($deliveredCount)" 
            :subtitle="$deliverySuccessRate . '% Success Rate'"
            icon="bi-check-circle" 
            color="success" />
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <x-kpi-card 
            title="Pending COD" 
            :value="'$' . number_format($codTotalPending, 2)" 
            subtitle="Awaiting carrier remittance"
            icon="bi-hourglass-split" 
            color="warning" />
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <x-kpi-card 
            title="Collected COD" 
            :value="'$' . number_format($codTotalCollected, 2)" 
            subtitle="Settled collections"
            icon="bi-cash-stack" 
            color="info" />
    </div>
</div>

<!-- Delivery Companies & Services Grid -->
<div class="row g-4 mb-4">
    <div class="col-12 col-lg-4">
        <x-card title="Integrated Couriers" subtitle="Active Cambodia logistics partners">
            <div class="list-group list-group-flush">
                @forelse($companies as $company)
                    <div class="list-group-item d-flex justify-content-between align-items-center px-0 py-3">
                        <div>
                            <h6 class="mb-0 fw-semibold">{{ $company->name_en }}</h6>
                            <small class="text-muted">{{ $company->code }} &bull; {{ $company->services->count() }} service tiers</small>
                        </div>
                        <span class="badge {{ $company->is_active ? 'bg-success' : 'bg-secondary' }}">
                            {{ $company->is_active ? 'Active' : 'Inactive' }}
                        </span>
                    </div>
                @empty
                    <p class="text-muted small py-3 mb-0">No delivery companies registered.</p>
                @endforelse
            </div>
        </x-card>
    </div>

    <div class="col-12 col-lg-8">
        <x-card title="Recent Delivery Orders" subtitle="Live tracking and shipment status">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light text-muted small">
                        <tr>
                            <th>Tracking #</th>
                            <th>Recipient</th>
                            <th>Destination</th>
                            <th>Carrier</th>
                            <th>COD</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                        @forelse($deliveryOrders as $order)
                            <tr>
                                <td class="fw-semibold">{{ $order->tracking_number ?? 'N/A' }}</td>
                                <td>{{ $order->recipient_name }}</td>
                                <td>{{ $order->province }}</td>
                                <td>{{ $order->company->name_en ?? 'Standard' }}</td>
                                <td>{{ $order->is_cod ? '$' . number_format($order->cod_amount, 2) : 'Paid' }}</td>
                                <td>
                                    <span class="badge bg-light text-dark border">
                                        {{ ucfirst(str_replace('_', ' ', $order->status)) }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">No delivery orders recorded yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($deliveryOrders->hasPages())
                <div class="p-3 border-top">
                    {{ $deliveryOrders->links() }}
                </div>
            @endif
        </x-card>
    </div>
</div>
@endsection
