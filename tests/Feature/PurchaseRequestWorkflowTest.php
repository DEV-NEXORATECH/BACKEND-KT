<?php

namespace Tests\Feature;

use App\Models\Budget\BudgetCommitment;
use App\Models\Master\ApprovalMatrix;
use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\Vendor;
use App\Models\Permission;
use App\Models\Procurement\ProcurementWaiver;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_pr_auto_submits_then_creates_and_approves_waiver_po(): void
    {
        [$requester, $approver, $budgetLine] = $this->fixture([
            'procurement.pr.create',
            'procurement.pr.approve',
            'procurement.po.create',
            'procurement.po.approve',
        ]);

        $pr = $this->actingAs($requester, 'sanctum')
            ->postJson('/api/v1/procurement/purchase-requests', [
                'request_date' => '2026-09-20',
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'Office supplies',
                    'item_type' => 'goods',
                    'quantity' => 1,
                    'unit_price' => 3000000,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->json('data');

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$pr['id']}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $waiver = $this->actingAs($approver, 'sanctum')
            ->postJson('/api/v1/procurement/waivers', [
                'purchase_request_id' => $pr['id'],
                'total_amount' => 3000000,
                'description' => 'Sole vendor waiver',
                'justification' => 'Only one certified vendor available in the field region.',
            ])
            ->assertCreated()
            ->json('data');

        ProcurementWaiver::whereKey($waiver['id'])->update(['status' => 'approved']);

        $po = $this->actingAs($approver, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$pr['id']}/purchase-orders", [
                'po_number' => 'PO-E2E-001',
                'po_date' => '2026-09-20',
                'payment_method' => 'ebt',
                'supplier_company_name' => 'Test Supplier',
                'terms' => 'Net 30',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.payment_method', 'ebt')
            ->json('data');

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-orders/{$po['id']}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    public function test_approved_purchase_request_creates_budget_commitment(): void
    {
        [$requester, $approver, $budgetLine] = $this->fixture([
            'procurement.pr.create',
            'procurement.pr.submit',
            'procurement.pr.approve',
            'procurement.pr.view',
        ]);

        $purchaseRequestId = $this->actingAs($requester, 'sanctum')
            ->postJson('/api/v1/procurement/purchase-requests', [
                'request_date' => '2026-09-20',
                'required_date' => '2026-09-27',
                'country' => 'Indonesia - IDN',
                'office' => 'Bogor',
                'requester_name' => 'Rika Putri Andini',
                'requester_program' => 'EUDR Program',
                'requester_email' => 'rika.andini@kaoemtelapak.org',
                'requester_phone' => '081280922592',
                'requester_address' => 'Sempur 05 - Bogor Jawa Barat',
                'destination' => 'Bogor Office',
                'donor_name' => 'Program Donor',
                'delivery_method' => 'hand_carry',
                'requirements' => 'Local catering and on-time delivery',
                'preferred_incoterm' => 'DAP',
                'shipping_requirements' => 'Deliver before lunch',
                'justification' => 'Procure project materials',
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'Training materials',
                    'account_code' => '5100',
                    'budget_code' => 'PROC-001',
                    'source_of_fund' => 'Program Donor',
                    'unit' => 'package',
                    'currency' => 'IDR',
                    'item_type' => 'goods',
                    'quantity' => 2,
                    'unit_price' => 1500000,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.requester_email', 'rika.andini@kaoemtelapak.org')
            ->assertJsonPath('data.delivery_method', 'hand_carry')
            ->assertJsonPath('data.lines.0.account_code', '5100')
            ->assertJsonPath('data.lines.0.budget_code', 'PROC-001')
            ->assertJsonPath('data.lines.0.source_of_fund', 'Program Donor')
            ->assertJsonPath('data.lines.0.unit', 'package')
            ->assertJsonPath('data.lines.0.currency', 'IDR')
            ->json('data.id');

        $this->actingAs($requester, 'sanctum')
            ->get("/api/v1/procurement/purchase-requests/{$purchaseRequestId}/pdf")
            ->assertOk()
            ->assertDownload();

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$purchaseRequestId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('budget_commitments', [
            'budget_line_id' => $budgetLine->id,
            'source_id' => $purchaseRequestId,
            'amount' => 3000000,
            'status' => 'open',
        ]);
    }

    public function test_purchase_request_approval_blocks_over_budget_commitment(): void
    {
        [$requester, $approver, $budgetLine] = $this->fixture([
            'procurement.pr.create',
            'procurement.pr.submit',
            'procurement.pr.approve',
        ], 2500000);

        $purchaseRequestId = $this->actingAs($requester, 'sanctum')
            ->postJson('/api/v1/procurement/purchase-requests', [
                'request_date' => '2026-09-20',
                'justification' => 'Over budget request',
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'Large equipment',
                    'item_type' => 'goods',
                    'quantity' => 2,
                    'unit_price' => 1500000,
                ]],
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/v1/procurement/purchase-requests/{$purchaseRequestId}/approve")
            ->assertUnprocessable();

        $this->assertSame(0, BudgetCommitment::query()->count());
    }

    public function test_requester_cannot_assign_or_change_vendor_in_pr(): void
    {
        [$requester, , $budgetLine] = $this->fixture([
            'procurement.pr.create',
            'procurement.pr.update',
            'procurement.pr.view',
        ]);

        $vendor = Vendor::create([
            'name' => 'PT Test Vendor Mandiri',
            'type' => 'company',
        ]);

        $response = $this->actingAs($requester, 'sanctum')
            ->postJson('/api/v1/procurement/purchase-requests', [
                'request_date' => '2026-09-20',
                'vendor_id' => $vendor->id,
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'ATK dan supplies',
                    'item_type' => 'goods',
                    'quantity' => 1,
                    'unit_price' => 3000000,
                ]],
            ])
            ->assertCreated();

        $prId = $response->json('data.id');
        $this->assertNull($response->json('data.vendor_id'), 'Requester PR cannot set vendor_id upon PR creation.');

        $this->actingAs($requester, 'sanctum')
            ->putJson("/api/v1/procurement/purchase-requests/{$prId}", [
                'request_date' => '2026-09-21',
                'vendor_id' => $vendor->id,
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'ATK dan supplies updated',
                    'item_type' => 'goods',
                    'quantity' => 2,
                    'unit_price' => 3000000,
                ]],
            ])
            ->assertUnprocessable();
    }

    public function test_procurement_staff_can_assign_and_change_vendor_in_pr(): void
    {
        [$procurementStaff, , $budgetLine] = $this->fixture([
            'procurement.pr.create',
            'procurement.pr.update',
            'procurement.pr.view',
            'procurement.po.create',
            'procurement.rfq.create',
        ]);

        $vendor1 = Vendor::create([
            'name' => 'PT Vendor Rekanan A',
            'type' => 'company',
        ]);

        $vendor2 = Vendor::create([
            'name' => 'PT Vendor Rekanan B',
            'type' => 'company',
        ]);

        $response = $this->actingAs($procurementStaff, 'sanctum')
            ->postJson('/api/v1/procurement/purchase-requests', [
                'request_date' => '2026-09-20',
                'vendor_id' => $vendor1->id,
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'Hardware Server',
                    'item_type' => 'goods',
                    'quantity' => 1,
                    'unit_price' => 10000000,
                ]],
            ])
            ->assertCreated();

        $prId = $response->json('data.id');
        $this->assertEquals($vendor1->id, $response->json('data.vendor_id'));

        $updateResponse = $this->actingAs($procurementStaff, 'sanctum')
            ->putJson("/api/v1/procurement/purchase-requests/{$prId}", [
                'request_date' => '2026-09-20',
                'vendor_id' => $vendor2->id,
                'lines' => [[
                    'budget_line_id' => $budgetLine->id,
                    'item_description' => 'Hardware Server',
                    'item_type' => 'goods',
                    'quantity' => 1,
                    'unit_price' => 10000000,
                ]],
            ])
            ->assertOk();

        $this->assertEquals($vendor2->id, $updateResponse->json('data.vendor_id'));
    }

    private function fixture(array $permissions, float $budgetAmount = 50000000): array
    {
        $requesterRole = Role::create(['name' => 'PR Role', 'slug' => 'pr-role']);
        $approverRole = Role::create(['name' => 'PR Approver', 'slug' => 'super-admin']);
        foreach ($permissions as $permission) {
            $perm = Permission::firstOrCreate(['slug' => $permission], ['name' => $permission]);
            $requesterRole->permissions()->syncWithoutDetaching([$perm->id]);
            $approverRole->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $requester = User::factory()->create(['role_id' => $requesterRole->id, 'is_active' => true]);
        $approver = User::factory()->create(['role_id' => $approverRole->id, 'is_active' => true]);

        ApprovalMatrix::create([
            'module' => 'procurement',
            'level' => 1,
            'min_amount' => 0,
            'max_amount' => 999999999999,
            'approver_role_id' => $approverRole->id,
            'approver_user_id' => $approver->id,
            'is_active' => true,
        ]);

        $category = BudgetCategory::create([
            'code' => 'PROC',
            'name' => 'Procurement',
            'is_active' => true,
        ]);
        $budgetLine = BudgetLine::create([
            'budget_category_id' => $category->id,
            'line_code' => 'PROC-001',
            'description' => 'Procurement budget',
            'unit_price' => $budgetAmount,
            'quantity' => 1,
            'total_amount' => $budgetAmount,
            'is_active' => true,
        ]);

        return [$requester, $approver, $budgetLine];
    }
}
