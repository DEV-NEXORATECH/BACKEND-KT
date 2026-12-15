<?php

namespace App\Models\Procurement;

use App\Models\Master\Vendor;
use App\Traits\AuditTrailTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $rfq_id
 * @property int|null $purchase_request_id
 * @property string $status
 * @property int|null $selected_vendor_id
 * @property int|null $selected_quotation_id
 * @property Carbon|null $analysis_date
 * @property Carbon|null $approved_at
 */
class ComparativeBidAnalysis extends Model
{
    use SoftDeletes, AuditTrailTrait;

    protected $fillable = [
        'rfq_id', 'purchase_request_id', 'cba_number', 'analysis_date', 'selected_vendor_id', 'selected_quotation_id',
        'selection_reason', 'remarks', 'bidding_results', 'prepared_by', 'prepared_by_position',
        'budget_holder_name', 'budget_holder_position', 'panelist_1_name', 'panelist_1_position',
        'panelist_2_name', 'panelist_2_position', 'panelist_3_name', 'panelist_3_position',
        'panelist_4_name', 'panelist_4_position', 'panelist_5_name', 'panelist_5_position',
        'bid_comparison', 'status',
        'attachments', 'approved_by', 'approved_at', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected $casts = ['analysis_date' => 'date', 'approved_at' => 'datetime', 'attachments' => 'array', 'bid_comparison' => 'array'];

    public function rfq(): BelongsTo { return $this->belongsTo(Rfq::class, 'rfq_id'); }
    public function formalRfq(): HasOne { return $this->hasOne(Rfq::class, 'cba_id'); }
    public function purchaseRequest(): BelongsTo { return $this->belongsTo(PurchaseRequest::class, 'purchase_request_id'); }
    public function vendors(): BelongsToMany { return $this->belongsToMany(Vendor::class, 'cba_vendors', 'cba_id', 'vendor_id')->withPivot('status')->withTimestamps(); }
    public function quotations(): HasMany { return $this->hasMany(VendorQuotation::class, 'cba_id'); }
    public function selectedVendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'selected_vendor_id'); }
    public function selectedQuotation(): BelongsTo { return $this->belongsTo(VendorQuotation::class, 'selected_quotation_id'); }
}
