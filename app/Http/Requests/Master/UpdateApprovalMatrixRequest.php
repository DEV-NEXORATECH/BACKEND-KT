<?php

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class UpdateApprovalMatrixRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fiscal_year_id' => 'nullable|integer|exists:fiscal_years,id',
            'module' => 'required|string|max:50',
            'level' => 'required|integer|min:1',
            'min_amount' => 'required|numeric|min:0',
            'max_amount' => 'nullable|numeric|gte:min_amount',
            'role_id' => 'nullable|integer|exists:roles,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'employee_id' => 'nullable|integer|exists:employees,id',
            'project_id' => 'nullable|integer|exists:projects,id',
            'donor_id' => 'nullable|integer|exists:donors,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'scope_type' => 'nullable|string|in:any,project,internal',
            'approval_mode' => 'nullable|string|in:all,any',
            'approver_title' => 'nullable|string|max:100',
            'is_conditional_project_manager' => 'boolean',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ];
    }
}
