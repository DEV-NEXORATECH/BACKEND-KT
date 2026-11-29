<?php

namespace App\Models\Procurement;

use App\Models\Master\BudgetLine;
use App\Models\Master\ProcurementItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseRequestLine extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'purchase_request_id',
        'budget_line_id',
        'procurement_item_id',
        'item_type',
        'item_description',
        'account_code',
        'budget_code',
        'source_of_fund',
        'unit',
        'currency',
        'quantity',
        'unit_price',
        'total_amount',
        'line_order',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_amount' => 'decimal:2',
    ];

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    public function procurementItem(): BelongsTo
    {
        return $this->belongsTo(ProcurementItem::class);
    }
}
