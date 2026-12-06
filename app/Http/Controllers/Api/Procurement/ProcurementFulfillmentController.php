<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Procurement\Contract;
use App\Models\Procurement\GoodsReceipt;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\ProcurementWaiver;
use App\Models\Procurement\SupplierContractNotification;
use App\Models\Procurement\SupplierInvoice;
use App\Models\Finance\Payment;
use App\Models\Finance\BankTransaction;
use App\Models\Accounting\Journal;
use App\Models\Master\BankAccount;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Project;
use App\Models\Procurement\PoAmendment;
use App\Models\Procurement\VendorEvaluation;
use App\Models\ApprovalWorkflowAction;
use App\Models\ApprovalWorkflowRun;
use App\Models\Master\Vendor;
use App\Services\Procurement\ProcurementPolicyService;
use App\Services\Rbac\DataScopeService;
use App\Services\Approval\ApprovalWorkflowService;
use App\Services\Accounting\AccountingPeriodService;
use App\Services\Budget\BudgetMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProcurementFulfillmentController extends Controller
{
    public function quickVendor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:80'],
        ]);
        $duplicate = Vendor::withoutGlobalScopes()->where(function ($query) use ($data) {
            $query->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))]);
            if (!empty($data['email'])) $query->orWhereRaw('LOWER(email) = ?', [mb_strtolower(trim($data['email']))]);
            if (!empty($data['phone'])) $query->orWhere('phone', trim($data['phone']));
        })->first();
        if ($duplicate) {
            return response()->json(['success' => false, 'message' => 'Vendor dengan nama, email, atau nomor telepon tersebut sudah terdaftar.', 'data' => $duplicate], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $vendor = Vendor::create([...$data, 'is_active' => false, 'created_by' => $request->user()->id]);
        return response()->json(['success' => true, 'message' => 'Vendor dibuat dan menunggu verifikasi.', 'data' => $vendor], Response::HTTP_CREATED);
    }
    public function amendments(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        return response()->json(['success' => true, 'data' => $purchaseOrder->amendments()->latest('version')->get()]);
    }

    public function createAmendment(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        if ($purchaseOrder->status !== 'approved') throw ValidationException::withMessages(['status' => 'Amendment hanya dapat dibuat untuk PO approved.']);
        $data = $request->validate(['contract_number' => ['nullable', 'string', 'max:80'], 'contract_date' => ['nullable', 'date'], 'terms' => ['nullable', 'string'], 'reason' => ['required', 'string', 'max:2000']]);
        $changed = collect(['contract_number', 'contract_date', 'terms'])->filter(fn ($field) => array_key_exists($field, $data) && (string) $purchaseOrder->getAttribute($field) !== (string) $data[$field])->mapWithKeys(fn ($field) => [$field => ['old' => $purchaseOrder->getAttribute($field), 'new' => $data[$field]]])->all();
        if ($changed === []) throw ValidationException::withMessages(['changes' => 'Tidak ada perubahan kontrak yang diajukan.']);
        $version = (int) $purchaseOrder->amendments()->max('version') + 1;
        $amendment = $purchaseOrder->amendments()->create(['amendment_number' => $purchaseOrder->getAttribute('po_number').'-AMD-'.str_pad((string) $version, 2, '0', STR_PAD_LEFT), 'version' => $version, 'changes' => $changed, 'reason' => $data['reason'], 'status' => 'pending_approval', 'created_by' => $request->user()->id]);
        return response()->json(['success' => true, 'message' => 'PO amendment diajukan untuk approval.', 'data' => $amendment], Response::HTTP_CREATED);
    }

    public function approveAmendment(Request $request, PoAmendment $poAmendment): JsonResponse
    {
        $po = $poAmendment->purchaseOrder()->withoutGlobalScope('fiscal_year_context')->first();
        if (! $po) throw ValidationException::withMessages(['purchase_order' => 'Purchase order untuk amendment ini tidak ditemukan.']);
        $this->ensureRelatedScope($request, PurchaseOrder::class, $po->id, 'created_by', 'purchaseRequest');
        if ($poAmendment->status !== 'pending_approval') throw ValidationException::withMessages(['status' => 'Amendment tidak menunggu approval.']);
        $changes = collect($poAmendment->changes)->mapWithKeys(fn ($value, $field) => [$field => $value['new']])->all();
        DB::transaction(function () use ($po, $poAmendment, $changes, $request) { $po->update([...$changes, 'updated_by' => $request->user()->id]); $poAmendment->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]); });
        return response()->json(['success' => true, 'message' => 'PO amendment berhasil diapprove.', 'data' => $poAmendment->fresh()]);
    }

    public function evaluateVendor(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        $data = $request->validate(['goods_receipt_id' => ['nullable', 'integer', 'exists:goods_receipts,id'], 'quality_score' => ['required', 'integer', 'between:1,5'], 'delivery_score' => ['required', 'integer', 'between:1,5'], 'price_score' => ['required', 'integer', 'between:1,5'], 'service_score' => ['required', 'integer', 'between:1,5'], 'evaluator_notes' => ['nullable', 'string', 'max:2000']]);
        if (! $purchaseOrder->vendor_id) throw ValidationException::withMessages(['vendor' => 'PO belum memiliki vendor.']);
        if (! empty($data['goods_receipt_id']) && ! $purchaseOrder->goodsReceipts()->whereKey($data['goods_receipt_id'])->exists()) throw ValidationException::withMessages(['goods_receipt_id' => 'GRN harus berasal dari PO yang sama.']);
        $data['vendor_id'] = $purchaseOrder->vendor_id; $data['purchase_order_id'] = $purchaseOrder->id; $data['overall_score'] = round(collect(['quality_score','delivery_score','price_score','service_score'])->avg(fn ($key) => $data[$key]), 1); $data['evaluated_by'] = $request->user()->id;
        $evaluation = VendorEvaluation::create($data);
        return response()->json(['success' => true, 'message' => 'Evaluasi vendor berhasil dicatat.', 'data' => $evaluation->load('vendor:id,code,name')], Response::HTTP_CREATED);
    }
    public function processOptions(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            ['value' => 'pr', 'title' => 'Purchase Request', 'subtitle' => 'Ajukan dan pantau permintaan pembelian.', 'endpoint' => '/v1/procurement/purchase-requests', 'columns' => [['key' => 'pr_number', 'label' => 'PR Number'], ['key' => 'request_date', 'label' => 'Date'], ['key' => 'status', 'label' => 'Status'], ['key' => 'total_amount', 'label' => 'Amount']]],
            ['value' => 'po', 'title' => 'Purchase Orders', 'subtitle' => 'Manage purchase orders created from approved purchase requests.', 'endpoint' => '/v1/procurement/purchase-orders', 'columns' => [['key' => 'po_number', 'label' => 'PO Number'], ['key' => 'po_date', 'label' => 'Date'], ['key' => 'vendor', 'label' => 'Vendor'], ['key' => 'status', 'label' => 'Status']]],
            ['value' => 'grn', 'title' => 'Goods Receipts', 'subtitle' => 'Record goods received against a purchase order.', 'endpoint' => '/v1/procurement/goods-receipts', 'columns' => [['key' => 'grn_number', 'label' => 'GRN Number'], ['key' => 'receipt_date', 'label' => 'Date'], ['key' => 'purchase_order', 'label' => 'Purchase Order'], ['key' => 'status', 'label' => 'Status']]],
            ['value' => 'invoice', 'title' => 'Supplier Invoices', 'subtitle' => 'Manage supplier invoices and 3-way matching.', 'endpoint' => '/v1/procurement/supplier-invoices', 'columns' => [['key' => 'invoice_number', 'label' => 'Invoice Number'], ['key' => 'invoice_date', 'label' => 'Date'], ['key' => 'vendor', 'label' => 'Vendor'], ['key' => 'tax', 'label' => 'Tax'], ['key' => 'match_status', 'label' => 'Match Status'], ['key' => 'status', 'label' => 'Status']]],
        ]]);
    }

    public function workflowReview(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('search', ''));
        $prQuery = PurchaseRequest::query()->whereNotIn('status', ['draft', 'cancelled']);
        $invoiceQuery = SupplierInvoice::query()->whereIn('status', ['draft', 'matched']);
        app(DataScopeService::class)->applyScope($prQuery, $request->user(), 'created_by', 'project_id', null);
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
            $invoiceQuery->where(function ($inner) use ($request, $projectIds) {
                $inner->where('created_by', $request->user()->id);
                if ($projectIds !== []) {
                    $inner->orWhereHas('purchaseOrder.purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('contract', fn ($q) => $q->whereIn('project_id', $projectIds));
                }
            });
        }
        if ($term !== '') { $prQuery->where('pr_number', 'like', "%{$term}%"); $invoiceQuery->where('invoice_number', 'like', "%{$term}%"); }
        $items = $prQuery->latest('id')->get()->map(fn ($row) => ['id' => $row->id, 'ref' => $row->pr_number ?: '-', 'kind' => 'Purchase Request', 'status' => $row->status ?: '-'])->concat($invoiceQuery->latest('id')->get()->map(fn ($row) => ['id' => $row->id, 'ref' => $row->invoice_number ?: '-', 'kind' => 'Supplier Invoice', 'status' => $row->status ?: '-']))->sortByDesc('ref')->values();
        $meta = null; $rows = $items;
        if ($request->has('page') || $request->has('per_page')) { $perPage = min(100, max(1, (int) $request->query('per_page', 10))); $page = max(1, (int) $request->query('page', 1)); $meta = ['current_page' => $page, 'last_page' => max(1, (int) ceil($items->count() / $perPage)), 'per_page' => $perPage, 'total' => $items->count()]; $rows = $items->forPage($page, $perPage)->values(); }
        return response()->json(['success' => true, 'data' => $rows, 'meta' => $meta]);
    }

    public function goodsReceipts(Request $request): JsonResponse
    {
        $query = GoodsReceipt::with($this->grnRelations());
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
            $query->where(function ($inner) use ($request, $projectIds) {
                $inner->where('created_by', $request->user()->id);
                if ($projectIds !== []) {
                    $inner->orWhereHas('purchaseOrder.purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('contract', fn ($q) => $q->whereIn('project_id', $projectIds));
                }
            });
        }
        $query->when($request->filled('search'), function ($q) use ($request) {
            $search = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($scope) use ($search) {
                $scope->where('grn_number', 'like', $search)->orWhere('notes', 'like', $search)->orWhere('remarks', 'like', $search)
                    ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_number', 'like', $search))
                    ->orWhereHas('contract', fn ($c) => $c->where('contract_number', 'like', $search));
            });
        })->when($request->input('status') === 'completed', fn ($q) => $q->whereIn('status', ['received', 'completed', 'approved']))
            ->when($request->input('status') === 'pending', fn ($q) => $q->whereNotIn('status', ['received', 'completed', 'approved']));
        $sort = $request->input('sort', 'newest');
        $rows = $query->orderBy($sort === 'oldest' ? 'receipt_date' : 'id', $sort === 'oldest' ? 'asc' : 'desc')
            ->when($request->has('page') || $request->has('per_page'), fn ($q) => $q->paginate(min(100, max(1, (int) $request->query('per_page', 10)))), fn ($q) => $q->get());
        $items = $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? $rows->items() : $rows;
        return response()->json(['success' => true, 'data' => collect($items)->map(fn (GoodsReceipt $grn) => $this->formatGrn($grn)), 'meta' => $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()] : null]);
    }

    public function showGoodsReceipt(Request $request, GoodsReceipt $goodsReceipt): JsonResponse
    {
        if ($goodsReceipt->purchase_order_id) {
            $this->ensureRelatedScope($request, GoodsReceipt::class, $goodsReceipt->id, 'created_by', 'purchaseOrder.purchaseRequest');
        }
        return response()->json(['success' => true, 'data' => $this->formatGrn($goodsReceipt->load($this->grnRelations()))]);
    }

    public function updateGoodsReceipt(Request $request, GoodsReceipt $goodsReceipt): JsonResponse
    {
        $this->ensureGrnScope($request, $goodsReceipt);
        if ($goodsReceipt->status === 'cancelled') throw ValidationException::withMessages(['status' => 'GRN sudah dibatalkan.']);
        $isPoGrn = (bool) $goodsReceipt->purchase_order_id;
        $data = $request->validate([
            'grn_number' => ['sometimes', 'string', 'max:80', 'unique:goods_receipts,grn_number,'.$goodsReceipt->id],
            'receipt_date' => ['sometimes', 'date'], 'supplier_waybill_number' => ['nullable', 'string', 'max:100'],
            'receiving_location' => ['nullable', 'string', 'max:200'], 'donor_name' => ['nullable', 'string', 'max:200'],
            'acceptable_for_payment' => ['nullable', 'boolean'], 'remarks' => ['nullable', 'string'],
            'receipt_by_name' => ['nullable', 'string', 'max:120'], 'receipt_by_position' => ['nullable', 'string', 'max:120'],
            'requester_name' => ['nullable', 'string', 'max:120'], 'requester_position' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'], 'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => [$isPoGrn ? 'required_with:lines' : 'nullable', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.item_description' => [$isPoGrn ? 'nullable' : 'required_with:lines', 'string', 'max:255'],
            'lines.*.unit' => ['nullable', 'string', 'max:50'],
            'lines.*.received_quantity' => ['required_with:lines', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.quality_check' => ['nullable', 'string', 'max:50'], 'lines.*.comment' => ['nullable', 'string'],
        ]);
        if (isset($data['lines'])) {
            if ($isPoGrn && $goodsReceipt->purchaseOrder) {
                $this->validateOrderLines($goodsReceipt->purchaseOrder, $data['lines'], $goodsReceipt->id);
            }
            $goodsReceipt->lines()->get()->each->delete();
            foreach ($data['lines'] as $line) {
                if (! $isPoGrn) {
                    $qty = round((float) $line['received_quantity'], 2);
                    $price = round((float) ($line['unit_price'] ?? 0), 2);
                    $line['purchase_order_line_id'] = null;
                    $line['total_amount'] = round($qty * $price, 2);
                }
                $goodsReceipt->lines()->create($line);
            }
            unset($data['lines']);
        }
        $goodsReceipt->update($data);
        return response()->json(['success' => true, 'message' => 'GRN berhasil diperbarui.', 'data' => $this->formatGrn($goodsReceipt->fresh($this->grnRelations()))]);
    }

    public function cancelGoodsReceipt(Request $request, GoodsReceipt $goodsReceipt): JsonResponse
    {
        $this->ensureGrnScope($request, $goodsReceipt);
        if ($goodsReceipt->status === 'cancelled') throw ValidationException::withMessages(['status' => 'GRN sudah dibatalkan.']);
        if (SupplierInvoice::withoutGlobalScopes()->whereNull('deleted_at')->where('goods_receipt_id', $goodsReceipt->id)->whereNotIn('status', ['cancelled'])->exists()) throw ValidationException::withMessages(['status' => 'GRN yang sudah direferensikan invoice tidak dapat dibatalkan.']);
        $goodsReceipt->update(['status' => 'cancelled']);
        return response()->json(['success' => true, 'message' => 'GRN berhasil dibatalkan.', 'data' => $this->formatGrn($goodsReceipt->fresh($this->grnRelations()))]);
    }

    public function supplierInvoices(Request $request): JsonResponse
    {
        $query = SupplierInvoice::with([
            'purchaseOrder:id,purchase_request_id,po_number,payment_method',
            'purchaseOrder.purchaseRequest:id,pr_number,project_id,donor_name',
            'purchaseOrder.purchaseRequest.project:id,code,name,grant_agreement_id',
            'purchaseOrder.purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseOrder.purchaseRequest.project.grantAgreement.donor:id,code,name',
            'contract:id,contract_number,title,project_id,donor_id,donor_name,project_name,vendor_id,vendor_name,payment_method',
            'contract.project:id,code,name',
            'contract.donor:id,code,name',
            'goodsReceipt:id,grn_number',
            'supplierContractNotification:id,scn_number,status',
            'purchaseRequest:id,pr_number,project_id,donor_name',
            'purchaseRequest.project:id,code,name,grant_agreement_id',
            'purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseRequest.project.grantAgreement.donor:id,code,name',
            'purchaseRequest.lines:id,purchase_request_id,budget_line_id,source_of_fund,currency',
            'purchaseRequest.lines.budgetLine:id,line_code,grant_agreement_id,currency_id',
            'purchaseRequest.lines.budgetLine.currency:id,code,name',
            'purchaseRequest.lines.budgetLine.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseRequest.lines.budgetLine.grantAgreement.donor:id,code,name',
            'journal:id,journal_number',
            'journal.lines:id,journal_id,project_id,donor_id,line_description',
            'journal.lines.donor:id,code,name',
            'journal.lines.project' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select('id', 'code', 'name', 'grant_agreement_id'),
            'journal.lines.project.grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select('id', 'grant_no', 'agreement_name', 'donor_id'),
            'journal.lines.project.grantAgreement.donor:id,code,name',
            'lines:id,supplier_invoice_id,item_description,quantity,unit_price,total_amount',
            'vendor:id,code,name',
        ]);
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
            $assignedInvoiceIds = $this->assignedApInvoiceIds($request->user());
            $query->where(function ($inner) use ($request, $projectIds, $assignedInvoiceIds) {
                $inner->where('created_by', $request->user()->id);
                if ($projectIds !== []) {
                    $inner->orWhereHas('purchaseOrder.purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('contract', fn ($q) => $q->whereIn('project_id', $projectIds));
                }
                if ($assignedInvoiceIds !== []) {
                    $inner->orWhereIn('id', $assignedInvoiceIds);
                }
            });
        }
        $query->when($request->filled('search'), function ($q) use ($request) {
            $search = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($scope) use ($search) {
                $scope->where('invoice_number', 'like', $search)->orWhere('notes', 'like', $search)
                    ->orWhereHas('lines', fn ($line) => $line->where('item_description', 'like', $search))
                    ->orWhereHas('vendor', fn ($vendor) => $vendor->where('name', 'like', $search))
                    ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_number', 'like', $search))
                    ->orWhereHas('contract', fn ($c) => $c->where('contract_number', 'like', $search));
            });
        })->when($request->input('status') === 'completed', fn ($q) => $q->whereIn('status', ['paid', 'completed', 'approved', 'matched']))
            ->when($request->input('status') === 'pending', fn ($q) => $q->whereNotIn('status', ['paid', 'completed', 'approved', 'matched']));
        $sort = $request->input('sort', 'newest');
        $rows = $query->orderBy($sort === 'oldest' ? 'invoice_date' : 'id', $sort === 'oldest' ? 'asc' : 'desc')
            ->when($request->has('page') || $request->has('per_page'), fn ($q) => $q->paginate(min(100, max(1, (int) $request->query('per_page', 10)))), fn ($q) => $q->get());
        $items = $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? $rows->items() : $rows;
        return response()->json(['success' => true, 'data' => collect($items)->map(function ($invoice) {
            $purchaseRequest = $invoice->purchaseRequest ?: $invoice->purchaseOrder?->purchaseRequest;
            $line = $purchaseRequest?->lines?->first();
            $isDirectReceipt = $this->isDirectReceiptInvoice($invoice);

            return [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'description' => $this->resolveInvoiceDescription($invoice),
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'purchase_request_id' => $invoice->purchase_request_id,
                'purchase_order_id' => $invoice->purchase_order_id,
                'contract_id' => $invoice->contract_id,
                'goods_receipt_id' => $invoice->goods_receipt_id,
                'supplier_contract_notification_id' => $invoice->supplier_contract_notification_id,
                'purchase_order' => $invoice->purchaseOrder?->po_number,
                'contract_number' => $invoice->contract?->contract_number,
                'grn_number' => $invoice->goodsReceipt?->grn_number,
                'scn_number' => $invoice->supplierContractNotification?->scn_number,
                'vendor' => $invoice->vendor?->name ?: $invoice->contract?->vendor_name,
                'vendor_name' => $invoice->vendor?->name ?: $invoice->contract?->vendor_name,
                'fund_grant' => $this->resolveInvoiceFundGrant($invoice),
                'currency_code' => strtoupper((string) ($invoice->currency_code ?: $line?->currency ?: $line?->budgetLine?->currency?->code ?: 'IDR')),
                'payment_method' => $invoice->payment_method ?: $invoice->purchaseOrder?->payment_method ?: $invoice->contract?->payment_method,
                'source_type' => $invoice->source_type,
                'is_direct_receipt' => $isDirectReceipt,
                'notes' => $invoice->notes,
                'match_status' => $invoice->match_status,
                'status' => $invoice->status,
                'total_amount' => $invoice->total_amount,
                'lines' => $invoice->lines,
                'approval_progress' => $isDirectReceipt ? null : app(ApprovalWorkflowService::class)->progressFor('ap', $invoice, request()->user()),
            ];
        }), 'meta' => $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()] : null]);
    }

    public function showSupplierInvoice(Request $request, SupplierInvoice $supplierInvoice): JsonResponse
    {
        $this->ensureInvoiceScope($request, $supplierInvoice);
        return response()->json(['success' => true, 'data' => $this->formatInvoice($supplierInvoice->load(['purchaseOrder:id,po_number', 'contract:id,contract_number,title', 'goodsReceipt:id,grn_number', 'supplierContractNotification:id,scn_number,status', 'vendor:id,code,name', 'tax:id,code,name,tax_type,rate_percent', 'lines']))]);
    }

    public function updateSupplierInvoice(Request $request, SupplierInvoice $supplierInvoice): JsonResponse
    {
        $this->ensureInvoiceScope($request, $supplierInvoice);
        if (! in_array($supplierInvoice->status, ['draft', 'matched'], true)) throw ValidationException::withMessages(['status' => 'Invoice hanya dapat diubah saat draft atau matched.']);
        $isPoInvoice = (bool) $supplierInvoice->purchase_order_id;
        $data = $request->validate([
            'invoice_date' => ['sometimes', 'date'], 'due_date' => ['nullable', 'date'], 'tax_id' => ['nullable', 'integer', 'exists:taxes,id'], 'notes' => ['nullable', 'string'],
            'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => [$isPoInvoice ? 'required_with:lines' : 'nullable', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.item_description' => ['required_with:lines', 'string', 'max:255'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required_with:lines', 'numeric', 'min:0.01'],
        ]);
        if (isset($data['lines'])) {
            if ($isPoInvoice && $supplierInvoice->purchaseOrder) {
                $this->validateOrderLines($supplierInvoice->purchaseOrder, $data['lines']);
            }
            $supplierInvoice->lines()->get()->each->delete();
            $total = 0;
            foreach ($data['lines'] as $line) {
                $line['total_amount'] = round((float) $line['quantity'] * (float) $line['unit_price'], 2);
                if (! $isPoInvoice) {
                    $line['purchase_order_line_id'] = null;
                }
                $total += $line['total_amount'];
                $supplierInvoice->lines()->create($line);
            }
            $data['total_amount'] = $total;
            $supplierInvoice->update(['match_status' => 'unchecked', 'status' => 'draft']);
            unset($data['lines']);
        }
        $supplierInvoice->update($data);
        return response()->json(['success' => true, 'message' => 'Supplier invoice berhasil diperbarui.', 'data' => $this->formatInvoice($supplierInvoice->fresh(['purchaseOrder:id,po_number', 'contract:id,contract_number,title', 'goodsReceipt:id,grn_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function cancelSupplierInvoice(Request $request, SupplierInvoice $supplierInvoice): JsonResponse
    {
        $this->ensureInvoiceScope($request, $supplierInvoice);
        if (in_array($supplierInvoice->status, ['posted', 'paid', 'cancelled'], true)) throw ValidationException::withMessages(['status' => 'Invoice tidak dapat dibatalkan dari status saat ini.']);
        $supplierInvoice->update(['status' => 'cancelled']);
        return response()->json(['success' => true, 'message' => 'Supplier invoice berhasil dibatalkan.', 'data' => $this->formatInvoice($supplierInvoice->fresh(['purchaseOrder:id,po_number', 'contract:id,contract_number,title', 'goodsReceipt:id,grn_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        // Listing is an operational procurement view. Do not let the model's
        // implicit fiscal-year context hide existing POs when the client did
        // not explicitly choose a year (this was returning an empty list for
        // users whose active-year context differed from the PO's stored year).
        $query = PurchaseOrder::withoutGlobalScope('fiscal_year_context')->with([
            'purchaseRequest:id,pr_number,project_id,donor_name,requester_program,justification',
            'purchaseRequest.project:id,code,name,program_id,grant_agreement_id,relation_no',
            'purchaseRequest.project.program:id,code,name',
            'purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id,relation_no',
            'purchaseRequest.project.grantAgreement.donor:id,code,name',
            'vendor:id,code,name',
            'lines',
            'goodsReceipts.lines',
        ]);
        // Apply a year filter only when the caller explicitly asks for one.
        $query->when($request->filled('fiscal_year_id'), function ($q) use ($request) {
            $q->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        });
        // PO visibility is controlled by the route permission (procurement.po.view).
        // Do not apply the project-owner scope here: approvers and procurement users
        // must be able to see all POs, while action permissions still protect approve/cancel.
        $query->when($request->filled('search'), function ($q) use ($request) {
            $search = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($scope) use ($search) {
                $scope->where('po_number', 'like', $search)->orWhere('terms', 'like', $search)->orWhere('supplier_company_name', 'like', $search)
                    ->orWhereHas('purchaseRequest', fn ($pr) => $pr->where('pr_number', 'like', $search)->orWhere('justification', 'like', $search))
                    ->orWhereHas('vendor', fn ($vendor) => $vendor->where('name', 'like', $search));
            });
        })->when($request->input('status') === 'completed', fn ($q) => $q->whereIn('status', ['completed', 'received', 'approved']))
            ->when($request->input('status') === 'pending', fn ($q) => $q->whereNotIn('status', ['completed', 'received', 'approved']))
            ->when($request->filled('purchase_request_id'), fn ($q) => $q->where('purchase_request_id', $request->integer('purchase_request_id')));
        $sort = $request->input('sort', 'newest');
        $rows = $query->orderBy($sort === 'oldest' ? 'po_date' : 'id', $sort === 'oldest' ? 'asc' : 'desc')
            ->when($request->has('page') || $request->has('per_page'), fn ($q) => $q->paginate(min(100, max(1, (int) $request->query('per_page', 10)))), fn ($q) => $q->get());
        $items = $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? $rows->items() : $rows;
        return response()->json([
            'success' => true,
            'data' => collect($items)->map(fn ($po) => $this->formatPo($po)),
            'meta' => $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()] : null,
        ]);
    }

    public function showPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        return response()->json(['success' => true, 'data' => $this->formatPo($purchaseOrder->load(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function updatePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        if ($purchaseOrder->status !== 'draft') throw ValidationException::withMessages(['status' => 'PO hanya dapat diubah saat draft.']);
        $data = $request->validate([
            'po_date' => ['sometimes', 'date'],
            'required_delivery_date' => ['nullable', 'date'],
            'delivery_method' => ['nullable', 'string', 'max:30'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['sometimes', 'nullable', 'in:ebt'],
            'delivery_address' => ['nullable', 'string'],
            'delivery_contact_name' => ['nullable', 'string', 'max:120'],
            'delivery_contact_email' => ['nullable', 'email', 'max:160'],
            'supplier_company_name' => ['nullable', 'string', 'max:180'],
            'supplier_contact_name' => ['nullable', 'string', 'max:120'],
            'supplier_email' => ['nullable', 'email', 'max:160'],
            'supplier_phone' => ['nullable', 'string', 'max:50'],
            'supplier_fax' => ['nullable', 'string', 'max:50'],
            'supplier_mobile' => ['nullable', 'string', 'max:50'],
            'supplier_address' => ['nullable', 'string'],
            'procurement_contact_name' => ['nullable', 'string', 'max:120'],
            'procurement_contact_email' => ['nullable', 'email', 'max:160'],
            'procurement_address' => ['nullable', 'string'],
            'other_tax' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'checked_by' => ['nullable', 'string', 'max:120'],
            'checked_by_title' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_title' => ['nullable', 'string', 'max:120'],
            'supplier_acceptance_name' => ['nullable', 'string', 'max:120'],
            'supplier_acceptance_title' => ['nullable', 'string', 'max:120'],
            'contract_number' => ['nullable', 'string', 'max:80'],
            'contract_date' => ['nullable', 'date'],
            'terms' => ['nullable', 'string'],
        ]);
        $purchaseOrder->update($data);
        return response()->json(['success' => true, 'message' => 'PO berhasil diperbarui.', 'data' => $this->formatPo($purchaseOrder->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function cancelPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        if (! in_array($purchaseOrder->status, ['draft', 'submitted', 'approved'], true)) throw ValidationException::withMessages(['status' => 'PO tidak dapat dibatalkan dari status saat ini.']);
        $hasActiveGrn = $purchaseOrder->goodsReceipts()->where('status', '!=', 'cancelled')->exists();
        $hasActiveScn = $purchaseOrder->scns()->where('status', '!=', 'cancelled')->exists();
        $hasActiveInvoice = $purchaseOrder->supplierInvoices()->where('status', '!=', 'cancelled')->exists();
        if ($hasActiveGrn || $hasActiveScn || $hasActiveInvoice) {
            throw ValidationException::withMessages(['status' => 'PO yang sudah memiliki GRN, SCN, atau invoice aktif tidak dapat dibatalkan.']);
        }
        $purchaseOrder->update(['status' => 'cancelled']);
        return response()->json(['success' => true, 'message' => 'PO berhasil dibatalkan.', 'data' => $this->formatPo($purchaseOrder->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function createPoFromPr(PurchaseRequest $purchaseRequest, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'PO hanya dapat dibuat dari PR approved.']);
        }

        $amount = (float) $purchaseRequest->total_amount;
        $route = $purchaseRequest->procurement_route;
        if ($amount <= 2000000) {
            throw ValidationException::withMessages([
                'procurement_route' => 'Nominal 0 – Rp 2.000.000 wajib menggunakan Direct Receipt / Invoice (Cash / EBT), bukan PO.',
            ]);
        }
        $waiverApproved = ProcurementWaiver::query()
            ->where('purchase_request_id', $purchaseRequest->id)
            ->whereIn('status', ['approved', 'completed'])
            ->exists();
        if ($route === 'waiver' && ! $waiverApproved) {
            throw ValidationException::withMessages(['procurement_route' => 'Waiver harus disetujui sebelum PO dibuat.']);
        }
        if ($route === 'rfq') {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini belum menyelesaikan jalur procurement yang dipilih.']);
        }
        if ($route !== 'waiver' && $amount > 2000000) {
            throw ValidationException::withMessages(['status' => 'PR di atas Rp2.000.000 wajib melalui RFQ dan quotation sebelum PO/Contract.']);
        }
        if ($route && ! in_array($route, ['direct_po', 'waiver'], true)) {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini belum menyelesaikan jalur procurement yang dipilih.']);
        }
        if (! $route) {
            $purchaseRequest->update(['procurement_route' => 'direct_po']);
        }

        if ($purchaseRequest->contracts()->whereNotIn('status', ['terminated', 'cancelled'])->exists()) {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini sudah memiliki Contract aktif.']);
        }
        $existingPo = $purchaseRequest->purchaseOrders()
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->with(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines'])
            ->first();
        if ($existingPo) {
            return response()->json(['success' => true, 'message' => 'PO untuk PR ini sudah tersedia.', 'data' => $this->formatPo($existingPo)]);
        }

        $data = $request->validate([
            'po_number' => ['nullable', 'string', 'max:80', 'unique:purchase_orders,po_number'],
            'po_date' => ['required', 'date'],
            'required_delivery_date' => ['nullable', 'date', 'after_or_equal:po_date'],
            'delivery_method' => ['nullable', 'string', 'max:30'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['required', 'in:ebt'],
            'delivery_address' => ['nullable', 'string'],
            'delivery_contact_name' => ['nullable', 'string', 'max:120'],
            'delivery_contact_email' => ['nullable', 'email', 'max:160'],
            'supplier_company_name' => ['nullable', 'string', 'max:180'],
            'supplier_contact_name' => ['nullable', 'string', 'max:120'],
            'supplier_email' => ['nullable', 'email', 'max:160'],
            'supplier_phone' => ['nullable', 'string', 'max:50'],
            'supplier_fax' => ['nullable', 'string', 'max:50'],
            'supplier_mobile' => ['nullable', 'string', 'max:50'],
            'supplier_address' => ['nullable', 'string'],
            'procurement_contact_name' => ['nullable', 'string', 'max:120'],
            'procurement_contact_email' => ['nullable', 'email', 'max:160'],
            'procurement_address' => ['nullable', 'string'],
            'other_tax' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'checked_by' => ['nullable', 'string', 'max:120'],
            'checked_by_title' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_title' => ['nullable', 'string', 'max:120'],
            'supplier_acceptance_name' => ['nullable', 'string', 'max:120'],
            'supplier_acceptance_title' => ['nullable', 'string', 'max:120'],
            'terms' => ['nullable', 'string'],
        ]);

        $purchaseRequest->loadMissing([
            'vendor:id,code,name,contact_person,contact_person_title,email,phone,address',
            'lines.budgetLine:id,line_code,description,currency_id',
            'lines.budgetLine.currency:id,code,name',
        ]);

        $po = DB::transaction(function () use ($purchaseRequest, $data) {
            $vendor = $purchaseRequest->vendor;
            $po = PurchaseOrder::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'purchase_request_id' => $purchaseRequest->id,
                'vendor_id' => $purchaseRequest->vendor_id,
                'po_number' => $data['po_number'] ?? ('PO-'.now()->format('YmdHis').'-'.random_int(100, 999)),
                'po_date' => $data['po_date'],
                ...collect($data)->except(['po_number', 'po_date'])->all(),
                'required_delivery_date' => $data['required_delivery_date'] ?? $purchaseRequest->required_date,
                'delivery_method' => $data['delivery_method'] ?? $purchaseRequest->delivery_method,
                'delivery_address' => $data['delivery_address'] ?? $purchaseRequest->destination,
                'supplier_company_name' => $data['supplier_company_name'] ?? $vendor?->name,
                'supplier_contact_name' => $data['supplier_contact_name'] ?? $vendor?->contact_person,
                'supplier_email' => $data['supplier_email'] ?? $vendor?->email,
                'supplier_phone' => $data['supplier_phone'] ?? $vendor?->phone,
                'supplier_address' => $data['supplier_address'] ?? $vendor?->address,
                'terms' => $data['terms'] ?? null,
                'status' => 'draft',
                'approved_by' => null,
                'approved_at' => null,
                'created_by' => request()->user()->id,
            ]);

            foreach ($purchaseRequest->lines as $line) {
                $po->lines()->create([
                    'purchase_request_line_id' => $line->id,
                    'budget_line_id' => $line->budget_line_id,
                    'budget_code' => $line->budget_code ?: $line->budgetLine?->line_code,
                    'budget_line' => $line->budgetLine?->description,
                    'pr_line_item_no' => $line->line_order,
                    'item_description' => $line->item_description,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                    'currency' => $line->currency ?: ($line->budgetLine?->currency?->code ?: 'IDR'),
                    'unit_price' => $line->unit_price,
                    'total_amount' => $line->total_amount,
                    'line_order' => $line->line_order,
                ]);
            }

            return $po->load(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']);
        });

        $workflow->start('po', $po, (float) $po->getAttribute('total_amount'), $po->getAttribute('created_by'));
        $po->update(['status' => 'submitted']);

        return response()->json(['success' => true, 'message' => 'PO berhasil dibuat dan diajukan ke Approval Matrix.', 'data' => $this->formatPo($po->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))], Response::HTTP_CREATED);
    }

    public function submitPo(Request $request, PurchaseOrder $purchaseOrder, ApprovalWorkflowService $workflow): JsonResponse
    {
        $runExists = ApprovalWorkflowRun::query()
            ->where('module', 'po')
            ->where('approvable_type', $purchaseOrder::class)
            ->where('approvable_id', $purchaseOrder->id)
            ->exists();
        if ($purchaseOrder->status !== 'draft' && ! ($purchaseOrder->status === 'submitted' && ! $runExists)) {
            throw ValidationException::withMessages(['status' => 'PO sudah diajukan ke Approval Matrix atau tidak dapat diajukan dari status saat ini.']);
        }
        // The requester is the PO creator, not the approver submitting the
        // action. Using the current approver here can remove their own matrix
        // stage through the anti-self-approval rule and leave no workflow.
        $run = $workflow->start('po', $purchaseOrder, (float) $purchaseOrder->getAttribute('total_amount'), $purchaseOrder->getAttribute('created_by'));
        return response()->json(['success' => true, 'workflow_managed' => (bool) $run, 'message' => $run ? 'PO diajukan ke Approval Matrix.' : 'Tidak ada Approval Matrix PO aktif; PO siap diapprove.', 'data' => $this->formatPo($purchaseOrder->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function approvePo(Request $request, PurchaseOrder $purchaseOrder, ApprovalWorkflowService $workflow): JsonResponse
    {
        if (! in_array($purchaseOrder->status, ['draft', 'submitted'], true)) {
            throw ValidationException::withMessages(['status' => 'PO hanya dapat diapprove saat menunggu approval.']);
        }

        // Older POs may have been created before the approval workflow was
        // started. Super Admin could still approve them because it bypasses
        // requiresApproval(), while normal approvers received a misleading
        // "must be submitted" error. Initialise the missing run here so the
        // actual approver can approve the existing PO without recreating it.
        $runExists = ApprovalWorkflowRun::query()
            ->where('module', 'po')
            ->where('approvable_type', $purchaseOrder::class)
            ->where('approvable_id', $purchaseOrder->id)
            ->exists();
        if (! $runExists) {
            $workflow->start('po', $purchaseOrder, (float) $purchaseOrder->getAttribute('total_amount'), $purchaseOrder->getAttribute('created_by'));
        }

        $approval = $workflow->approve('po', $purchaseOrder, $request->user(), $request->input('notes'));
        if (! $approval['managed'] && $workflow->requiresApproval('po', $purchaseOrder, (float) $purchaseOrder->getAttribute('total_amount'))) throw ValidationException::withMessages(['approval' => 'PO harus disubmit ke Approval Matrix sebelum approval.']);
        if ($approval['managed'] && ! $approval['completed']) return response()->json(['success' => true, 'message' => "Approval PO tahap selesai. Menunggu approver level {$approval['next_level']}.", 'data' => $this->formatPo($purchaseOrder->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);

        $purchaseOrder->update([
            'status' => 'approved',
            'approved_by' => request()->user()->id,
            'approved_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'PO berhasil diapprove.', 'data' => $this->formatPo($purchaseOrder->fresh(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))]);
    }

    public function createGrn(PurchaseOrder $purchaseOrder, Request $request): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        if ($purchaseOrder->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'GRN hanya dapat dibuat dari PO approved.']);
        }
        $purchaseOrder->loadMissing('purchaseRequest.lines');
        if ($purchaseOrder->purchaseRequest?->lines->contains(fn ($line) => in_array(strtolower((string) ($line->item_type ?: $line->procurementItem?->item_type ?: 'goods')), ['service', 'hotel'], true))) {
            throw ValidationException::withMessages(['purchase_order_id' => 'PO untuk service/hotel harus dilanjutkan dengan SCN, bukan GRN.']);
        }

        $data = $request->validate([
            'grn_number' => ['nullable', 'string', 'max:80', 'unique:goods_receipts,grn_number'],
            'receipt_date' => ['required', 'date'],
            'supplier_waybill_number' => ['nullable', 'string', 'max:100'],
            'receiving_location' => ['nullable', 'string', 'max:200'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'acceptable_for_payment' => ['nullable', 'boolean'],
            'remarks' => ['nullable', 'string'],
            'receipt_by_name' => ['nullable', 'string', 'max:120'],
            'receipt_by_position' => ['nullable', 'string', 'max:120'],
            'requester_name' => ['nullable', 'string', 'max:120'],
            'requester_position' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:20480'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.received_quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.quality_check' => ['nullable', 'string', 'max:50'],
            'lines.*.comment' => ['nullable', 'string'],
        ]);
        $this->validateOrderLines($purchaseOrder, $data['lines']);
        $attachment = $request->file('attachment');

        $grn = DB::transaction(function () use ($purchaseOrder, $data, $attachment) {
            $grn = GoodsReceipt::create([
                'purchase_order_id' => $purchaseOrder->id,
                'grn_number' => $data['grn_number'] ?? ('GRN-'.now()->format('YmdHis').'-'.random_int(100, 999)),
                'receipt_date' => $data['receipt_date'],
                'supplier_waybill_number' => $data['supplier_waybill_number'] ?? null,
                'receiving_location' => $data['receiving_location'] ?? null,
                // Donor is the funding source from the PR, not the supplier sending the goods.
                'donor_name' => $purchaseOrder->purchaseRequest?->donor_name,
                'acceptable_for_payment' => $data['acceptable_for_payment'] ?? true,
                'remarks' => $data['remarks'] ?? null,
                'receipt_by_name' => $data['receipt_by_name'] ?? null,
                'receipt_by_position' => $data['receipt_by_position'] ?? null,
                'requester_name' => $data['requester_name'] ?? null,
                'requester_position' => $data['requester_position'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'received',
                'received_by' => request()->user()->id,
                'received_at' => now(),
                'created_by' => request()->user()->id,
            ]);

            if ($attachment) {
                $extension = strtolower($attachment->getClientOriginalExtension());
                $filename = Str::uuid().'_'.Str::slug(pathinfo($attachment->getClientOriginalName(), PATHINFO_FILENAME)).'.'.$extension;
                $path = $attachment->storeAs("goods-receipt-attachments/{$grn->id}", $filename, 'local');
                $existingAttachments = collect((array) $grn->attachments)
                    ->map(fn ($item) => is_array($item) ? ($item['path'] ?? null) : $item)
                    ->filter(fn ($item) => is_string($item) && $item !== '')
                    ->all();
                $attachments = array_values(array_unique([...$existingAttachments, $path]));
                $grn->update(['attachments' => $attachments]);
            }

            foreach ($data['lines'] as $line) {
                $grn->lines()->create($line);
            }

            return $grn->load($this->grnRelations());
        });

        return response()->json(['success' => true, 'message' => 'GRN berhasil dibuat.', 'data' => $this->formatGrn($grn)], Response::HTTP_CREATED);
    }

    public function createGrnForContract(Contract $contract, Request $request): JsonResponse
    {
        if (! in_array($contract->status, ['active', 'ongoing'], true)) {
            throw ValidationException::withMessages(['status' => 'GRN hanya dapat dibuat dari Contract berstatus active atau ongoing.']);
        }
        $contract->loadMissing('purchaseRequest.lines');
        if ($contract->purchaseRequest?->lines->contains(fn ($line) => in_array(strtolower((string) ($line->item_type ?: $line->procurementItem?->item_type ?: 'goods')), ['service', 'hotel'], true))) {
            throw ValidationException::withMessages(['contract_id' => 'Contract untuk service/hotel harus dilanjutkan dengan SCN, bukan GRN.']);
        }

        $data = $request->validate([
            'grn_number' => ['nullable', 'string', 'max:80', 'unique:goods_receipts,grn_number'],
            'receipt_date' => ['required', 'date'],
            'supplier_waybill_number' => ['nullable', 'string', 'max:100'],
            'receiving_location' => ['nullable', 'string', 'max:200'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'acceptable_for_payment' => ['nullable', 'boolean'],
            'remarks' => ['nullable', 'string'],
            'receipt_by_name' => ['nullable', 'string', 'max:120'],
            'receipt_by_position' => ['nullable', 'string', 'max:120'],
            'requester_name' => ['nullable', 'string', 'max:120'],
            'requester_position' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:20480'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_request_line_id' => ['nullable', 'integer', 'exists:purchase_request_lines,id'],
            'lines.*.item_description' => ['required', 'string', 'max:255'],
            'lines.*.unit' => ['nullable', 'string', 'max:50'],
            'lines.*.received_quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.quality_check' => ['nullable', 'string', 'max:50'],
            'lines.*.comment' => ['nullable', 'string'],
        ]);
        $attachment = $request->file('attachment');

        $grn = DB::transaction(function () use ($contract, $data, $attachment) {
            $grn = GoodsReceipt::create([
                'fiscal_year_id' => $contract->fiscal_year_id,
                'purchase_order_id' => null,
                'contract_id' => $contract->id,
                'grn_number' => $data['grn_number'] ?? ('GRN-'.now()->format('YmdHis').'-'.random_int(100, 999)),
                'receipt_date' => $data['receipt_date'],
                'supplier_waybill_number' => $data['supplier_waybill_number'] ?? null,
                'receiving_location' => $data['receiving_location'] ?? null,
                'donor_name' => $data['donor_name'] ?? $contract->donor_name,
                'acceptable_for_payment' => $data['acceptable_for_payment'] ?? true,
                'remarks' => $data['remarks'] ?? null,
                'receipt_by_name' => $data['receipt_by_name'] ?? null,
                'receipt_by_position' => $data['receipt_by_position'] ?? null,
                'requester_name' => $data['requester_name'] ?? null,
                'requester_position' => $data['requester_position'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'received',
                'received_by' => request()->user()->id,
                'received_at' => now(),
                'created_by' => request()->user()->id,
            ]);

            if ($attachment) {
                $extension = strtolower($attachment->getClientOriginalExtension());
                $filename = Str::uuid().'_'.Str::slug(pathinfo($attachment->getClientOriginalName(), PATHINFO_FILENAME)).'.'.$extension;
                $path = $attachment->storeAs("goods-receipt-attachments/{$grn->id}", $filename, 'local');
                $grn->update(['attachments' => [$path]]);
            }

            foreach ($data['lines'] as $line) {
                $qty = round((float) $line['received_quantity'], 2);
                $price = round((float) $line['unit_price'], 2);
                $grn->lines()->create([
                    'purchase_order_line_id' => null,
                    'purchase_request_line_id' => $line['purchase_request_line_id'] ?? null,
                    'item_description' => $line['item_description'],
                    'unit' => $line['unit'] ?? null,
                    'received_quantity' => $qty,
                    'unit_price' => $price,
                    'total_amount' => round($qty * $price, 2),
                    'quality_check' => $line['quality_check'] ?? null,
                    'comment' => $line['comment'] ?? null,
                ]);
            }

            return $grn->load($this->grnRelations());
        });

        return response()->json(['success' => true, 'message' => 'GRN untuk Contract berhasil dibuat.', 'data' => $this->formatGrn($grn)], Response::HTTP_CREATED);
    }

    public function createInvoice(PurchaseOrder $purchaseOrder, Request $request): JsonResponse
    {
        $this->ensureRelatedScope($request, PurchaseOrder::class, $purchaseOrder->id, 'created_by', 'purchaseRequest');
        if ($purchaseOrder->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'Supplier invoice hanya dapat dibuat dari PO approved.']);
        }

        $data = $request->validate([
            'goods_receipt_id' => ['nullable', 'integer', 'exists:goods_receipts,id'],
            'supplier_contract_notification_id' => ['nullable', 'integer', 'exists:supplier_contract_notifications,id'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'tax_id' => ['nullable', 'integer', 'exists:taxes,id'],
            'notes' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.item_description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0.01'],
        ]);
        $this->validateOrderLines($purchaseOrder, $data['lines']);
        if (! empty($data['goods_receipt_id']) && ! $purchaseOrder->goodsReceipts()->whereKey($data['goods_receipt_id'])->exists()) {
            throw ValidationException::withMessages(['goods_receipt_id' => 'Goods receipt harus berasal dari PO yang sama.']);
        }
        if (! empty($data['supplier_contract_notification_id']) && ! $purchaseOrder->scns()->whereKey($data['supplier_contract_notification_id'])->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages(['supplier_contract_notification_id' => 'SCN harus berasal dari PO yang sama.']);
        }

        $invoice = DB::transaction(function () use ($purchaseOrder, $data) {
            $lines = $data['lines'];
            unset($data['lines']);
            $invoiceNumber = trim((string) ($data['invoice_number'] ?? ''));
            if ($invoiceNumber === '') {
                $base = substr('INV-'.$purchaseOrder->po_number, 0, 72);
                $invoiceNumber = $base;
                $suffix = 1;
                while (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->exists()) {
                    $suffix++;
                    $invoiceNumber = substr($base, 0, 72).'-'.$suffix;
                }
            } elseif (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->exists()) {
                throw ValidationException::withMessages(['invoice_number' => 'Nomor invoice sudah digunakan.']);
            }
            $data['invoice_number'] = $invoiceNumber;

            $invoice = SupplierInvoice::create([
                ...$data,
                'fiscal_year_id' => $purchaseOrder->fiscal_year_id,
                'purchase_request_id' => $purchaseOrder->purchase_request_id,
                'purchase_order_id' => $purchaseOrder->id,
                'contract_id' => null,
                'vendor_id' => $purchaseOrder->vendor_id,
                'payment_method' => $purchaseOrder->payment_method ?: 'ebt',
                'status' => 'draft',
                'created_by' => request()->user()->id,
                'match_status' => 'unchecked',
                'total_amount' => 0,
            ]);

            $purchaseOrder->loadMissing('lines');
            $total = 0;
            foreach ($lines as $line) {
                $poLine = $purchaseOrder->lines->firstWhere('id', $line['purchase_order_line_id']);
                $qty = (float) $line['quantity'];
                $unitPrice = (float) $line['unit_price'];
                if ($poLine && abs($qty - (float) $poLine->quantity) < 0.0001 && abs($unitPrice - (float) $poLine->unit_price) < 0.01) {
                    $line['total_amount'] = round((float) $poLine->total_amount, 2);
                } else {
                    $line['total_amount'] = round($qty * $unitPrice, 2);
                }
                $total += $line['total_amount'];
                $invoice->lines()->create($line);
            }
            $invoice->update([
                'total_amount' => round($total, 2),
                'original_amount' => round($total, 2),
                'converted_amount' => round($total, 2),
            ]);

            return $invoice->load(['purchaseOrder:id,po_number', 'contract:id,contract_number,title', 'goodsReceipt:id,grn_number', 'supplierContractNotification:id,scn_number,status', 'vendor:id,code,name,npwp', 'tax:id,code,name,tax_type,rate_percent', 'lines']);
        });

        return response()->json(['success' => true, 'message' => 'Supplier invoice berhasil dibuat.', 'data' => $this->formatInvoice($invoice)], Response::HTTP_CREATED);
    }

    public function createInvoiceForContract(Contract $contract, Request $request): JsonResponse
    {
        if (! in_array($contract->status, ['active', 'ongoing', 'completed'], true)) {
            throw ValidationException::withMessages(['status' => 'Supplier invoice hanya dapat dibuat dari Contract active, ongoing, atau completed.']);
        }

        $data = $request->validate([
            'goods_receipt_id' => ['nullable', 'integer', 'exists:goods_receipts,id'],
            'supplier_contract_notification_id' => ['nullable', 'integer', 'exists:supplier_contract_notifications,id'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'tax_id' => ['nullable', 'integer', 'exists:taxes,id'],
            'notes' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0.01'],
        ]);

        if (! empty($data['goods_receipt_id']) && ! $contract->goodsReceipts()->whereKey($data['goods_receipt_id'])->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages(['goods_receipt_id' => 'Goods receipt harus berasal dari Contract yang sama.']);
        }
        if (! empty($data['supplier_contract_notification_id']) && ! $contract->scns()->whereKey($data['supplier_contract_notification_id'])->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages(['supplier_contract_notification_id' => 'SCN harus berasal dari Contract yang sama.']);
        }

        // Cegah invoice ganda untuk Contract yang sama: jika sudah ada AP draft dari
        // contract_completed, tautkan & perbarui draft tersebut alih-alih membuat invoice kedua.
        $existingInvoice = SupplierInvoice::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($contract) {
                $query->where('contract_id', $contract->id)
                    ->orWhere(function ($legacy) use ($contract) {
                        $legacy->where('reference_number', $contract->contract_number)
                            ->where('source_type', 'contract_completed');
                    });
            })
            ->latest('id')
            ->first();

        if ($existingInvoice && ! ($existingInvoice->source_type === 'contract_completed' && $existingInvoice->status === 'draft')) {
            throw ValidationException::withMessages([
                'contract_id' => "Invoice {$existingInvoice->invoice_number} untuk Contract ini sudah tersedia.",
            ]);
        }

        $invoice = DB::transaction(function () use ($contract, $data, $existingInvoice) {
            $lines = $data['lines'];
            unset($data['lines']);
            $total = 0;
            foreach ($lines as $idx => $line) {
                $lines[$idx]['total_amount'] = round((float) $line['quantity'] * (float) $line['unit_price'], 2);
                $total += $lines[$idx]['total_amount'];
            }

            if ($existingInvoice) {
                $updateData = [
                    'contract_id' => $contract->id,
                    'purchase_order_id' => null,
                    'purchase_request_id' => $contract->purchase_request_id,
                    'goods_receipt_id' => $data['goods_receipt_id'] ?? $existingInvoice->goods_receipt_id,
                    'supplier_contract_notification_id' => $data['supplier_contract_notification_id'] ?? $existingInvoice->supplier_contract_notification_id,
                    'vendor_id' => $contract->vendor_id,
                    'invoice_date' => $data['invoice_date'],
                    'due_date' => $data['due_date'] ?? $existingInvoice->due_date,
                    'tax_id' => $data['tax_id'] ?? $existingInvoice->tax_id,
                    'payment_method' => $contract->payment_method ?: 'ebt',
                    'notes' => $data['notes'] ?? $existingInvoice->notes,
                    'total_amount' => round($total, 2),
                    'original_amount' => round($total, 2),
                    'converted_amount' => round($total, 2),
                    'updated_by' => request()->user()->id,
                ];
                if (! empty($data['invoice_number']) && $data['invoice_number'] !== $existingInvoice->invoice_number) {
                    if (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $data['invoice_number'])->where('id', '!=', $existingInvoice->id)->exists()) {
                        throw ValidationException::withMessages(['invoice_number' => 'Nomor invoice sudah digunakan.']);
                    }
                    $updateData['invoice_number'] = $data['invoice_number'];
                }
                $existingInvoice->update($updateData);
                $existingInvoice->lines()->delete();
                foreach ($lines as $line) {
                    $existingInvoice->lines()->create([
                        'purchase_order_line_id' => null,
                        'item_description' => $line['item_description'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'total_amount' => $line['total_amount'],
                    ]);
                }
                $invoice = $existingInvoice;
            } else {
                $invoiceNumber = trim((string) ($data['invoice_number'] ?? ''));
                if ($invoiceNumber === '') {
                    $base = substr('INV-'.$contract->contract_number, 0, 72);
                    $invoiceNumber = $base;
                    $suffix = 1;
                    while (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->exists()) {
                        $suffix++;
                        $invoiceNumber = substr($base, 0, 72).'-'.$suffix;
                    }
                } elseif (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->exists()) {
                    throw ValidationException::withMessages(['invoice_number' => 'Nomor invoice sudah digunakan.']);
                }
                $invoice = SupplierInvoice::create([
                    'fiscal_year_id' => $contract->fiscal_year_id,
                    'purchase_request_id' => $contract->purchase_request_id,
                    'purchase_order_id' => null,
                    'contract_id' => $contract->id,
                    'goods_receipt_id' => $data['goods_receipt_id'] ?? null,
                    'supplier_contract_notification_id' => $data['supplier_contract_notification_id'] ?? null,
                    'vendor_id' => $contract->vendor_id,
                    'tax_id' => $data['tax_id'] ?? null,
                    'invoice_number' => $invoiceNumber,
                    'reference_number' => $contract->contract_number,
                    'invoice_date' => $data['invoice_date'],
                    'due_date' => $data['due_date'] ?? null,
                    'currency_code' => $contract->currency ?: 'IDR',
                    'payment_method' => $contract->payment_method ?: 'ebt',
                    'notes' => $data['notes'] ?? null,
                    'status' => 'draft',
                    'match_status' => 'unchecked',
                    'total_amount' => round($total, 2),
                    'original_amount' => round($total, 2),
                    'converted_amount' => round($total, 2),
                    'paid_amount' => 0,
                    'source_type' => 'contract_invoice',
                    'created_by' => request()->user()->id,
                ]);
                foreach ($lines as $line) {
                    $invoice->lines()->create([
                        'purchase_order_line_id' => null,
                        'item_description' => $line['item_description'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'total_amount' => $line['total_amount'],
                    ]);
                }
            }

            return $invoice->load(['purchaseOrder:id,po_number', 'contract:id,contract_number,title', 'goodsReceipt:id,grn_number', 'supplierContractNotification:id,scn_number,status', 'vendor:id,code,name,npwp', 'tax:id,code,name,tax_type,rate_percent', 'lines']);
        });

        return response()->json([
            'success' => true,
            'message' => $existingInvoice ? 'Invoice Contract ditautkan ke AP draft yang sudah ada.' : 'Supplier invoice untuk Contract berhasil dibuat.',
            'data' => $this->formatInvoice($invoice),
        ], $existingInvoice ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function createStandaloneDirectInvoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'invoice_number' => ['nullable', 'string', 'max:80', 'unique:supplier_invoices,invoice_number'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'budget_line_id' => ['nullable', 'integer', 'exists:budget_lines,id'],
            'coa_id' => ['required', 'integer', 'exists:chart_of_accounts,id'],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_method' => ['required', 'in:cash,ebt'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'description' => ['nullable', 'string', 'max:255'],
            'total_amount' => ['nullable', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'lines' => ['nullable', 'array', 'min:1'],
            'lines.*.item_description' => ['required_with:lines', 'string', 'max:255'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required_with:lines', 'numeric', 'min:0.01'],
            'lines.*.budget_line_id' => ['nullable', 'integer', 'exists:budget_lines,id'],
        ]);

        $normalizedLines = [];
        if (! empty($data['lines'])) {
            foreach ($data['lines'] as $line) {
                $qty = round((float) $line['quantity'], 2);
                $price = round((float) $line['unit_price'], 2);
                $normalizedLines[] = [
                    'item_description' => trim((string) $line['item_description']),
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total_amount' => round($qty * $price, 2),
                    'budget_line_id' => $line['budget_line_id'] ?? ($data['budget_line_id'] ?? null),
                ];
            }
            $totalAmount = round((float) collect($normalizedLines)->sum('total_amount'), 2);
        } elseif (! empty($data['total_amount'])) {
            $totalAmount = round((float) $data['total_amount'], 2);
            $normalizedLines[] = [
                'item_description' => trim((string) ($data['description'] ?? $data['notes'] ?? 'Direct purchase')),
                'quantity' => 1,
                'unit_price' => $totalAmount,
                'total_amount' => $totalAmount,
                'budget_line_id' => $data['budget_line_id'] ?? null,
            ];
        } else {
            throw ValidationException::withMessages(['total_amount' => 'Isi rincian item atau nominal transaksi Direct Receipt/Invoice.']);
        }

        if ($totalAmount <= 0 || $totalAmount > ProcurementPolicyService::TIER_1_MAX) {
            throw ValidationException::withMessages([
                'total_amount' => 'Direct Receipt / Invoice hanya berlaku untuk nominal 0 – Rp 2.000.000. Nominal di atas Rp 2.000.000 wajib menggunakan Purchase Request.',
            ]);
        }

        app(AccountingPeriodService::class)->ensureOpen($data['invoice_date'], 'invoice_date');

        $project = ! empty($data['project_id'])
            ? Project::withoutGlobalScope('fiscal_year_context')->with('grantAgreement')->findOrFail($data['project_id'])
            : null;
        $fiscalYearId = $request->integer('fiscal_year_id') ?: ($project?->fiscal_year_id ?: null);
        $bank = BankAccount::withoutGlobalScope('fiscal_year_context')->findOrFail($data['bank_account_id']);
        $bankGlAccountId = $bank->resolveGlAccountId($project?->id, $data['invoice_date'], $fiscalYearId);
        if (! $bankGlAccountId) {
            throw ValidationException::withMessages(['bank_account_id' => 'Bank account belum memiliki GL account.']);
        }
        $expenseCoa = ChartOfAccount::findOrFail($data['coa_id']);
        if ($expenseCoa->is_header) {
            throw ValidationException::withMessages(['coa_id' => 'COA Expense harus berupa akun detail (bukan header).']);
        }

        $attachment = $request->file('attachment');

        $invoice = DB::transaction(function () use ($request, $data, $normalizedLines, $totalAmount, $project, $fiscalYearId, $bank, $bankGlAccountId, $expenseCoa, $attachment) {
            $invoiceNumber = trim((string) ($data['invoice_number'] ?? ''))
                ?: ('DIR-'.now()->format('YmdHis').'-'.random_int(100, 999));

            $attachments = [];
            if ($attachment) {
                $stored = $attachment->store('procurement/direct-receipts', 'public');
                $attachments[] = [
                    'name' => $attachment->getClientOriginalName(),
                    'path' => $stored,
                ];
            }

            $invoice = SupplierInvoice::create([
                'fiscal_year_id' => $fiscalYearId,
                'purchase_request_id' => null,
                'purchase_order_id' => null,
                'contract_id' => null,
                'vendor_id' => $data['vendor_id'] ?? null,
                'coa_id' => $expenseCoa->id,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'currency_code' => 'IDR',
                'payment_method' => $data['payment_method'],
                'notes' => trim(($data['notes'] ?? '')."\nPayment method: ".strtoupper($data['payment_method'])),
                'attachments' => $attachments !== [] ? $attachments : null,
                'status' => 'paid',
                'match_status' => 'unchecked',
                'total_amount' => $totalAmount,
                'original_amount' => $totalAmount,
                'converted_amount' => $totalAmount,
                'paid_amount' => $totalAmount,
                'source_type' => 'direct_receipt_invoice',
                'created_by' => $request->user()->id,
            ]);

            foreach ($normalizedLines as $line) {
                $invoice->lines()->create([
                    'purchase_order_line_id' => null,
                    'item_description' => $line['item_description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'total_amount' => $line['total_amount'],
                ]);
            }

            $journal = Journal::create([
                'fiscal_year_id' => $fiscalYearId,
                'journal_number' => 'PAY-DIR-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'journal_date' => $data['invoice_date'],
                'journal_type' => 'manual',
                'reference' => $invoice->invoice_number,
                'description' => 'Direct receipt/invoice '.$invoice->invoice_number,
                'status' => 'posted',
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
                'source_type' => 'direct_receipt_invoice',
                'source_id' => $invoice->id,
                'original_amount' => $totalAmount,
                'converted_amount' => $totalAmount,
                'exchange_rate' => 1,
                'rate_date' => $data['invoice_date'],
                'rate_source' => 'direct_receipt_snapshot',
            ]);

            foreach ($normalizedLines as $index => $line) {
                $lineBudget = ! empty($line['budget_line_id'])
                    ? BudgetLine::withoutGlobalScope('fiscal_year_context')->with('glAccount')->find($line['budget_line_id'])
                    : null;
                $lineCoaId = $lineBudget?->glAccount?->id ?: $expenseCoa->id;
                $journal->lines()->create([
                    'account_id' => $lineCoaId,
                    'project_id' => $project?->id,
                    'donor_id' => $project?->grantAgreement?->donor_id,
                    'program_id' => $project?->program_id,
                    'budget_line_id' => $lineBudget?->id,
                    'line_description' => $line['item_description'],
                    'debit' => $line['total_amount'],
                    'credit' => 0,
                    'line_order' => $index + 1,
                ]);
            }

            $journal->lines()->create([
                'account_id' => $bankGlAccountId,
                'project_id' => $project?->id,
                'donor_id' => $project?->grantAgreement?->donor_id,
                'program_id' => $project?->program_id,
                'line_description' => 'Direct payment '.$invoice->invoice_number,
                'debit' => 0,
                'credit' => $totalAmount,
                'line_order' => 999,
            ]);

            $payment = Payment::create([
                'fiscal_year_id' => $fiscalYearId,
                'supplier_invoice_id' => $invoice->id,
                'vendor_id' => $data['vendor_id'] ?? null,
                'bank_account_id' => $bank->id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'payment_number' => 'DIR-PAY-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'payment_date' => $data['invoice_date'],
                'amount' => $totalAmount,
                'original_amount' => $totalAmount,
                'converted_amount' => $totalAmount,
                'reference' => $invoice->invoice_number,
                'status' => 'paid',
                'journal_id' => $journal->id,
                'created_by' => $request->user()->id,
            ]);

            BankTransaction::create([
                'fiscal_year_id' => $fiscalYearId,
                'bank_account_id' => $bank->id,
                'project_id' => $project?->id,
                'payment_id' => $payment->id,
                'journal_id' => $journal->id,
                'transaction_date' => $data['invoice_date'],
                'reference' => $payment->payment_number,
                'description' => 'Direct payment '.$invoice->invoice_number,
                'debit' => 0,
                'credit' => $totalAmount,
                'status' => 'matched',
                'created_by' => $request->user()->id,
            ]);

            $invoice->update([
                'journal_id' => $journal->id,
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
            ]);

            return $invoice->fresh();
        });

        return response()->json([
            'success' => true,
            'message' => 'Direct receipt/invoice berhasil dibuat dan dibayar.',
            'data' => $this->formatInvoice($invoice->load(['vendor:id,code,name', 'lines'])),
        ], Response::HTTP_CREATED);
    }

    public function createDirectInvoice(PurchaseRequest $purchaseRequest, Request $request): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'Direct invoice hanya dapat dibuat dari PR approved.']);
        }
        if ((float) $purchaseRequest->total_amount > 2000000) {
            throw ValidationException::withMessages(['total_amount' => 'Jalur direct hanya untuk nilai sampai Rp2.000.000.']);
        }
        if ($purchaseRequest->procurement_route && $purchaseRequest->procurement_route !== 'direct_receipt') {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini sudah menggunakan jalur procurement lain.']);
        }
        if ($purchaseRequest->purchaseOrders()->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages([
                'procurement_route' => 'PR ini sudah memiliki PO. Batalkan PO yang belum diproses terlebih dahulu sebelum membuat Direct Receipt / Invoice.',
            ]);
        }
        $existingDirectInvoice = $purchaseRequest->supplierInvoices()
            ->whereNull('purchase_order_id')
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->first();
        if ($existingDirectInvoice) {
            throw ValidationException::withMessages([
                'procurement_route' => "Direct Invoice {$existingDirectInvoice->invoice_number} untuk PR ini sudah tersedia.",
            ]);
        }

        $data = $request->validate([
            'invoice_number' => ['required', 'string', 'max:80', 'unique:supplier_invoices,invoice_number'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'payment_method' => ['required', 'in:cash,ebt'],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
        ]);

        app(AccountingPeriodService::class)->ensureOpen($data['invoice_date'], 'invoice_date');

        $purchaseRequest->load(['project.grantAgreement', 'lines.budgetLine.glAccount']);
        $bank = BankAccount::withoutGlobalScope('fiscal_year_context')->findOrFail($data['bank_account_id']);
        $bankGlAccountId = $bank->resolveGlAccountId($purchaseRequest->project_id, $data['invoice_date'], $purchaseRequest->fiscal_year_id);
        if (! $bankGlAccountId) {
            throw ValidationException::withMessages(['bank_account_id' => 'Bank account belum memiliki GL account.']);
        }

        $fallbackExpenseAccount = ChartOfAccount::query()
            ->where('account_type', 'expense')
            ->where('is_header', false)
            ->first();
        if (! $fallbackExpenseAccount && $purchaseRequest->lines->isEmpty()) {
            throw ValidationException::withMessages(['account' => 'COA expense belum tersedia untuk Direct Receipt/Invoice.']);
        }

        $invoice = DB::transaction(function () use ($purchaseRequest, $request, $data, $bank, $bankGlAccountId, $fallbackExpenseAccount) {
            $purchaseRequest->update(['procurement_route' => 'direct_receipt']);
            $totalAmount = round((float) $purchaseRequest->total_amount, 2);
            $invoice = SupplierInvoice::create([
                'purchase_request_id' => $purchaseRequest->id,
                'vendor_id' => $purchaseRequest->vendor_id,
                'invoice_number' => $data['invoice_number'] ?: ('DIR-'.$purchaseRequest->pr_number.'-'.now()->format('YmdHis').'-'.random_int(100, 999)),
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'payment_method' => $data['payment_method'],
                'notes' => trim(($data['notes'] ?? '')."\nPayment method: ".strtoupper($data['payment_method'])),
                'status' => 'paid',
                'source_type' => 'direct_receipt_invoice',
                // Direct Receipt/Invoice does not use 3-way matching, but the
                // column only accepts the standard match enum values.
                'match_status' => 'unchecked',
                'total_amount' => $totalAmount,
                'paid_amount' => $totalAmount,
                'created_by' => $request->user()->id,
            ]);

            $journal = Journal::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'journal_number' => 'PAY-DIR-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'journal_date' => $data['invoice_date'],
                'journal_type' => 'manual',
                'reference' => $invoice->invoice_number,
                'description' => 'Direct receipt/payment '.$invoice->invoice_number,
                'status' => 'posted',
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
                'source_type' => 'direct_receipt_invoice',
                'source_id' => $invoice->id,
                'original_amount' => $totalAmount,
                'converted_amount' => $totalAmount,
                'exchange_rate' => 1,
                'rate_date' => $data['invoice_date'],
                'rate_source' => 'direct_receipt_snapshot',
            ]);

            $expenseTotal = 0;
            foreach ($purchaseRequest->lines as $line) {
                $lineAmount = round((float) ($line->total_amount ?: ((float) $line->quantity * (float) $line->unit_price)), 2);
                if ($lineAmount <= 0) continue;
                $expenseAccount = $line->budgetLine?->glAccount ?: $fallbackExpenseAccount;
                if (! $expenseAccount) {
                    throw ValidationException::withMessages(['account' => 'COA expense belum tersedia untuk item '.$line->item_description.'.']);
                }
                $journal->lines()->create([
                    'account_id' => $expenseAccount->id,
                    'project_id' => $purchaseRequest->project_id,
                    'donor_id' => $purchaseRequest->project?->grantAgreement?->donor_id,
                    'program_id' => $purchaseRequest->project?->program_id,
                    'budget_line_id' => $line->budget_line_id,
                    'line_description' => $line->item_description,
                    'debit' => $lineAmount,
                    'credit' => 0,
                    'line_order' => $line->line_order ?: $line->id,
                ]);
                $expenseTotal += $lineAmount;
            }
            if ($expenseTotal <= 0) {
                $expenseAccount = $fallbackExpenseAccount;
                if (! $expenseAccount) {
                    throw ValidationException::withMessages(['account' => 'COA expense belum tersedia untuk Direct Receipt/Invoice.']);
                }
                $journal->lines()->create([
                    'account_id' => $expenseAccount->id,
                    'project_id' => $purchaseRequest->project_id,
                    'donor_id' => $purchaseRequest->project?->grantAgreement?->donor_id,
                    'program_id' => $purchaseRequest->project?->program_id,
                    'line_description' => 'Direct receipt '.$invoice->invoice_number,
                    'debit' => $totalAmount,
                    'credit' => 0,
                    'line_order' => 1,
                ]);
                $expenseTotal = $totalAmount;
            } elseif (abs($expenseTotal - $totalAmount) >= 0.01) {
                $expenseAccount = $fallbackExpenseAccount;
                if (! $expenseAccount) {
                    throw ValidationException::withMessages(['amount' => 'Total line PR tidak sama dengan total PR dan tidak dapat diseimbangkan.']);
                }
                $journal->lines()->create([
                    'account_id' => $expenseAccount->id,
                    'project_id' => $purchaseRequest->project_id,
                    'donor_id' => $purchaseRequest->project?->grantAgreement?->donor_id,
                    'program_id' => $purchaseRequest->project?->program_id,
                    'line_description' => 'Direct receipt adjustment '.$invoice->invoice_number,
                    'debit' => max(round($totalAmount - $expenseTotal, 2), 0),
                    'credit' => max(round($expenseTotal - $totalAmount, 2), 0),
                    'line_order' => 998,
                ]);
            }
            $journal->lines()->create([
                'account_id' => $bankGlAccountId,
                'project_id' => $purchaseRequest->project_id,
                'donor_id' => $purchaseRequest->project?->grantAgreement?->donor_id,
                'program_id' => $purchaseRequest->project?->program_id,
                'line_description' => 'Direct payment '.$invoice->invoice_number,
                'debit' => 0,
                'credit' => $totalAmount,
                'line_order' => 999,
            ]);

            $payment = Payment::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'supplier_invoice_id' => $invoice->id,
                'vendor_id' => $purchaseRequest->vendor_id,
                'bank_account_id' => $bank->id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'payment_number' => 'DIR-PAY-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'payment_date' => $data['invoice_date'],
                'amount' => $totalAmount,
                'original_amount' => $totalAmount,
                'converted_amount' => $totalAmount,
                'reference' => $invoice->invoice_number,
                'status' => 'paid',
                'journal_id' => $journal->id,
                'created_by' => $request->user()->id,
            ]);

            BankTransaction::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'bank_account_id' => $bank->id,
                'project_id' => $purchaseRequest->project_id,
                'payment_id' => $payment->id,
                'journal_id' => $journal->id,
                'transaction_date' => $data['invoice_date'],
                'reference' => $payment->payment_number,
                'description' => 'Direct payment '.$invoice->invoice_number,
                'debit' => 0,
                'credit' => $totalAmount,
                'status' => 'matched',
                'created_by' => $request->user()->id,
            ]);

            $invoice->update([
                'journal_id' => $journal->id,
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
            ]);

            app(BudgetMonitoringService::class)->releaseForSource(
                PurchaseRequest::class,
                $purchaseRequest->id,
                'converted',
                $request->user()->id,
            );

            return $invoice->fresh();
        });

        return response()->json(['success' => true, 'message' => 'Direct receipt/invoice berhasil dibuat dan dibayar.', 'data' => $this->formatInvoice($invoice->load(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']))], Response::HTTP_CREATED);
    }

    public function threeWayMatch(Request $request, SupplierInvoice $supplierInvoice): JsonResponse
    {
        if ($supplierInvoice->purchase_order_id) {
            $this->ensureRelatedScope($request, SupplierInvoice::class, $supplierInvoice->id, 'created_by', 'purchaseOrder.purchaseRequest');
        }
        if ($supplierInvoice->status === 'posted' || $supplierInvoice->status === 'paid') {
            throw ValidationException::withMessages(['status' => 'Invoice yang sudah diposting atau dibayar tidak dapat di-match ulang.']);
        }
        $supplierInvoice->load(['purchaseOrder.lines', 'purchaseOrder.purchaseRequest.lines', 'purchaseOrder.scns', 'contract.scns', 'contract.goodsReceipts.lines', 'goodsReceipt.lines', 'supplierContractNotification', 'lines']);

        $invoiceTotal = round((float) ($supplierInvoice->lines->sum('total_amount') ?: $supplierInvoice->total_amount), 2);
        $sourceTotal = 0.0;
        $receivedTotal = 0.0;
        $acceptable = true;

        if ($supplierInvoice->purchaseOrder) {
            $sourceTotal = round((float) $supplierInvoice->purchaseOrder->lines->sum('total_amount'), 2);
            $isServicePo = $supplierInvoice->purchaseOrder->purchaseRequest?->lines->contains(
                fn ($line) => in_array(strtolower((string) ($line->item_type ?: 'goods')), ['service', 'hotel'], true),
            );

            if ($isServicePo) {
                $scn = $supplierInvoice->supplierContractNotification
                    ?: $supplierInvoice->purchaseOrder->scns->first(fn ($item) => $item->status === 'issued');
                $acceptable = $scn !== null && $scn->status === 'issued' && $scn->acceptable_for_payment !== false;
                if ($acceptable) {
                    $scnLinesTotal = collect((array) ($scn->service_lines ?? []))->sum(function ($item) {
                        if (! is_array($item)) return 0;
                        if (isset($item['total_amount'])) return (float) $item['total_amount'];
                        return (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0);
                    });
                    $receivedTotal = $scnLinesTotal > 0 ? round($scnLinesTotal, 2) : $sourceTotal;
                }
            } else {
                $acceptable = $supplierInvoice->goodsReceipt?->acceptable_for_payment !== false;
                foreach ($supplierInvoice->goodsReceipt?->lines ?? [] as $line) {
                    $poLine = $supplierInvoice->purchaseOrder->lines->firstWhere('id', $line->purchase_order_line_id);
                    $receivedQty = (float) $line->received_quantity;
                    if ($poLine && (float) $poLine->quantity > 0 && abs($receivedQty - (float) $poLine->quantity) < 0.0001) {
                        $receivedTotal += round((float) $poLine->total_amount, 2);
                    } elseif ($poLine && (float) $poLine->quantity > 0) {
                        $receivedTotal += round((float) $poLine->total_amount * ($receivedQty / (float) $poLine->quantity), 2);
                    } else {
                        $receivedTotal += round($receivedQty * (float) ($poLine?->unit_price ?? 0), 2);
                    }
                }
                $receivedTotal = round($receivedTotal, 2);
            }
        } elseif ($supplierInvoice->contract) {
            $sourceTotal = round((float) $supplierInvoice->contract->total_value, 2);
            if ($supplierInvoice->supplierContractNotification) {
                $scn = $supplierInvoice->supplierContractNotification;
                $acceptable = $scn->status === 'issued' && $scn->acceptable_for_payment !== false;
                $receivedTotal = $acceptable ? $sourceTotal : 0.0;
            } elseif ($supplierInvoice->goodsReceipt) {
                $acceptable = $supplierInvoice->goodsReceipt->acceptable_for_payment !== false;
                foreach ($supplierInvoice->goodsReceipt->lines as $line) {
                    $lineTotal = (float) ($line->total_amount ?? ((float) $line->received_quantity * (float) ($line->unit_price ?? 0)));
                    $receivedTotal += round($lineTotal, 2);
                }
                $receivedTotal = round($receivedTotal, 2);
            } else {
                $issuedScn = $supplierInvoice->contract->scns->first(fn ($item) => $item->status === 'issued' && $item->acceptable_for_payment !== false);
                if ($issuedScn) {
                    $receivedTotal = $sourceTotal;
                } else {
                    $contractGrns = $supplierInvoice->contract->goodsReceipts->filter(fn ($grn) => $grn->status !== 'cancelled' && $grn->acceptable_for_payment !== false);
                    foreach ($contractGrns as $grn) {
                        foreach ($grn->lines as $line) {
                            $lineTotal = (float) ($line->total_amount ?? ((float) $line->received_quantity * (float) ($line->unit_price ?? 0)));
                            $receivedTotal += round($lineTotal, 2);
                        }
                    }
                    $receivedTotal = round($receivedTotal, 2);
                }
            }
        }

        $matchStatus = 'mismatch';
        if ($acceptable && $sourceTotal > 0) {
            if (abs($sourceTotal - $receivedTotal) < 0.01 && abs($sourceTotal - $invoiceTotal) < 0.01) {
                $matchStatus = 'matched';
            } elseif ($receivedTotal > 0 && $invoiceTotal <= $sourceTotal) {
                $matchStatus = 'partial_match';
            }
        }

        $supplierInvoice->update([
            'match_status' => $matchStatus,
            'status' => $matchStatus === 'matched' ? 'matched' : 'draft',
        ]);

        return response()->json([
            'success' => true,
            'message' => '3-way match selesai.',
            'data' => [
                'invoice_id' => $supplierInvoice->id,
                'po_total' => $sourceTotal,
                'grn_total' => round($receivedTotal, 2),
                'invoice_total' => $invoiceTotal,
                'match_status' => $matchStatus,
            ],
        ]);
    }

    private function validateOrderLines(PurchaseOrder $purchaseOrder, array $lines, ?int $ignoreGoodsReceiptId = null): void
    {
        $lineIds = collect($lines)->pluck('purchase_order_line_id')->filter()->unique()->values();
        $validIds = $purchaseOrder->lines()->whereIn('id', $lineIds)->pluck('id');
        if ($validIds->count() !== $lineIds->count()) {
            throw ValidationException::withMessages(['lines' => 'Semua line harus berasal dari purchase order yang dipilih.']);
        }
        foreach ($lines as $line) {
            if (! isset($line['received_quantity'])) continue;
            $ordered = (float) $purchaseOrder->lines()->whereKey($line['purchase_order_line_id'])->value('quantity');
            $received = (float) $purchaseOrder->goodsReceipts()->where('status', '!=', 'cancelled')->when($ignoreGoodsReceiptId, fn ($q) => $q->where('id', '!=', $ignoreGoodsReceiptId))->with('lines')->get()->sum(fn ($grn) => (float) $grn->lines->where('purchase_order_line_id', $line['purchase_order_line_id'])->sum('received_quantity'));
            if ($received + (float) $line['received_quantity'] > $ordered) throw ValidationException::withMessages(['lines' => 'The received quantity exceeds the purchase order quantity.']);
        }
    }

    private function ensureRelatedScope(Request $request, string $model, int $id, string $ownerColumn, string $relationPath): void
    {
        $query = $model::withoutGlobalScope('fiscal_year_context')->whereKey($id);
        app(DataScopeService::class)->applyRelatedProjectScope($query, $request->user(), $ownerColumn, $relationPath);
        if (! $query->exists()) abort(Response::HTTP_FORBIDDEN, 'Tidak boleh mengakses dokumen procurement ini.');
    }

    private function ensureGrnScope(Request $request, GoodsReceipt $goodsReceipt): void
    {
        if (app(DataScopeService::class)->canAccessAll($request->user())) return;
        if ((int) $goodsReceipt->created_by === (int) $request->user()->id) return;
        $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
        $goodsReceipt->loadMissing(['purchaseOrder.purchaseRequest', 'contract']);
        $projectId = $goodsReceipt->purchaseOrder?->purchaseRequest?->project_id ?? $goodsReceipt->contract?->project_id;
        if (! $projectId || ! in_array((int) $projectId, $projectIds, true)) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak boleh mengakses dokumen GRN ini.');
        }
    }

    private function assignedApInvoiceIds(\App\Models\User $user): array
    {
        $employeeId = $user->employee()->value('id');
        $approvalService = app(ApprovalWorkflowService::class);

        return ApprovalWorkflowAction::query()
            ->select('approval_workflow_actions.*')
            ->join('approval_workflow_runs', 'approval_workflow_runs.id', '=', 'approval_workflow_actions.approval_workflow_run_id')
            ->where('approval_workflow_runs.module', 'ap')
            ->where('approval_workflow_runs.approvable_type', SupplierInvoice::class)
            ->where('approval_workflow_runs.status', 'in_progress')
            ->where('approval_workflow_actions.status', 'pending')
            ->whereColumn('approval_workflow_actions.level', 'approval_workflow_runs.current_level')
            ->where(fn ($query) => $query
                ->where('approval_workflow_actions.user_id', $user->id)
                ->orWhere('approval_workflow_actions.role_id', $user->role_id)
                ->when($employeeId, fn ($q) => $q->orWhere('approval_workflow_actions.employee_id', $employeeId)))
            ->with(['approvalMatrix', 'run:id,module,approvable_type,approvable_id,status,current_level'])
            ->get()
            ->filter(function (ApprovalWorkflowAction $action) use ($approvalService, $user) {
                $invoice = SupplierInvoice::withoutGlobalScope('fiscal_year_context')->find($action->run?->approvable_id);
                return $invoice !== null && $approvalService->userCanApproveAction($action, $user, $invoice);
            })
            ->pluck('run.approvable_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function ensureInvoiceScope(Request $request, SupplierInvoice $supplierInvoice): void
    {
        if (app(DataScopeService::class)->canAccessAll($request->user())) return;
        if ((int) $supplierInvoice->created_by === (int) $request->user()->id) return;
        if (app(ApprovalWorkflowService::class)->progressFor('ap', $supplierInvoice, $request->user())['can_approve'] ?? false) return;
        $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
        $supplierInvoice->loadMissing(['purchaseOrder.purchaseRequest', 'purchaseRequest', 'contract']);
        $projectId = $supplierInvoice->purchaseOrder?->purchaseRequest?->project_id
            ?? $supplierInvoice->purchaseRequest?->project_id
            ?? $supplierInvoice->contract?->project_id;
        if (! $projectId || ! in_array((int) $projectId, $projectIds, true)) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak boleh mengakses supplier invoice ini.');
        }
    }

    private function formatPo(PurchaseOrder $po): array
    {
        $po->loadMissing([
            'fiscalYear:id,year,name',
            'purchaseRequest:id,pr_number,project_id,justification,requester_name,requester_email,requester_phone,requester_address,donor_name,requester_program',
            'purchaseRequest.project:id,code,name,program_id,grant_agreement_id,relation_no',
            'purchaseRequest.project.program:id,code,name',
            'purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id,relation_no',
            'purchaseRequest.project.grantAgreement.donor:id,code,name',
            'purchaseRequest.lines:id,purchase_request_id,item_type',
            'vendor:id,code,name,contact_person,contact_person_title,email,phone,address',
            'rfq:id,purchase_request_id,rfq_number',
            'rfq.quotations.vendor:id,code,name',
            'approvedBy:id,name,email',
            'lines.purchaseRequestLine:id,purchase_request_id,budget_line_id,account_code,budget_code,source_of_fund,unit,currency,line_order',
            'lines.budgetLine:id,line_code,description,gl_account_id,currency_id',
            'lines.budgetLine.glAccount:id,code,name',
            'lines.budgetLine.currency:id,code,name',
            'goodsReceipts.lines',
        ]);

        $fiscalYear = $po->getRelationValue('fiscalYear');
        $purchaseRequest = $po->getRelationValue('purchaseRequest');
        $vendor = $po->getRelationValue('vendor');
        $rfq = $po->getRelationValue('rfq');
        $approvedBy = $po->getRelationValue('approvedBy');
        $lines = $po->getRelationValue('lines') ?? collect();
        $goodsReceipts = $po->getRelationValue('goodsReceipts') ?? collect();
        $fulfillmentType = $purchaseRequest?->lines?->contains(fn ($line) => in_array(strtolower((string) ($line->item_type ?: 'goods')), ['service', 'hotel'], true)) ? 'service' : 'goods';

        return [
            'id' => $po->getKey(),
            'fiscal_year_id' => $po->getAttribute('fiscal_year_id'),
            'fiscal_year' => $fiscalYear?->only(['id', 'year', 'name']),
            'po_number' => $po->getAttribute('po_number'),
            'purchase_request_id' => $po->getAttribute('purchase_request_id'),
            'rfq_id' => $po->getAttribute('rfq_id'),
            'pr_number' => $purchaseRequest?->pr_number,
            'requester_name' => $purchaseRequest?->requester_name,
            'requester_email' => $purchaseRequest?->requester_email,
            'project_id' => $purchaseRequest?->project_id,
            'project_name' => $purchaseRequest?->project?->name,
            'relation_no' => $purchaseRequest?->project?->relation_no,
            'program_name' => $purchaseRequest?->project?->program?->name ?: $purchaseRequest?->requester_program,
            'grant_name' => $purchaseRequest?->project?->grantAgreement?->agreement_name,
            'donor_name' => $purchaseRequest?->donor_name ?: $purchaseRequest?->project?->grantAgreement?->donor?->name,
            'vendor_id' => $po->getAttribute('vendor_id'),
            'vendor_name' => $vendor?->name,
            'supplier_company_name' => $po->getAttribute('supplier_company_name') ?: $vendor?->name,
            'po_date' => $po->getAttribute('po_date')?->toDateString(),
            'required_delivery_date' => $po->getAttribute('required_delivery_date')?->toDateString(),
            'delivery_method' => $po->getAttribute('delivery_method'),
            'payment_terms' => $po->getAttribute('payment_terms'),
            'payment_method' => $po->getAttribute('payment_method'),
            'delivery_address' => $po->getAttribute('delivery_address'),
            'delivery_contact_name' => $po->getAttribute('delivery_contact_name'),
            'delivery_contact_email' => $po->getAttribute('delivery_contact_email'),
            'supplier_contact_name' => $po->getAttribute('supplier_contact_name'),
            'supplier_email' => $po->getAttribute('supplier_email'),
            'supplier_phone' => $po->getAttribute('supplier_phone'),
            'supplier_fax' => $po->getAttribute('supplier_fax'),
            'supplier_mobile' => $po->getAttribute('supplier_mobile'),
            'supplier_address' => $po->getAttribute('supplier_address'),
            'procurement_contact_name' => $po->getAttribute('procurement_contact_name'),
            'procurement_contact_email' => $po->getAttribute('procurement_contact_email'),
            'procurement_address' => $po->getAttribute('procurement_address'),
            'other_tax' => $po->getAttribute('other_tax'),
            'other_charges' => $po->getAttribute('other_charges'),
            'checked_by' => $po->getAttribute('checked_by'),
            'checked_by_title' => $po->getAttribute('checked_by_title'),
            'budget_holder_name' => $po->getAttribute('budget_holder_name'),
            'budget_holder_title' => $po->getAttribute('budget_holder_title'),
            'supplier_acceptance_name' => $po->getAttribute('supplier_acceptance_name'),
            'supplier_acceptance_title' => $po->getAttribute('supplier_acceptance_title'),
            'terms' => $po->getAttribute('terms'),
            'status' => $po->getAttribute('status'),
            'fulfillment_type' => $fulfillmentType,
            'approval_progress' => app(ApprovalWorkflowService::class)->progressFor('po', $po, request()->user()),
            'subtotal_amount' => $po->getAttribute('subtotal_amount'),
            'total_amount' => $po->getAttribute('total_amount'),
            'selected_quotation_id' => $po->getAttribute('selected_quotation_id'),
            'pr_estimated_total' => $po->getAttribute('pr_estimated_total'),
            'price_variance' => $po->getAttribute('price_variance'),
            'approved_by_name' => $approvedBy?->name,
            'approved_at' => $po->getAttribute('approved_at')?->toISOString(),
            'quotations' => ($rfq?->quotations ?? collect())->map(function ($quotation) use ($po) {
                $attachmentUrl = filled($quotation->attachment_path)
                    ? url(Storage::disk('public')->url($quotation->attachment_path))
                    : null;

                return [
                    'id' => $quotation->id,
                    'vendor_id' => $quotation->vendor_id,
                    'vendor_name' => $quotation->vendor?->name,
                    'quotation_number' => $quotation->quotation_number,
                    'quotation_date' => $quotation->quotation_date?->toDateString(),
                    'total_amount' => $quotation->total_amount,
                    'currency_code' => $quotation->currency_code ?: 'IDR',
                    'technical_score' => $quotation->technical_score,
                    'financial_score' => $quotation->financial_score,
                    'total_score' => $quotation->total_score,
                    'status' => $quotation->status,
                    'is_selected' => (int) $quotation->vendor_id === (int) $po->getAttribute('vendor_id'),
                    'attachment_name' => $quotation->attachment_name,
                    'attachment_url' => $attachmentUrl,
                    'has_attachment' => filled($quotation->attachment_path),
                ];
            })->values(),
            'lines' => $lines->map(function ($line) use ($purchaseRequest, $goodsReceipts) {
                $received = $goodsReceipts->where('status', '!=', 'cancelled')->sum(fn ($grn) => (float) $grn->lines->where('purchase_order_line_id', $line->id)->sum('received_quantity'));
                return [
                'id' => $line->id,
                'purchase_request_line_id' => $line->purchase_request_line_id,
                'budget_line_id' => $line->budget_line_id,
                'budget_code' => $line->budget_code ?: ($line->purchaseRequestLine?->budget_code ?: $line->budgetLine?->line_code),
                'budget_line' => $line->budget_line ?: $line->budgetLine?->description,
                'account_code' => $line->purchaseRequestLine?->account_code ?: $line->budgetLine?->glAccount?->code,
                'source_of_fund' => $line->purchaseRequestLine?->source_of_fund,
                'pr_number' => $purchaseRequest?->pr_number,
                'pr_line_item_no' => $line->pr_line_item_no ?: ($line->purchaseRequestLine?->line_order ?: $line->line_order),
                'item_description' => $line->item_description,
                'unit' => $line->unit ?: $line->purchaseRequestLine?->unit,
                'quantity' => $line->quantity,
                'received_quantity' => $received,
                'remaining_quantity' => max(0, (float) $line->quantity - $received),
                'currency' => $line->currency ?: ($line->purchaseRequestLine?->currency ?: $line->budgetLine?->currency?->code),
                'unit_price' => $line->unit_price,
                'total_amount' => $line->total_amount,
                'line_order' => $line->line_order,
                ];
            })->values(),
        ];
    }

    private function formatGrn(GoodsReceipt $grn): array
    {
        $grn->loadMissing($this->grnRelations());
        $po = $grn->purchaseOrder;
        $contract = $grn->contract;
        $pr = $po?->purchaseRequest ?: $contract?->purchaseRequest;
        $vendor = $po?->vendor ?: $contract?->vendor;
        $lines = $grn->lines->map(function ($line) use ($po, $pr) {
            $poLine = $line->purchaseOrderLine;
            $receivedQuantity = (float) $line->received_quantity;
            $unitPrice = (float) ($poLine?->unit_price ?? $line->unit_price ?? 0);
            return [
                'id' => $line->id,
                'purchase_order_line_id' => $line->purchase_order_line_id,
                'purchase_request_line_id' => $line->purchase_request_line_id,
                'pr_number' => $pr?->pr_number,
                'line_item' => $poLine?->pr_line_item_no ?: $poLine?->line_order,
                'item_description' => $poLine?->item_description ?: $line->item_description,
                'unit' => $poLine?->unit ?: $line->unit,
                'quantity_expected' => $poLine?->quantity,
                'received_quantity' => $line->received_quantity,
                'quality_check' => $line->quality_check,
                'comment' => $line->comment,
                'unit_price' => $poLine?->unit_price ?? $line->unit_price,
                'total_amount' => $line->total_amount !== null ? round((float) $line->total_amount, 2) : round($receivedQuantity * $unitPrice, 2),
            ];
        })->values();

        return [
            'id' => $grn->id,
            'fiscal_year_id' => $grn->fiscal_year_id,
            'fiscal_year' => $grn->fiscalYear?->only(['id', 'year', 'name']),
            'grn_number' => $grn->grn_number,
            'purchase_order_id' => $grn->purchase_order_id,
            'contract_id' => $grn->contract_id,
            'po_number' => $po?->po_number,
            'contract_number' => $contract?->contract_number,
            'purchase_order' => $po ? ['id' => $po->id, 'po_number' => $po->po_number, 'pr_number' => $pr?->pr_number, 'vendor_name' => $vendor?->name] : null,
            'contract' => $contract ? ['id' => $contract->id, 'contract_number' => $contract->contract_number, 'title' => $contract->title, 'vendor_name' => $vendor?->name ?: $contract->vendor_name] : null,
            'pr_number' => $pr?->pr_number,
            'purchase_request' => $pr ? ['id' => $pr->id, 'pr_number' => $pr->pr_number, 'project_name' => $pr->project?->name, 'donor_name' => $pr->donor_name] : null,
            'vendor_name' => $vendor?->name ?: $contract?->vendor_name,
            'supplier_name' => $vendor?->name ?: $contract?->vendor_name,
            'received_from' => $vendor?->name ?: ($contract?->vendor_name ?: $grn->donor_name),
            'receipt_date' => $grn->receipt_date?->toDateString(),
            'grn_date' => $grn->receipt_date?->toDateString(),
            'supplier_waybill_number' => $grn->supplier_waybill_number,
            'receiving_location' => $grn->receiving_location,
            'donor_name' => $grn->donor_name,
            'acceptable_for_payment' => $grn->acceptable_for_payment,
            'remarks' => $grn->remarks,
            'receipt_by_name' => $grn->receipt_by_name,
            'receipt_by_position' => $grn->receipt_by_position,
            'requester_name' => $grn->requester_name,
            'requester_position' => $grn->requester_position,
            'notes' => $grn->notes,
            'attachments' => collect((array) ($grn->attachments ?? []))->map(function ($item, $index) use ($grn) {
                if (is_array($item)) {
                    return array_merge($item, [
                        'index' => $item['index'] ?? $index,
                        'url' => $item['url'] ?? url("/api/v1/attachments/grn/{$grn->id}/{$index}"),
                        'download_url' => $item['download_url'] ?? url("/api/v1/attachments/grn/{$grn->id}/{$index}"),
                    ]);
                }
                $filename = basename((string) $item);
                $cleanName = str_contains($filename, '_') ? Str::after($filename, '_') : $filename;
                return [
                    'index' => $index,
                    'name' => $cleanName,
                    'path' => (string) $item,
                    'url' => url("/api/v1/attachments/grn/{$grn->id}/{$index}"),
                    'download_url' => url("/api/v1/attachments/grn/{$grn->id}/{$index}"),
                    'is_image' => in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true),
                ];
            })->values()->all(),
            'status' => $grn->status,
            'total_amount' => $lines->sum('total_amount'),
            'lines' => $lines,
        ];
    }

    private function grnRelations(): array
    {
        return [
            'fiscalYear:id,year,name',
            'purchaseOrder:id,purchase_request_id,vendor_id,po_number',
            'purchaseOrder.purchaseRequest:id,pr_number,project_id,donor_name',
            'purchaseOrder.purchaseRequest.project:id,code,name',
            'purchaseOrder.vendor:id,code,name',
            'contract:id,purchase_request_id,vendor_id,vendor_name,contract_number,title',
            'contract.purchaseRequest:id,pr_number,project_id,donor_name',
            'contract.purchaseRequest.project:id,code,name',
            'contract.vendor:id,code,name',
            'lines.purchaseOrderLine:id,purchase_order_id,item_description,unit,quantity,unit_price,pr_line_item_no,line_order',
        ];
    }

    private function isDirectReceiptInvoice(SupplierInvoice $invoice): bool
    {
        return strtolower((string) $invoice->source_type) === 'direct_receipt_invoice'
            || (! $invoice->purchase_order_id && ! $invoice->contract_id && (bool) $invoice->purchase_request_id);
    }

    private function resolveInvoiceFundGrant(SupplierInvoice $invoice): ?string
    {
        $purchaseRequest = $invoice->purchaseRequest ?: $invoice->purchaseOrder?->purchaseRequest;
        $line = $purchaseRequest?->lines?->first();
        $grant = $line?->budgetLine?->grantAgreement ?: $purchaseRequest?->project?->grantAgreement;
        $journalLine = $invoice->journal?->lines?->first(fn ($item) => $item->donor_id || $item->project_id);

        return $line?->source_of_fund
            ?: $grant?->donor?->name
            ?: $grant?->agreement_name
            ?: $purchaseRequest?->donor_name
            ?: $purchaseRequest?->project?->name
            ?: $invoice->contract?->donor_name
            ?: $invoice->contract?->project_name
            ?: $journalLine?->donor?->name
            ?: $journalLine?->project?->grantAgreement?->donor?->name
            ?: $journalLine?->project?->grantAgreement?->agreement_name
            ?: $journalLine?->project?->name;
    }

    private function resolveInvoiceDescription(SupplierInvoice $invoice): string
    {
        $invoiceNumber = trim((string) ($invoice->invoice_number ?? ''));
        $firstLineDesc = trim((string) ($invoice->lines?->first()?->item_description ?? ''));
        if ($invoiceNumber !== '' && $firstLineDesc !== '' && strcasecmp($invoiceNumber, $firstLineDesc) !== 0) {
            return "{$invoiceNumber} — {$firstLineDesc}";
        }

        return $invoiceNumber !== '' ? $invoiceNumber : ($firstLineDesc !== '' ? $firstLineDesc : '-');
    }

    private function formatInvoice(SupplierInvoice $invoice): array
    {
        $invoice->load([
            'purchaseOrder:id,purchase_request_id,po_number,payment_method',
            'purchaseOrder.purchaseRequest:id,pr_number,project_id,donor_name',
            'purchaseOrder.purchaseRequest.project:id,code,name,grant_agreement_id',
            'purchaseOrder.purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseOrder.purchaseRequest.project.grantAgreement.donor:id,code,name',
            'contract:id,contract_number,title,project_name,donor_name,vendor_name,payment_method',
            'goodsReceipt:id,grn_number',
            'supplierContractNotification:id,scn_number,status',
            'purchaseRequest:id,pr_number,project_id,donor_name',
            'purchaseRequest.project:id,code,name,grant_agreement_id',
            'purchaseRequest.project.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseRequest.project.grantAgreement.donor:id,code,name',
            'purchaseRequest.lines:id,purchase_request_id,budget_line_id,source_of_fund,currency',
            'purchaseRequest.lines.budgetLine:id,line_code,grant_agreement_id,currency_id',
            'purchaseRequest.lines.budgetLine.currency:id,code,name',
            'purchaseRequest.lines.budgetLine.grantAgreement:id,grant_no,agreement_name,donor_id',
            'purchaseRequest.lines.budgetLine.grantAgreement.donor:id,code,name',
            'journal:id,journal_number',
            'journal.lines:id,journal_id,project_id,donor_id,line_description',
            'journal.lines.donor:id,code,name',
            'journal.lines.project' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select('id', 'code', 'name', 'grant_agreement_id'),
            'journal.lines.project.grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select('id', 'grant_no', 'agreement_name', 'donor_id'),
            'journal.lines.project.grantAgreement.donor:id,code,name',
            'lines',
        ]);
        $purchaseRequest = $invoice->purchaseRequest ?: $invoice->purchaseOrder?->purchaseRequest;
        $line = $purchaseRequest?->lines?->first();
        $isDirectReceipt = $this->isDirectReceiptInvoice($invoice);

        return [
            'id' => $invoice->id,
            'fiscal_year_id' => $invoice->fiscal_year_id,
            'fiscal_year' => $invoice->fiscalYear?->only(['id', 'year', 'name']),
            'invoice_number' => $invoice->invoice_number,
            'description' => $this->resolveInvoiceDescription($invoice),
            'purchase_order_id' => $invoice->purchase_order_id,
            'contract_id' => $invoice->contract_id,
            'goods_receipt_id' => $invoice->goods_receipt_id,
            'supplier_contract_notification_id' => $invoice->supplier_contract_notification_id,
            'po_number' => $invoice->purchaseOrder?->po_number,
            'contract_number' => $invoice->contract?->contract_number,
            'grn_number' => $invoice->goodsReceipt?->grn_number,
            'scn_number' => $invoice->supplierContractNotification?->scn_number,
            'vendor_name' => $invoice->vendor?->name ?: $invoice->contract?->vendor_name,
            'fund_grant' => $this->resolveInvoiceFundGrant($invoice),
            'currency_code' => strtoupper((string) ($invoice->currency_code ?: $line?->currency ?: $line?->budgetLine?->currency?->code ?: 'IDR')),
            'payment_method' => $invoice->payment_method ?: $invoice->purchaseOrder?->payment_method ?: $invoice->contract?->payment_method,
            'source_type' => $invoice->source_type,
            'is_direct_receipt' => $isDirectReceipt,
            'notes' => $invoice->notes,
            'tax' => $invoice->tax ? ['id' => $invoice->tax->id, 'code' => $invoice->tax->code, 'name' => $invoice->tax->name, 'tax_type' => $invoice->tax->tax_type, 'rate_percent' => $invoice->tax->rate_percent] : null,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'status' => $invoice->status,
            'approval_progress' => $isDirectReceipt ? null : app(ApprovalWorkflowService::class)->progressFor('ap', $invoice, request()->user()),
            'match_status' => $invoice->match_status,
            'total_amount' => $invoice->total_amount,
            'lines' => $invoice->lines,
        ];
    }
}
