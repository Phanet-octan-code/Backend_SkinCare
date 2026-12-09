<?php

namespace App\Http\Controllers\Api;

use App\Data\CambodiaGeography;
use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\DeliveryOrder;
use App\Models\Sale;
use App\Services\DeliveryCalculationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryApiController extends Controller
{
    public function __construct(
        protected DeliveryCalculationService $deliveryCalculator
    ) {}

    /**
     * Get all active delivery companies and their services.
     */
    public function companies(Request $request): JsonResponse
    {
        $companies = DeliveryCompany::active()
            ->with(['services' => function ($q) {
                $q->active()->orderBy('sort_order');
            }])
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'success' => true,
            'companies' => $companies->map(function ($comp) {
                return [
                    'id' => $comp->id,
                    'code' => $comp->code,
                    'name' => $comp->name,
                    'khmer_name' => $comp->khmer_name,
                    'category' => $comp->category,
                    'logo_url' => $comp->logo_url,
                    'description' => $comp->description,
                    'base_rate_phnom_penh' => (float) $comp->base_rate_phnom_penh,
                    'base_rate_provinces' => (float) $comp->base_rate_provinces,
                    'supports_cod' => (bool) $comp->supports_cod,
                    'cod_fee_percentage' => (float) $comp->cod_fee_percentage,
                    'cod_fee_flat' => (float) $comp->cod_fee_flat,
                    'cod_terms_note' => $comp->cod_terms_note,
                    'contact_phone' => $comp->contact_phone,
                    'rating' => (float) $comp->rating,
                    'estimated_delivery_time' => $comp->estimated_delivery_time,
                    'is_default' => (bool) $comp->is_default,
                    'services' => $comp->services->map(function ($srv) {
                        return [
                            'id' => $srv->id,
                            'code' => $srv->code,
                            'name' => $srv->name,
                            'description' => $srv->description,
                            'price_adjustment' => (float) $srv->price_adjustment,
                            'estimated_time_phnom_penh' => $srv->estimated_time_phnom_penh,
                            'estimated_time_provinces' => $srv->estimated_time_provinces,
                        ];
                    }),
                ];
            }),
        ]);
    }

    /**
     * Dynamic delivery calculation for checkout.
     */
    public function calculateRate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => 'nullable|integer|exists:delivery_companies,id',
            'service_id' => 'nullable|integer|exists:delivery_services,id',
            'province' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',
            'subtotal' => 'nullable|numeric|min:0',
            'weight_kg' => 'nullable|numeric|min:0.01',
            'is_cod' => 'nullable|boolean',
        ]);

        $calculation = $this->deliveryCalculator->calculate(
            companyId: $validated['company_id'] ?? null,
            serviceId: $validated['service_id'] ?? null,
            province: $validated['province'] ?? 'Phnom Penh',
            district: $validated['district'] ?? null,
            subtotal: (float) ($validated['subtotal'] ?? 0.00),
            weightKg: (float) ($validated['weight_kg'] ?? 0.5),
            isCod: (bool) ($validated['is_cod'] ?? false)
        );

        return response()->json([
            'success' => true,
            'calculation' => $calculation,
        ]);
    }

    /**
     * Get Cambodia geography dataset (25 provinces, districts, and communes).
     */
    public function cambodiaGeography(): JsonResponse
    {
        $hierarchy = CambodiaGeography::getHierarchy();

        $provinces = [];
        foreach ($hierarchy as $name => $data) {
            $provinces[] = [
                'name' => $name,
                'type' => $data['type'],
                'postal_code' => $data['postal_code'],
                'districts' => array_keys($data['districts']),
                'districts_with_communes' => $data['districts'],
            ];
        }

        return response()->json([
            'success' => true,
            'provinces' => $provinces,
            'hierarchy' => $hierarchy,
        ]);
    }

    /**
     * Get tracking status and 11-step timeline for an order or tracking number.
     */
    public function tracking(Request $request, string $identifier): JsonResponse
    {
        $sale = Sale::where('invoice_number', $identifier)
            ->orWhere('tracking_number', $identifier)
            ->orWhere('id', is_numeric($identifier) ? (int)$identifier : 0)
            ->with(['deliveryCompany', 'deliveryService', 'deliveryOrder.trackingEvents', 'details.product'])
            ->first();

        if (!$sale) {
            // Check direct delivery_orders table
            $delivOrder = DeliveryOrder::where('tracking_number', $identifier)
                ->with(['trackingEvents', 'sale.details.product', 'company', 'service'])
                ->first();

            if (!$delivOrder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tracking information not found for the provided identifier.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'delivery_order' => $delivOrder,
                'tracking_events' => $delivOrder->trackingEvents,
                'status' => $delivOrder->status,
                'tracking_number' => $delivOrder->tracking_number,
                'carrier' => $delivOrder->carrier_name,
            ]);
        }

        $delivOrder = $sale->deliveryOrder;
        $events = $delivOrder ? $delivOrder->trackingEvents : collect([]);

        // If no events yet, provide a baseline event
        if ($events->isEmpty()) {
            $events = collect([[
                'status' => $sale->delivery_status ?: DeliveryOrder::STATUS_ORDER_PLACED,
                'title' => 'Order Registered & In Preparation',
                'description' => "Order #{$sale->invoice_number} is scheduled for dispatch via {$sale->delivery_company_name}.",
                'location' => 'Phnom Penh Fulfillment Center',
                'happened_at' => $sale->created_at?->toIso8601String(),
            ]]);
        }

        return response()->json([
            'success' => true,
            'order_id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'tracking_number' => $sale->tracking_number,
            'delivery_company' => $sale->delivery_company_name,
            'delivery_service' => $sale->delivery_service_name,
            'delivery_status' => $sale->delivery_status ?: DeliveryOrder::STATUS_ORDER_PLACED,
            'delivery_order' => $delivOrder,
            'tracking_events' => $events,
            'recipient_name' => $delivOrder?->recipient_name,
            'full_address' => $delivOrder?->full_address ?: $sale->shipping_address,
            'estimated_delivery' => $delivOrder?->estimated_delivery_at?->format('M d, Y') ?? '1-2 Days',
        ]);
    }

    /**
     * Generate dynamic Bakong KHQR payload with deep links and MD5 transaction hash.
     */
    public function generateKhqr(Request $request, \App\Services\BakongKhqrService $bakongService): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'nullable|string|in:USD,KHR,usd,khr',
            'invoice_number' => 'nullable|string|max:100',
            'order_id' => 'nullable|integer',
        ]);

        $amount = (float) $validated['amount'];
        $curr = strtoupper($validated['currency'] ?? 'USD');
        $invoice = $validated['invoice_number'] ?? ('INV-' . date('Ymd') . '-' . rand(1000, 9999));

        $formattedAmount = ($curr === 'KHR') ? (float) round($amount) : round($amount, 2);
        $khqr = $bakongService->generateDynamicKhqrPayload(
            amount: $formattedAmount,
            currency: $curr,
            billReference: $invoice,
            purpose: 'Order ' . $invoice
        );

        return response()->json([
            'success' => true,
            'qr_payload' => $khqr['qr'],
            'md5' => $khqr['md5'],
            'deep_link' => 'bakong://qr?data=' . urlencode($khqr['qr']),
            'currency' => $curr,
            'amount' => $formattedAmount,
            'merchant_name' => config('bakong.merchant_name', 'PHANET THAI'),
            'merchant_account' => config('bakong.account_id', 'abaakhppxxx@abaa'),
            'acquiring_bank' => config('bakong.acquiring_bank', 'ABA Bank'),
            'invoice_number' => $invoice,
        ]);
    }

    /**
     * CRC16-CCITT implementation for EMVCo / KHQR standard.
     */
    protected function calculateCrc16(string $data): int
    {
        $crc = 0xFFFF;
        for ($i = 0; $i < strlen($data); $i++) {
            $crc ^= (ord($data[$i]) << 8);
            for ($j = 0; $j < 8; $j++) {
                if ($crc & 0x8000) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }
        return $crc;
    }
}
