<?php

namespace Tests\Feature;

use App\Models\Master\BankAccount;
use App\Models\Master\ApprovalMatrix;
use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Currency;
use App\Models\Master\ExpenseCategory;
use App\Models\Master\FiscalYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExpenseWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $approver;

    public function test_expense_request_posts_and_pays_with_mobile_reference(): void
    {
        [$user, $budgetLine, $category, $bank] = $this->fixture();

        $expenseId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/requests', [
                'external_request_id' => 'MOB-REQ-001',
                'expense_type' => 'reimbursement',
                'request_date' => '2026-09-20',
                'currency_code' => 'IDR',
                'description' => 'Mobile reimbursement',
                'attachments' => ['https://example.test/receipt-mob-req-001.pdf'],
                'lines' => [[
                    'expense_category_id' => $category->id,
                    'budget_line_id' => $budgetLine->id,
                    'description' => 'Transport',
                    'amount' => 150,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.external_request_id', 'MOB-REQ-001')
            ->json('data.id');

        $this->postJson("/api/v1/expenses/requests/{$expenseId}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/verify")->assertOk()->assertJsonPath('data.status', 'verified');
        $this->approveExpense($expenseId);
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/pay", [
            'bank_account_id' => $bank->id,
            'payment_date' => '2026-09-21',
            'amount' => 150,
            'reference' => 'EXP-PAY-001',
        ])->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payment_status', 'paid');

        $this->assertDatabaseHas('journals', ['reference' => 'MOB-REQ-001', 'status' => 'posted']);
        $this->assertDatabaseHas('bank_transactions', ['credit' => 150, 'status' => 'matched']);
    }

    public function test_required_receipt_can_be_uploaded_before_submission(): void
    {
        Storage::fake('local');
        [$user, $budgetLine, $category] = $this->fixture();

        $expenseId = $this->actingAs($user, 'sanctum')->postJson('/api/v1/expenses/requests', [
            'expense_type' => 'reimbursement',
            'request_date' => '2026-09-20',
            'description' => 'Receipt-controlled expense',
            'lines' => [['expense_category_id' => $category->id, 'budget_line_id' => $budgetLine->id, 'description' => 'Transport', 'amount' => 10]],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/expenses/requests/{$expenseId}/submit")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attachments');

        $upload = $this->post("/api/v1/expenses/requests/{$expenseId}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf'),
        ])->assertCreated()->assertJsonCount(1, 'data.attachments');

        $this->get("/api/v1/expenses/requests/{$expenseId}/attachments/0")
            ->assertOk()
            ->assertDownload('receipt.pdf');

        $this->postJson("/api/v1/expenses/requests/{$expenseId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');
    }

    public function test_upload_replaces_client_filename_placeholders(): void
    {
        Storage::fake('local');
        [$user, $budgetLine, $category] = $this->fixture();

        $expenseId = $this->actingAs($user, 'sanctum')->postJson('/api/v1/expenses/requests', [
            'expense_type' => 'reimbursement',
            'request_date' => '2026-09-20',
            'description' => 'Filename placeholder regression',
            'attachments' => ['receipt.pdf'],
            'lines' => [['expense_category_id' => $category->id, 'budget_line_id' => $budgetLine->id, 'description' => 'Transport', 'amount' => 10]],
        ])->assertCreated()->json('data.id');

        $this->post("/api/v1/expenses/requests/{$expenseId}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf'),
        ])->assertCreated()->assertJsonCount(1, 'data.attachments');

        $this->get("/api/v1/expenses/requests/{$expenseId}/attachments/0")
            ->assertOk()->assertDownload('receipt.pdf');
    }

    public function test_download_attachment_uses_filtered_index_for_legacy_placeholders(): void
    {
        Storage::fake('local');
        [$user, $budgetLine, $category] = $this->fixture();

        $expenseId = $this->actingAs($user, 'sanctum')->postJson('/api/v1/expenses/requests', [
            'expense_type' => 'reimbursement',
            'request_date' => '2026-09-20',
            'description' => 'Legacy attachment index regression',
            'attachments' => ['receipt.pdf'],
            'lines' => [['expense_category_id' => $category->id, 'budget_line_id' => $budgetLine->id, 'description' => 'Transport', 'amount' => 10]],
        ])->assertCreated()->json('data.id');

        $path = "expense-attachments/{$expenseId}/real-receipt.pdf";
        Storage::disk('local')->put($path, '%PDF-1.4 test');
        \App\Models\Expense\ExpenseRequest::findOrFail($expenseId)->update([
            'attachments' => ['receipt.pdf', $path],
        ]);

        $this->get("/api/v1/expenses/requests/{$expenseId}/attachments/0")
            ->assertOk()
            ->assertDownload('real-receipt.pdf');
    }

    public function test_expense_payment_uses_new_fx_rate_and_preserves_request_snapshot(): void
    {
        [$user, $budgetLine, $category, $bank] = $this->fixture();
        $expenseId = $this->actingAs($user, 'sanctum')->postJson('/api/v1/expenses/requests', [
            'expense_type' => 'reimbursement', 'request_date' => '2026-09-20', 'currency_code' => 'USD', 'exchange_rate' => 15000, 'description' => 'FX expense', 'attachments' => ['receipt-fx.pdf'],
            'lines' => [['expense_category_id' => $category->id, 'budget_line_id' => $budgetLine->id, 'description' => 'FX travel', 'amount' => 100]],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/submit")->assertOk();
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/verify")->assertOk();
        $this->approveExpense($expenseId);
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/post")->assertOk();
        $this->postJson("/api/v1/expenses/requests/{$expenseId}/pay", ['bank_account_id' => $bank->id, 'payment_date' => '2026-09-21', 'amount' => 100, 'exchange_rate' => 15300])->assertCreated();
        // Requester FX is intentionally normalized to 1; the payment captures
        // the actual settlement rate and calculates the complete FX delta.
        $this->assertDatabaseHas('expense_requests', ['id' => $expenseId, 'exchange_rate' => 1, 'currency_code' => 'USD']);
        $this->assertDatabaseHas('payments', ['expense_request_id' => $expenseId, 'exchange_rate' => 15300, 'converted_amount' => 1530000, 'fx_gain_loss' => 1529900]);
        $journalId = \App\Models\Finance\Payment::where('expense_request_id', $expenseId)->value('journal_id');
        $this->assertSame((float) \App\Models\Accounting\JournalLine::where('journal_id', $journalId)->sum('debit'), (float) \App\Models\Accounting\JournalLine::where('journal_id', $journalId)->sum('credit'));
    }

    public function test_expense_request_can_use_non_active_fiscal_year_budget_line_without_404(): void
    {
        Storage::fake('local');
        [$user, $budgetLine, $category] = $this->fixture();

        $fy2025 = FiscalYear::create([
            'year' => 2025,
            'name' => 'FY 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_active' => false,
            'is_closed' => false,
        ]);
        FiscalYear::create([
            'year' => 2026,
            'name' => 'FY 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_closed' => false,
        ]);

        // Place the budget line in FY 2025 while FY 2026 is the active fiscal year.
        $budgetLine->update([
            'fiscal_year_id' => $fy2025->id,
            'line_code' => 'BL-FOREST-2025-1',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/expenses/requests', [
                'expense_type' => 'reimbursement',
                'request_date' => '2025-02-06',
                'currency_code' => 'IDR',
                'description' => 'Cross fiscal year expense test',
                'lines' => [[
                    'expense_category_id' => $category->id,
                    'budget_line_id' => $budgetLine->id,
                    'description' => 'Field transport',
                    'amount' => 150000,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.fiscal_year_id', $fy2025->id)
            ->assertJsonPath('data.lines.0.budget_line_code', 'BL-FOREST-2025-1');

        $expenseId = $response->json('data.id');

        // Follow-up route-bound actions must also succeed without sending fiscal_year_id=2025.
        $this->post("/api/v1/expenses/requests/{$expenseId}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf'),
        ])->assertCreated();

        $this->postJson("/api/v1/expenses/requests/{$expenseId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');
    }

    private function fixture(): array
    {
        $role = Role::create(['name' => 'Expense Role', 'slug' => 'expense-role']);
        foreach (['expense.view', 'expense.create', 'expense.submit', 'expense.verify', 'expense.approve', 'expense.post', 'expense.pay'] as $permission) {
            $role->permissions()->attach(Permission::create(['name' => $permission, 'slug' => $permission]));
        }
        $user = User::factory()->create(['role_id' => $role->id]);
        $approverRole = Role::create(['name' => 'Test Super Admin', 'slug' => 'super-admin']);
        foreach (['expense.view', 'expense.approve', 'expense.post', 'expense.pay'] as $permission) {
            $approverRole->permissions()->attach(Permission::firstOrCreate(['slug' => $permission], ['name' => $permission]));
        }
        $this->approver = User::factory()->create(['role_id' => $approverRole->id, 'email' => 'expense-approver@example.test']);
        // The workflow service requires an explicit matrix action. Keep the
        // fixture aligned with production approval behavior instead of relying
        // on a missing/default matrix or bypassing approval in the test.
        ApprovalMatrix::create([
            'module' => 'expense',
            'level' => 1,
            'min_amount' => 0,
            'max_amount' => null,
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $currency = Currency::create(['code' => 'IDR', 'name' => 'Rupiah', 'is_base_currency' => true, 'is_active' => true]);
        $cash = ChartOfAccount::create(['code' => '1000', 'name' => 'Bank', 'account_type' => 'asset', 'normal_balance' => 'debit', 'level' => 1, 'is_header' => false, 'is_active' => true]);
        ChartOfAccount::create(['code' => '2000', 'name' => 'Payable', 'account_type' => 'liability', 'normal_balance' => 'credit', 'level' => 1, 'is_header' => false, 'is_active' => true]);
        $expenseAccount = ChartOfAccount::create(['code' => '5100', 'name' => 'Expense', 'account_type' => 'expense', 'normal_balance' => 'debit', 'level' => 1, 'is_header' => false, 'is_active' => true]);
        $bank = BankAccount::create(['bank_name' => 'Bank', 'account_number' => '001', 'account_name' => 'Main', 'currency_id' => $currency->id, 'gl_account_id' => $cash->id, 'is_active' => true]);
        $category = BudgetCategory::create(['code' => 'OPS', 'name' => 'Ops', 'is_active' => true]);
        $budgetLine = BudgetLine::create(['budget_category_id' => $category->id, 'line_code' => 'OPS-001', 'description' => 'Ops', 'total_amount' => 1000, 'gl_account_id' => $expenseAccount->id, 'is_active' => true]);
        $expenseCategory = ExpenseCategory::create(['code' => 'TRV', 'name' => 'Travel', 'default_gl_account_id' => $expenseAccount->id, 'is_active' => true]);

        return [$user, $budgetLine, $expenseCategory, $bank];
    }

    private function approveExpense(int $expenseId): void
    {
        $status = 'verified';
        for ($attempt = 0; $attempt < 10 && $status !== 'approved'; $attempt++) {
            $response = $this->actingAs($this->approver, 'sanctum')
                ->postJson("/api/v1/expenses/requests/{$expenseId}/approve")
                ->assertOk();
            $status = (string) $response->json('data.status');
        }
        $this->assertSame('approved', $status);
    }
}
