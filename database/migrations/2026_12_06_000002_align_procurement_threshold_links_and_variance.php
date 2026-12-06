<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_orders', 'selected_quotation_id')) {
                $table->foreignId('selected_quotation_id')->nullable()->after('cba_id')->constrained('vendor_quotations')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'pr_estimated_total')) {
                $table->decimal('pr_estimated_total', 18, 2)->nullable()->after('other_charges');
            }
            if (! Schema::hasColumn('purchase_orders', 'price_variance')) {
                $table->decimal('price_variance', 18, 2)->nullable()->after('pr_estimated_total');
            }
        });

        Schema::table('procurement_contracts', function (Blueprint $table) {
            if (! Schema::hasColumn('procurement_contracts', 'purchase_request_id')) {
                $table->foreignId('purchase_request_id')->nullable()->after('fiscal_year_id')->constrained('purchase_requests')->nullOnDelete();
            }
            if (! Schema::hasColumn('procurement_contracts', 'rfq_id')) {
                $table->foreignId('rfq_id')->nullable()->after('purchase_request_id')->constrained('rfqs')->nullOnDelete();
            }
            if (! Schema::hasColumn('procurement_contracts', 'cba_id')) {
                $table->foreignId('cba_id')->nullable()->after('rfq_id')->constrained('comparative_bid_analyses')->nullOnDelete();
            }
            if (! Schema::hasColumn('procurement_contracts', 'selected_quotation_id')) {
                $table->foreignId('selected_quotation_id')->nullable()->after('cba_id')->constrained('vendor_quotations')->nullOnDelete();
            }
            if (! Schema::hasColumn('procurement_contracts', 'payment_method')) {
                $table->string('payment_method', 20)->nullable()->after('payment_terms');
            }
            if (! Schema::hasColumn('procurement_contracts', 'pr_estimated_total')) {
                $table->decimal('pr_estimated_total', 18, 2)->nullable()->after('total_value');
            }
            if (! Schema::hasColumn('procurement_contracts', 'price_variance')) {
                $table->decimal('price_variance', 18, 2)->nullable()->after('pr_estimated_total');
            }
            if (! Schema::hasColumn('procurement_contracts', 'justification_of_decision')) {
                $table->text('justification_of_decision')->nullable()->after('scope_of_work');
            }
        });

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->foreignId('purchase_order_id')->nullable()->change();
            if (! Schema::hasColumn('goods_receipts', 'contract_id')) {
                $table->foreignId('contract_id')->nullable()->after('purchase_order_id')->constrained('procurement_contracts')->nullOnDelete();
            }
        });

        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            $table->foreignId('purchase_order_line_id')->nullable()->change();
            if (! Schema::hasColumn('goods_receipt_lines', 'purchase_request_line_id')) {
                $table->foreignId('purchase_request_line_id')->nullable()->after('purchase_order_line_id')->constrained('purchase_request_lines')->nullOnDelete();
            }
            if (! Schema::hasColumn('goods_receipt_lines', 'item_description')) {
                $table->string('item_description', 255)->nullable()->after('purchase_request_line_id');
            }
            if (! Schema::hasColumn('goods_receipt_lines', 'unit')) {
                $table->string('unit', 50)->nullable()->after('item_description');
            }
            if (! Schema::hasColumn('goods_receipt_lines', 'unit_price')) {
                $table->decimal('unit_price', 18, 2)->nullable()->after('received_quantity');
            }
            if (! Schema::hasColumn('goods_receipt_lines', 'total_amount')) {
                $table->decimal('total_amount', 18, 2)->nullable()->after('unit_price');
            }
        });

        Schema::table('supplier_contract_notifications', function (Blueprint $table) {
            if (! Schema::hasColumn('supplier_contract_notifications', 'contract_id')) {
                $table->foreignId('contract_id')->nullable()->after('purchase_order_id')->constrained('procurement_contracts')->nullOnDelete();
            }
        });

        Schema::table('supplier_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('supplier_invoices', 'contract_id')) {
                $table->foreignId('contract_id')->nullable()->after('purchase_order_id')->constrained('procurement_contracts')->nullOnDelete();
            }
            if (! Schema::hasColumn('supplier_invoices', 'supplier_contract_notification_id')) {
                $table->foreignId('supplier_contract_notification_id')->nullable()->after('goods_receipt_id')->constrained('supplier_contract_notifications')->nullOnDelete();
            }
            if (! Schema::hasColumn('supplier_invoices', 'payment_method')) {
                $table->string('payment_method', 20)->nullable()->after('currency_code');
            }
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('supplier_invoices', 'payment_method')) {
                $table->dropColumn('payment_method');
            }
            if (Schema::hasColumn('supplier_invoices', 'supplier_contract_notification_id')) {
                $table->dropConstrainedForeignId('supplier_contract_notification_id');
            }
            if (Schema::hasColumn('supplier_invoices', 'contract_id')) {
                $table->dropConstrainedForeignId('contract_id');
            }
        });

        Schema::table('supplier_contract_notifications', function (Blueprint $table) {
            if (Schema::hasColumn('supplier_contract_notifications', 'contract_id')) {
                $table->dropConstrainedForeignId('contract_id');
            }
        });

        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            foreach (['total_amount', 'unit_price', 'unit', 'item_description'] as $col) {
                if (Schema::hasColumn('goods_receipt_lines', $col)) {
                    $table->dropColumn($col);
                }
            }
            if (Schema::hasColumn('goods_receipt_lines', 'purchase_request_line_id')) {
                $table->dropConstrainedForeignId('purchase_request_line_id');
            }
        });

        Schema::table('goods_receipts', function (Blueprint $table) {
            if (Schema::hasColumn('goods_receipts', 'contract_id')) {
                $table->dropConstrainedForeignId('contract_id');
            }
        });

        Schema::table('procurement_contracts', function (Blueprint $table) {
            foreach (['justification_of_decision', 'price_variance', 'pr_estimated_total', 'payment_method'] as $col) {
                if (Schema::hasColumn('procurement_contracts', $col)) {
                    $table->dropColumn($col);
                }
            }
            foreach (['selected_quotation_id', 'cba_id', 'rfq_id', 'purchase_request_id'] as $col) {
                if (Schema::hasColumn('procurement_contracts', $col)) {
                    $table->dropConstrainedForeignId($col);
                }
            }
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            foreach (['price_variance', 'pr_estimated_total'] as $col) {
                if (Schema::hasColumn('purchase_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
            if (Schema::hasColumn('purchase_orders', 'selected_quotation_id')) {
                $table->dropConstrainedForeignId('selected_quotation_id');
            }
        });
    }
};
