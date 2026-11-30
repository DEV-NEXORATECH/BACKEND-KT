<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchase_orders', 'payment_method')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->enum('payment_method', ['cash', 'ebt'])->nullable()->after('payment_terms');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_orders', 'payment_method')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->dropColumn('payment_method');
            });
        }
    }
};
