<?php

namespace Tests\Feature;

use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Currency;
use App\Models\Master\ExpenseCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ClientExpenseMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpensePwaReferenceApiTest extends TestCase
{
    use RefreshDatabase;

    private function createRequester(): User
    {
        $role = Role::create(['name' => 'PWA Requester', 'slug' => 'pwa-requester']);
        foreach (['expense.view', 'expense.create', 'expense.submit'] as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]));
        }

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_payment_types_endpoint_returns_all_seven_client_types(): void
    {
        $user = $this->createRequester();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/expenses/payment-types')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(7, 'data');

        $labels = collect($response->json('data'))->pluck('label')->all();
        $this->assertSame([
            'Settlement Advance',
            'Cash Advance',
            'Supplier Payment',
            'Staff Reimbursement',
            'Cash Received',
            'Cash Disbursement',
            'Loan of the employee',
        ], $labels);
    }

    public function test_expense_request_supports_cash_received_and_cash_disbursement(): void
    {
        $user = $this->createRequester();
        $coa = ChartOfAccount::create([
            'code' => '5200',
            'name' => 'Direct Activity Costs',
            'account_type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_header' => false,
            'is_active' => true,
        ]);
        $bcat = BudgetCategory::create(['code' => 'BCAT', 'name' => 'Program', 'is_active' => true]);
        $budgetLine = BudgetLine::create([
            'budget_category_id' => $bcat->id,
            'line_code' => 'BL-001',
            'description' => 'Operational',
            'total_amount' => 1000000,
            'gl_account_id' => $coa->id,
            'is_active' => true,
        ]);
        $category = ExpenseCategory::create([
            'code' => 'EXP-SUPPLIES',
            'name' => 'Supplies',
            'default_gl_account_id' => $coa->id,
            'is_active' => true,
        ]);

        foreach (['cash_received', 'cash_disbursement'] as $type) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/expenses/requests', [
                    'expense_type' => $type,
                    'request_date' => '2026-12-07',
                    'currency_code' => 'IDR',
                    'description' => "Test {$type}",
                    'lines' => [[
                        'expense_category_id' => $category->id,
                        'budget_line_id' => $budgetLine->id,
                        'description' => "Line {$type}",
                        'amount' => 50000,
                    ]],
                ])
                ->assertCreated()
                ->assertJsonPath('data.expense_type', $type);
        }
    }

    public function test_quick_create_donor_works_for_expense_requester_and_appears_in_options(): void
    {
        $user = $this->createRequester();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/quick-donors', [
                'code' => '990001',
                'name' => 'New Partner Foundation',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', '990001')
            ->assertJsonPath('data.name', 'New Partner Foundation')
            ->assertJsonPath('data.type', 'Institutional');

        $options = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/master/donors?options=true')
            ->assertOk()
            ->json('data');

        $codes = collect($options)->pluck('code')->all();
        $this->assertContains('990001', $codes);
    }

    public function test_client_expense_master_seeder_populates_donors_and_categories(): void
    {
        $user = $this->createRequester();
        Currency::create(['code' => 'IDR', 'name' => 'Rupiah', 'is_base_currency' => true, 'is_active' => true]);
        foreach (['5100', '5200', '5300', '5400'] as $code) {
            ChartOfAccount::create([
                'code' => $code,
                'name' => "Expense {$code}",
                'account_type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'is_header' => false,
                'is_active' => true,
            ]);
        }

        $this->seed(ClientExpenseMasterSeeder::class);

        $donors = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/master/donors?options=true')
            ->assertOk()
            ->json('data');

        $this->assertCount(7, $donors);
        $this->assertContains('620001', collect($donors)->pluck('code')->all());
        $this->assertContains('440017', collect($donors)->pluck('code')->all());

        $categories = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/master/expense-categories?options=true')
            ->assertOk()
            ->json('data');

        $this->assertCount(7, $categories);
        $this->assertEqualsCanonicalizing([
            'Supplies',
            'Local transportation and Airfare',
            'Accommodation',
            'Consumption',
            'Honorarium',
            'Admin',
            'Pajak',
        ], collect($categories)->pluck('name')->all());
    }

    public function test_next_document_number_skips_soft_deleted_request_numbers(): void
    {
        $user = $this->createRequester();
        $coa = ChartOfAccount::create([
            'code' => '5200',
            'name' => 'Direct Activity',
            'account_type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_header' => false,
            'is_active' => true,
        ]);
        $bcat = BudgetCategory::create(['code' => 'BCAT', 'name' => 'Program', 'is_active' => true]);
        $budgetLine = BudgetLine::create([
            'budget_category_id' => $bcat->id,
            'line_code' => 'BL-002',
            'description' => 'Operational',
            'total_amount' => 5000000,
            'gl_account_id' => $coa->id,
            'is_active' => true,
        ]);
        $category = ExpenseCategory::create([
            'code' => 'EXP-SUPPLIES',
            'name' => 'Supplies',
            'default_gl_account_id' => $coa->id,
            'is_active' => true,
        ]);

        $parent = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/requests', [
                'expense_type' => 'cash_advance',
                'request_date' => '2026-12-16',
                'activity_start_date' => '2026-12-17',
                'activity_end_date' => '2026-12-18',
                'currency_code' => 'IDR',
                'description' => 'Parent CA',
                'lines' => [[
                    'expense_category_id' => $category->id,
                    'budget_line_id' => $budgetLine->id,
                    'description' => 'CA line',
                    'quantity' => 1,
                    'unit' => 'paket',
                    'frequency' => 1,
                    'unit_price' => 1000000,
                    'amount' => 1000000,
                ]],
            ])
            ->assertCreated();

        $draftToDelete = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/requests', [
                'expense_type' => 'reimbursement',
                'request_date' => '2026-12-16',
                'currency_code' => 'IDR',
                'description' => 'Draft to delete',
                'lines' => [[
                    'expense_category_id' => $category->id,
                    'budget_line_id' => $budgetLine->id,
                    'description' => 'Temp line',
                    'amount' => 50000,
                ]],
            ])
            ->assertCreated();

        \App\Models\Expense\ExpenseRequest::query()->findOrFail($draftToDelete->json('data.id'))->delete();

        $settlement = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/requests', [
                'expense_type' => 'settlement_advance',
                'parent_expense_request_id' => $parent->json('data.id'),
                'request_date' => '2026-12-16',
                'currency_code' => 'IDR',
                'description' => 'Settlement after soft delete',
                'attachments' => ['nota.pdf'],
                'lines' => [[
                    'expense_category_id' => $category->id,
                    'budget_line_id' => $budgetLine->id,
                    'description' => 'Settlement line',
                    'quantity' => 1,
                    'unit' => 'paket',
                    'frequency' => 1,
                    'unit_price' => 100000,
                    'amount' => 100000,
                    'gl_account_id' => $coa->id,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.request_number', 'REQ-2026-000003');

        $submitPermission = Permission::firstOrCreate(['slug' => 'expense.submit'], ['name' => 'Submit Expense', 'module' => 'expense']);
        $user->role->permissions()->syncWithoutDetaching([$submitPermission->id]);

        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/expenses/requests/'.$settlement->json('data.id').'/submit')
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');
    }
}
