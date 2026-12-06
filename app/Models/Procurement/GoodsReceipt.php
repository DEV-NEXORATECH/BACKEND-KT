<?php

namespace App\Models\Procurement;

use App\Traits\AuditTrailTrait;
use App\Traits\FiscalYearScopedTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $status
 * @property string $grn_number
 * @property int $purchase_order_id
 */
class GoodsReceipt extends Model
{
    use SoftDeletes, AuditTrailTrait, FiscalYearScopedTrait;

    protected $fillable = [
        'fiscal_year_id', 'purchase_order_id', 'contract_id', 'grn_number', 'receipt_date', 'supplier_waybill_number',
        'receiving_location', 'donor_name', 'acceptable_for_payment', 'remarks', 'receipt_by_name',
        'receipt_by_position', 'requester_name', 'requester_position', 'notes', 'status', 'attachments',
        'received_by', 'received_at', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected $casts = ['receipt_date' => 'date', 'acceptable_for_payment' => 'boolean', 'attachments' => 'array', 'received_at' => 'datetime'];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('fiscal_year_context');
    }
}
