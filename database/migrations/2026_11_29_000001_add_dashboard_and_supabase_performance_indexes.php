<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Disable transaction wrapping so PostgreSQL DDL index creation runs cleanly.
     */
    public $withinTransaction = false;

    /**
     * Run the migrations.
     * Strategic database indexes for Supabase PostgreSQL and high-speed dashboard analytics.
     */
    public function up(): void
    {
        // 1. Sales query acceleration for completed/paid revenue aggregates and date filtering
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_sales_status_payment_created ON sales (status, payment_status, created_at);');

        // 2. Sales by user/cashier filtering for daily/weekly reports
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_sales_user_status_created ON sales (user_id, status, created_at);');

        // 3. Products status and quantity composite index for active catalog and inventory alerts
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_products_status_qty ON products (status, qty);');

        // 4. Customer membership tiers acceleration
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_customers_membership ON customers (membership_level);');

        // 5. Product reviews approved status and product lookup
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_reviews_product_status ON product_reviews (product_id, status);');

        // 6. Sale details composite lookup for sales reporting and item resolution
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_sale_details_sale_product ON sale_details (sale_id, product_id);');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared('DROP INDEX IF EXISTS idx_sales_status_payment_created;');
        DB::unprepared('DROP INDEX IF EXISTS idx_sales_user_status_created;');
        DB::unprepared('DROP INDEX IF EXISTS idx_products_status_qty;');
        DB::unprepared('DROP INDEX IF EXISTS idx_customers_membership;');
        DB::unprepared('DROP INDEX IF EXISTS idx_reviews_product_status;');
        DB::unprepared('DROP INDEX IF EXISTS idx_sale_details_sale_product;');
    }
};
