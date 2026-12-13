<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class UserSecurityController extends Controller
{
    public function roles(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        return response()->json(['success' => true, 'data' => Role::query()->orderBy('name')->get(['id', 'name', 'slug'])]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'email' => ['required', 'email', 'max:180', 'unique:users,email'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'worker_type' => ['required', 'in:internal,external,consultant'],
            'external_party_name' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:180'],
            'contract_reference' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'min:8'],
        ]);
        $plainPassword = $data['password'] ?? 'Kt!'.Str::password(11, true, true, true, false);
        unset($data['password']);
        if ($data['worker_type'] === 'internal') {
            $data['external_party_name'] = null;
            $data['contract_reference'] = null;
        }
        $user = User::create([
            ...$data,
            'password' => Hash::make($plainPassword),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        return response()->json([
            'success' => true,
            'message' => 'User berhasil dibuat. Sampaikan password sementara secara aman.',
            'password' => $plainPassword,
            'data' => $user->load('role:id,name')->only(['id', 'name', 'email', 'role_id', 'worker_type', 'external_party_name', 'contract_reference', 'is_active', 'must_change_password']),
        ], 201);
    }

    public function users(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        $query = User::query()->with('role.permissions:id,slug')
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($scope) use ($search) {
                    $scope->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('worker_type', 'like', "%{$search}%")
                        ->orWhereHas('role', fn ($role) => $role->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($request->filled('status') && $request->input('status') !== 'all', function ($q) use ($request) {
                if ($request->input('status') === 'active') {
                    $q->where(fn ($scope) => $scope->where('is_active', true)->orWhereNull('is_active'));
                } else {
                    $q->where('is_active', false);
                }
            })
            ->when($request->filled('worker_type') && $request->input('worker_type') !== 'all', function ($q) use ($request) {
                $type = $request->input('worker_type');
                if ($type === 'internal') {
                    $q->where(fn ($scope) => $scope->where('worker_type', 'internal')->orWhereNull('worker_type')->orWhere('worker_type', ''));
                } elseif ($type === 'external') {
                    $q->whereIn('worker_type', ['external', 'consultant']);
                } else {
                    $q->where('worker_type', $type);
                }
            });
        $sort = $request->input('sort', 'name_asc');
        $sortColumn = in_array($sort, ['email_asc', 'email_desc'], true) ? 'email' : 'name';
        $query->orderBy($sortColumn, str_ends_with($sort, '_desc') ? 'desc' : 'asc')->orderBy('id', 'asc');
        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $page = max(1, (int) $request->input('page', 1));
        $paginator = $query->paginate(
            $perPage,
            ['id','name','email','role_id','employee_id','worker_type','external_party_name','contract_reference','is_active','must_change_password'],
            'page',
            $page,
        );
        return response()->json(['success' => true, 'data' => collect($paginator->items())->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'role' => $user->role?->name,
            'role_slug' => $user->role?->slug,
            'employee_id' => $user->employee_id,
            'can_approve_journal' => $user->hasPermission('accounting.journal.post'),
            'worker_type' => $user->worker_type ?: 'internal',
            'external_party_name' => $user->external_party_name,
            'contract_reference' => $user->contract_reference,
            'is_active' => $user->is_active,
            'must_change_password' => $user->must_change_password,
            'signature_url' => $user->employee?->signature_path ? Storage::disk('public')->url($user->employee->signature_path) : null,
        ]), 'meta' => ['current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(), 'last_page' => $paginator->lastPage()]]);
    }

    public function updateProfile(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        $data = $request->validate([
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'worker_type' => ['required', 'in:internal,external,consultant'],
            'external_party_name' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:180'],
            'contract_reference' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:120'],
            'signature_file' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);
        if ($data['worker_type'] === 'internal') {
            $data['external_party_name'] = null;
            $data['contract_reference'] = null;
        }
        $user->update(collect($data)->except('signature_file')->all());
        $employee = $user->employee()->first();
        if ($request->hasFile('signature_file') && $employee) {
            if ($employee->signature_path) Storage::disk('public')->delete($employee->signature_path);
            $employee->update(['signature_path' => $request->file('signature_file')->store('employee-signatures', 'public')]);
        }
        $user->load('role:id,name', 'employee:id,email,signature_path');
        return response()->json(['success' => true, 'message' => 'Profil pengguna berhasil diperbarui.', 'data' => [
            'id' => $user->id, 'role_id' => $user->role_id, 'role' => $user->role?->name,
            'worker_type' => $user->worker_type, 'external_party_name' => $user->external_party_name,
            'contract_reference' => $user->contract_reference,
            'signature_url' => $user->employee?->signature_path ? Storage::disk('public')->url($user->employee->signature_path) : null,
        ]]);
    }

    public function updateClassification(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        $data = $request->validate([
            'worker_type' => ['required', 'string', 'in:internal,external,consultant'],
            'external_party_name' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:180'],
            'contract_reference' => ['nullable', 'required_if:worker_type,external', 'required_if:worker_type,consultant', 'string', 'max:120'],
        ]);
        if ($data['worker_type'] === 'internal') {
            $data['external_party_name'] = null;
            $data['contract_reference'] = null;
        }
        $user->update($data);
        return response()->json(['success' => true, 'message' => 'Klasifikasi user berhasil disimpan.', 'data' => $user->fresh()->only(['id', 'worker_type', 'external_party_name', 'contract_reference'])]);
    }

    public function sessions(Request $request, ?User $user = null): JsonResponse
    {
        $user ??= $request->user();
        $this->ensureCanManage($request, $user);
        $currentId = $user->is($request->user()) ? $request->user()->currentAccessToken()?->id : null;

        return response()->json(['success' => true, 'data' => $user->tokens()->latest('id')->get()->map(fn (PersonalAccessToken $token) => [
            'id' => $token->id, 'name' => $token->name, 'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(), 'is_current' => $token->id === $currentId,
        ])->values()]);
    }

    public function revokeSession(Request $request, int $tokenId, ?User $user = null): JsonResponse
    {
        $user ??= $request->user();
        $this->ensureCanManage($request, $user);
        $token = $user->tokens()->findOrFail($tokenId);
        $token->delete();
        $this->audit($request, 'REVOKE_SESSION', $user, ['token_id' => $tokenId]);
        return response()->json(['success' => true, 'message' => 'Sesi perangkat berhasil dicabut.']);
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'confirmed']]);
        $user->forceFill(['password' => Hash::make($data['password']), 'must_change_password' => false])->save();
        $user->tokens()->delete();
        $this->audit($request, 'ADMIN_RESET_PASSWORD', $user, ['all_sessions_revoked' => true]);
        return response()->json(['success' => true, 'message' => 'Password direset dan seluruh sesi pengguna dicabut.']);
    }

    public function generatePassword(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->hasPermission('user.manage'), 403);
        $password = 'Kt!'.Str::password(11, true, true, true, false);
        $user->forceFill(['password' => Hash::make($password), 'must_change_password' => false])->save();
        $user->tokens()->delete();
        $this->audit($request, 'ADMIN_GENERATE_PASSWORD', $user, ['all_sessions_revoked' => true]);
        return response()->json(['success' => true, 'message' => 'Password baru berhasil dibuat. Sampaikan password ini kepada pengguna secara aman.', 'password' => $password]);
    }

    public function setActive(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['is_active' => ['present', 'boolean']]);
        $user->update(['is_active' => $data['is_active']]);
        if (! $data['is_active']) $user->tokens()->delete();
        if ($employee = $user->employee()->first()) $employee->update(['is_active' => $data['is_active']]);
        $this->audit($request, $data['is_active'] ? 'ACTIVATE_USER' : 'DEACTIVATE_USER', $user, ['is_active' => $data['is_active']]);
        return response()->json(['success' => true, 'message' => $data['is_active'] ? 'Akun pengguna diaktifkan.' : 'Akun dinonaktifkan dan semua sesi dicabut.']);
    }

    private function ensureCanManage(Request $request, User $target): void
    {
        if (! $target->is($request->user()) && ! $request->user()->hasPermission('user.manage')) abort(403, 'Tidak boleh mengelola sesi pengguna lain.');
    }

    private function audit(Request $request, string $action, User $user, array $newValues): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'module' => 'user_security', 'action' => $action, 'entity_type' => User::class, 'entity_id' => $user->id, 'new_values' => $newValues, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}
