<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('goods_receipts')
            ->whereNull('acceptable_for_payment')
            ->update(['acceptable_for_payment' => true]);

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->boolean('acceptable_for_payment')->default(true)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->boolean('acceptable_for_payment')->nullable()->default(null)->change();
        });
    }
};
