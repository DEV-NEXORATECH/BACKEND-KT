<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->string('po_number', 80)->change();
                $table->string('status', 30)->default('draft')->change();
            });
        }

        if (Schema::hasTable('goods_receipts')) {
            Schema::table('goods_receipts', function (Blueprint $table) {
                $table->string('grn_number', 80)->change();
                $table->string('status', 30)->default('draft')->change();
            });
        }

        if (Schema::hasTable('po_amendments')) {
            Schema::table('po_amendments', function (Blueprint $table) {
                $table->string('amendment_number', 80)->change();
            });
        }

        if (Schema::hasTable('purchase_requests')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->string('status', 30)->default('draft')->change();
            });
        }

        if (Schema::hasTable('competitive_bid_analyses')) {
            Schema::table('competitive_bid_analyses', function (Blueprint $table) {
                $table->string('status', 30)->default('draft')->change();
            });
        }

        if (Schema::hasTable('supplier_contract_notifications')) {
            Schema::table('supplier_contract_notifications', function (Blueprint $table) {
                $table->string('status', 30)->default('draft')->change();
            });
        }

        if (Schema::hasTable('supplier_invoices')) {
            Schema::table('supplier_invoices', function (Blueprint $table) {
                $table->string('status', 30)->default('draft')->change();
            });
        }
    }

    public function down(): void
    {
        // Intentionally left as safe no-op to avoid truncating wider statuses/numbers on rollback.
    }
};
