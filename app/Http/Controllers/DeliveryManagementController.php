<?php

namespace App\Http\Controllers;

use App\Data\CambodiaGeography;
use App\Models\DeliveryCompany;
use App\Models\DeliveryOrder;
use App\Models\DeliveryService;
use App\Models\Sale;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeliveryManagementController extends Controller
{
    /**
     * Display the Delivery Management Hub with 9 operational sub-modules.
     */
    public function index(Request $request): View
    {
        $companies = DeliveryCompany::with('services')->orderBy('sort_order')->get();
        $services = DeliveryService::with('company')->orderBy('delivery_company_id')->orderBy('sort_order')->get();
        
        $deliveryOrders = DeliveryOrder::with(['sale', 'company', 'service', 'trackingEvents'])
            ->latest()
            ->paginate(15);

        $provincesHierarchy = CambodiaGeography::getHierarchy();

        // COD Financial Overview
        $codTotalPending = DeliveryOrder::where('is_cod', true)
            ->whereIn('status', [
                DeliveryOrder::STATUS_ORDER_PLACED,
                DeliveryOrder::STATUS_ORDER_CONFIRMED,
                DeliveryOrder::STATUS_PICKED_UP,
                DeliveryOrder::STATUS_IN_TRANSIT,
                DeliveryOrder::STATUS_ARRIVED_HUB,
                DeliveryOrder::STATUS_ASSIGNED_DRIVER,
                DeliveryOrder::STATUS_OUT_FOR_DELIVERY,
            ])
            ->sum('cod_amount');

        $codTotalCollected = DeliveryOrder::where('is_cod', true)
            ->where('status', DeliveryOrder::STATUS_DELIVERED)
            ->sum('cod_amount');

        $codCarrierBreakdown = DeliveryCompany::withCount(['deliveryOrders as total_orders'])
            ->withSum(['deliveryOrders as cod_collected' => function ($q) {
                $q->where('status', DeliveryOrder::STATUS_DELIVERED)->where('is_cod', true);
            }], 'cod_amount')
            ->get();

        // Performance Metrics
        $totalDeliveries = DeliveryOrder::count();
        $deliveredCount = DeliveryOrder::where('status', DeliveryOrder::STATUS_DELIVERED)->count();
        $deliverySuccessRate = $totalDeliveries > 0 ? round(($deliveredCount / $totalDeliveries) * 100, 1) : 100;

        return view('delivery.index', compact(
            'companies',
            'services',
            'deliveryOrders',
            'provincesHierarchy',
            'codTotalPending',
            'codTotalCollected',
            'codCarrierBreakdown',
            'totalDeliveries',
            'deliveredCount',
            'deliverySuccessRate'
        ));
    }

    /**
     * Update delivery company details, rates, and COD settings.
     */
    public function updateCompany(Request $request, DeliveryCompany $company): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'khmer_name' => 'nullable|string|max:100',
            'base_rate_phnom_penh' => 'required|numeric|min:0',
            'base_rate_provinces' => 'required|numeric|min:0',
            'extra_kg_rate' => 'required|numeric|min:0',
            'supports_cod' => 'nullable|boolean',
            'cod_fee_percentage' => 'required|numeric|min:0|max:100',
            'cod_fee_flat' => 'required|numeric|min:0',
            'cod_terms_note' => 'nullable|string|max:255',
            'contact_phone' => 'nullable|string|max:50',
            'status' => 'required|string|in:active,inactive',
            'is_default' => 'nullable|boolean',
        ]);

        if (!empty($validated['is_default'])) {
            DeliveryCompany::query()->update(['is_default' => false]);
            $company->is_default = true;
        }

        $company->update([
            'name' => $validated['name'],
            'khmer_name' => $validated['khmer_name'] ?? $company->khmer_name,
            'base_rate_phnom_penh' => $validated['base_rate_phnom_penh'],
            'base_rate_provinces' => $validated['base_rate_provinces'],
            'extra_kg_rate' => $validated['extra_kg_rate'],
            'supports_cod' => $request->has('supports_cod'),
            'cod_fee_percentage' => $validated['cod_fee_percentage'],
            'cod_fee_flat' => $validated['cod_fee_flat'],
            'cod_terms_note' => $validated['cod_terms_note'] ?? $company->cod_terms_note,
            'contact_phone' => $validated['contact_phone'] ?? $company->contact_phone,
            'status' => $validated['status'],
        ]);

        return back()->with('success', "Delivery provider [{$company->name}] updated successfully.");
    }

    /**
     * Update delivery service tier pricing and transit timeframe.
     */
    public function updateService(Request $request, DeliveryService $service): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'price_adjustment' => 'required|numeric',
            'estimated_time_phnom_penh' => 'required|string|max:100',
            'estimated_time_provinces' => 'required|string|max:100',
            'status' => 'required|string|in:active,inactive',
        ]);

        $service->update($validated);

        return back()->with('success', "Delivery service tier [{$service->name}] updated successfully.");
    }

    /**
     * Update order delivery status across the 11-step pipeline and log tracking event.
     */
    public function updateOrderStatus(Request $request, DeliveryOrder $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:' . implode(',', [
                DeliveryOrder::STATUS_ORDER_PLACED,
                DeliveryOrder::STATUS_ORDER_CONFIRMED,
                DeliveryOrder::STATUS_PICKED_UP,
                DeliveryOrder::STATUS_IN_TRANSIT,
                DeliveryOrder::STATUS_ARRIVED_HUB,
                DeliveryOrder::STATUS_ASSIGNED_DRIVER,
                DeliveryOrder::STATUS_OUT_FOR_DELIVERY,
                DeliveryOrder::STATUS_DELIVERY_ATTEMPTED,
                DeliveryOrder::STATUS_DELIVERED,
                DeliveryOrder::STATUS_DELIVERY_FAILED,
                DeliveryOrder::STATUS_RETURNED_TO_WAREHOUSE,
            ]),
            'location' => 'nullable|string|max:100',
            'title' => 'nullable|string|max:150',
            'description' => 'nullable|string|max:500',
        ]);

        $newStatus = $validated['status'];
        $order->status = $newStatus;

        if ($newStatus === DeliveryOrder::STATUS_DELIVERED) {
            $order->actual_delivered_at = now();
        }

        $order->save();

        // Sync with Sale
        if ($order->sale) {
            $order->sale->delivery_status = $newStatus;
            if ($newStatus === DeliveryOrder::STATUS_DELIVERED) {
                $order->sale->status = Sale::STATUS_DELIVERED;
                if ($order->is_cod) {
                    $order->sale->payment_status = Sale::PAYMENT_PAID;
                }
            }
            $order->sale->save();
        }

        // Add tracking timeline event
        $defaultTitles = [
            DeliveryOrder::STATUS_ORDER_PLACED => 'Order Placed & Registered',
            DeliveryOrder::STATUS_ORDER_CONFIRMED => 'Fulfillment Confirmed & Manifested',
            DeliveryOrder::STATUS_PICKED_UP => 'Picked Up by Courier Driver',
            DeliveryOrder::STATUS_IN_TRANSIT => 'Departed Logistics Sorting Hub',
            DeliveryOrder::STATUS_ARRIVED_HUB => 'Arrived at Destination Regional Hub',
            DeliveryOrder::STATUS_ASSIGNED_DRIVER => 'Assigned to Final-Mile Delivery Courier',
            DeliveryOrder::STATUS_OUT_FOR_DELIVERY => 'Out for Delivery to Recipient',
            DeliveryOrder::STATUS_DELIVERY_ATTEMPTED => 'Delivery Attempted - Courier Follow-up',
            DeliveryOrder::STATUS_DELIVERED => 'Delivered & Completed Successfully',
            DeliveryOrder::STATUS_DELIVERY_FAILED => 'Delivery Issue / Unable to Contact Recipient',
            DeliveryOrder::STATUS_RETURNED_TO_WAREHOUSE => 'Returned to Origin Hub',
        ];

        $order->addTrackingEvent(
            status: $newStatus,
            title: $validated['title'] ?: ($defaultTitles[$newStatus] ?? 'Status Updated'),
            description: $validated['description'] ?: "Order tracking updated to {$newStatus}.",
            location: $validated['location'] ?: ($order->province ?: 'Phnom Penh Hub')
        );

        return back()->with('success', "Order #{$order->tracking_number} status updated to [{$newStatus}].");
    }

    /**
     * Update global delivery settings.
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'free_shipping_threshold' => 'required|numeric|min:0',
            'default_carrier_id' => 'required|integer|exists:delivery_companies,id',
        ]);

        Setting::set('free_shipping_threshold', (string)$validated['free_shipping_threshold']);

        DeliveryCompany::query()->update(['is_default' => false]);
        DeliveryCompany::where('id', $validated['default_carrier_id'])->update(['is_default' => true]);

        return back()->with('success', 'Global delivery settings updated successfully.');
    }
}
