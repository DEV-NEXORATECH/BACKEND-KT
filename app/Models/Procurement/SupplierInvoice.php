<?php

namespace App\Models\Procurement;

use App\Models\Master\Vendor;
use App\Traits\AuditTrailTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $invoice_number
 * @property Carbon|null $invoice_date
 * @property Carbon|null $due_date
 * @property string|null $status
 * @property string|null $match_status
 * @property string|float|null $total_amount
 */
class SupplierInvoice extends Model
{
    use SoftDeletes, AuditTrailTrait, FiscalYearScopedTrait;

    protected $fillable = ['fiscal_year_id', 'purchase_request_id', 'purchase_order_id', 'contract_id', 'goods_receipt_id', 'supplier_contract_notification_id', 'vendor_id', 'tax_id', 'invoice_number', 'reference_number', 'coa_id', 'invoice_date', 'due_date', 'currency_code', 'payment_method', 'exchange_rate', 'functional_currency_code', 'original_amount', 'converted_amount', 'rate_source', 'rate_date', 'fx_gain_loss', 'status', 'match_status', 'total_amount', 'paid_amount', 'notes', 'attachments', 'journal_id', 'posted_at', 'posted_by', 'created_by', 'updated_by', 'deleted_by', 'source_type'];

    protected $casts = ['invoice_date' => 'date', 'due_date' => 'date', 'rate_date' => 'date', 'exchange_rate' => 'decimal:6', 'original_amount' => 'decimal:2', 'converted_amount' => 'decimal:2', 'fx_gain_loss' => 'decimal:2', 'total_amount' => 'decimal:2', 'paid_amount' => 'decimal:2', 'attachments' => 'array', 'posted_at' => 'datetime'];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function supplierContractNotification(): BelongsTo
    {
        return $this->belongsTo(SupplierContractNotification::class, 'supplier_contract_notification_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Master\Tax::class);
    }

    public function coa(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Master\ChartOfAccount::class, 'coa_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierInvoiceLine::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(\App\Models\Finance\Payment::class);
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Accounting\Journal::class, 'journal_id');
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('fiscal_year_context');
    }
}
