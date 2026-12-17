<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_matrices')) {
            return;
        }

        Schema::table('approval_matrices', function (Blueprint $table) {
            if (! Schema::hasColumn('approval_matrices', 'scope_type')) {
                $table->string('scope_type', 20)->default('any')->after('department_id');
            }
            if (! Schema::hasColumn('approval_matrices', 'approval_mode')) {
                $table->string('approval_mode', 10)->default('all')->after('scope_type');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('approval_matrices')) {
            return;
        }

        Schema::table('approval_matrices', function (Blueprint $table) {
            if (Schema::hasColumn('approval_matrices', 'approval_mode')) {
                $table->dropColumn('approval_mode');
            }
            if (Schema::hasColumn('approval_matrices', 'scope_type')) {
                $table->dropColumn('scope_type');
            }
        });
    }
};
