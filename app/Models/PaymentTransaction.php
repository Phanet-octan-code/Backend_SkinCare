<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID = 'paid';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REFUNDED = 'refunded';

    public const TERMINAL_STATUSES = [
        self::STATUS_PAID,
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    protected $fillable = [
        'sale_id',
        'payment_method',
        'transaction_reference',
        'amount',
        'currency',
        'amount_khr',
        'qr_string',
        'md5',
        'transaction_hash',
        'external_ref',
        'bakong_account_id',
        'payer_account_id',
        'status',
        'payment_gateway',
        'gateway_response',
        'expires_at',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_khr' => 'decimal:2',
            'gateway_response' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function isPaid(): bool
    {
        return in_array($this->status, [self::STATUS_PAID, self::STATUS_COMPLETED], true);
    }

    public function isExpired(): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        return !$this->isPaid()
            && $this->expires_at !== null
            && $this->expires_at->isPast();
    }

    public function getDisplayAmount(): string
    {
        if (strtoupper((string) $this->currency) === 'KHR') {
            return number_format((float) $this->amount, 0) . ' ៛';
        }

        return '$' . number_format((float) $this->amount, 2);
    }
}
