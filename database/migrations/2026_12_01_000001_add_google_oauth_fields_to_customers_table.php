<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'google_id')) {
                $table->string('google_id', 255)->nullable()->unique()->after('email');
            }
            if (!Schema::hasColumn('customers', 'auth_provider')) {
                $table->string('auth_provider', 50)->default('email')->after('google_id');
            }
            if (!Schema::hasColumn('customers', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable()->after('auth_provider');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['google_id', 'auth_provider', 'email_verified_at'],
                fn (string $col) => Schema::hasColumn('customers', $col)
            ));

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
