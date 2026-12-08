<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            if (! Schema::hasColumn('budget_lines', 'loe_qty')) {
                $table->decimal('loe_qty', 18, 4)->nullable();
            }
            if (! Schema::hasColumn('budget_lines', 'loe_unit')) {
                $table->string('loe_unit', 50)->nullable();
            }
            if (! Schema::hasColumn('budget_lines', 'frequency')) {
                $table->decimal('frequency', 18, 4)->nullable();
            }
            if (! Schema::hasColumn('budget_lines', 'frequency_unit')) {
                $table->string('frequency_unit', 50)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('budget_lines', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['loe_qty', 'loe_unit', 'frequency', 'frequency_unit'],
                fn (string $column) => Schema::hasColumn('budget_lines', $column)
            ));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
