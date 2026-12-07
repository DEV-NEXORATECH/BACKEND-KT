<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_own_profile_and_audit_is_written(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/me/profile', [
                'name' => 'Updated Staff',
                'email' => 'updated.staff@example.test',
                'bank_name' => 'BCA',
            ])
            ->assertOk()
            ->assertJsonPath('data.email', 'updated.staff@example.test');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'updated.staff@example.test']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'module' => 'profile', 'action' => 'UPDATE_PROFILE']);
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/me/password', [
                'current_password' => 'incorrect-password',
                'new_password' => 'new-password-123',
                'new_password_confirmation' => 'new-password-123',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('correct-password', $user->fresh()->password));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'CHANGE_PASSWORD']);
    }

    public function test_password_change_updates_hash_and_is_audited(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/me/password', [
                'current_password' => 'correct-password',
                'new_password' => 'new-password-123',
                'new_password_confirmation' => 'new-password-123',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
        $this->assertSame('CHANGE_PASSWORD', AuditLog::query()->latest('id')->value('action'));
    }

    public function test_users_endpoint_paginates_filters_and_searches_accurately(): void
    {
        $role = Role::create(['name' => 'Super Admin', 'slug' => 'super-admin']);
        $perm = \App\Models\Permission::create(['name' => 'Manage users', 'slug' => 'user.manage']);
        $role->permissions()->attach($perm->id);
        $admin = User::factory()->create(['name' => 'AAA Admin', 'email' => 'aaa@kt.test', 'role_id' => $role->id, 'worker_type' => 'internal', 'is_active' => true]);

        for ($i = 1; $i <= 12; $i++) {
            User::factory()->create([
                'name' => sprintf('User %02d', $i),
                'email' => sprintf('user%02d@kt.test', $i),
                'role_id' => $role->id,
                'worker_type' => $i === 12 ? 'external' : 'internal',
                'is_active' => $i !== 11,
            ]);
        }

        $page1 = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?page=1&per_page=10&sort=name_asc&status=all&worker_type=all')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 13)
            ->assertJsonPath('meta.last_page', 2)
            ->json('data');

        $page2 = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?page=2&per_page=10&sort=name_asc&status=all&worker_type=all')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 13)
            ->json('data');

        $this->assertCount(10, $page1);
        $this->assertCount(3, $page2);
        $this->assertNotSame($page1[0]['id'], $page2[0]['id']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?search=User%2012')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'User 12');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?status=inactive')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'User 11');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?worker_type=external')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'User 12');
    }
}
