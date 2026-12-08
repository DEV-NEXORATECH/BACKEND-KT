<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_permission')) {
            return;
        }

        $permissionIds = collect([
            'expense.create' => 'Create expense',
            'expense.submit' => 'Submit expense',
        ])->map(fn (string $name, string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $name],
        )->id)->values()->all();

        // Only backfill existing seeded roles; fresh installs leave roles empty until RoleSeeder runs.
        Role::query()
            ->whereIn('slug', ['finance-officer', 'finance'])
            ->whereHas('permissions')
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($permissionIds));
    }

    public function down(): void
    {
        // Do not revoke permissions automatically on rollback because admins may have customized role access.
    }
};
