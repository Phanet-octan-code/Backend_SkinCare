<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryService extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_company_id',
        'code',
        'name',
        'description',
        'price_phnom_penh',
        'price_provinces',
        'estimated_delivery',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price_phnom_penh' => 'decimal:2',
            'price_provinces' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'delivery_company_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
