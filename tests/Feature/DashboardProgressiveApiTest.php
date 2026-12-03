<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardProgressiveApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    public function test_dashboard_stats_api_returns_kpis(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/dashboard/stats?period=7days');

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'period',
                'period_label',
                'data' => [
                    'todaySalesTotal',
                    'monthlyRevenue',
                    'totalProducts',
                    'lowStockCount',
                    'totalCustomers',
                    'periodTransactionsCount',
                ],
            ]);
    }

    public function test_dashboard_charts_api_returns_series_and_payment_map(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/dashboard/charts?period=7days');

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'period',
                'data' => [
                    'chartData' => [
                        'daily' => ['labels', 'data'],
                        'weekly' => ['labels', 'data'],
                        'monthly' => ['labels', 'data'],
                    ],
                    'paymentMap',
                    'paymentTotalSum',
                ],
            ]);
    }

    public function test_dashboard_recent_sales_and_bestsellers_api(): void
    {
        $recentRes = $this->actingAs($this->admin)->getJson('/dashboard/recent-sales');
        $recentRes->assertOk()->assertJsonStructure(['success', 'data']);

        $bestRes = $this->actingAs($this->admin)->getJson('/dashboard/bestsellers');
        $bestRes->assertOk()->assertJsonStructure(['success', 'data']);

        $alertRes = $this->actingAs($this->admin)->getJson('/dashboard/inventory-alerts');
        $alertRes->assertOk()->assertJsonStructure(['success', 'data' => ['low_stock_products', 'valuations']]);
    }
}
