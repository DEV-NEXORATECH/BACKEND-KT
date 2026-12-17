<?php

namespace Database\Seeders;

use App\Models\Master\ApprovalMatrix;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Authoritative 3-stage Scheme of Delegation (SoD) approval chain for Expense.
 *
 * Stage 1 (Budget Holder — approval_mode: any, 1 approver completes the stage):
 *   - Campaigns Lead (Abil): project budgets only, up to USD 10,000 / IDR 178,000,000
 *   - PoM (Denny): project + internal KT budgets, up to USD 15,000 / IDR 267,000,000
 *   - Board of Executives (Sandika & Sarah Megumi): all scopes, no limit
 * Stage 2: Finance Officer (Winda Apriyani)
 * Stage 3: Finance Manager (Syaifani Auliana Havid)
 */
class ExpenseApprovalChainSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'budget-holder' => 'Budget Holder',
            'finance-officer' => 'Finance Officer',
            'finance-manager' => 'Finance Manager',
            'board-director' => 'Board of Executives',
        ];
        $roleIds = [];
        foreach ($roles as $slug => $name) {
            $roleIds[$slug] = Role::firstOrCreate(['slug' => $slug], ['name' => $name])->id;
        }

        // Ensure Board of Executives role has baseline approval permissions when newly created.
        $boardRole = Role::find($roleIds['board-director']);
        if ($boardRole && $boardRole->permissions()->count() === 0) {
            $permissionIds = Permission::query()
                ->whereIn('slug', ['dashboard.view', 'expenses-approvals.view', 'expense.view', 'expense.approve', 'expenses.approve'])
                ->pluck('id');
            if ($permissionIds->isNotEmpty()) {
                $boardRole->permissions()->syncWithoutDetaching($permissionIds->all());
            }
        }

        // Ensure Sandika exists (idempotent; preserves any existing account/email matched by name).
        $sandika = User::query()
            ->whereRaw('LOWER(email) = ?', ['sandika@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Sandika%')
            ->first();
        if (! $sandika) {
            $sandika = User::create([
                'name' => 'Sandika',
                'email' => 'sandika@kaoemtelapak.org',
                'password' => Hash::make('password123'),
                'role_id' => $roleIds['board-director'],
                'must_change_password' => true,
            ]);
        }

        $abil = User::query()
            ->whereRaw('LOWER(email) = ?', ['abil.akbar@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Abil Ahmad Akbar%')
            ->first();
        $denny = User::query()
            ->whereRaw('LOWER(email) = ?', ['denny.bhatara@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Denny Bhatara%')
            ->first();
        $megumi = User::query()
            ->whereRaw('LOWER(email) = ?', ['sarah.megumi@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Sarah%Megumi%')
            ->first();
        $winda = User::query()
            ->whereRaw('LOWER(email) = ?', ['winda.apriani@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Winda Apriyani%')
            ->first();
        $syaifani = User::query()
            ->whereRaw('LOWER(email) = ?', ['syaifani.havid@kaoemtelapak.org'])
            ->orWhere('name', 'like', '%Syaifani Auliana Havid%')
            ->first();

        // Replace legacy 4-level / per-project expense rows with one global SoD matrix.
        ApprovalMatrix::withoutGlobalScope('fiscal_year_context')
            ->where('module', 'expense')
            ->delete();

        $tenK = 178000000;
        $fifteenK = 267000000;

        $stages = [
            [
                'level' => 1,
                'user' => $abil,
                'role' => 'budget-holder',
                'min_amount' => 0,
                'max_amount' => $tenK,
                'scope_type' => 'project',
                'approval_mode' => 'any',
                'title' => 'Budget Holder (Campaigns Lead)',
                'description' => 'Project budgets only up to USD 10,000 / IDR 178,000,000 (1 Budget Holder required).',
            ],
            [
                'level' => 1,
                'user' => $denny,
                'role' => 'budget-holder',
                'min_amount' => 0,
                'max_amount' => $fifteenK,
                'scope_type' => 'any',
                'approval_mode' => 'any',
                'title' => 'Budget Holder (PoM)',
                'description' => 'Project and internal KT budgets up to USD 15,000 / IDR 267,000,000 (1 Budget Holder required).',
            ],
            [
                'level' => 1,
                'user' => $sandika,
                'role' => 'board-director',
                'min_amount' => 0,
                'max_amount' => null,
                'scope_type' => 'any',
                'approval_mode' => 'any',
                'title' => 'Budget Holder (Board of Executives)',
                'description' => 'All scopes, no amount limit (1 Budget Holder required).',
            ],
            [
                'level' => 1,
                'user' => $megumi,
                'role' => 'board-director',
                'min_amount' => 0,
                'max_amount' => null,
                'scope_type' => 'any',
                'approval_mode' => 'any',
                'title' => 'Budget Holder (Board of Executives)',
                'description' => 'All scopes, no amount limit (1 Budget Holder required).',
            ],
            [
                'level' => 2,
                'user' => $winda,
                'role' => 'finance-officer',
                'min_amount' => 0,
                'max_amount' => null,
                'scope_type' => 'any',
                'approval_mode' => 'all',
                'title' => 'Finance Officer',
                'description' => 'Finance review after Budget Holder approval.',
            ],
            [
                'level' => 3,
                'user' => $syaifani,
                'role' => 'finance-manager',
                'min_amount' => 0,
                'max_amount' => null,
                'scope_type' => 'any',
                'approval_mode' => 'all',
                'title' => 'Finance Manager',
                'description' => 'Finance Manager approval after Finance Officer review.',
            ],
        ];

        foreach ($stages as $stage) {
            $matrix = ApprovalMatrix::create([
                'fiscal_year_id' => null,
                'module' => 'expense',
                'project_id' => null,
                'donor_id' => null,
                'department_id' => null,
                'scope_type' => $stage['scope_type'],
                'approval_mode' => $stage['approval_mode'],
                'level' => $stage['level'],
                'min_amount' => $stage['min_amount'],
                'max_amount' => $stage['max_amount'],
                'role_id' => $stage['user'] ? null : $roleIds[$stage['role']],
                'user_id' => $stage['user']?->id,
                'employee_id' => $stage['user']?->employee_id,
                'approver_title' => $stage['title'],
                'description' => $stage['description'],
                'is_conditional_project_manager' => false,
                'is_active' => true,
            ]);
            // Bypass FiscalYearScopedTrait::creating defaulting so SoD rules remain global across all fiscal years.
            if ($matrix->fiscal_year_id !== null) {
                $matrix->forceFill(['fiscal_year_id' => null])->saveQuietly();
            }
        }
    }
}
