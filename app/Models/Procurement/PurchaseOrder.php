<?php

namespace App\Models\Procurement;

use App\Models\Master\Project;
use App\Models\Master\Vendor;
use App\Traits\AuditTrailTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int|null $fiscal_year_id
 * @property int|null $purchase_request_id
 * @property int|null $rfq_id
 * @property int|null $cba_id
 * @property string|null $po_date
 * @property string|null $required_delivery_date
 * @property string|null $delivery_method
 * @property string|null $payment_terms
 * @property string|null $payment_method
 * @property string|null $delivery_address
 * @property string|null $supplier_company_name
 * @property string|null $supplier_contact_name
 * @property string|null $supplier_email
 * @property string|null $supplier_phone
 * @property string|null $supplier_fax
 * @property string|null $supplier_mobile
 * @property string|null $delivery_contact_name
 * @property string|null $delivery_contact_email
 * @property string|null $procurement_contact_name
 * @property string|null $procurement_contact_email
 * @property string|null $procurement_address
 * @property string|float|null $other_tax
 * @property string|float|null $other_charges
 * @property string|null $checked_by
 * @property string|null $checked_by_title
 * @property string|null $budget_holder_name
 * @property string|null $budget_holder_title
 * @property string|null $supplier_acceptance_name
 * @property string|null $supplier_acceptance_title
 * @property string|null $contract_number
 * @property string|null $contract_date
 * @property string|null $terms
 * @property string $status
 * @property string $po_number
 * @property int|null $vendor_id
 * @property int|null $approved_by
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $deleted_by
 * @property-read string $total_amount
 * @property-read string $subtotal_amount
 * @property-read \App\Models\Master\FiscalYear|null $fiscalYear
 * @property-read \App\Models\Procurement\PurchaseRequest|null $purchaseRequest
 * @property-read \App\Models\Master\Vendor|null $vendor
 * @property-read \App\Models\User|null $approvedBy
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Procurement\PurchaseOrderLine> $lines
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Procurement\GoodsReceipt> $goodsReceipts
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Procurement\SupplierInvoice> $supplierInvoices
 */
class PurchaseOrder extends Model
{
    use SoftDeletes, AuditTrailTrait, FiscalYearScopedTrait;

    protected $fillable = [
        'fiscal_year_id', 'purchase_request_id', 'rfq_id', 'cba_id', 'selected_quotation_id', 'vendor_id', 'po_number', 'po_date',
        'required_delivery_date', 'delivery_method', 'payment_terms', 'payment_method', 'delivery_address',
        'supplier_company_name', 'supplier_contact_name', 'supplier_email', 'supplier_phone', 'supplier_fax', 'supplier_mobile', 'supplier_address',
        'delivery_contact_name', 'delivery_contact_email',
        'procurement_contact_name', 'procurement_contact_email', 'procurement_address',
        'other_tax', 'other_charges', 'pr_estimated_total', 'price_variance', 'checked_by', 'checked_by_title', 'budget_holder_name', 'budget_holder_title',
        'supplier_acceptance_name', 'supplier_acceptance_title', 'contract_number', 'contract_date', 'terms',
        'status', 'attachments', 'approved_by', 'approved_at', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected $casts = [
        'po_date' => 'date', 'required_delivery_date' => 'date', 'contract_date' => 'date',
        'other_tax' => 'decimal:2', 'other_charges' => 'decimal:2',
        'pr_estimated_total' => 'decimal:2', 'price_variance' => 'decimal:2',
        'attachments' => 'array', 'approved_at' => 'datetime',
    ];

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    /**
     * A purchase order inherits its project from the related purchase request.
     */
    public function project()
    {
        return $this->hasOneThrough(
            Project::class,
            PurchaseRequest::class,
            'id',
            'id',
            'purchase_request_id',
            'project_id',
        );
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'approved_by');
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

    public function scns(): HasMany
    {
        return $this->hasMany(SupplierContractNotification::class, 'purchase_order_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('line_order');
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function amendments(): HasMany { return $this->hasMany(PoAmendment::class); }
    public function vendorEvaluations(): HasMany { return $this->hasMany(VendorEvaluation::class); }

    public function getTotalAmountAttribute(): string
    {
        return number_format((float) $this->lines->sum('total_amount') + (float) $this->other_tax + (float) $this->other_charges, 2, '.', '');
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('fiscal_year_context');
    }

    public function getSubtotalAmountAttribute(): string
    {
        return number_format((float) $this->lines->sum('total_amount'), 2, '.', '');
    }
}
