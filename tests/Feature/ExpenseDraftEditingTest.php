<?php

namespace Tests\Feature;

use App\Models\Expense\ExpenseRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseDraftEditingTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_update_an_existing_draft_without_creating_another_request(): void
    {
        $role = Role::create(['name' => 'Expense requester', 'slug' => 'expense-requester']);
        $role->permissions()->attach(Permission::create(['name' => 'Create expense', 'slug' => 'expense.create']));
        $user = User::factory()->create(['role_id' => $role->id]);
        $draft = ExpenseRequest::create([
            'request_number' => 'EXP-DRAFT-EDIT-001',
            'requester_id' => $user->id,
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-01',
            'description' => 'Old draft description',
            'status' => 'draft',
        ]);
        $draft->lines()->create(['description' => 'Old line', 'amount' => 100, 'line_order' => 1]);

        $response = $this->actingAs($user, 'sanctum')->putJson("/api/v1/expenses/requests/{$draft->id}", [
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-02',
            'currency_code' => 'IDR',
            'description' => 'Updated draft description',
            'lines' => [['description' => 'Updated line', 'amount' => 250]],
            'funding_allocations' => [],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.id', $draft->id)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.description', 'Updated draft description');
        $this->assertDatabaseCount('expense_requests', 1);
        $this->assertDatabaseHas('expense_request_lines', [
            'expense_request_id' => $draft->id,
            'description' => 'Updated line',
            'deleted_at' => null,
        ]);
    }

    public function test_only_the_owner_can_edit_a_draft_and_submitted_requests_are_immutable(): void
    {
        $role = Role::create(['name' => 'Expense editors', 'slug' => 'expense-editors']);
        $role->permissions()->attach(Permission::create(['name' => 'Create expenses', 'slug' => 'expense.create']));
        $owner = User::factory()->create(['role_id' => $role->id]);
        $otherUser = User::factory()->create(['role_id' => $role->id]);
        $draft = ExpenseRequest::create([
            'request_number' => 'EXP-DRAFT-EDIT-002',
            'requester_id' => $owner->id,
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-01',
            'description' => 'Owner draft',
            'status' => 'draft',
        ]);
        $payload = [
            'expense_type' => 'reimbursement',
            'request_date' => '2026-12-02',
            'description' => 'Attempted edit',
            'lines' => [['description' => 'Line', 'amount' => 100]],
        ];

        $this->actingAs($otherUser, 'sanctum')
            ->putJson("/api/v1/expenses/requests/{$draft->id}", $payload)
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')->putJson("/api/v1/expenses/requests/{$draft->id}", $payload)->assertOk();
        $draft->refresh()->update(['status' => 'submitted']);

        $this->putJson("/api/v1/expenses/requests/{$draft->id}", $payload)->assertUnprocessable();
        $this->assertDatabaseHas('expense_requests', ['id' => $draft->id, 'status' => 'submitted']);
    }
}
