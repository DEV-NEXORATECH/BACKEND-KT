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

    public function test_expense_sod_scopes_limits_and_any_one_budget_holder_mode(): void
    {
        $requesterRole = $this->role('Staff Requester', ['expense.submit']);
        $bhRole = $this->role('Budget Holder', ['expense.approve', 'expenses-approvals.view']);
        $foRole = $this->role('Finance Officer', ['expense.approve', 'expense.verify']);
        $fmRole = $this->role('Finance Manager', ['expense.approve']);
        $boardRole = $this->role('Board of Executives', ['expense.approve', 'expenses-approvals.view']);

        $requester = User::factory()->create(['name' => 'Staff A', 'role_id' => $requesterRole->id]);
        $abil = User::factory()->create(['name' => 'Abil Ahmad Akbar', 'email' => 'abil.akbar@kaoemtelapak.org', 'role_id' => $bhRole->id]);
        $denny = User::factory()->create(['name' => 'Denny Bhatara', 'email' => 'denny.bhatara@kaoemtelapak.org', 'role_id' => $bhRole->id]);
        $sandika = User::factory()->create(['name' => 'Sandika', 'email' => 'sandika@kaoemtelapak.org', 'role_id' => $boardRole->id]);
        $megumi = User::factory()->create(['name' => 'Sarah Megumi', 'email' => 'sarah.megumi@kaoemtelapak.org', 'role_id' => $bhRole->id]);
        $winda = User::factory()->create(['name' => 'Winda Apriyani', 'email' => 'winda.apriani@kaoemtelapak.org', 'role_id' => $foRole->id]);
        $syaifani = User::factory()->create(['name' => 'Syaifani Auliana Havid', 'email' => 'syaifani.havid@kaoemtelapak.org', 'role_id' => $fmRole->id]);

        \App\Models\Master\FiscalYear::updateOrCreate(['year' => 2026], [
            'name' => 'Fiscal Year 2026',
            'calendar_code' => 'JAN-DEC',
            'start_month' => 1,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
            'is_active' => true,
        ]);

        $this->seed(\Database\Seeders\ExpenseApprovalChainSeeder::class);

        // Seeded SoD matrices must remain global (fiscal_year_id = null) even when an active fiscal year exists.
        $this->assertSame(
            0,
            ApprovalMatrix::withoutGlobalScope('fiscal_year_context')->where('module', 'expense')->whereNotNull('fiscal_year_id')->count()
        );

        $workflow = app(ApprovalWorkflowService::class);
        $l1Names = function (?int $projectId, float $amount) use ($workflow, $requester): array {
            $exp = new ExpenseRequest(['requester_id' => $requester->id, 'project_id' => $projectId]);
            $preview = $workflow->previewFor('expense', $exp, $amount, $requester);
            $steps = collect($preview['configured_steps']);
            // Always 3 stages max (no Level 4)
            $this->assertSame([1, 2, 3], $steps->pluck('level')->unique()->values()->all());
            return $steps->where('level', 1)->pluck('approver_name')->values()->all();
        };

        // 1. Project small (50M) -> Abil, Denny, Sandika, Megumi
        $this->assertSame(['Abil Ahmad Akbar', 'Denny Bhatara', 'Sandika', 'Sarah Megumi'], $l1Names(1, 50_000_000));
        // 1b. Donor-funded project (FCDO, no project_id) 50M -> Abil included; INTERNAL donor 50M -> Abil excluded
        $fcdoDonor = \App\Models\Master\Donor::create(['code' => '400011', 'name' => 'FCDO - UK Embassy', 'type' => 'Government', 'is_active' => true]);
        $internalDonor = \App\Models\Master\Donor::create(['code' => '620001', 'name' => 'INTERNAL', 'type' => 'Internal', 'is_active' => true]);
        $fcdoPreview = $workflow->previewFor('expense', new ExpenseRequest(['requester_id' => $requester->id, 'donor_id' => $fcdoDonor->id]), 50_000_000, $requester);
        $this->assertSame(
            ['Abil Ahmad Akbar', 'Denny Bhatara', 'Sandika', 'Sarah Megumi'],
            collect($fcdoPreview['configured_steps'])->where('level', 1)->pluck('approver_name')->values()->all()
        );
        $internalPreview = $workflow->previewFor('expense', new ExpenseRequest(['requester_id' => $requester->id, 'donor_id' => $internalDonor->id]), 50_000_000, $requester);
        $this->assertSame(
            ['Denny Bhatara', 'Sandika', 'Sarah Megumi'],
            collect($internalPreview['configured_steps'])->where('level', 1)->pluck('approver_name')->values()->all()
        );
        // 2. Project 200M (> 178M) -> Denny, Sandika, Megumi (Abil excluded)
        $this->assertSame(['Denny Bhatara', 'Sandika', 'Sarah Megumi'], $l1Names(1, 200_000_000));
        // 3. Internal KT 100M (no project) -> Denny, Sandika, Megumi (Abil excluded: project-only)
        $this->assertSame(['Denny Bhatara', 'Sandika', 'Sarah Megumi'], $l1Names(null, 100_000_000));
        // 4. Above 267M (300M) -> Sandika, Megumi only
        $this->assertSame(['Sandika', 'Sarah Megumi'], $l1Names(1, 300_000_000));

        // 5. End-to-end "any" mode: 1 Budget Holder (Denny) approves -> siblings skipped -> directly to Winda -> Syaifani
        $expense = ExpenseRequest::create([
            'request_number' => 'EXP-SOD-001',
            'requester_id' => $requester->id,
            'project_id' => null,
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-17',
            'description' => 'Internal KT 100M test',
            'attachments' => ['nota.pdf'],
            'total_amount' => 100_000_000,
            'status' => 'draft',
        ]);

        $workflow->start('expense', $expense, 100_000_000, $requester->id);
        $expense->update(['status' => 'submitted']);

        // Abil cannot approve internal KT expense
        $this->assertFalse($workflow->progressFor('expense', $expense, $abil)['can_approve']);
        // Denny, Sandika, Megumi can all approve Level 1
        $dennyProgress = $workflow->progressFor('expense', $expense, $denny);
        $this->assertTrue($dennyProgress['can_approve']);
        $this->assertSame('Budget Holder (salah satu)', $dennyProgress['current_stage']);
        $this->assertSame(3, $dennyProgress['total_count']);
        $this->assertTrue($workflow->progressFor('expense', $expense, $sandika)['can_approve']);
        $this->assertTrue($workflow->progressFor('expense', $expense, $megumi)['can_approve']);

        // Denny approves Level 1 -> immediately advances to Level 2 (Winda)
        $res1 = $workflow->approve('expense', $expense, $denny, 'Approved by PoM');
        $this->assertFalse($res1['completed']);
        $this->assertSame(2, $res1['next_level']);

        $run = ApprovalWorkflowRun::query()->where('approvable_id', $expense->id)->firstOrFail();
        $this->assertSame(2, $run->actions()->where('level', 1)->where('status', 'skipped')->count());
        $this->assertSame(1, $run->actions()->where('level', 1)->where('status', 'approved')->count());

        // Winda approves Level 2 -> advances to Level 3 (Syaifani)
        $res2 = $workflow->approve('expense', $expense, $winda, 'OK Finance');
        $this->assertFalse($res2['completed']);
        $this->assertSame(3, $res2['next_level']);

        // Syaifani approves Level 3 -> completed
        $res3 = $workflow->approve('expense', $expense, $syaifani, 'Approved FM');
        $this->assertTrue($res3['completed']);
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_default_all_mode_still_requires_every_approver_at_same_level(): void
    {
        ApprovalMatrix::query()->delete();
        $role = $this->role('Dual Approver', ['expense.approve']);
        $requester = User::factory()->create(['role_id' => $role->id]);
        $approverA = User::factory()->create(['name' => 'Approver A', 'role_id' => $role->id]);
        $approverB = User::factory()->create(['name' => 'Approver B', 'role_id' => $role->id]);

        ApprovalMatrix::create(['module' => 'po', 'level' => 1, 'min_amount' => 0, 'user_id' => $approverA->id, 'approval_mode' => 'all', 'is_active' => true]);
        ApprovalMatrix::create(['module' => 'po', 'level' => 1, 'min_amount' => 0, 'user_id' => $approverB->id, 'approval_mode' => 'all', 'is_active' => true]);

        $doc = ExpenseRequest::create([
            'request_number' => 'EXP-ALL-001',
            'requester_id' => $requester->id,
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-17',
            'description' => 'Regression all mode',
            'attachments' => ['nota.pdf'],
            'total_amount' => 1000,
            'status' => 'submitted',
        ]);

        $workflow = app(ApprovalWorkflowService::class);
        $workflow->start('po', $doc, 1000, $requester->id);

        $first = $workflow->approve('po', $doc, $approverA, 'First');
        $this->assertFalse($first['completed']);
        $this->assertSame(1, $first['next_level']);

        $second = $workflow->approve('po', $doc, $approverB, 'Second');
        $this->assertTrue($second['completed']);
    }

    private function role(string $name, array $permissions): Role
    {
        $role = Role::firstOrCreate(['slug' => str($name)->slug()->toString()], ['name' => $name]);
        foreach ($permissions as $permission) $role->permissions()->attach(Permission::firstOrCreate(['slug' => $permission], ['name' => $permission]));
        return $role;
    }
}
