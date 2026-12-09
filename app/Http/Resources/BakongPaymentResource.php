<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BakongPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sale = $this->whenLoaded('sale') ? $this->sale : $this->sale;
        $qrString = (string) ($this->qr_string ?? '');

        return [
            'id' => $this->id,
            'order_id' => $this->sale_id,
            'invoice_number' => $sale?->invoice_number,
            'payment_method' => $this->payment_method,
            'payment_gateway' => $this->payment_gateway,
            'transaction_reference' => $this->transaction_reference,
            'amount' => (float) $this->amount,
            'currency' => strtoupper((string) ($this->currency ?: 'USD')),
            'amount_khr' => $this->amount_khr !== null ? (float) $this->amount_khr : null,
            'qr_string' => $this->isPaid() ? null : $qrString,
            'deep_link' => (!$this->isPaid() && $qrString !== '') ? 'bakong://qr?data=' . urlencode($qrString) : null,
            'md5' => $this->md5,
            'transaction_hash' => $this->transaction_hash,
            'external_ref' => $this->external_ref,
            'merchant_name' => config('bakong.merchant_name', 'PHANET THAI'),
            'merchant_city' => config('bakong.merchant_city', 'Phnom Penh'),
            'acquiring_bank' => config('bakong.acquiring_bank', 'ABA Bank'),
            'bakong_account_id' => $this->bakong_account_id,
            'account_number' => strtoupper((string) ($this->currency ?: 'USD')) === 'KHR'
                ? config('bakong.account_information_khr', '008270004')
                : config('bakong.account_information_usd', '008270003'),
            'status' => $this->status,
            'is_paid' => $this->isPaid(),
            'is_expired' => $this->isExpired(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'remaining_seconds' => $this->expires_at
                ? max(0, (int) now()->diffInSeconds($this->expires_at, false))
                : 0,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
