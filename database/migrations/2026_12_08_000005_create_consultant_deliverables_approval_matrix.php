<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_matrices')) {
            return;
        }

        DB::table('approval_matrices')->where('module', 'scn')->whereNull('deleted_at')->get()
            ->each(function ($source) {
                $query = DB::table('approval_matrices')
                    ->where('module', 'consultant_deliverable')
                    ->where('fiscal_year_id', $source->fiscal_year_id)
                    ->where('level', $source->level);
                foreach (['project_id', 'donor_id', 'department_id'] as $scope) {
                    $source->{$scope} === null
                        ? $query->whereNull($scope)
                        : $query->where($scope, $source->{$scope});
                }
                if ($query->whereNull('deleted_at')->exists()) {
                    return;
                }

                $row = (array) $source;
                unset($row['id']);
                $row['module'] = 'consultant_deliverable';
                $row['created_at'] = now();
                $row['updated_at'] = now();
                DB::table('approval_matrices')->insert($row);
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('approval_matrices')) {
            DB::table('approval_matrices')->where('module', 'consultant_deliverable')->delete();
        }
    }
};
