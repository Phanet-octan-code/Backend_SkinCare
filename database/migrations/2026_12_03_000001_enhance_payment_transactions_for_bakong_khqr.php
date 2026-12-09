<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Safely ensure payment_transactions supports full Bakong KHQR lifecycle
     * while preserving all existing Supabase / POS / Ecommerce records.
     */
    public function up(): void
    {
        if (!Schema::hasTable('payment_transactions')) {
            Schema::create('payment_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
                $table->string('payment_method', 50)->default('bakong_khqr');
                $table->string('transaction_reference', 120)->nullable()->index();
                $table->decimal('amount', 12, 2);
                $table->string('currency', 10)->default('USD');
                $table->decimal('amount_khr', 16, 2)->nullable();
                $table->text('qr_string')->nullable();
                $table->string('md5', 64)->nullable()->unique();
                $table->string('transaction_hash', 128)->nullable()->unique();
                $table->string('external_ref', 128)->nullable()->index();
                $table->string('bakong_account_id', 120)->nullable();
                $table->string('payer_account_id', 120)->nullable();
                $table->string('status', 30)->default('pending')->index();
                $table->string('payment_gateway', 50)->default('bakong_khqr');
                $table->json('gateway_response')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });

            return;
        }

        Schema::table('payment_transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_transactions', 'qr_string')) {
                $table->text('qr_string')->nullable();
            }
            if (!Schema::hasColumn('payment_transactions', 'md5')) {
                $table->string('md5', 64)->nullable()->unique();
            }
            if (!Schema::hasColumn('payment_transactions', 'transaction_hash')) {
                $table->string('transaction_hash', 128)->nullable()->unique();
            }
            if (!Schema::hasColumn('payment_transactions', 'external_ref')) {
                $table->string('external_ref', 128)->nullable()->index();
            }
            if (!Schema::hasColumn('payment_transactions', 'bakong_account_id')) {
                $table->string('bakong_account_id', 120)->nullable();
            }
            if (!Schema::hasColumn('payment_transactions', 'payer_account_id')) {
                $table->string('payer_account_id', 120)->nullable();
            }
            if (!Schema::hasColumn('payment_transactions', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->index();
            }
        });
    }

    /**
     * Reverse only columns introduced by this Bakong KHQR migration.
     */
    public function down(): void
    {
        if (!Schema::hasTable('payment_transactions')) {
            return;
        }

        $columns = array_values(array_filter([
            Schema::hasColumn('payment_transactions', 'qr_string') ? 'qr_string' : null,
            Schema::hasColumn('payment_transactions', 'md5') ? 'md5' : null,
            Schema::hasColumn('payment_transactions', 'transaction_hash') ? 'transaction_hash' : null,
            Schema::hasColumn('payment_transactions', 'external_ref') ? 'external_ref' : null,
            Schema::hasColumn('payment_transactions', 'bakong_account_id') ? 'bakong_account_id' : null,
            Schema::hasColumn('payment_transactions', 'payer_account_id') ? 'payer_account_id' : null,
            Schema::hasColumn('payment_transactions', 'expires_at') ? 'expires_at' : null,
        ]));

        if (!empty($columns)) {
            Schema::table('payment_transactions', function (Blueprint $table) use ($columns) {
                if (in_array('md5', $columns, true)) {
                    $table->dropUnique(['md5']);
                }
                if (in_array('transaction_hash', $columns, true)) {
                    $table->dropUnique(['transaction_hash']);
                }
                $table->dropColumn($columns);
            });
        }
    }
};
