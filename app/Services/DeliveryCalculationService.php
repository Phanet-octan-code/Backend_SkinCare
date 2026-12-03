<?php

namespace App\Services;

use App\Models\DeliveryCompany;

class DeliveryCalculationService
{
    /**
     * Calculate delivery quote for a specific company/service combination, or return all available options.
     */
    public function calculate(
        ?int $companyId = null,
        ?int $serviceId = null,
        ?string $province = 'Phnom Penh',
        ?string $district = null,
        float $subtotal = 0.00,
        float $weightKg = 0.5,
        bool $isCod = false
    ): array {
        $province = trim($province ?: 'Phnom Penh');
        $isPhnomPenh = (strcasecmp($province, 'Phnom Penh') === 0 || str_contains(strtolower($province), 'phnom penh'));

        // Load all active delivery companies with active services
        $companies = DeliveryCompany::active()
            ->with(['services' => function ($q) {
                $q->active()->orderBy('sort_order');
            }])
            ->orderBy('sort_order')
            ->get();

        if ($companies->isEmpty()) {
            return [
                'company' => null,
                'service' => null,
                'shipping_fee' => 0.00,
                'cod_fee' => 0.00,
                'total_delivery_fee' => 0.00,
                'is_free_shipping' => false,
                'estimated_delivery_time' => '1-2 Days',
                'options' => [],
            ];
        }

        $allOptions = [];
        $selectedOption = null;

        foreach ($companies as $comp) {
            // Check if company supports destination
            if ($comp->category === 'local_phnom_penh' && !$isPhnomPenh) {
                // Phnom Penh-only courier (e.g., instant motorbike) does not deliver to outer provinces
                continue;
            }

            // Base rate depending on destination
            $baseRate = $isPhnomPenh ? (float) $comp->base_rate_phnom_penh : (float) $comp->base_rate_provinces;

            // Extra weight charge
            $extraWeightCharge = 0.00;
            if ($weightKg > (float) $comp->base_weight_kg && (float) $comp->extra_kg_rate > 0) {
                $extraKg = ceil($weightKg - (float) $comp->base_weight_kg);
                $extraWeightCharge = $extraKg * (float) $comp->extra_kg_rate;
            }

            // Free shipping threshold
            $compFreeShipping = (float) ($comp->free_shipping_threshold ?? 0.00);
            $hasFreeShipping = ($compFreeShipping > 0 && $subtotal >= $compFreeShipping);

            foreach ($comp->services as $srv) {
                // If service is same-day, it's typically only available in Phnom Penh
                if ($srv->code === 'same_day' && !$isPhnomPenh) {
                    continue;
                }

                $serviceFee = $baseRate + (float) $srv->price_adjustment + $extraWeightCharge;
                if ($hasFreeShipping) {
                    $serviceFee = 0.00;
                }
                $serviceFee = max(0.00, round($serviceFee, 2));

                // COD Fee calculation
                $codFee = 0.00;
                if ($isCod && $comp->supports_cod) {
                    $codPercentageFee = round($subtotal * ((float) $comp->cod_fee_percentage / 100), 2);
                    $codFee = max((float) $comp->cod_fee_flat, $codPercentageFee);
                }

                $estTime = $isPhnomPenh ? $srv->estimated_time_phnom_penh : $srv->estimated_time_provinces;

                $option = [
                    'company_id' => $comp->id,
                    'company_code' => $comp->code,
                    'company_name' => $comp->name,
                    'company_khmer_name' => $comp->khmer_name,
                    'company_logo' => $comp->logo_url,
                    'carrier_category' => $comp->category,
                    'service_id' => $srv->id,
                    'service_code' => $srv->code,
                    'service_name' => $srv->name,
                    'service_description' => $srv->description,
                    'shipping_fee' => $serviceFee,
                    'cod_fee' => $codFee,
                    'total_delivery_fee' => round($serviceFee + $codFee, 2),
                    'is_free_shipping' => $hasFreeShipping,
                    'supports_cod' => $comp->supports_cod,
                    'cod_note' => $comp->cod_terms_note,
                    'estimated_delivery_time' => $estTime ?: '1-2 Days',
                    'rating' => (float) $comp->rating,
                    'contact_phone' => $comp->contact_phone,
                ];

                $allOptions[] = $option;

                // Match selected
                if ($companyId && $serviceId && $comp->id === $companyId && $srv->id === $serviceId) {
                    $selectedOption = $option;
                } elseif ($companyId && !$serviceId && $comp->id === $companyId && $selectedOption === null) {
                    $selectedOption = $option;
                }
            }
        }

        // Default selection fallback if none specified or match not found
        if ($selectedOption === null && !empty($allOptions)) {
            // Find default company or first
            $defaultComp = $companies->firstWhere('is_default', true) ?? $companies->first();
            $match = collect($allOptions)->firstWhere('company_id', $defaultComp->id);
            $selectedOption = $match ?: $allOptions[0];
        }

        return [
            'selected' => $selectedOption,
            'shipping_fee' => $selectedOption['shipping_fee'] ?? 0.00,
            'cod_fee' => $selectedOption['cod_fee'] ?? 0.00,
            'total_delivery_fee' => $selectedOption['total_delivery_fee'] ?? 0.00,
            'is_free_shipping' => $selectedOption['is_free_shipping'] ?? false,
            'estimated_delivery_time' => $selectedOption['estimated_delivery_time'] ?? '1-2 Days',
            'options' => $allOptions,
        ];
    }
}
