<?php

namespace App\Models\Master;

use App\Traits\AuditTrailTrait;
use App\Traits\FilterableSearchableTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BudgetLine extends Model
{
    use HasFactory, SoftDeletes, FilterableSearchableTrait, AuditTrailTrait, FiscalYearScopedTrait;

    protected $table = 'budget_lines';

    protected $fillable = ['fiscal_year_id', 'grant_agreement_id', 'project_id', 'relation_no', 'budget_name', 'activity_id', 'sub_output_code', 'budget_category_id', 'line_code', 'description', 'cost_type', 'document_path', 'proposal_period', 'loe_qty', 'loe_unit', 'quantity', 'unit_of_measure_id', 'frequency', 'frequency_unit', 'currency_id', 'exchange_rate', 'unit_price', 'total_amount', 'base_amount', 'period_allocations', 'gl_account_id', 'is_active', 'created_by', 'updated_by', 'deleted_by'];

    protected $casts = [
        'is_active' => 'boolean',
        'loe_qty' => 'decimal:4',
        'frequency' => 'decimal:4',
        'exchange_rate' => 'decimal:6',
        'base_amount' => 'decimal:2',
        'period_allocations' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $line) {
            if ($line->total_amount !== null) {
                $line->base_amount = round((float) $line->total_amount * max((float) ($line->exchange_rate ?: 1), 0.000001), 2);
            }

            if (empty($line->grant_agreement_id) && ! empty($line->project_id)) {
                $line->grant_agreement_id = Project::query()
                    ->whereKey($line->project_id)
                    ->value('grant_agreement_id');
            }

            if (empty($line->relation_no)) {
                $projectRelation = ! empty($line->project_id)
                    ? Project::query()->whereKey($line->project_id)->value('relation_no')
                    : null;
                $grantRelation = ! empty($line->grant_agreement_id)
                    ? GrantAgreement::query()->whereKey($line->grant_agreement_id)->value('relation_no')
                    : null;

                $line->relation_no = $projectRelation ?: $grantRelation;
            }
        });
    }

    public function grantAgreement()
    {
        return $this->belongsTo(\App\Models\Master\GrantAgreement::class, 'grant_agreement_id')
            ->withoutGlobalScope('fiscal_year_context');
    }

    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
    }

    public function project()
    {
        return $this->belongsTo(\App\Models\Master\Project::class, 'project_id');
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class, 'activity_id')
            ->withoutGlobalScope('fiscal_year_context');
    }

    public function budgetCategory()
    {
        return $this->belongsTo(\App\Models\Master\BudgetCategory::class, 'budget_category_id');
    }

    public function unitOfMeasure()
    {
        return $this->belongsTo(\App\Models\Master\UnitOfMeasure::class, 'unit_of_measure_id');
    }

    public function glAccount()
    {
        return $this->belongsTo(\App\Models\Master\ChartOfAccount::class, 'gl_account_id')
            ->withoutGlobalScope('fiscal_year_context');
    }

    public function currency()
    {
        return $this->belongsTo(\App\Models\Master\Currency::class, 'currency_id');
    }

}
