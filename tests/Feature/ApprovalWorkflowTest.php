<?php

namespace Tests\Feature;

use App\Models\ApprovalWorkflowRun;
use App\Models\Expense\ExpenseRequest;
use App\Models\Master\ApprovalMatrix;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_follows_configured_two_level_approval_matrix(): void
    {
        ApprovalMatrix::query()->delete();
        $requesterRole = $this->role('Requester', ['expense.submit']);
        $budgetHolderRole = $this->role('Budget Holder', ['expense.approve']);
        $financeRole = $this->role('Finance', ['expense.approve', 'expense.verify']);
        $requester = User::factory()->create(['role_id' => $requesterRole->id]);
        $budgetHolder = User::factory()->create(['name' => 'Denny Bhatara', 'role_id' => $budgetHolderRole->id]);
        $finance = User::factory()->create(['role_id' => $financeRole->id]);

        ApprovalMatrix::create(['module' => 'expense', 'level' => 1, 'min_amount' => 0, 'role_id' => $budgetHolderRole->id, 'is_active' => true]);
        ApprovalMatrix::create(['module' => 'expense', 'level' => 2, 'min_amount' => 0, 'role_id' => $financeRole->id, 'is_active' => true]);
        $expense = ExpenseRequest::create(['request_number' => 'EXP-WF-001', 'requester_id' => $requester->id, 'expense_type' => 'reimbursement', 'request_date' => '2026-09-23', 'description' => 'Two-stage approval', 'attachments' => ['receipt.pdf'], 'total_amount' => 500, 'status' => 'draft']);

        $this->actingAs($requester, 'sanctum')->postJson("/api/v1/expenses/requests/{$expense->id}/submit")->assertOk();
        $this->actingAs($finance, 'sanctum')->postJson("/api/v1/expenses/requests/{$expense->id}/verify")->assertOk()->assertJsonPath('data.status', 'verified');
        $this->actingAs($finance, 'sanctum')->postJson("/api/v1/expenses/requests/{$expense->id}/approve")->assertUnprocessable();
        $this->actingAs($budgetHolder, 'sanctum')->postJson("/api/v1/expenses/requests/{$expense->id}/approve")->assertOk()->assertJsonPath('data.status', 'verified');
        $this->actingAs($finance, 'sanctum')->postJson("/api/v1/expenses/requests/{$expense->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame('approved', ApprovalWorkflowRun::query()->first()->status);
        $this->assertDatabaseCount('approval_workflow_actions', 2);
    }

    public function test_missing_workflow_does_not_fallback_to_matrix_preview(): void
    {
        ApprovalMatrix::query()->delete();
        $requesterRole = $this->role('Requester Without Run', ['expense.submit']);
        $approverRole = $this->role('Configured Approver Without Run', ['expense.approve']);
        $requester = User::factory()->create(['role_id' => $requesterRole->id]);
        $approver = User::factory()->create(['name' => 'Denny Bhatara', 'role_id' => $approverRole->id]);

        ApprovalMatrix::create([
            'module' => 'expense',
            'level' => 1,
            'min_amount' => 0,
            'role_id' => $approverRole->id,
            'is_active' => true,
        ]);
        $expense = ExpenseRequest::create([
            'request_number' => 'EXP-WF-NO-RUN',
            'requester_id' => $requester->id,
            'expense_type' => 'reimbursement',
            'request_date' => '2026-09-23',
            'description' => 'Configured matrix without workflow run',
            'attachments' => ['receipt.pdf'],
            'total_amount' => 500,
            'status' => 'submitted',
        ]);

        $progress = app(ApprovalWorkflowService::class)->progressFor('expense', $expense, $approver);

        $this->assertFalse($progress['can_approve']);
        $this->assertSame('approval_not_started', $progress['can_approve_reason']);
        $this->assertSame([], $progress['steps']);
    }

    public function test_expense_preview_shows_all_non_requester_configured_levels(): void
    {
        ApprovalMatrix::query()->delete();
        $requesterRole = $this->role('Preview Requester', ['expense.submit']);
        $approverRole = $this->role('Preview Approver', ['expense.approve']);
        $requester = User::factory()->create(['role_id' => $requesterRole->id]);
        $approver = User::factory()->create(['role_id' => $approverRole->id]);

        ApprovalMatrix::create([
            'module' => 'expense', 'level' => 1, 'min_amount' => 178000000,
            'max_amount' => null, 'user_id' => $requester->id, 'is_active' => true,
        ]);
        ApprovalMatrix::create([
            'module' => 'expense', 'level' => 2, 'min_amount' => 0,
            'role_id' => $approverRole->id, 'is_active' => true,
        ]);
        ApprovalMatrix::create([
            'module' => 'expense', 'level' => 4, 'min_amount' => 267000000,
            'role_id' => $approverRole->id, 'is_active' => true,
        ]);

        $expense = new ExpenseRequest(['requester_id' => $requester->id]);
        $progress = app(ApprovalWorkflowService::class)->previewFor('expense', $expense, 500, $requester, true);

        $this->assertSame([2, 4], collect($progress['configured_steps'])->pluck('level')->all());
        $this->assertSame([$approver->name, $approver->name], collect($progress['configured_steps'])->pluck('approvers')->flatten(1)->pluck('name')->all());

        $expense->forceFill([
            'request_number' => 'EXP-WF-PREVIEW',
            'expense_type' => 'reimbursement',
            'request_date' => '2026-09-23',
            'description' => 'Approval preview detail regression',
            'status' => 'draft',
        ])->save();
        app(ApprovalWorkflowService::class)->start('expense', $expense, 500, $requester->id);
        $detailProgress = app(ApprovalWorkflowService::class)->progressFor('expense', $expense->fresh(), $requester, true);

        $this->assertSame([2, 4], collect($detailProgress['configured_steps'])->pluck('level')->all());
        $this->assertSame(['current', 'upcoming'], collect($detailProgress['configured_steps'])->pluck('status')->all());
    }

    private function role(string $name, array $permissions): Role
    {
        $role = Role::firstOrCreate(['slug' => str($name)->slug()->toString()], ['name' => $name]);
        foreach ($permissions as $permission) $role->permissions()->attach(Permission::firstOrCreate(['slug' => $permission], ['name' => $permission]));
        return $role;
    }
}
