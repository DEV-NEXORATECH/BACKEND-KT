<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('menus')->where('slug', 'procurement-cba')->update([
            'sort_order' => 493,
            'updated_at' => now(),
        ]);
        DB::table('menus')->where('slug', 'procurement-rfq')->update([
            'sort_order' => 494,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('menus')->where('slug', 'procurement-rfq')->update([
            'sort_order' => 493,
            'updated_at' => now(),
        ]);
        DB::table('menus')->where('slug', 'procurement-cba')->update([
            'sort_order' => 494,
            'updated_at' => now(),
        ]);
    }
};
