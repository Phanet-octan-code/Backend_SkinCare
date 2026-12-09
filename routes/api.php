<?php

use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\CustomerAddressController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\CustomerLoyaltyController;
use App\Http\Controllers\Api\CustomerNotificationController;
use App\Http\Controllers\Api\CustomerOrderController;
use App\Http\Controllers\Api\CustomerSubscriptionController;
use App\Http\Controllers\Api\CustomerWishlistController;
use App\Http\Controllers\Api\GoogleAuthController;
use App\Http\Controllers\Api\StorefrontController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Google OAuth 2.0 & Unified Auth API Routes (/api/auth/*)
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::middleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        'throttle:60,1',
    ])->group(function () {
        Route::get('/google/redirect', [GoogleAuthController::class, 'redirect']);
        Route::get('/google/callback', [GoogleAuthController::class, 'callback']);
    });

    Route::middleware('throttle:60,1')->get('/google/config', [GoogleAuthController::class, 'config']);
    Route::middleware('throttle:30,1')->post('/google/exchange', [GoogleAuthController::class, 'exchange']);
    Route::middleware('throttle:30,1')->post('/google/one-tap', [GoogleAuthController::class, 'oneTap']);

    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
        Route::post('/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/user', [CustomerAuthController::class, 'profile']);
    });
});

/*
|--------------------------------------------------------------------------
| SkinCare E-Commerce REST API Routes
| Prefix: /api/v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->middleware(['throttle:120,1'])->group(function () {

    // ──────────────────────────────────────────────
    // 1. PUBLIC STOREFRONT MODULES
    // ──────────────────────────────────────────────
    Route::prefix('store')->group(function () {
        Route::get('/bootstrap', [StorefrontController::class, 'bootstrap']);
        Route::get('/settings', [StorefrontController::class, 'settings']);
        Route::get('/shipping-zones', [StorefrontController::class, 'shippingZones']);
        Route::get('/stats', [StorefrontController::class, 'stats']);
        Route::get('/categories', [StorefrontController::class, 'categories']);
        Route::get('/brands', [StorefrontController::class, 'brands']);
        Route::get('/products', [StorefrontController::class, 'products']);
        Route::get('/products/featured', [StorefrontController::class, 'featured']);
        Route::get('/products/bestsellers', [StorefrontController::class, 'bestsellers']);
        Route::get('/products/new-arrivals', [StorefrontController::class, 'newArrivals']);
        Route::get('/products/{product}', [StorefrontController::class, 'product']);
        Route::get('/products/{product}/reviews', [StorefrontController::class, 'reviews']);
        Route::get('/promotions', [StorefrontController::class, 'promotions']);
        Route::get('/bundles', [StorefrontController::class, 'bundles']);
        Route::get('/bundles/{bundle}', [StorefrontController::class, 'bundle']);
        Route::get('/flash-sales', [StorefrontController::class, 'flashSales']);
    });

    // Referral code validation (Public / Guest / Member)
    Route::post('/referral/validate', [CustomerLoyaltyController::class, 'validateReferral']);

    // Cart quoting (Public / Guest / Member)
    Route::post('/cart/quote', [CartController::class, 'quote']);

    // Order Tracking (Public / Guest / Member)
    Route::post('/orders/track', [CustomerOrderController::class, 'track']);

    // Cambodia Delivery & Logistics (Public / Checkout)
    Route::prefix('delivery')->group(function () {
        Route::get('/companies', [\App\Http\Controllers\Api\DeliveryApiController::class, 'companies']);
        Route::post('/calculate', [\App\Http\Controllers\Api\DeliveryApiController::class, 'calculateRate']);
        Route::get('/geography', [\App\Http\Controllers\Api\DeliveryApiController::class, 'cambodiaGeography']);
        Route::get('/track/{identifier}', [\App\Http\Controllers\Api\DeliveryApiController::class, 'tracking']);
        Route::post('/khqr', [\App\Http\Controllers\Api\DeliveryApiController::class, 'generateKhqr']);
    });

    // ──────────────────────────────────────────────
    // 2. CUSTOMER AUTHENTICATION (Public)
    // ──────────────────────────────────────────────
    Route::prefix('customer')->group(function () {
        Route::post('/register', [CustomerAuthController::class, 'register']);
        Route::post('/login', [CustomerAuthController::class, 'login']);
        Route::post('/forgot-password', [CustomerAuthController::class, 'forgotPassword']);
        Route::post('/reset-password', [CustomerAuthController::class, 'resetPassword']);
    });

    // ──────────────────────────────────────────────
    // 3. CHECKOUT, BAKONG KHQR PAYMENTS & ORDERS (Guest or Authenticated)
    // ──────────────────────────────────────────────
    Route::post('/customer/checkout', [CheckoutController::class, 'checkout']);
    Route::post('/orders/{order}/verify-payment', [CheckoutController::class, 'verifyPayment'])
        ->middleware('throttle:30,1');

    Route::prefix('payments/bakong')->group(function () {
        Route::post('/khqr', [\App\Http\Controllers\Api\BakongPaymentController::class, 'createKhqr'])
            ->middleware('throttle:30,1');
        Route::post('/verify', [\App\Http\Controllers\Api\BakongPaymentController::class, 'verify'])
            ->middleware('throttle:30,1');
        Route::get('/{payment}', [\App\Http\Controllers\Api\BakongPaymentController::class, 'show'])
            ->middleware('throttle:60,1');
        Route::get('/{payment}/status', [\App\Http\Controllers\Api\BakongPaymentController::class, 'status'])
            ->middleware('throttle:60,1');
        Route::post('/{payment}/refresh', [\App\Http\Controllers\Api\BakongPaymentController::class, 'refresh'])
            ->middleware('throttle:20,1');
        Route::post('/{payment}/cancel', [\App\Http\Controllers\Api\BakongPaymentController::class, 'cancel'])
            ->middleware('throttle:20,1');
    });

    // ──────────────────────────────────────────────
    // 4. AUTHENTICATED CUSTOMER PORTAL & DASHBOARD (Sanctum)
    // ──────────────────────────────────────────────
    Route::middleware('auth:sanctum')->group(function () {
        // Management Dashboard Progressive APIs
        Route::prefix('dashboard')->group(function () {
            Route::get('/stats', [\App\Http\Controllers\DashboardController::class, 'statsApi']);
            Route::get('/charts', [\App\Http\Controllers\DashboardController::class, 'chartsApi']);
            Route::get('/recent-sales', [\App\Http\Controllers\DashboardController::class, 'recentSalesApi']);
            Route::get('/bestsellers', [\App\Http\Controllers\DashboardController::class, 'bestSellersApi']);
            Route::get('/inventory-alerts', [\App\Http\Controllers\DashboardController::class, 'inventoryAlertsApi']);
        });

        // Customer profile
        Route::prefix('customer')->group(function () {
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            Route::get('/profile', [CustomerAuthController::class, 'profile']);
            Route::put('/profile', [CustomerAuthController::class, 'updateProfile']);
            Route::put('/password', [CustomerAuthController::class, 'updatePassword']);

            // Addresses
            Route::get('/addresses', [CustomerAddressController::class, 'index']);
            Route::post('/addresses', [CustomerAddressController::class, 'store']);
            Route::put('/addresses/{address}', [CustomerAddressController::class, 'update']);
            Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy']);

            // Order History & Management
            Route::get('/orders', [CustomerOrderController::class, 'index']);
            Route::get('/orders/{order}', [CustomerOrderController::class, 'show']);
            Route::post('/orders/{order}/cancel', [CustomerOrderController::class, 'cancel']);

            // Customer Payment History
            Route::get('/payments', [\App\Http\Controllers\Api\BakongPaymentController::class, 'history']);

            // Wishlist
            Route::get('/wishlist', [CustomerWishlistController::class, 'index']);
            Route::post('/wishlist/{product?}', [CustomerWishlistController::class, 'store']);
            Route::delete('/wishlist/{product}', [CustomerWishlistController::class, 'destroy']);

            // Customer Notifications
            Route::get('/notifications', [CustomerNotificationController::class, 'index']);
            Route::post('/notifications/{id}/read', [CustomerNotificationController::class, 'markAsRead']);
            Route::post('/notifications/read-all', [CustomerNotificationController::class, 'markAllAsRead']);

            // Loyalty Rewards & Referral Center
            Route::get('/loyalty', [CustomerLoyaltyController::class, 'profile']);

            // Skincare Replenishment Subscriptions
            Route::get('/subscriptions', [CustomerSubscriptionController::class, 'index']);
            Route::post('/subscriptions/{subscription}/pause', [CustomerSubscriptionController::class, 'pause']);
            Route::post('/subscriptions/{subscription}/resume', [CustomerSubscriptionController::class, 'resume']);
            Route::post('/subscriptions/{subscription}/cancel', [CustomerSubscriptionController::class, 'cancel']);
        });

        // Reviews submission
        Route::post('/store/products/{product}/reviews', [StorefrontController::class, 'storeReview']);

        // Server-side Cart Persistence
        Route::prefix('cart')->group(function () {
            Route::get('/', [CartController::class, 'index']);
            Route::post('/sync', [CartController::class, 'sync']);
            Route::post('/add', [CartController::class, 'add']);
            Route::delete('/{product}', [CartController::class, 'remove']);
        });
    });
});
