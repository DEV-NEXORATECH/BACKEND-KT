<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('expense_requests')) {
            return;
        }

        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE expense_requests MODIFY COLUMN expense_type VARCHAR(50) NOT NULL DEFAULT 'reimbursement'");
        } else {
            Schema::table('expense_requests', function (Blueprint $table) {
                $table->string('expense_type', 50)->default('reimbursement')->change();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('expense_requests')) {
            return;
        }

        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE expense_requests MODIFY COLUMN expense_type VARCHAR(50) NOT NULL DEFAULT 'reimbursement'");
        }
    }
};
