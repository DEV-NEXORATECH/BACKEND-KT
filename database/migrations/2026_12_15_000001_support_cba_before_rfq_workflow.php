<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cba_vendors')) {
            Schema::create('cba_vendors', function (Blueprint $table) {
                $table->id();
                $table->foreignId('cba_id')->constrained('comparative_bid_analyses')->cascadeOnDelete();
                $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
                $table->enum('status', ['invited', 'responded', 'declined'])->default('invited');
                $table->timestamps();
                $table->unique(['cba_id', 'vendor_id']);
            });
        }

        if (Schema::hasTable('vendor_quotations')) {
            Schema::table('vendor_quotations', function (Blueprint $table) {
                if (! Schema::hasColumn('vendor_quotations', 'cba_id')) {
                    $table->foreignId('cba_id')->nullable()->after('rfq_id')->constrained('comparative_bid_analyses')->cascadeOnDelete();
                    $table->unique(['cba_id', 'vendor_id']);
                }
            });

            $driver = DB::getDriverName();
            if ($driver === 'mysql') {
                $fkName = DB::table('information_schema.KEY_COLUMN_USAGE')
                    ->whereRaw('TABLE_SCHEMA = DATABASE()')
                    ->where('TABLE_NAME', 'vendor_quotations')
                    ->where('COLUMN_NAME', 'rfq_id')
                    ->whereNotNull('REFERENCED_TABLE_NAME')
                    ->value('CONSTRAINT_NAME');

                if ($fkName) {
                    DB::statement("ALTER TABLE `vendor_quotations` DROP FOREIGN KEY `{$fkName}`");
                }
                DB::statement('ALTER TABLE `vendor_quotations` MODIFY `rfq_id` BIGINT UNSIGNED NULL');
                DB::statement('ALTER TABLE `vendor_quotations` ADD CONSTRAINT `vendor_quotations_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `rfqs`(`id`) ON DELETE SET NULL');
            } else {
                Schema::table('vendor_quotations', function (Blueprint $table) {
                    $table->dropForeign(['rfq_id']);
                    $table->foreignId('rfq_id')->nullable()->change();
                    $table->foreign('rfq_id')->references('id')->on('rfqs')->nullOnDelete();
                });
            }
        }

        if (Schema::hasTable('rfqs') && ! Schema::hasColumn('rfqs', 'cba_id')) {
            Schema::table('rfqs', function (Blueprint $table) {
                $table->foreignId('cba_id')->nullable()->after('purchase_request_id')->constrained('comparative_bid_analyses')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rfqs') && Schema::hasColumn('rfqs', 'cba_id')) {
            Schema::table('rfqs', function (Blueprint $table) {
                $table->dropConstrainedForeignId('cba_id');
            });
        }

        if (Schema::hasTable('vendor_quotations') && Schema::hasColumn('vendor_quotations', 'cba_id')) {
            // Drop foreign key BEFORE dropping composite unique index (MySQL 1553 safety)
            Schema::table('vendor_quotations', function (Blueprint $table) {
                $table->dropForeign(['cba_id']);
            });
            Schema::table('vendor_quotations', function (Blueprint $table) {
                $table->dropUnique(['cba_id', 'vendor_id']);
                $table->dropColumn('cba_id');
            });
        }

        Schema::dropIfExists('cba_vendors');
    }
};
