<?php

namespace Tests\Feature;

use App\Models\Master\AccountingPeriod;
use App\Models\Master\ApprovalMatrix;
use App\Models\Master\BankAccount;
use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Currency;
use App\Models\Master\FiscalYear;
use App\Models\Master\Project;
use App\Models\Master\Vendor;
use App\Models\Permission;
use App\Models\Procurement\Contract;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\SupplierInvoice;
use App\Models\Role;
use App\Models\User;
use App\Services\Procurement\ProcurementPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProcurementThresholdPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function seedProcurementActor(): array
    {
        $role = Role::create(['name' => 'Procurement Admin', 'slug' => 'super-admin', 'is_active' => true]);
        $permissions = [
            'procurement.pr.view', 'procurement.pr.create', 'procurement.pr.update', 'procurement.pr.submit', 'procurement.pr.approve',
            'procurement.rfq.view', 'procurement.rfq.create',
            'procurement.cba.view', 'procurement.cba.create', 'procurement.cba.approve',
            'procurement.po.view', 'procurement.po.create', 'procurement.po.approve',
            'procurement.grn.view', 'procurement.grn.create',
            'procurement.invoice.view', 'procurement.invoice.create', 'procurement.invoice.match',
            'ap.view', 'ap.post',
        ];
        $permIds = [];
        foreach ($permissions as $code) {
            $permIds[] = Permission::firstOrCreate(['slug' => $code], ['name' => $code])->id;
        }
        $role->permissions()->sync($permIds);

        $requesterRole = Role::create(['name' => 'Requester', 'slug' => 'requester', 'is_active' => true]);
        $requesterRole->permissions()->sync($permIds);

        $approver = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $requester = User::factory()->create(['role_id' => $requesterRole->id, 'is_active' => true]);

        ApprovalMatrix::create([
            'module' => 'procurement',
            'level' => 1,
            'min_amount' => 0,
            'max_amount' => 999999999999,
            'approver_role_id' => $role->id,
            'approver_user_id' => $approver->id,
            'is_active' => true,
        ]);

        $fiscalYear = FiscalYear::create([
            'year' => 2026,
            'name' => 'FY 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 6,
            'name' => 'June 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
            'status' => 'open',
            'is_active' => true,
        ]);

        $expenseCoa = ChartOfAccount::create([
            'code' => '5101',
            'name' => 'Office Supplies Expense',
            'account_type' => 'expense',
            'normal_balance' => 'debit',
            'is_header' => false,
            'is_active' => true,
        ]);
        $bankCoa = ChartOfAccount::create([
            'code' => '1101',
            'name' => 'Bank Operational',
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'is_header' => false,
            'is_active' => true,
        ]);
        $currency = Currency::firstOrCreate(['code' => 'IDR'], [
            'name' => 'Indonesian Rupiah',
            'symbol' => 'Rp',
            'is_active' => true,
        ]);
        $bank = BankAccount::create([
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1234567890',
            'account_name' => 'Kaoem Telapak',
            'currency_id' => $currency->id,
            'gl_account_id' => $bankCoa->id,
            'is_active' => true,
        ]);
        $project = Project::create([
            'fiscal_year_id' => $fiscalYear->id,
            'code' => 'PRJ-01',
            'name' => 'Forest Conservation',
            'is_active' => true,
        ]);
        $category = BudgetCategory::create(['code' => 'CAT-01', 'name' => 'Operational', 'is_active' => true]);
        $budgetLine = BudgetLine::create([
            'fiscal_year_id' => $fiscalYear->id,
            'project_id' => $project->id,
            'budget_category_id' => $category->id,
            'line_code' => 'BL-01',
            'description' => 'Field Equipment',
            'total_amount' => 500000000,
            'gl_account_id' => $expenseCoa->id,
            'is_active' => true,
        ]);

        $vendors = [];
        foreach (range(1, 5) as $i) {
            $vendors[] = Vendor::create([
                'code' => "VND-0{$i}",
                'name' => "Vendor {$i}",
                'email' => "vendor{$i}@example.com",
                'is_active' => true,
            ]);
        }

        return compact('approver', 'requester', 'fiscalYear', 'expenseCoa', 'bank', 'project', 'budgetLine', 'vendors');
    }

    public function test_tier_1_allows_standalone_direct_invoice_without_pr_and_blocks_pr_creation(): void
    {
        $ctx = $this->seedProcurementActor();
        Sanctum::actingAs($ctx['approver']);

        // Tier 1 PR creation (<= 2.000.000) must be blocked
        $this->postJson('/api/v1/procurement/purchase-requests', [
            'request_date' => '2026-06-10',
            'project_id' => $ctx['project']->id,
            'lines' => [[
                'budget_line_id' => $ctx['budgetLine']->id,
                'item_type' => 'goods',
                'item_description' => 'ATK Rapat',
                'quantity' => 1,
                'unit_price' => 1500000,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['lines']);

        // Direct Receipt/Invoice > 2.000.000 must be blocked
        $this->postJson('/api/v1/procurement/direct-invoices', [
            'invoice_number' => 'DIR-OVER-001',
            'invoice_date' => '2026-06-10',
            'coa_id' => $ctx['expenseCoa']->id,
            'bank_account_id' => $ctx['bank']->id,
            'payment_method' => 'cash',
            'description' => 'Too expensive for Tier 1',
            'total_amount' => 2000001,
        ])->assertUnprocessable()->assertJsonValidationErrors(['total_amount']);

        // Standalone Direct Receipt/Invoice <= 2.000.000 WITHOUT PR & WITHOUT project/budget_line succeeds (Cash)
        $resCash = $this->postJson('/api/v1/procurement/direct-invoices', [
            'invoice_number' => 'DIR-CASH-001',
            'invoice_date' => '2026-06-10',
            'coa_id' => $ctx['expenseCoa']->id,
            'bank_account_id' => $ctx['bank']->id,
            'payment_method' => 'cash',
            'description' => 'ATK Rapat Bulanan',
            'total_amount' => 1500000,
        ])->assertCreated();

        $resCash->assertJsonPath('data.invoice_number', 'DIR-CASH-001')
            ->assertJsonPath('data.payment_method', 'cash')
            ->assertJsonPath('data.status', 'paid');

        // Also accepts EBT with optional project + budget_line
        $resEbt = $this->postJson('/api/v1/procurement/direct-invoices', [
            'invoice_number' => 'DIR-EBT-002',
            'invoice_date' => '2026-06-11',
            'project_id' => $ctx['project']->id,
            'budget_line_id' => $ctx['budgetLine']->id,
            'coa_id' => $ctx['expenseCoa']->id,
            'bank_account_id' => $ctx['bank']->id,
            'payment_method' => 'ebt',
            'description' => 'Konsumsi Workshop',
            'total_amount' => 2000000,
        ])->assertCreated();

        $resEbt->assertJsonPath('data.invoice_number', 'DIR-EBT-002')
            ->assertJsonPath('data.payment_method', 'ebt')
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.is_direct_receipt', true)
            ->assertJsonPath('data.approval_progress', null)
            ->assertJsonPath('data.description', 'DIR-EBT-002 — Konsumsi Workshop')
            ->assertJsonPath('data.fund_grant', 'Forest Conservation');

        // Listing must preserve description, fund_grant, and no-approval state for standalone direct receipts
        $listRes = $this->getJson('/api/v1/procurement/supplier-invoices?per_page=10')->assertOk();
        $rows = collect($listRes->json('data'));
        $ebtRow = $rows->firstWhere('invoice_number', 'DIR-EBT-002');
        $cashRow = $rows->firstWhere('invoice_number', 'DIR-CASH-001');
        $this->assertNotNull($ebtRow);
        $this->assertNotNull($cashRow);
        $this->assertTrue($ebtRow['is_direct_receipt']);
        $this->assertNull($ebtRow['approval_progress']);
        $this->assertSame('DIR-EBT-002 — Konsumsi Workshop', $ebtRow['description']);
        $this->assertSame('Forest Conservation', $ebtRow['fund_grant']);
        $this->assertTrue($cashRow['is_direct_receipt']);
        $this->assertNull($cashRow['approval_progress']);
        $this->assertSame('DIR-CASH-001 — ATK Rapat Bulanan', $cashRow['description']);
    }

    public function test_tier_2_single_quote_enforces_max_1_quotation_ebt_only_and_proportional_winning_price(): void
    {
        Storage::fake('public');
        $ctx = $this->seedProcurementActor();
        Sanctum::actingAs($ctx['requester']);

        // Create Tier 2 PR (Rp 8.000.000 across 2 lines: 2jt + 6jt) with short required_date (must NOT block)
        $prRes = $this->postJson('/api/v1/procurement/purchase-requests', [
            'request_date' => '2026-06-10',
            'required_date' => '2026-06-12',
            'project_id' => $ctx['project']->id,
            'lines' => [
                [
                    'budget_line_id' => $ctx['budgetLine']->id,
                    'item_type' => 'goods',
                    'item_description' => 'Printer',
                    'quantity' => 1,
                    'unit_price' => 2000000,
                ],
                [
                    'budget_line_id' => $ctx['budgetLine']->id,
                    'item_type' => 'goods',
                    'item_description' => 'Laptop',
                    'quantity' => 2,
                    'unit_price' => 3000000,
                ],
            ],
        ])->assertCreated();

        $prRes->assertJsonPath('data.procurement_checklist.tier', 2)
            ->assertJsonPath('data.procurement_checklist.time_process_label', '1 Week')
            ->assertJsonPath('data.procurement_checklist.allowed_payment_methods', ['ebt']);

        $prId = $prRes->json('data.id');

        Sanctum::actingAs($ctx['approver']);
        $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/approve")->assertOk();

        // Tier 2 Single Quote blocks inviting > 1 vendor on RFQ creation
        $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/rfqs", [
            'rfq_date' => '2026-06-10',
            'vendor_ids' => [$ctx['vendors'][0]->id, $ctx['vendors'][1]->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['vendor_ids']);

        // Create RFQ inviting 1 vendor (Single Quote)
        $rfqId = $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/rfqs", [
            'rfq_date' => '2026-06-10',
            'vendor_ids' => [$ctx['vendors'][0]->id],
        ])->assertCreated()->json('data.id');

        // 1st quotation succeeds (winning quote: Rp 7.000.000 vs PR estimate 8.000.000 => variance -1.000.000)
        $q1Id = $this->post("/api/v1/procurement/rfqs/{$rfqId}/quotations", [
            'vendor_id' => $ctx['vendors'][0]->id,
            'quotation_number' => 'Q-T2-01',
            'quotation_date' => '2026-06-11',
            'total_amount' => 7000000,
            'quotation_document' => UploadedFile::fake()->create('q1.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        // 2nd quotation on Tier 2 Single Quote MUST be blocked
        $this->post("/api/v1/procurement/rfqs/{$rfqId}/quotations", [
            'vendor_id' => $ctx['vendors'][0]->id,
            'quotation_number' => 'Q-T2-02',
            'quotation_date' => '2026-06-11',
            'total_amount' => 7500000,
            'quotation_document' => UploadedFile::fake()->create('q2.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['quotations']);

        // Cash payment method MUST be blocked for Tier 2 (> 2jt)
        $this->postJson("/api/v1/procurement/rfqs/{$rfqId}/purchase-orders", [
            'selected_quotation_id' => $q1Id,
            'po_date' => '2026-06-12',
            'payment_method' => 'cash',
        ])->assertUnprocessable()->assertJsonValidationErrors(['payment_method']);

        // EBT succeeds and PO total equals winning quotation (7.000.000), distributed proportionally (1.750.000 + 5.250.000)
        $poRes = $this->postJson("/api/v1/procurement/rfqs/{$rfqId}/purchase-orders", [
            'issue_type' => 'po',
            'selected_quotation_id' => $q1Id,
            'po_date' => '2026-06-12',
            'payment_method' => 'ebt',
        ])->assertCreated();

        $poRes->assertJsonPath('data.issue_type', 'po')
            ->assertJsonPath('data.payment_method', 'ebt')
            ->assertJsonPath('data.total_amount', '7000000.00')
            ->assertJsonPath('data.pr_estimated_total', '8000000.00')
            ->assertJsonPath('data.price_variance', '-1000000.00');

        $po = PurchaseOrder::with('lines')->findOrFail($poRes->json('data.id'));
        $this->assertEquals(7000000.00, round((float) $po->lines->sum('total_amount'), 2));
        $this->assertEquals(1750000.00, (float) $po->lines[0]->total_amount);
        $this->assertEquals(5250000.00, (float) $po->lines[1]->total_amount);
    }

    public function test_tier_3_allows_more_than_3_quotations_issues_contract_and_prevents_duplicate_contract_invoice(): void
    {
        Storage::fake('public');
        $ctx = $this->seedProcurementActor();
        Sanctum::actingAs($ctx['requester']);

        // Tier 3 PR (Rp 20.000.000) — service type
        $prId = $this->postJson('/api/v1/procurement/purchase-requests', [
            'request_date' => '2026-06-10',
            'project_id' => $ctx['project']->id,
            'lines' => [[
                'budget_line_id' => $ctx['budgetLine']->id,
                'item_type' => 'service',
                'item_description' => 'Consultancy Field Mapping',
                'quantity' => 1,
                'unit_price' => 20000000,
            ]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($ctx['approver']);
        $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/approve")->assertOk();

        // Strict gating: Tier 3 (> Rp 10 jt) blocks RFQ creation before CBA is completed and approved
        $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/rfqs", [
            'rfq_date' => '2026-06-10',
            'vendor_ids' => [$ctx['vendors'][0]->id, $ctx['vendors'][1]->id, $ctx['vendors'][2]->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['cba']);

        // Create CBA from PR inviting 4 vendors (more than min 3!)
        $cbaId = $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/cba", [
            'analysis_date' => '2026-06-12',
            'vendor_ids' => [
                $ctx['vendors'][0]->id,
                $ctx['vendors'][1]->id,
                $ctx['vendors'][2]->id,
                $ctx['vendors'][3]->id,
            ],
            'prepared_by' => 'Procurement Officer',
            'panelist_1_name' => $ctx['approver']->name,
            'panelist_1_position' => 'Panelist',
        ])->assertCreated()->json('data.id');

        $quoteIds = [];
        foreach ([0, 1, 2, 3] as $idx) {
            $quoteIds[] = $this->post("/api/v1/procurement/cba/{$cbaId}/quotations", [
                'vendor_id' => $ctx['vendors'][$idx]->id,
                'quotation_number' => "Q-T3-0{$idx}",
                'quotation_date' => '2026-06-11',
                'total_amount' => 18500000 + ($idx * 500000),
                'quotation_document' => UploadedFile::fake()->create("q{$idx}.pdf", 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        }
        $this->assertCount(4, $quoteIds);

        $scores = [];
        foreach ($quoteIds as $quoteId) {
            $scores[(string) $quoteId] = ['technical_score' => 90, 'financial_score' => 90];
        }
        $this->putJson("/api/v1/procurement/cba/{$cbaId}/panelist-scores", [
            'panelist_number' => 1,
            'scores' => $scores,
        ])->assertOk();

        // Tier 3 (10-50 jt) allows finalizing CBA even without selection_reason (justification mandatory only > 50 jt)
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/finalize", [
            'analysis_date' => '2026-06-12',
            'selected_quotation_id' => $quoteIds[0],
            'prepared_by' => 'Procurement Officer',
            'panelist_1_name' => $ctx['approver']->name,
            'panelist_1_position' => 'Panelist',
        ])->assertOk()->assertJsonPath('data.is_complete', true);

        $this->postJson("/api/v1/procurement/cba/{$cbaId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Formal RFQ from approved CBA (no approval required)
        $rfqId = $this->postJson("/api/v1/procurement/cba/{$cbaId}/rfqs", [
            'rfq_date' => '2026-06-12',
            'submission_deadline' => '2026-06-14',
        ])->assertCreated()->json('data.id');

        $contractRes = $this->postJson("/api/v1/procurement/cba/{$cbaId}/purchase-orders", [
            'issue_type' => 'contract',
            'po_date' => '2026-06-12',
            'contract_title' => 'Field Mapping Services Contract',
            'payment_method' => 'ebt',
        ])->assertCreated();

        $contractId = $contractRes->json('data.id');
        $contractRes->assertJsonPath('data.issue_type', 'contract')
            ->assertJsonPath('data.purchase_request_id', $prId)
            ->assertJsonPath('data.rfq_id', $rfqId)
            ->assertJsonPath('data.total_value', '18500000.00')
            ->assertJsonPath('data.pr_estimated_total', '20000000.00')
            ->assertJsonPath('data.price_variance', '-1500000.00');

        // Activate contract -> create SCN linked to contract -> issue SCN -> record Invoice linked to contract
        $this->postJson("/api/v1/procurement/contracts/{$contractId}/activate")->assertOk();

        $scnId = $this->postJson('/api/v1/procurement/scns', [
            'contract_id' => $contractId,
            'notification_date' => '2026-06-15',
            'subject' => 'Completion of Field Mapping',
            'acceptable_for_payment' => true,
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/procurement/scns/{$scnId}/issue")->assertOk();

        $invRes = $this->postJson("/api/v1/procurement/contracts/{$contractId}/supplier-invoices", [
            'supplier_contract_notification_id' => $scnId,
            'invoice_number' => 'INV-CTR-001',
            'invoice_date' => '2026-06-16',
            'lines' => [[
                'item_description' => 'Field Mapping Services',
                'quantity' => 1,
                'unit_price' => 18500000,
            ]],
        ])->assertCreated();

        $invoiceId = $invRes->json('data.id');

        // Completing contract MUST NOT create a duplicate SupplierInvoice — must reuse existing invoice!
        $completeRes = $this->postJson("/api/v1/procurement/contracts/{$contractId}/completed")->assertOk();
        $completeRes->assertJsonPath('ap_invoice_id', $invoiceId);
        $this->assertEquals(1, SupplierInvoice::where('contract_id', $contractId)->count());
    }

    public function test_policy_service_covers_all_6_tiers_and_proportional_distribution_rounding(): void
    {
        $service = app(ProcurementPolicyService::class);

        $this->assertSame(1, $service->resolve(2000000)['tier']);
        $this->assertSame('3 Days', $service->resolve(2000000)['time_process_label']);
        $this->assertSame(['cash', 'ebt'], $service->resolve(2000000)['allowed_payment_methods']);

        $this->assertSame(2, $service->resolve(2000001)['tier']);
        $this->assertSame(1, $service->resolve(10000000)['max_quotes']);
        $this->assertSame(['ebt'], $service->resolve(10000000)['allowed_payment_methods']);
        $this->assertTrue($service->resolve(10000001)['requires_cba']);
        $this->assertSame(3, $service->resolve(10000001)['min_quotes']);

        $this->assertSame(3, $service->resolve(50000000)['tier']);
        $this->assertNull($service->resolve(50000000)['max_quotes']);
        $this->assertTrue($service->resolve(50000000)['requires_cba']);
        $this->assertFalse($service->resolve(50000000)['requires_justification']);

        $this->assertSame(4, $service->resolve(50000001)['tier']);
        $this->assertTrue($service->resolve(50000001)['requires_cba']);
        $this->assertTrue($service->resolve(50000001)['requires_justification']);
        $this->assertSame('3 Weeks', $service->resolve(150000000)['time_process_label']);

        $this->assertSame(5, $service->resolve(150000001)['tier']);
        $this->assertSame(5, $service->resolve(250000000)['min_quotes']);
        $this->assertSame('4-8 Weeks', $service->resolve(250000000)['time_process_label']);

        $this->assertSame(6, $service->resolve(250000001)['tier']);
        $this->assertSame(5, $service->resolve(250000001)['tender_committee_size']);
        $this->assertSame('open_tender', $service->resolve(250000001)['process']);

        // Proportional distribution rounding check (100 divided across 3 equal lines -> 33.33 + 33.33 + 33.34 = 100.00)
        $distributed = $service->distributeQuotationAmount([
            ['quantity' => 1, 'total_amount' => 1000],
            ['quantity' => 1, 'total_amount' => 1000],
            ['quantity' => 1, 'total_amount' => 1000],
        ], 100.00);
        $this->assertEquals(100.00, round(array_sum(array_column($distributed, 'total_amount')), 2));
        $this->assertEquals(33.34, $distributed[2]['total_amount']);

        // Zero estimate fallback -> equal split
        $equalSplit = $service->distributeQuotationAmount([
            ['quantity' => 1, 'total_amount' => 0],
            ['quantity' => 1, 'total_amount' => 0],
        ], 5000000.00);
        $this->assertEquals(2500000.00, $equalSplit[0]['total_amount']);
        $this->assertEquals(2500000.00, $equalSplit[1]['total_amount']);
    }

    public function test_procurement_audit_regression_fixes(): void
    {
        $ctx = $this->seedProcurementActor();
        Sanctum::actingAs($ctx['approver']);

        // 1. PO search endpoint must not crash with Unknown column 'description'
        $this->getJson('/api/v1/procurement/purchase-orders?search=PO-TEST')->assertOk();

        // 2. Contract store cannot bypass approval via status injection
        $contractRes = $this->postJson('/api/v1/procurement/contracts', [
            'contract_type' => 'procurement',
            'title' => 'Pengadaan Perangkat Lapangan',
            'vendor_id' => $ctx['vendors'][0]->id,
            'vendor_name' => $ctx['vendors'][0]->name,
            'project_id' => $ctx['project']->id,
            'project_name' => $ctx['project']->name,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-30',
            'total_value' => 12000000,
            'payment_method' => 'ebt',
            'status' => 'active',
        ])->assertCreated();
        $contractRes->assertJsonPath('data.status', 'draft');
        $contractId = $contractRes->json('data.id');

        // Activate contract -> create GRN -> complete contract -> 3-way match auto-detects Contract GRN
        $this->postJson("/api/v1/procurement/contracts/{$contractId}/activate")->assertOk();
        $this->postJson("/api/v1/procurement/contracts/{$contractId}/goods-receipts", [
            'receipt_date' => '2026-06-15',
            'acceptable_for_payment' => true,
            'lines' => [[
                'item_description' => 'Perangkat Lapangan',
                'unit' => 'Lot',
                'received_quantity' => 1,
                'unit_price' => 12000000,
            ]],
        ])->assertCreated();

        $completeRes = $this->postJson("/api/v1/procurement/contracts/{$contractId}/completed")->assertOk();
        $apInvoiceId = $completeRes->json('ap_invoice_id');
        $this->assertNotNull($apInvoiceId);

        // Auto-created AP invoice from Contract::completed() MUST have line items (no unbalanced GL!)
        $invoice = SupplierInvoice::with('lines')->findOrFail($apInvoiceId);
        $this->assertCount(1, $invoice->lines);

        // 3-Way Match endpoint is removed; contract invoice submits directly to AP approval
        $removedRes = $this->postJson("/api/v1/procurement/supplier-invoices/{$apInvoiceId}/three-way-match");
        $this->assertTrue(in_array($removedRes->status(), [404, 405], true));
        $this->postJson("/api/v1/finance/ap/invoices/{$apInvoiceId}/submit")->assertOk();

        // 3. Waiver store ignores status=approved injection, and rejecting waiver releases PR procurement_route
        Sanctum::actingAs($ctx['requester']);
        $prId = $this->postJson('/api/v1/procurement/purchase-requests', [
            'request_date' => '2026-06-10',
            'project_id' => $ctx['project']->id,
            'lines' => [[
                'budget_line_id' => $ctx['budgetLine']->id,
                'item_type' => 'goods',
                'item_description' => 'Alat Survey Khusus',
                'quantity' => 1,
                'unit_price' => 15000000,
            ]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($ctx['approver']);
        $this->postJson("/api/v1/procurement/purchase-requests/{$prId}/approve")->assertOk();

        Sanctum::actingAs($ctx['requester']);
        $waiverRes = $this->postJson('/api/v1/procurement/waivers', [
            'pr_id' => $prId,
            'total_amount' => 15000000,
            'description' => 'Sole source waiver test',
            'justification' => 'Only one certified supplier available for specialized survey device.',
            'status' => 'approved',
        ])->assertCreated();
        $waiverRes->assertJsonPath('data.status', 'pending');
        $waiverId = $waiverRes->json('data.id');

        Sanctum::actingAs($ctx['approver']);
        $this->postJson("/api/v1/procurement/waivers/{$waiverId}/reject", ['notes' => 'Perlu tender biasa'])->assertOk();
        $this->assertNull(\App\Models\Procurement\PurchaseRequest::find($prId)->procurement_route);
    }

    public function test_assigned_ap_approver_without_ap_post_can_view_and_approve_invoice(): void
    {
        $ctx = $this->seedProcurementActor();
        Sanctum::actingAs($ctx['approver']);

        // Create a dedicated AP approver who does NOT have ap.post/ap.pay and is NOT assigned to the project
        $limitedRole = Role::firstOrCreate(['slug' => 'ap-matrix-approver'], ['name' => 'AP Matrix Approver']);
        $limitedPermIds = Permission::whereIn('slug', ['procurement.pr.view', 'procurement.invoice.view'])->pluck('id')->all();
        $limitedRole->permissions()->sync($limitedPermIds);
        $assignedApprover = User::factory()->create(['name' => 'Riki Approver', 'role_id' => $limitedRole->id]);
        $outsider = User::factory()->create(['name' => 'Outsider User', 'role_id' => $limitedRole->id]);

        \App\Models\Master\ApprovalMatrix::create([
            'module' => 'ap',
            'level' => 1,
            'min_amount' => 0,
            'max_amount' => 100000000,
            'role_id' => $limitedRole->id,
            'user_id' => $assignedApprover->id,
            'approver_title' => 'Finance Approver',
            'is_active' => true,
        ]);

        // Create a matched SupplierInvoice via contract completion
        $contractId = $this->postJson('/api/v1/procurement/contracts', [
            'contract_type' => 'procurement',
            'title' => 'Pengadaan AP Matrix Test',
            'vendor_id' => $ctx['vendors'][0]->id,
            'vendor_name' => $ctx['vendors'][0]->name,
            'project_id' => $ctx['project']->id,
            'project_name' => $ctx['project']->name,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-30',
            'total_value' => 7000000,
            'payment_method' => 'ebt',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/procurement/contracts/{$contractId}/activate")->assertOk();
        $this->postJson("/api/v1/procurement/contracts/{$contractId}/goods-receipts", [
            'receipt_date' => '2026-06-12',
            'acceptable_for_payment' => true,
            'lines' => [[
                'item_description' => 'Item AP Test',
                'unit' => 'Unit',
                'received_quantity' => 1,
                'unit_price' => 7000000,
            ]],
        ])->assertCreated();
        $invoiceId = $this->postJson("/api/v1/procurement/contracts/{$contractId}/completed")
            ->assertOk()
            ->json('ap_invoice_id');
        $this->postJson("/api/v1/finance/ap/invoices/{$invoiceId}/submit")->assertOk();

        // Ensure liability COA exists for final posting
        ChartOfAccount::firstOrCreate(
            ['code' => '21100'],
            ['name' => 'Accounts Payable', 'account_type' => 'liability', 'normal_balance' => 'credit', 'is_header' => false, 'is_active' => true]
        );

        // Outsider without ap.post and NOT assigned must see 0 and get 403
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/approval-center/pending?module=ap')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/procurement/supplier-invoices')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/approval-center/batch-action', [
            'action' => 'approve',
            'items' => [['module' => 'ap', 'id' => $invoiceId]],
        ])->assertForbidden();

        // Assigned approver without ap.post MUST see it in both Approval Center and Supplier Invoices, and approve cleanly
        Sanctum::actingAs($assignedApprover);
        $this->getJson('/api/v1/approval-center/pending?module=ap')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoiceId);
        $this->getJson('/api/v1/procurement/supplier-invoices')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoiceId)
            ->assertJsonPath('data.0.approval_progress.can_approve', true);
        $this->postJson('/api/v1/approval-center/batch-action', [
            'action' => 'approve',
            'notes' => 'Approved by assigned AP approver',
            'items' => [['module' => 'ap', 'id' => $invoiceId]],
        ])->assertOk()
            ->assertJsonPath('processed_count', 1)
            ->assertJsonPath('errors', []);
    }
}
