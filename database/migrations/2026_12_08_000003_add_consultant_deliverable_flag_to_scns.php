<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_contract_notifications') && ! Schema::hasColumn('supplier_contract_notifications', 'is_consultant_deliverable')) {
            Schema::table('supplier_contract_notifications', function (Blueprint $table) {
                $table->boolean('is_consultant_deliverable')->default(false)->after('contract_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_contract_notifications') && Schema::hasColumn('supplier_contract_notifications', 'is_consultant_deliverable')) {
            Schema::table('supplier_contract_notifications', function (Blueprint $table) {
                $table->dropColumn('is_consultant_deliverable');
            });
        }
    }
};
