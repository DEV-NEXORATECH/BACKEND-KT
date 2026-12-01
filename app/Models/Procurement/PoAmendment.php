<?php

namespace App\Models\Procurement;

use App\Traits\AuditTrailTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $status
 * @property-read \App\Models\Procurement\PurchaseOrder|null $purchaseOrder
 */
class PoAmendment extends Model
{
    use AuditTrailTrait, SoftDeletes;

    protected $fillable = [
        'purchase_order_id', 'amendment_number', 'version', 'changes',
        'reason', 'status', 'approved_by', 'approved_at',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'changes' => 'array',
        'approved_at' => 'datetime',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }
}
