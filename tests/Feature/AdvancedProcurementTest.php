<?php

namespace Tests\Feature;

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

        $rfqResponse = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$pr->id}/rfqs", [
                'rfq_date' => '2026-09-20',
                'submission_deadline' => '2026-09-25',
                'vendor_ids' => [$vendorA->id, $vendorB->id, $vendorC->id],
                'terms' => 'Submit best offer',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'issued');

        $rfqId = $rfqResponse->json('data.id');

        $quotationA = $this->post("/api/v1/procurement/rfqs/{$rfqId}/quotations", [
            'vendor_id' => $vendorA->id,
            'quotation_number' => 'Q-A',
            'quotation_date' => '2026-09-21',
            'total_amount' => 58000000,
            'technical_score' => 85,
            'financial_score' => 95,
            'delivery_terms' => '7 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-a.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.total_score', '91.00')->json('data.id');

        $quotationB = $this->post("/api/v1/procurement/rfqs/{$rfqId}/quotations", [
            'vendor_id' => $vendorB->id,
            'quotation_number' => 'Q-B',
            'quotation_date' => '2026-09-21',
            'total_amount' => 59000000,
            'technical_score' => 95,
            'financial_score' => 90,
            'delivery_terms' => '5 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-b.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $quotationC = $this->post("/api/v1/procurement/rfqs/{$rfqId}/quotations", [
            'vendor_id' => $vendorC->id,
            'quotation_number' => 'Q-C',
            'quotation_date' => '2026-09-21',
            'total_amount' => 59500000,
            'technical_score' => 90,
            'financial_score' => 92,
            'delivery_terms' => '6 days',
            'quotation_document' => UploadedFile::fake()->create('quotation-c.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        // 1. Save panelist assignment first
        $cbaId = $this->postJson("/api/v1/procurement/rfqs/{$rfqId}/cba", [
            'analysis_date' => '2026-09-22',
            'prepared_by' => 'Procurement Officer',
            'prepared_by_position' => 'Supply Chain',
            'budget_holder_name' => 'Program Manager',
            'budget_holder_position' => 'Budget Holder',
            'panelist_1_name' => $user->name,
            'panelist_1_position' => 'Panelist',
        ])->assertCreated()->json('data.id');

        // 2. Panelist submits scores for all quotations
        $this->putJson("/api/v1/procurement/cba/{$cbaId}/panelist-scores", [
            'panelist_number' => 1,
            'scores' => [
                (string) $quotationA => ['technical_score' => 85, 'financial_score' => 90],
                (string) $quotationB => ['technical_score' => 95, 'financial_score' => 92],
                (string) $quotationC => ['technical_score' => 80, 'financial_score' => 85],
            ],
        ])->assertOk();

        // 3. Finalize CBA with winning quotation B
        $this->postJson("/api/v1/procurement/rfqs/{$rfqId}/cba", [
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
            ->assertCreated()
            ->assertJsonPath('data.selected_vendor_id', $vendorB->id)
            ->assertJsonPath('data.prepared_by_position', 'Supply Chain')
            ->assertJsonPath('data.panelist_1_position', 'Panelist');

        $this->getJson('/api/v1/procurement/cba')
            ->assertOk()
            ->assertJsonPath('data.0.id', $rfqId)
            ->assertJsonPath('data.0.purchase_request.pr_number', 'PR-ADV-001')
            ->assertJsonPath('data.0.purchase_request.lines.0.item_description', 'Equipment')
            ->assertJsonPath('data.0.cba.prepared_by_position', 'Supply Chain');

        $this->postJson("/api/v1/procurement/cba/{$cbaId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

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
