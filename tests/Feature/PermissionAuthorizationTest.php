<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_master_data_endpoints_require_granular_permissions(): void
    {
        $role = Role::create(['name' => 'Read only', 'slug' => 'read-only']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/master/organizations')
            ->assertForbidden();

        $role->permissions()->attach(Permission::create([
            'name' => 'View master data',
            'slug' => 'master-data.view',
        ]));

        $this->getJson('/api/v1/master/organizations')->assertOk();

        $this->postJson('/api/v1/master/organizations', [
            'code' => 'TEST',
            'name' => 'Test Organization',
        ])->assertForbidden();
    }

    public function test_procurement_master_requires_permission_for_each_action(): void
    {
        $role = Role::create(['name' => 'Procurement master reader', 'slug' => 'procurement-master-reader']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/master/procurement-items')
            ->assertForbidden();

        $role->permissions()->attach(Permission::create([
            'name' => 'View master data',
            'slug' => 'master-data.view',
        ]));

        $this->getJson('/api/v1/master/procurement-items')->assertOk();
        $this->postJson('/api/v1/master/vendor-categories', [
            'code' => 'CONSULTANT',
            'name' => 'Consultant',
        ])->assertForbidden();

        $role->permissions()->attach(Permission::create([
            'name' => 'Manage master data',
            'slug' => 'master-data.manage',
        ]));

        $this->postJson('/api/v1/master/vendor-categories', [
            'code' => 'CONSULTANT',
            'name' => 'Consultant',
        ])->assertCreated()->assertJsonPath('data.code', 'CONSULTANT');
    }

    public function test_role_permission_matrix_changes_the_users_effective_access(): void
    {
        $adminRole = Role::create(['name' => 'Access Admin', 'slug' => 'access-admin']);
        $manageAccess = Permission::create(['name' => 'Manage role access', 'slug' => 'role-access.manage']);
        $viewMaster = Permission::create(['name' => 'View master data', 'slug' => 'master-data.view']);
        $adminRole->permissions()->attach($manageAccess);

        $targetRole = Role::create(['name' => 'Target', 'slug' => 'target']);
        $target = User::factory()->create(['role_id' => $targetRole->id]);
        $admin = User::factory()->create(['role_id' => $adminRole->id]);

        $this->actingAs($target, 'sanctum')
            ->getJson('/api/v1/master/organizations')->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/roles/{$targetRole->id}/permissions", ['permission_ids' => [$viewMaster->id]])
            ->assertOk();

        $this->actingAs($target, 'sanctum')
            ->getJson('/api/rbac/me')->assertOk()->assertJsonPath('permissions.0.slug', 'master-data.view');
        $this->getJson('/api/v1/master/organizations')->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/roles/{$targetRole->id}/permissions", ['permission_ids' => []])
            ->assertOk();

        $this->actingAs($target, 'sanctum')
            ->getJson('/api/rbac/me')->assertOk()->assertJsonCount(0, 'permissions');
        $this->getJson('/api/v1/master/organizations')->assertForbidden();
    }

    public function test_cba_role_can_load_cba_without_purchase_request_access(): void
    {
        $role = Role::create(['name' => 'CBA only', 'slug' => 'cba-only']);
        foreach (['view', 'create', 'approve'] as $action) {
            $role->permissions()->attach(Permission::create([
                'name' => "CBA {$action}",
                'slug' => "procurement.cba.{$action}",
            ]));
        }
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/procurement/cba')->assertOk();
        $this->getJson('/api/v1/procurement/purchase-requests')->assertForbidden();
        $this->getJson('/api/v1/master/vendors?options=true')->assertOk();
        $this->getJson('/api/v1/master/employees?options=true')->assertOk();
        $this->getJson('/api/v1/master/delivery-methods?options=true')->assertOk();
        $this->getJson('/api/v1/master/payment-terms?options=true')->assertOk();
    }

    public function test_view_permissions_do_not_authorize_writes_in_other_modules(): void
    {
        $role = Role::create(['name' => 'Viewer', 'slug' => 'viewer']);
        $user = User::factory()->create(['role_id' => $role->id]);
        foreach (['tax.view', 'asset.view', 'procurement.cba.view', 'reports.view', 'banking.view'] as $slug) {
            $role->permissions()->attach(Permission::create(['name' => $slug, 'slug' => $slug]));
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tax/calendar/reminders', [])->assertForbidden();
        $this->postJson('/api/v1/assets/fixed-assets/stock-opname', [])->assertForbidden();
        $this->postJson('/api/v1/reports/custom/saved', [])->assertForbidden();
        $this->postJson('/api/v1/finance/bank-transactions/import', [])->assertForbidden();

        foreach (['tax.manage', 'asset.create', 'procurement.cba.create', 'reports.manage', 'banking.manage'] as $slug) {
            $role->permissions()->attach(Permission::create(['name' => $slug, 'slug' => $slug]));
        }

        $this->postJson('/api/v1/tax/calendar/reminders', [])->assertUnprocessable();
        $this->postJson('/api/v1/assets/fixed-assets/stock-opname', [])->assertUnprocessable();
        $this->postJson('/api/v1/reports/custom/saved', [])->assertUnprocessable();
        $this->postJson('/api/v1/finance/bank-transactions/import', [])->assertUnprocessable();
    }
}
