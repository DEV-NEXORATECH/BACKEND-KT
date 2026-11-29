<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $orders = [
            'procurement-purchase-orders' => 496,
            'procurement-goods-receipts' => 497,
            'procurement-scn' => 498,
        ];

        foreach ($orders as $slug => $sortOrder) {
            DB::table('menus')->where('slug', $slug)->update([
                'sort_order' => $sortOrder,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menus')->where('slug', 'procurement-scn')->update(['sort_order' => 496, 'updated_at' => now()]);
        DB::table('menus')->where('slug', 'procurement-purchase-orders')->update(['sort_order' => 497, 'updated_at' => now()]);
        DB::table('menus')->where('slug', 'procurement-goods-receipts')->update(['sort_order' => 498, 'updated_at' => now()]);
    }
};
