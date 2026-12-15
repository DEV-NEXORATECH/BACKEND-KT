<?php

namespace App\Models\Procurement;

use App\Models\Master\Department;
use App\Models\Master\FiscalYear;
use App\Models\Master\Project;
use App\Models\Master\Vendor;
use App\Models\User;
use App\Traits\AuditTrailTrait;
use App\Traits\FiscalYearScopedTrait;
use App\Traits\FilterableSearchableTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $fiscal_year_id
 * @property string $pr_number
 * @property Carbon|null $request_date
 * @property Carbon|null $required_date
 * @property string|null $country
 * @property string|null $office
 * @property string|null $requester_name
 * @property string|null $requester_program
 * @property string|null $requester_email
 * @property string|null $requester_phone
 * @property string|null $requester_address
 * @property string|null $destination
 * @property string|null $donor_name
 * @property string|null $delivery_method
 * @property string|null $requirements
 * @property string|null $preferred_incoterm
 * @property string|null $shipping_requirements
 * @property string|null $justification
 * @property string $status
 * @property string|null $procurement_route
 * @property string $total_amount
 * @property int|null $requester_id
 * @property int|null $department_id
 * @property int|null $project_id
 * @property int|null $vendor_id
 * @property array<int, int>|null $vendor_ids
 * @property string|null $decision_notes
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $rejected_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $deleted_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FiscalYear|null $fiscalYear
 */
class PurchaseRequest extends Model
{
    use HasFactory, SoftDeletes, FilterableSearchableTrait, AuditTrailTrait, FiscalYearScopedTrait;

    protected $fillable = [
        'fiscal_year_id',
        'pr_number',
        'request_date',
        'required_date',
        'country',
        'office',
        'requester_name',
        'requester_program',
        'requester_email',
        'requester_phone',
        'requester_address',
        'destination',
        'donor_name',
        'delivery_method',
        'requirements',
        'preferred_incoterm',
        'shipping_requirements',
        'requester_id',
        'department_id',
        'project_id',
        'vendor_id',
        'vendor_ids',
        'justification',
        'status',
        'procurement_route',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'decision_notes',
        'attachments',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'request_date' => 'date',
        'required_date' => 'date',
        'attachments' => 'array',
        'vendor_ids' => 'array',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class)->orderBy('line_order');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function rfqs(): HasMany
    {
        return $this->hasMany(Rfq::class);
    }

    public function cbas(): HasMany
    {
        return $this->hasMany(ComparativeBidAnalysis::class, 'purchase_request_id');
    }

    public function waivers(): HasMany
    {
        return $this->hasMany(ProcurementWaiver::class, 'purchase_request_id');
    }

    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class, 'purchase_request_id');
    }

    public function scns(): HasMany
    {
        return $this->hasMany(SupplierContractNotification::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('fiscal_year_context');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function getTotalAmountAttribute(): string
    {
        return number_format((float) $this->lines->sum('total_amount'), 2, '.', '');
    }
}
