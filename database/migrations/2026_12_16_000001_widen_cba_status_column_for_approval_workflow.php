<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (Schema::hasTable('comparative_bid_analyses')) {
            DB::statement("ALTER TABLE `comparative_bid_analyses` MODIFY `status` VARCHAR(40) NOT NULL DEFAULT 'draft'");
        }
    }

    public function down(): void
    {
        // Keep widened VARCHAR(40) to avoid truncating workflow statuses on rollback.
    }
};
