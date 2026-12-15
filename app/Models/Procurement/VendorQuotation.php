<?php

namespace App\Models\Procurement;

use App\Models\Master\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $vendor_id
 * @property Carbon|null $quotation_date
 */
class VendorQuotation extends Model
{
    use SoftDeletes;
    protected $fillable = ['rfq_id', 'cba_id', 'vendor_id', 'quotation_number', 'quotation_date', 'total_amount', 'currency_code', 'terms', 'delivery_terms', 'technical_score', 'financial_score', 'total_score', 'status', 'notes', 'attachment_name', 'attachment_path', 'created_by'];

    protected $casts = ['quotation_date' => 'date', 'total_amount' => 'decimal:2', 'technical_score' => 'decimal:2', 'financial_score' => 'decimal:2', 'total_score' => 'decimal:2'];

    public function rfq(): BelongsTo { return $this->belongsTo(Rfq::class, 'rfq_id'); }
    public function cba(): BelongsTo { return $this->belongsTo(ComparativeBidAnalysis::class, 'cba_id'); }
    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class); }
}
