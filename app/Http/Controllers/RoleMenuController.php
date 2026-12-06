<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleMenuController extends Controller
{
    private const PROTECTED_ROLE_SLUGS = [
        'super-admin',
        'super_admin',
        'superadmin',
        'admin-system-owner',
        'system-owner',
    ];

    public function index(): JsonResponse
    {
        return response()->json([
            'roles' => Role::query()
                ->with([
                    'menus' => fn ($query) => $query->orderBy('sort_order'),
                    'permissions' => fn ($query) => $query->orderBy('slug'),
                ])
                ->orderBy('name')
                ->get()
                ->map(fn (Role $role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug,
                    'menu_ids' => $role->menus->pluck('id')->values(),
                    'permission_ids' => $role->permissions->pluck('id')->values(),
                ]),
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'data' => Role::query()
                ->with('permissions:id,slug')
                ->orderBy('name')
                ->get(['id', 'name', 'slug'])
                ->map(fn (Role $role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug,
                    'can_approve_journal' => $role->slug === 'super-admin' || $role->permissions->contains('slug', 'accounting.journal.post'),
                ]),
        ]);
    }

    public function permissionOptions(): JsonResponse
    {
        return response()->json([
            'data' => Permission::query()
                ->orderBy('slug')
                ->get(['id', 'name', 'slug']),
        ]);
    }

    public function sync(Request $request, Role $role): JsonResponse
    {
        $this->ensureRoleIsManageable($role);

        $data = $request->validate([
            'menu_ids' => ['present', 'array'],
            'menu_ids.*' => ['integer', 'exists:menus,id'],
        ]);

        $role->menus()->sync($data['menu_ids']);

        return response()->json([
            'message' => 'Akses menu role berhasil diperbarui.',
        ]);
    }

    public function syncPermissions(Request $request, Role $role): JsonResponse
    {
        $this->ensureRoleIsManageable($role);

        $data = $request->validate([
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'exists:permissions,id'],
        ]);

        $role->permissions()->sync($data['permission_ids']);

        return response()->json([
            'message' => 'Permission role berhasil diperbarui.',
        ]);
    }

    private function ensureRoleIsManageable(Role $role): void
    {
        abort_unless(
            ! in_array($role->slug, self::PROTECTED_ROLE_SLUGS, true),
            403,
            'Protected system roles cannot be changed.',
        );
    }
}
