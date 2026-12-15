<?php

namespace Tests\Feature;

use App\Models\Master\ApprovalMatrix;
use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Vendor;
use App\Models\Permission;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdvancedProcurementTest extends TestCase
{
    use RefreshDatabase;

    public function test_rfq_cba_and_po_from_selected_vendor(): void
    {
        Storage::fake('public');
        [$user, $pr, $vendorA, $vendorB, $vendorC] = $this->fixture();

        // Strict gating: > Rp 10 jt cannot create RFQ before CBA is completed and approved
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$pr->id}/rfqs", [
                'rfq_date' => '2026-09-20',
                'submission_deadline' => '2026-09-25',
                'vendor_ids' => [$vendorA->id, $vendorB->id, $vendorC->id],
                'terms' => 'Submit best offer',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cba']);

        // 1. Create CBA from PR with 3 candidate vendors + panelist
        $cbaId = $this->postJson("/api/v1/procurement/purchase-requests/{$pr->id}/cba", [
            'analysis_date' => '2026-09-22',
            'vendor_ids' => [$vendorA->id, $vendorB->id, $vendorC->id],
            'prepared_by' => 'Procurement Officer',
            'prepared_by_position' => 'Supply Chain',
            'budget_holder_name' => 'Program Manager',
            'budget_holder_position' => 'Budget Holder',
            'panelist_1_name' => $user->name,
            'panelist_1_position' => 'Panelist',
        ])
            ->assertCreated()
            ->assertJsonPath('data.is_complete', false)
            ->json('data.id');

        // 2. Upload 3 vendor quotations inside CBA
        $quotationA = $this->post("/api/v1/procurement/cba/{$cbaId}/quotations", [
            'vendor_id' => $vendorA->id,
            'quotation_number' => 'Q-A',
            'quotation_date' => '2026-09-21',
            'total_amount' => 58000000,
            'delivery_terms' => '7 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-a.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $quotationB = $this->post("/api/v1/procurement/cba/{$cbaId}/quotations", [
            'vendor_id' => $vendorB->id,
            'quotation_number' => 'Q-B',
            'quotation_date' => '2026-09-21',
            'total_amount' => 59000000,
            'delivery_terms' => '5 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-b.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $quotationC = $this->post("/api/v1/procurement/cba/{$cbaId}/quotations", [
            'vendor_id' => $vendorC->id,
            'quotation_number' => 'Q-C',
            'quotation_date' => '2026-09-21',
            'total_amount' => 59500000,
            'delivery_terms' => '6 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-c.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        // Strict gating: cannot finalize CBA before panelist submits scores
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/finalize", [
            'selected_quotation_id' => $quotationB,
            'selection_reason' => 'Best technical score and fastest delivery.',
        ])->assertUnprocessable()->assertJsonValidationErrors(['bid_comparison']);

        // 3. Panelist submits scores for all quotations
        $this->putJson("/api/v1/procurement/cba/{$cbaId}/panelist-scores", [
            'panelist_number' => 1,
            'scores' => [
                (string) $quotationA => ['technical_score' => 85, 'financial_score' => 90],
                (string) $quotationB => ['technical_score' => 95, 'financial_score' => 92],
                (string) $quotationC => ['technical_score' => 80, 'financial_score' => 85],
            ],
        ])->assertOk();

        // Strict gating: > Rp 50 jt requires selection_reason (Justification of Decision)
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/finalize", [
            'selected_quotation_id' => $quotationB,
            'selection_reason' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['selection_reason']);

        // 4. Finalize CBA with winning quotation B and justification
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/finalize", [
            'analysis_date' => '2026-09-22',
            'selected_quotation_id' => $quotationB,
            'selection_reason' => 'Best technical score and fastest delivery.',
            'prepared_by' => 'Procurement Officer',
            'prepared_by_position' => 'Supply Chain',
            'budget_holder_name' => 'Program Manager',
            'budget_holder_position' => 'Budget Holder',
            'panelist_1_name' => $user->name,
            'panelist_1_position' => 'Panelist',
        ])
            ->assertOk()
            ->assertJsonPath('data.selected_vendor_id', $vendorB->id)
            ->assertJsonPath('data.prepared_by_position', 'Supply Chain')
            ->assertJsonPath('data.panelist_1_position', 'Panelist')
            ->assertJsonPath('data.is_complete', true);

        // Strict gating: cannot create RFQ before CBA is approved
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/rfqs", [
            'rfq_date' => '2026-09-22',
            'submission_deadline' => '2026-09-25',
            'terms' => 'Formal RFQ for winning vendor',
        ])->assertUnprocessable()->assertJsonValidationErrors(['cba']);

        // 5. Approve CBA
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Strict gating: cannot issue PO from CBA before formal RFQ exists
        $this->postJson("/api/v1/procurement/cba/{$cbaId}/purchase-orders", [
            'po_date' => '2026-09-23',
            'payment_method' => 'ebt',
        ])->assertUnprocessable()->assertJsonValidationErrors(['rfq']);

        // 6. Create formal RFQ from approved CBA (no approval needed on RFQ)
        $rfqId = $this->postJson("/api/v1/procurement/cba/{$cbaId}/rfqs", [
            'rfq_date' => '2026-09-22',
            'submission_deadline' => '2026-09-25',
            'terms' => 'Formal RFQ for winning vendor',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.cba_id', $cbaId)
            ->json('data.id');

        $this->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonPath('data.0.id', $cbaId)
            ->assertJsonPath('data.0.purchase_request.pr_number', 'PR-ADV-001')
            ->assertJsonPath('data.0.purchase_request.lines.0.item_description', 'Equipment')
            ->assertJsonPath('data.0.cba.prepared_by_position', 'Supply Chain')
            ->assertJsonPath('data.0.formal_rfq.id', $rfqId);

        // 7. Create PO after formal RFQ is complete
        $poId = $this->postJson("/api/v1/procurement/cba/{$cbaId}/purchase-orders", [
            'po_date' => '2026-09-23',
            'contract_number' => 'CON-001',
            'contract_date' => '2026-09-23',
            'payment_method' => 'ebt',
        ])
            ->assertCreated()
            ->assertJsonPath('data.vendor_name', $vendorB->name)
            ->assertJsonPath('data.contract_number', 'CON-001')
            ->assertJsonPath('data.total_amount', '59000000.00')
            ->assertJsonPath('data.pr_estimated_total', '60000000.00')
            ->assertJsonPath('data.price_variance', '-1000000.00')
            ->json('data.id');

        $this->postJson("/api/v1/procurement/purchase-orders/{$poId}/approve")->assertOk();
        $amendment = $this->postJson("/api/v1/procurement/purchase-orders/{$poId}/amendments", ['terms' => 'Delivery within 14 days', 'reason' => 'Supplier delivery schedule revised.'])
            ->assertCreated()->assertJsonPath('data.status', 'pending_approval');
        $this->postJson('/api/v1/procurement/po-amendments/'.$amendment->json('data.id').'/approve')->assertOk();
        $this->postJson("/api/v1/procurement/purchase-orders/{$poId}/vendor-evaluations", ['quality_score' => 5, 'delivery_score' => 4, 'price_score' => 4, 'service_score' => 5])
            ->assertCreated()->assertJsonPath('data.overall_score', '4.5');
    }

    public function test_scoped_cba_approver_and_procurement_officer_can_view_and_approve_cba(): void
    {
        Storage::fake('public');
        [$creator, $pr, $vendorA, $vendorB, $vendorC] = $this->fixture();

        $cbaViewPerm = Permission::firstOrCreate(['slug' => 'procurement.cba.view'], ['name' => 'procurement.cba.view']);
        $cbaApprovePerm = Permission::firstOrCreate(['slug' => 'procurement.cba.approve'], ['name' => 'procurement.cba.approve']);
        $rfqViewPerm = Permission::firstOrCreate(['slug' => 'procurement.rfq.view'], ['name' => 'procurement.rfq.view']);

        // Generic scoped role WITH procurement.cba.view (not creator, not project-assigned, not super-admin)
        $scopedRole = Role::create(['name' => 'Scoped Approver Role', 'slug' => 'scoped-approver-role']);
        $scopedRole->permissions()->attach([$cbaViewPerm->id, $cbaApprovePerm->id]);
        $assignedApprover = User::factory()->create(['name' => 'Assigned Approver', 'role_id' => $scopedRole->id, 'is_active' => true]);
        $unrelatedViewer = User::factory()->create(['name' => 'Unrelated Viewer', 'role_id' => $scopedRole->id, 'is_active' => true]);

        // Procurement officer (like Riki Suryandi) who did NOT create this CBA
        $procurementOfficerRole = Role::create(['name' => 'Procurement Officer', 'slug' => 'procurement-officer']);
        $procurementOfficerRole->permissions()->attach([$cbaViewPerm->id, $cbaApprovePerm->id, $rfqViewPerm->id]);
        $procurementOfficer = User::factory()->create(['name' => 'Riki Suryandi', 'role_id' => $procurementOfficerRole->id, 'is_active' => true]);

        ApprovalMatrix::create([
            'module' => 'cba',
            'level' => 1,
            'min_amount' => 0,
            'max_amount' => 999999999999,
            'role_id' => $scopedRole->id,
            'user_id' => $assignedApprover->id,
            'approver_title' => 'Project Manager / Budget Holder',
            'is_active' => true,
        ]);

        // Creator builds & finalizes CBA (triggers CBA approval workflow for $assignedApprover)
        $cbaId = $this->actingAs($creator, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$pr->id}/cba", [
                'analysis_date' => '2026-09-22',
                'vendor_ids' => [$vendorA->id, $vendorB->id, $vendorC->id],
                'prepared_by' => 'Procurement Officer',
                'prepared_by_position' => 'Supply Chain',
                'budget_holder_name' => 'Assigned Approver',
                'budget_holder_position' => 'Budget Holder',
                'panelist_1_name' => $creator->name,
                'panelist_1_position' => 'Panelist',
            ])
            ->assertCreated()
            ->json('data.id');

        $quoteIds = [];
        foreach ([$vendorA, $vendorB, $vendorC] as $idx => $vendor) {
            $quoteIds[] = $this->post("/api/v1/procurement/cba/{$cbaId}/quotations", [
                'vendor_id' => $vendor->id,
                'quotation_number' => 'Q-SCOPE-'.($idx + 1),
                'quotation_date' => '2026-09-21',
                'total_amount' => 55000000 + ($idx * 1000000),
                'delivery_terms' => '5 days',
                'quotation_document' => UploadedFile::fake()->create("quote-{$idx}.pdf", 20, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        }

        $this->putJson("/api/v1/procurement/cba/{$cbaId}/panelist-scores", [
            'panelist_number' => 1,
            'scores' => [
                (string) $quoteIds[0] => ['technical_score' => 92, 'financial_score' => 95],
                (string) $quoteIds[1] => ['technical_score' => 85, 'financial_score' => 88],
                (string) $quoteIds[2] => ['technical_score' => 80, 'financial_score' => 82],
            ],
        ])->assertOk();

        $this->postJson("/api/v1/procurement/cba/{$cbaId}/finalize", [
            'analysis_date' => '2026-09-22',
            'selected_quotation_id' => $quoteIds[0],
            'selection_reason' => 'Lowest cost with best technical score.',
        ])->assertOk();

        // 1. Assigned approver WITH procurement.cba.view MUST see the CBA in listing & can approve it
        $this->actingAs($assignedApprover, 'sanctum')
            ->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cbaId)
            ->assertJsonPath('data.0.cba.approval_progress.can_approve', true);

        // 2. Procurement officer (even if not creator / not assigned to project) MUST see the CBA
        $this->actingAs($procurementOfficer, 'sanctum')
            ->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cbaId);

        // 3. Unrelated scoped user with procurement.cba.view MUST NOT see other users' CBA
        $this->actingAs($unrelatedViewer, 'sanctum')
            ->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 4. Assigned approver approves the CBA cleanly and STILL sees it in listing afterwards
        $this->actingAs($assignedApprover, 'sanctum')
            ->postJson("/api/v1/procurement/cba/{$cbaId}/approve", ['notes' => 'Approved by scoped approver'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->actingAs($assignedApprover, 'sanctum')
            ->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cbaId);
    }

    private function fixture(): array
    {
        $role = Role::create(['name' => 'Advanced Procurement Role', 'slug' => 'advanced-procurement-role']);
        foreach (['procurement.rfq.view', 'procurement.rfq.create', 'procurement.cba.view', 'procurement.cba.create', 'procurement.cba.approve', 'procurement.po.create', 'procurement.po.approve'] as $permission) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $permission], ['name' => $permission]));
        }
        $user = User::factory()->create(['name' => 'Senior Campaigner', 'role_id' => $role->id]);
        $vendorA = Vendor::create(['code' => 'V-A', 'name' => 'Vendor A', 'type' => 'company', 'is_active' => true]);
        $vendorB = Vendor::create(['code' => 'V-B', 'name' => 'Vendor B', 'type' => 'company', 'is_active' => true]);
        $vendorC = Vendor::create(['code' => 'V-C', 'name' => 'Vendor C', 'type' => 'company', 'is_active' => true]);
        $category = BudgetCategory::create(['code' => 'CAT', 'name' => 'Category', 'is_active' => true]);
        $account = ChartOfAccount::create(['code' => '5100', 'name' => 'Expense', 'account_type' => 'expense', 'normal_balance' => 'debit', 'level' => 1, 'is_header' => false, 'is_active' => true]);
        $budgetLine = BudgetLine::create(['budget_category_id' => $category->id, 'line_code' => 'BL-1', 'description' => 'Budget', 'total_amount' => 100000000, 'gl_account_id' => $account->id, 'is_active' => true]);
        $pr = PurchaseRequest::create(['pr_number' => 'PR-ADV-001', 'request_date' => '2026-09-20', 'requester_id' => $user->id, 'justification' => 'Advanced procurement', 'status' => 'approved']);
        $pr->lines()->create(['budget_line_id' => $budgetLine->id, 'item_type' => 'goods', 'item_description' => 'Equipment', 'quantity' => 1, 'unit_price' => 60000000, 'total_amount' => 60000000, 'line_order' => 1]);

        return [$user, $pr, $vendorA, $vendorB, $vendorC];
    }
}
