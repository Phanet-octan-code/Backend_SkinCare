<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryCompany extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'category',
        'logo_url',
        'phone',
        'website',
        'description',
        'supports_cod',
        'cod_fee_percent',
        'cod_fee_fixed',
        'cod_settlement_days',
        'estimated_delivery_time',
        'base_price_phnom_penh',
        'base_price_provinces',
        'remote_area_surcharge',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'supports_cod' => 'boolean',
            'cod_fee_percent' => 'decimal:2',
            'cod_fee_fixed' => 'decimal:2',
            'base_price_phnom_penh' => 'decimal:2',
            'base_price_provinces' => 'decimal:2',
            'remote_area_surcharge' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function services(): HasMany
    {
        return $this->hasMany(DeliveryService::class)->orderBy('sort_order');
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
