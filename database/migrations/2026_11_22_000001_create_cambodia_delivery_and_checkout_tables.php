<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('delivery_companies')) {
            Schema::create('delivery_companies', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
                $table->string('category')->default('domestic');
                $table->string('logo_url')->nullable();
                $table->string('phone')->nullable();
                $table->string('website')->nullable();
                $table->text('description')->nullable();
                $table->boolean('supports_cod')->default(true);
                $table->decimal('cod_fee_percent', 5, 2)->default(0.00);
                $table->decimal('cod_fee_fixed', 8, 2)->default(0.00);
                $table->integer('cod_settlement_days')->default(2);
                $table->string('estimated_delivery_time')->nullable();
                $table->decimal('base_price_phnom_penh', 8, 2)->default(1.25);
                $table->decimal('base_price_provinces', 8, 2)->default(2.00);
                $table->decimal('remote_area_surcharge', 8, 2)->default(0.75);
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('delivery_services')) {
            Schema::create('delivery_services', function (Blueprint $table) {
                $table->id();
                $table->foreignId('delivery_company_id')->constrained('delivery_companies')->cascadeOnDelete();
                $table->string('code');
                $table->string('name');
                $table->text('description')->nullable();
                $table->decimal('price_phnom_penh', 8, 2)->default(1.25);
                $table->decimal('price_provinces', 8, 2)->default(2.00);
                $table->string('estimated_delivery')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('delivery_orders')) {
            Schema::create('delivery_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
                $table->foreignId('delivery_company_id')->nullable()->constrained('delivery_companies')->nullOnDelete();
                $table->foreignId('delivery_service_id')->nullable()->constrained('delivery_services')->nullOnDelete();
                $table->string('tracking_number')->nullable()->index();
                $table->string('carrier_name')->nullable();
                $table->string('service_name')->nullable();
                $table->decimal('delivery_fee', 8, 2)->default(0.00);
                $table->decimal('cod_amount', 8, 2)->default(0.00);
                $table->string('status')->default('pending')->index();
                $table->string('recipient_name')->nullable();
                $table->string('recipient_phone')->nullable();
                $table->string('province')->nullable();
                $table->string('district')->nullable();
                $table->string('commune')->nullable();
                $table->text('street_address')->nullable();
                $table->text('delivery_instructions')->nullable();
                $table->timestamp('estimated_delivery_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('delivery_tracking_events')) {
            Schema::create('delivery_tracking_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('delivery_order_id')->constrained('delivery_orders')->cascadeOnDelete();
                $table->string('status');
                $table->string('location')->nullable();
                $table->text('description')->nullable();
                $table->timestamp('event_time')->useCurrent();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_tracking_events');
        Schema::dropIfExists('delivery_orders');
        Schema::dropIfExists('delivery_services');
        Schema::dropIfExists('delivery_companies');
    }
};
