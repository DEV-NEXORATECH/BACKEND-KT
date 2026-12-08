<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('grant_agreements') && Schema::hasColumn('grant_agreements', 'relation_no')) {
            Schema::table('grant_agreements', function (Blueprint $table): void {
                $table->dropUnique(['relation_no']);
            });
        }

        $dependentTables = [
            'projects',
            'project_logframes',
            'project_workplans',
            'budget_lines',
            'journal_lines',
            'prepaid_expenses',
            'bank_account_project_coas',
            'forecast_rules',
        ];

        DB::table('grant_agreements')
            ->join('donors', 'donors.id', '=', 'grant_agreements.donor_id')
            ->whereNotNull('grant_agreements.relation_no')
            ->select('grant_agreements.relation_no as old_relation_no', 'donors.code as donor_code')
            ->orderBy('grant_agreements.id')
            ->get()
            ->each(function (object $grant) use ($dependentTables): void {
                $donorCode = preg_replace('/[^A-Z0-9]+/', '', strtoupper(trim((string) $grant->donor_code))) ?: '';
                if ($donorCode === '') {
                    return;
                }

                $newRelationNo = 'D'.$donorCode;
                if ($grant->old_relation_no === $newRelationNo) {
                    return;
                }

                DB::table('grant_agreements')
                    ->where('relation_no', $grant->old_relation_no)
                    ->update(['relation_no' => $newRelationNo]);

                foreach ($dependentTables as $table) {
                    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'relation_no')) {
                        continue;
                    }

                    DB::table($table)
                        ->where('relation_no', $grant->old_relation_no)
                        ->update(['relation_no' => $newRelationNo]);
                }
            });
    }

    public function down(): void
    {
        // The previous relation values are business data and cannot be
        // reconstructed safely after this migration.
    }
};
