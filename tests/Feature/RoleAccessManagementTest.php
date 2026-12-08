<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_access_manager_cannot_change_protected_system_roles(): void
    {
        $managerRole = Role::create(['name' => 'Access Manager', 'slug' => 'access-manager']);
        $managerRole->permissions()->attach(Permission::create([
            'name' => 'Manage role access',
            'slug' => 'role-access.manage',
        ]));
        $manager = User::factory()->create(['role_id' => $managerRole->id]);

        foreach (['super-admin', 'super_admin', 'superadmin', 'admin-system-owner', 'system-owner'] as $slug) {
            $protectedRole = Role::create(['name' => $slug, 'slug' => $slug]);
            $existingMenu = Menu::create([
                'title' => "Existing {$slug}",
                'slug' => "existing-{$slug}",
                'path' => "/existing-{$slug}",
                'sort_order' => 1,
                'is_active' => true,
            ]);
            $replacementMenu = Menu::create([
                'title' => "Replacement {$slug}",
                'slug' => "replacement-{$slug}",
                'path' => "/replacement-{$slug}",
                'sort_order' => 2,
                'is_active' => true,
            ]);
            $existingPermission = Permission::create([
                'name' => "Existing {$slug}",
                'slug' => "existing.{$slug}",
            ]);
            $replacementPermission = Permission::create([
                'name' => "Replacement {$slug}",
                'slug' => "replacement.{$slug}",
            ]);
            $protectedRole->menus()->attach($existingMenu);
            $protectedRole->permissions()->attach($existingPermission);

            $this->actingAs($manager, 'sanctum')
                ->putJson("/api/roles/{$protectedRole->id}/menus", ['menu_ids' => [$replacementMenu->id]])
                ->assertForbidden();
            $this->putJson("/api/roles/{$protectedRole->id}/permissions", ['permission_ids' => [$replacementPermission->id]])
                ->assertForbidden();

            $this->assertSame([$existingMenu->id], $protectedRole->fresh()->menus()->pluck('menus.id')->all());
            $this->assertSame([$existingPermission->id], $protectedRole->fresh()->permissions()->pluck('permissions.id')->all());
        }
    }

    public function test_role_access_manager_can_sync_an_unprotected_role(): void
    {
        $managerRole = Role::create(['name' => 'Access Manager', 'slug' => 'access-manager']);
        $managerRole->permissions()->attach(Permission::create([
            'name' => 'Manage role access',
            'slug' => 'role-access.manage',
        ]));
        $targetRole = Role::create(['name' => 'Finance Viewer', 'slug' => 'finance-viewer']);
        $menu = Menu::create([
            'title' => 'Finance',
            'slug' => 'finance',
            'path' => '/finance',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $permission = Permission::create([
            'name' => 'View finance',
            'slug' => 'finance.view',
        ]);

        $this->actingAs(User::factory()->create(['role_id' => $managerRole->id]), 'sanctum')
            ->putJson("/api/roles/{$targetRole->id}/menus", ['menu_ids' => [$menu->id]])
            ->assertOk();
        $this->putJson("/api/roles/{$targetRole->id}/permissions", ['permission_ids' => [$permission->id]])
            ->assertOk();

        $this->assertTrue($targetRole->fresh()->menus()->whereKey($menu->id)->exists());
        $this->assertTrue($targetRole->fresh()->permissions()->whereKey($permission->id)->exists());
    }

    public function test_role_seeder_grants_expense_create_and_submit_to_finance_officer_and_alias(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        foreach (['finance-officer', 'finance'] as $slug) {
            $role = Role::where('slug', $slug)->first();
            $this->assertNotNull($role, "Role {$slug} should exist after seeding.");
            foreach (['dashboard.view', 'expense.view', 'expense.create', 'expense.submit', 'expense.approve'] as $permSlug) {
                $this->assertTrue(
                    $role->permissions()->where('slug', $permSlug)->exists(),
                    "Role {$slug} should have {$permSlug} permission."
                );
            }
        }
    }
}
