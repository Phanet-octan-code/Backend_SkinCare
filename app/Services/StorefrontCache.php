<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class StorefrontCache
{
    public const DEFAULT_TTL = 86400; // 24 hours (versioned by catalog busts)

    /**
     * Get the current global cache version for storefront catalog.
     */
    public static function version(): int
    {
        return (int) Cache::get('storefront_catalog_version', 1);
    }

    /**
     * Increment the catalog version to instantly invalidate all cached product queries.
     */
    public static function bust(): void
    {
        $newV = time();
        try {
            Cache::put('storefront_catalog_version', $newV, 86400 * 30);
            Cache::put('dashboard_metrics_version', $newV, 86400 * 30);
        } catch (\Throwable $e) {
            // Silently continue
        }

        // Direct legacy keys fallback
        Cache::forget('storefront_bootstrap');
        Cache::forget('storefront_categories');
        Cache::forget('storefront_brands');
        Cache::forget('storefront_promotions');
        Cache::forget('active_promotions_with_products');
        Cache::forget('loyalty:tiers:all');
        Cache::forget('referral:active_campaign');
        Cache::forget('storefront_featured');
        Cache::forget('storefront_stats');
        Cache::forget('storefront_api_settings');
        Cache::forget('storefront_flash_sales');
        Cache::forget('storefront_bundles');
    }

    /**
     * Generate versioned cache key.
     */
    public static function key(string $prefix, array $params = []): string
    {
        $v = self::version();
        $locale = \Illuminate\Support\Facades\App::getLocale();
        if (empty($params)) {
            return "{$prefix}_{$locale}_v{$v}";
        }
        // Normalize params for deterministic hashing
        ksort($params);
        $hash = md5(json_encode($params));
        return "{$prefix}_{$locale}_v{$v}_{$hash}";
    }
}

