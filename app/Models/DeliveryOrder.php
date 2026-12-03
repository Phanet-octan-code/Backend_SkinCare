<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryOrder extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_PREPARING_PACKAGE = 'preparing_package';
    public const STATUS_READY_FOR_PICKUP = 'ready_for_pickup';
    public const STATUS_PICKED_UP = 'picked_up';
    public const STATUS_IN_TRANSIT = 'in_transit';
    public const STATUS_ARRIVED_DESTINATION = 'arrived_destination';
    public const STATUS_OUT_FOR_DELIVERY = 'out_for_delivery';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_DELIVERY_FAILED = 'delivery_failed';
    public const STATUS_RETURNED = 'returned';

    protected $fillable = [
        'sale_id',
        'delivery_company_id',
        'delivery_service_id',
        'tracking_number',
        'carrier_name',
        'service_name',
        'delivery_fee',
        'cod_amount',
        'status',
        'recipient_name',
        'recipient_phone',
        'province',
        'district',
        'commune',
        'street_address',
        'delivery_instructions',
        'estimated_delivery_at',
        'delivered_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'delivery_fee' => 'decimal:2',
            'cod_amount' => 'decimal:2',
            'estimated_delivery_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'delivery_company_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(DeliveryService::class, 'delivery_service_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(DeliveryTrackingEvent::class)->orderBy('event_time', 'desc');
    }

    public function addTrackingEvent(string $status, string $description, ?string $location = null, ?int $userId = null): DeliveryTrackingEvent
    {
        $this->update(['status' => $status]);
        if ($status === self::STATUS_DELIVERED && !$this->delivered_at) {
            $this->update(['delivered_at' => now()]);
        }

        return $this->trackingEvents()->create([
            'status' => $status,
            'description' => $description,
            'location' => $location,
            'event_time' => now(),
            'created_by' => $userId,
        ]);
    }
}
