<?php

namespace App\Models\Procurement;

use App\Models\Master\Donor;
use App\Models\Master\FiscalYear;
use App\Models\Master\Project;
use App\Models\Master\Vendor;
use App\Models\User;
use App\Traits\AuditTrailTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contract extends Model
{
    use SoftDeletes, AuditTrailTrait, FiscalYearScopedTrait;

    protected $table = 'procurement_contracts';

    protected $fillable = [
        'fiscal_year_id',
        'purchase_request_id',
        'rfq_id',
        'cba_id',
        'selected_quotation_id',
        'contract_number',
        'contract_type',
        'title',
        'vendor_id',
        'vendor_name',
        'vendor_contact',
        'project_id',
        'project_name',
        'donor_id',
        'donor_name',
        'start_date',
        'end_date',
        'total_value',
        'pr_estimated_total',
        'price_variance',
        'currency',
        'status',
        'payment_terms',
        'payment_method',
        'scope_of_work',
        'justification_of_decision',
        'notes',
        'attachments',
        'signature_path',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'total_value' => 'decimal:2',
        'pr_estimated_total' => 'decimal:2',
        'price_variance' => 'decimal:2',
        'attachments' => 'array',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class, 'rfq_id');
    }

    public function cba(): BelongsTo
    {
        return $this->belongsTo(ComparativeBidAnalysis::class, 'cba_id');
    }

    public function selectedQuotation(): BelongsTo
    {
        return $this->belongsTo(VendorQuotation::class, 'selected_quotation_id');
    }

    public function goodsReceipts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GoodsReceipt::class, 'contract_id');
    }

    public function scns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SupplierContractNotification::class, 'contract_id');
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('fiscal_year_context');
    }

    public function supplierInvoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SupplierInvoice::class, 'contract_id');
    }
}
