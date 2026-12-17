<?php

namespace App\Models\Master;

use App\Traits\AuditTrailTrait;
use App\Traits\FilterableSearchableTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApprovalMatrix extends Model
{
    use HasFactory, SoftDeletes, FilterableSearchableTrait, AuditTrailTrait, FiscalYearScopedTrait;

    protected $table = 'approval_matrices';

    protected $fillable = [
        'fiscal_year_id',
        'module',
        'level',
        'min_amount',
        'max_amount',
        'role_id',
        'user_id',
        'employee_id',
        'project_id',
        'donor_id',
        'department_id',
        'scope_type',
        'approval_mode',
        'approver_title',
        'is_conditional_project_manager',
        'description',
        'is_active',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'level' => 'integer',
        'is_conditional_project_manager' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function role()
    {
        return $this->belongsTo(\App\Models\Role::class, 'role_id');
    }

    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function employee()
    {
        return $this->belongsTo(\App\Models\Master\Employee::class, 'employee_id');
    }

    public function project()
    {
        return $this->belongsTo(\App\Models\Master\Project::class, 'project_id');
    }

    public function donor()
    {
        return $this->belongsTo(\App\Models\Master\Donor::class, 'donor_id');
    }

    public function department()
    {
        return $this->belongsTo(\App\Models\Master\Department::class, 'department_id');
    }
}
