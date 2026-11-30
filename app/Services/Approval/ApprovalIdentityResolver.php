<?php

namespace App\Services\Approval;

use App\Models\Master\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ApprovalIdentityResolver
{
    public function employeeId(User $user): ?int
    {
        if ($user->employee_id) {
            return Employee::withoutGlobalScope('fiscal_year_context')->whereKey($user->employee_id)->value('id');
        }
        // Legacy email link is valid only when unique; names never authorize.
        if (!$user->email) return null;
        $ids = Employee::withoutGlobalScope('fiscal_year_context')->where('email', $user->email)->limit(2)->pluck('id');
        return $ids->count() === 1 ? (int)$ids->first() : null;
    }

    public function matches(Model $assignment, User $user): bool
    {
        if ($assignment->user_id || $assignment->employee_id) {
            // An explicit user assignment is authoritative. The employee link
            // can be stale after account/employee data is repaired; requiring
            // both identifiers would show the assigned user while blocking
            // that same user from approving.
            if ($assignment->user_id) {
                return (int) $assignment->user_id === (int) $user->id;
            }

            return (int) $assignment->employee_id === $this->employeeId($user);
        }
        return $assignment->role_id && (int)$assignment->role_id === (int)$user->role_id;
    }
}
