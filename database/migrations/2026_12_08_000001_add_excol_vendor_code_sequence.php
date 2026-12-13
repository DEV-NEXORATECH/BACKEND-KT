<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendor_code_sequences') || ! Schema::hasTable('vendors')) {
            return;
        }

        $codes = DB::table('vendors')
            ->whereNotNull('code')
            ->where('code', 'LIKE', 'EXCOL-%')
            ->pluck('code');

        $maxNumber = 0;
        foreach ($codes as $code) {
            if (preg_match('/^EXCOL-(\d+)$/', $code, $matches)) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        DB::table('vendor_code_sequences')->updateOrInsert(
            ['prefix' => 'EXCOL'],
            ['last_number' => $maxNumber, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        if (Schema::hasTable('vendor_code_sequences')) {
            DB::table('vendor_code_sequences')->where('prefix', 'EXCOL')->delete();
        }
    }
};
