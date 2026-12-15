<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Budget\BudgetCommitment;
use App\Models\Procurement\ComparativeBidAnalysis;
use App\Models\Procurement\GoodsReceipt;
use App\Models\Procurement\ProcurementWaiver;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\Rfq;
use App\Models\Procurement\SupplierInvoice;
use App\Models\Procurement\SupplierContractNotification;
use App\Models\Procurement\VendorQuotation;
use App\Models\Master\ProcurementItem;
use App\Models\Master\BudgetLine;
use App\Models\Master\Project;
use App\Services\Budget\BudgetMonitoringService;
use App\Services\Procurement\ProcurementPolicyService;
use App\Services\Settings\SystemPolicyService;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PurchaseRequestController extends Controller
{
    private array $with = [
        'requester:id,name,email,employee_id',
        'requester.employee.positionMaster',
        'department:id,code,name',
        'project:id,code,name,program_id,grant_agreement_id,relation_no',
        'project.program:id,code,name',
        'project.grantAgreement:id,grant_no,agreement_name,donor_id,relation_no',
        'project.grantAgreement.donor:id,code,name',
        'vendor:id,code,name,contact_person,contact_person_title,email,phone,address',
        'submittedBy:id,name,email',
        'approvedBy:id,name,email',
        'lines.budgetLine:id,line_code,description,total_amount,project_id,grant_agreement_id,gl_account_id,currency_id',
        'lines.budgetLine.glAccount:id,code,name',
        'lines.budgetLine.currency:id,code,name',
        'lines.budgetLine.grantAgreement:id,grant_no,agreement_name,donor_id',
        'lines.budgetLine.grantAgreement.donor:id,code,name',
        'lines.procurementItem:id,code,name,item_type,unit_of_measure_id,default_unit_price',
        'lines.procurementItem.unitOfMeasure:id,code,name',
        'rfqs.quotations:id,rfq_id,attachment_name,attachment_path',
        'rfqs.cba:id,rfq_id,status',
        'cbas:id,purchase_request_id,rfq_id,cba_number,status,selected_vendor_id,selected_quotation_id',
        'cbas.quotations:id,cba_id,attachment_name,attachment_path',
        'waivers:id,purchase_request_id,status',
        'supplierInvoices:id,purchase_request_id,purchase_order_id,contract_id,invoice_number,status,match_status,total_amount',
        'purchaseOrders:id,purchase_request_id,po_number,status,approved_at',
        'purchaseOrders.goodsReceipts:id,purchase_order_id,grn_number,status',
        'purchaseOrders.scns:id,purchase_order_id,purchase_request_id,scn_number,status,issued_at,is_consultant_deliverable',
        'contracts:id,purchase_request_id,contract_number,status,total_value,payment_method',
        'contracts.scns:id,contract_id,purchase_request_id,scn_number,status,issued_at,is_consultant_deliverable',
        'scns:id,purchase_request_id,purchase_order_id,contract_id,scn_number,status,issued_at,is_consultant_deliverable',
    ];

    public function pdf(Request $request, PurchaseRequest $purchaseRequest)
    {
        if (! $this->canAccessAll($request) && (int) $purchaseRequest->requester_id !== (int) $request->user()->id) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak boleh mengakses purchase request user lain.');
        }
        $purchaseRequest->load($this->with);
        $approvalSteps = collect(app(ApprovalWorkflowService::class)->progressFor('procurement', $purchaseRequest, $request->user())['steps'] ?? []);
        $budgetHolderStep = $approvalSteps->first(fn (array $step) => str_contains(strtolower((string) ($step['label'] ?? '')), 'budget')) ?? [];
        $procurementStep = $approvalSteps->first(fn (array $step) => str_contains(strtolower((string) ($step['label'] ?? '')), 'procurement')) ?? [];
        $budgetHolderName = $budgetHolderStep['approver_name'] ?? null;
        $procurementName = $procurementStep['approver_name'] ?? null;
        $rows = $purchaseRequest->lines->map(fn ($line, $index) => '<tr>'
            .'<td>'.e($line->account_code ?: $line->budgetLine?->glAccount?->code ?: '-').'</td>'
            .'<td>'.e($line->budget_code ?: $line->budgetLine?->line_code ?: '-').'</td>'
            .'<td>'.e($line->budgetLine?->description ?: '-').'</td>'
            .'<td>'.($line->line_order ?: $index + 1).'</td>'
            .'<td>'.e($line->item_description).'</td>'
            .'<td>'.e($line->unit ?: '-').'</td>'
            .'<td>'.e((string) $line->quantity).'</td>'
            .'<td>'.e($line->currency ?: 'IDR').'</td>'
            .'<td style="text-align:right">'.number_format((float) $line->unit_price, 2).'</td>'
            .'<td style="text-align:right">'.number_format((float) $line->total_amount, 2).'</td>'
            .'</tr>')->implode('');
        $html = '<style>body{font-family:DejaVu Sans,sans-serif;font-size:9px}h1{font-size:18px}table{width:100%;border-collapse:collapse;margin:8px 0}th,td{border:1px solid #777;padding:5px;vertical-align:top}.meta td:first-child{font-weight:bold;width:18%}.sign td{height:70px;width:33%}</style>'
            .'<h1>PURCHASE REQUEST '.e($purchaseRequest->pr_number).'</h1>'
            .'<table class="meta">'
            .'<tr><td>Country / Office</td><td>'.e(($purchaseRequest->country ?: '-').' / '.($purchaseRequest->office ?: '-')).'</td><td>Request Date</td><td>'.e($purchaseRequest->request_date?->format('d M Y') ?: '-').'</td></tr>'
            .'<tr><td>Requester</td><td>'.e($purchaseRequest->requester_name ?: $purchaseRequest->requester?->name ?: '-').'</td><td>Required Date</td><td>'.e($purchaseRequest->required_date?->format('d M Y') ?: '-').'</td></tr>'
            .'<tr><td>Email / Phone</td><td>'.e(($purchaseRequest->requester_email ?: '-').' / '.($purchaseRequest->requester_phone ?: '-')).'</td><td>Program / Function</td><td>'.e($purchaseRequest->requester_program ?: '-').'</td></tr>'
            .'<tr><td>Address / Location</td><td>'.e($purchaseRequest->requester_address ?: '-').'</td><td>Donor</td><td>'.e($purchaseRequest->donor_name ?: '-').'</td></tr>'
            .'<tr><td>Destination</td><td>'.e($purchaseRequest->destination ?: '-').'</td><td>Delivery / Incoterm</td><td>'.e(($purchaseRequest->delivery_method ?: '-').' / '.($purchaseRequest->preferred_incoterm ?: '-')).'</td></tr>'
            .'<tr><td>Selection Criteria</td><td>'.e($purchaseRequest->requirements ?: '-').'</td><td>Shipping Requirements</td><td>'.e($purchaseRequest->shipping_requirements ?: '-').'</td></tr>'
            .'</table>'
            .'<table><thead><tr><th>Account Code</th><th>Budget Code</th><th>Budget Line</th><th>Line Item</th><th>Description of Goods / Services</th><th>Unit / Form</th><th>Quantity</th><th>Currency</th><th>Estimated Unit Cost</th><th>Estimated Total Cost</th></tr></thead><tbody>'.$rows
            .'<tr><td colspan="9" style="text-align:right;font-weight:bold">TOTAL</td><td style="text-align:right;font-weight:bold">'.number_format((float) $purchaseRequest->total_amount, 2).'</td></tr></tbody></table>'
            .'<p><strong>Business Justification:</strong> '.e($purchaseRequest->justification).'</p>'
            .'<table class="sign"><tr>'
            .'<td><strong>Requester</strong><br>Name: '.e($purchaseRequest->requester_name ?: $purchaseRequest->requester?->name ?: '-').'<br><br>Signature:<br><br>Position: '.e($purchaseRequest->requester?->employee?->position ?: $purchaseRequest->requester?->employee?->positionMaster?->name ?: '-').'<br>Date: '.e($purchaseRequest->request_date?->format('d M Y') ?: '-').'</td>'
            .'<td><strong>Program Manager / Budget Holder</strong><br>Name: '.e($budgetHolderName ?: '-').'<br><br>Signature:<br><br>Position: '.e($budgetHolderStep['approver_position'] ?? '-').'<br>Date: '.e(isset($budgetHolderStep['approved_at']) ? substr((string) $budgetHolderStep['approved_at'], 0, 10) : '-').'</td>'
            .'<td><strong>Procurement</strong><br>Name: '.e($procurementName ?: $purchaseRequest->approvedBy?->name ?: '-').'<br><br>Signature:<br><br>Position: '.e($procurementStep['approver_position'] ?? '-').'<br>Date: '.e(isset($procurementStep['approved_at']) ? substr((string) $procurementStep['approved_at'], 0, 10) : '-').'</td>'
            .'</tr></table>';
        $filename = 'purchase-request-'.$purchaseRequest->pr_number.'.pdf';
        return response()->streamDownload(function () use ($html) {
            echo app('dompdf.wrapper')->loadHTML('<html><body>'.$html.'</body></html>')->output();
        }, $filename, ['Content-Type' => 'application/pdf']);
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 10);
        $perPage = $perPage < 1 || $perPage > 100 ? 10 : $perPage;
        $approvalOnly = filter_var($request->query('approval_only', false), FILTER_VALIDATE_BOOLEAN);

        $query = PurchaseRequest::query()
            ->with($this->with)
            ->when($request->filled('fiscal_year_id'), fn ($query) => $query->where('fiscal_year_id', (int) $request->query('fiscal_year_id')))
            ->when(! $this->canAccessAll($request) && ! $approvalOnly, fn ($query) => $query->where('requester_id', $request->user()->id))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->query('search');
                $query->where(function ($inner) use ($search) {
                    $inner->where('pr_number', 'like', "%{$search}%")
                        ->orWhere('justification', 'like', "%{$search}%");
                });
            })
            ->latest('request_date')
            ->latest('id');

        if ($approvalOnly) {
            $workflow = app(ApprovalWorkflowService::class);
            $all = $query->get()->filter(function (PurchaseRequest $purchaseRequest) use ($workflow, $request) {
                return (bool) ($workflow->progressFor('procurement', $purchaseRequest, $request->user())['can_approve'] ?? false);
            })->values();
            $page = LengthAwarePaginator::resolveCurrentPage();
            $requests = new LengthAwarePaginator(
                $all->forPage($page, $perPage)->values(),
                $all->count(),
                $perPage,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => $request->query()]
            );
        } else {
            $requests = $query->paginate($perPage);
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar purchase request berhasil dimuat.',
            'data' => $requests->getCollection()->map(fn (PurchaseRequest $request) => $this->format($request)),
            'meta' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }

    public function store(Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        $payload = $this->hydrateTemplateFields($this->validatePayload($request));
        $isProcurement = $this->isProcurementStaff($request);

        if (! $isProcurement) {
            $payload['requester_id'] = $request->user()->id;
            // Requester tidak boleh menentukan vendor; penetapan vendor adalah wewenang bagian procurement
            $payload['vendor_id'] = null;
            $payload['vendor_ids'] = [];
        }

        $purchaseRequest = DB::transaction(function () use ($payload, $request, $workflow) {
            $lines = $payload['lines'];
            unset($payload['lines']);

            $purchaseRequest = PurchaseRequest::query()->create([
                ...$payload,
                'pr_number' => $payload['pr_number'] ?? $this->nextNumber(),
                'requester_id' => $payload['requester_id'] ?? $request->user()->id,
                'status' => 'draft',
            ]);

            $this->syncLines($purchaseRequest, $lines);
            $purchaseRequest->load($this->with);

            // A saved PR is immediately submitted; the requester still cannot approve their own PR.
            $workflowRequesterId = $purchaseRequest->requester_id
                ?: $purchaseRequest->created_by
                ?: $request->user()->id;
            $run = $workflow->start('procurement', $purchaseRequest, (float) $purchaseRequest->total_amount, $workflowRequesterId);
            if (! $run) {
                throw ValidationException::withMessages([
                    'approval' => 'Approval Matrix belum menghasilkan workflow untuk Purchase Request ini.',
                ]);
            }
            $purchaseRequest->forceFill([
                'status' => 'submitted',
                'submitted_by' => $request->user()->id,
                'submitted_at' => now(),
            ])->save();

            return $purchaseRequest->load($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase request berhasil dibuat dan diajukan ke Approval Matrix.',
            'data' => $this->format($purchaseRequest),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, PurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->authorizeScope($request, $purchaseRequest);

        return response()->json([
            'success' => true,
            'message' => 'Detail purchase request berhasil dimuat.',
            'data' => $this->format($purchaseRequest->load($this->with)),
        ]);
    }

    public function update(Request $request, PurchaseRequest $purchaseRequest): JsonResponse
    {
        if (! $this->canEditAsProcurement($request)) {
            abort(Response::HTTP_FORBIDDEN, 'Purchase Request hanya dapat diubah oleh bagian Procurement.');
        }
        $this->authorizeScope($request, $purchaseRequest);

        $isProcurement = $this->isProcurementStaff($request);

        if (in_array($purchaseRequest->status, ['cancelled', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Purchase request yang sudah dibatalkan atau ditolak tidak dapat diubah.',
            ]);
        }

        // Hanya draft yang dapat diedit oleh requester biasa, sedangkan procurement staff dapat memperbarui data PR (misal menetapkan vendor)
        if ($purchaseRequest->status !== 'draft' && ! $isProcurement) {
            throw ValidationException::withMessages([
                'status' => 'Purchase request hanya dapat diubah saat status draft.',
            ]);
        }

        $payload = $this->hydrateTemplateFields($this->validatePayload($request, $purchaseRequest));
        // PR Number is assigned once on creation and must remain immutable
        // while the draft contents are edited.
        unset($payload['pr_number']);

        // Requester tidak boleh mengubah vendor; pertahankan vendor existing jika diedit oleh requester
        if (! $isProcurement) {
            $payload['vendor_id'] = $purchaseRequest->vendor_id;
            $payload['vendor_ids'] = $purchaseRequest->vendor_ids ?: ($purchaseRequest->vendor_id ? [$purchaseRequest->vendor_id] : []);
        }

        $purchaseRequest = DB::transaction(function () use ($purchaseRequest, $payload, $isProcurement) {
            $lines = $payload['lines'];
            unset($payload['lines']);

            $purchaseRequest->update($payload);
            if ($purchaseRequest->status === 'draft') {
                $purchaseRequest->lines()->get()->each->delete();
                $this->syncLines($purchaseRequest, $lines);
            }

            return $purchaseRequest->fresh()->load($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase request berhasil diperbarui.',
            'data' => $this->format($purchaseRequest),
        ]);
    }

    public function destroy(Request $request, PurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->authorizeScope($request, $purchaseRequest);

        if ($purchaseRequest->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Purchase request hanya dapat dihapus saat status draft.',
            ]);
        }

        $purchaseRequest->delete();

        return response()->json([
            'success' => true,
            'message' => 'Purchase request berhasil dihapus.',
        ]);
    }

    public function submit(Request $request, PurchaseRequest $purchaseRequest, ApprovalWorkflowService $workflow): JsonResponse
    {
        $this->authorizeScope($request, $purchaseRequest);

        $workflowRequesterId = $purchaseRequest->requester_id
            ?: $purchaseRequest->created_by
            ?: $request->user()->id;

        $run = $workflow->start('procurement', $purchaseRequest, (float) $purchaseRequest->total_amount, $workflowRequesterId);
        if (! $run) {
            throw ValidationException::withMessages([
                'approval' => 'Approval Matrix belum menghasilkan workflow untuk Purchase Request ini.',
            ]);
        }
        return $this->transition($purchaseRequest, 'draft', 'submitted', [
            'submitted_by' => request()->user()->id,
            'submitted_at' => now(),
        ], 'Purchase request berhasil disubmit.');
    }

    public function approve(Request $request, PurchaseRequest $purchaseRequest, BudgetMonitoringService $budgetService, SystemPolicyService $policies, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($purchaseRequest->status !== 'submitted') {
            throw ValidationException::withMessages([
                'status' => 'Purchase request harus berstatus submitted untuk approval.',
            ]);
        }

        $aggregated = $purchaseRequest->lines
            ->groupBy('budget_line_id')
            ->map(fn ($lines) => round((float) $lines->sum('total_amount'), 2));

        foreach ($aggregated as $budgetLineId => $amount) {
            $sourceLines = $purchaseRequest->lines
                ->where('budget_line_id', (int) $budgetLineId)
                ->values();
            $ownCommitted = (float) BudgetCommitment::query()
                ->where('source_type', PurchaseRequest::class)
                ->where('source_id', $purchaseRequest->id)
                ->where('budget_line_id', $budgetLineId)
                ->where('status', 'open')
                ->sum('amount');

            $netAmount = round($amount - $ownCommitted, 2);
            if ($netAmount <= 0) {
                continue;
            }
            $validation = $budgetService->validate($budgetLineId, $netAmount);
            if (! $validation['allowed'] && $policies->blocksOverBudget()) {
                $lineContext = $sourceLines->map(function ($line, $index) {
                    $lineNumber = $line->line_order ?: $index + 1;
                    $description = trim((string) ($line->item_description ?: 'Item tidak diisi'));

                    return "Line {$lineNumber} - {$description}";
                })->implode('; ');
                $budgetContext = trim(implode(' - ', array_filter([
                    $validation['line_code'] ?? null,
                    $validation['description'] ?? null,
                ])));

                throw ValidationException::withMessages([
                    'budget_line_id' => sprintf(
                        '%s. Budget line %s%s. %s Total budget: %s; sudah terpakai/terkomit: %s; nilai transaksi yang divalidasi: %s; budget tersedia sebelum transaksi: %s; kekurangan: %s; sisa setelah transaksi: %s.',
                        $lineContext !== '' ? $lineContext : 'Line tidak diketahui',
                        $budgetLineId,
                        $budgetContext !== '' ? " ({$budgetContext})" : '',
                        $validation['message'],
                        $this->formatIdr((float) ($validation['approved_budget'] ?? 0)),
                        $this->formatIdr((float) ($validation['total_spent'] ?? 0)),
                        $this->formatIdr((float) ($validation['requested_amount'] ?? $netAmount)),
                        $this->formatIdr((float) ($validation['available_before'] ?? $validation['available'] ?? 0)),
                        $this->formatIdr((float) ($validation['shortfall'] ?? 0)),
                        $this->formatIdr((float) ($validation['available_after'] ?? 0)),
                    ),
                ]);
            }
        }

        $approval = $workflow->approve('procurement', $purchaseRequest, $request->user(), $request->input('notes'));
        if ($approval['managed'] && ! $approval['completed']) {
            return response()->json(['success' => true, 'message' => "Approval tahap selesai. Menunggu approver level {$approval['next_level']}.", 'data' => $this->format($purchaseRequest->fresh()->load($this->with))]);
        }

        $purchaseRequest = DB::transaction(function () use ($purchaseRequest, $aggregated) {
            $purchaseRequest->update([
                'status' => 'approved',
                'approved_by' => request()->user()->id,
                'approved_at' => now(),
                'decision_notes' => request('notes'),
            ]);

            foreach ($aggregated as $budgetLineId => $amount) {
                BudgetCommitment::query()->updateOrCreate(
                    [
                        'source_type' => PurchaseRequest::class,
                        'source_id' => $purchaseRequest->id,
                        'budget_line_id' => $budgetLineId,
                    ],
                    [
                        'reference' => $purchaseRequest->pr_number,
                        'amount' => $amount,
                        'status' => 'open',
                        'created_by' => request()->user()->id,
                    ],
                );
            }

            return $purchaseRequest->fresh()->load($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase request approved dan budget commitment dibuat.',
            'data' => $this->format($purchaseRequest),
        ]);
    }

    public function reject(PurchaseRequest $purchaseRequest): JsonResponse
    {
        if (! in_array($purchaseRequest->status, ['submitted', 'approved'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Purchase request hanya dapat direject dari status submitted atau approved.',
            ]);
        }
        app(ApprovalWorkflowService::class)->reject('procurement', $purchaseRequest, request()->user(), (string) request('notes', 'Rejected'));

        $purchaseRequest = DB::transaction(function () use ($purchaseRequest) {
            $purchaseRequest->update([
                'status' => 'draft',
                'rejected_by' => request()->user()->id,
                'rejected_at' => now(),
                'decision_notes' => request('notes'),
            ]);
            $this->releaseCommitments($purchaseRequest, 'cancelled');

            return $purchaseRequest->fresh()->load($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase request dikembalikan ke requester untuk diperbaiki.',
            'data' => $this->format($purchaseRequest),
        ]);
    }

    public function cancel(Request $request, PurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->authorizeScope($request, $purchaseRequest);

        if (! in_array($purchaseRequest->status, ['draft', 'submitted', 'approved'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Purchase request tidak dapat dibatalkan dari status saat ini.',
            ]);
        }

        $purchaseRequest = DB::transaction(function () use ($purchaseRequest) {
            $rfqIds = $purchaseRequest->rfqs()->pluck('id');
            $cbaQuery = ComparativeBidAnalysis::query()->where(function ($query) use ($purchaseRequest, $rfqIds) {
                $query->where('purchase_request_id', $purchaseRequest->id);
                if ($rfqIds->isNotEmpty()) {
                    $query->orWhereIn('rfq_id', $rfqIds);
                }
            });
            $cbas = $cbaQuery->get();
            $cbaIds = $cbas->pluck('id')->all();

            $purchaseOrders = PurchaseOrder::query()
                ->where(function ($query) use ($purchaseRequest, $rfqIds, $cbaIds) {
                    $query->where('purchase_request_id', $purchaseRequest->id);
                    if ($rfqIds->isNotEmpty()) {
                        $query->orWhereIn('rfq_id', $rfqIds);
                    }
                    if ($cbaIds) {
                        $query->orWhereIn('cba_id', $cbaIds);
                    }
                })
                ->get();
            $purchaseOrderIds = $purchaseOrders->pluck('id')->all();

            $contracts = $purchaseRequest->contracts()->withoutGlobalScope('fiscal_year_context')->get();
            $contractIds = $contracts->pluck('id')->all();

            $goodsReceipts = collect();
            if ($purchaseOrderIds || $contractIds) {
                $goodsReceipts = GoodsReceipt::withoutGlobalScope('fiscal_year_context')
                    ->where(function ($query) use ($purchaseOrderIds, $contractIds) {
                        if ($purchaseOrderIds) {
                            $query->whereIn('purchase_order_id', $purchaseOrderIds);
                        }
                        if ($contractIds) {
                            $query->orWhereIn('contract_id', $contractIds);
                        }
                    })
                    ->where('status', '!=', 'cancelled')
                    ->get();
            }
            $goodsReceiptIds = $goodsReceipts->pluck('id')->all();

            $supplierInvoices = SupplierInvoice::withoutGlobalScope('fiscal_year_context')
                ->where(function ($query) use ($purchaseRequest, $purchaseOrderIds, $contractIds, $goodsReceiptIds) {
                    $query->where('purchase_request_id', $purchaseRequest->id);
                    if ($purchaseOrderIds) {
                        $query->orWhereIn('purchase_order_id', $purchaseOrderIds);
                    }
                    if ($contractIds) {
                        $query->orWhereIn('contract_id', $contractIds);
                    }
                    if ($goodsReceiptIds) {
                        $query->orWhereIn('goods_receipt_id', $goodsReceiptIds);
                    }
                })
                ->where('status', '!=', 'cancelled')
                ->get();

            $protectedInvoice = $supplierInvoices->first(function (SupplierInvoice $invoice) {
                return in_array($invoice->status, ['posted', 'paid'], true) || $invoice->payments()->exists();
            });
            if ($protectedInvoice) {
                throw ValidationException::withMessages([
                    'status' => "PR tidak dapat dibatalkan karena invoice {$protectedInvoice->invoice_number} sudah diposting/dibayar.",
                ]);
            }

            $purchaseRequest->waivers()
                ->where('status', '!=', 'cancelled')
                ->update(['status' => 'cancelled']);
            SupplierContractNotification::withoutGlobalScope('fiscal_year_context')
                ->where(function ($query) use ($purchaseRequest, $purchaseOrderIds, $contractIds) {
                    $query->where('purchase_request_id', $purchaseRequest->id);
                    if ($purchaseOrderIds) {
                        $query->orWhereIn('purchase_order_id', $purchaseOrderIds);
                    }
                    if ($contractIds) {
                        $query->orWhereIn('contract_id', $contractIds);
                    }
                })
                ->where('status', '!=', 'cancelled')
                ->update(['status' => 'cancelled']);
            $supplierInvoiceIds = $supplierInvoices->pluck('id')->all();
            if ($supplierInvoiceIds) {
                SupplierInvoice::withoutGlobalScope('fiscal_year_context')->whereIn('id', $supplierInvoiceIds)->update(['status' => 'cancelled']);
            }
            if ($goodsReceiptIds) {
                GoodsReceipt::withoutGlobalScope('fiscal_year_context')->whereIn('id', $goodsReceiptIds)->update(['status' => 'cancelled']);
            }
            if ($purchaseOrderIds) {
                PurchaseOrder::withoutGlobalScope('fiscal_year_context')->whereIn('id', $purchaseOrderIds)->update(['status' => 'cancelled']);
            }
            if ($contractIds) {
                \App\Models\Procurement\Contract::withoutGlobalScope('fiscal_year_context')
                    ->whereIn('id', $contractIds)
                    ->whereNotIn('status', ['terminated'])
                    ->update(['status' => 'terminated']);
            }
            $purchaseRequest->rfqs()
                ->where('status', '!=', 'cancelled')
                ->update(['status' => 'cancelled']);
            if ($rfqIds->isNotEmpty()) {
                VendorQuotation::query()
                    ->whereIn('rfq_id', $rfqIds)
                    ->where('status', '!=', 'rejected')
                    ->update(['status' => 'rejected']);
            }
            $cbaIds = $cbas->pluck('id')->filter()->values();
            if ($cbaIds->isNotEmpty()) {
                VendorQuotation::query()
                    ->whereIn('cba_id', $cbaIds)
                    ->where('status', '!=', 'rejected')
                    ->update(['status' => 'rejected']);
            }
            $cbas->each(function (ComparativeBidAnalysis $cba) {
                $remarks = trim((string) $cba->remarks);
                if (! str_contains($remarks, 'PR dibatalkan')) {
                    $remarks = trim($remarks."\nPR dibatalkan; CBA ditutup otomatis.");
                }
                $cba->update(['status' => 'rejected', 'remarks' => $remarks]);
            });

            $purchaseRequest->update([
                'status' => 'cancelled',
                'decision_notes' => request('notes'),
            ]);
            $this->releaseCommitments($purchaseRequest, 'cancelled');

            return $purchaseRequest->fresh()->load($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase request dan seluruh proses procurement terkait berhasil dibatalkan.',
            'data' => $this->format($purchaseRequest),
        ]);
    }

    private function formatIdr(float $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
    }

    private function validatePayload(Request $request, ?PurchaseRequest $purchaseRequest = null): array
    {
        $payload = $request->validate([
            'pr_number' => ['nullable', 'string', 'max:40', 'unique:purchase_requests,pr_number,'.($purchaseRequest?->id ?? 'NULL').',id'],
            'request_date' => ['required', 'date'],
            'required_date' => ['nullable', 'date', 'after_or_equal:request_date'],
            'country' => ['nullable', 'string', 'max:100'],
            'office' => ['nullable', 'string', 'max:100'],
            'requester_name' => ['nullable', 'string', 'max:150'],
            'requester_program' => ['nullable', 'string', 'max:150'],
            'requester_email' => ['nullable', 'email', 'max:150'],
            'requester_phone' => ['nullable', 'string', 'max:50'],
            'requester_address' => ['nullable', 'string', 'max:2000'],
            'destination' => ['nullable', 'string', 'max:255'],
            'donor_name' => ['nullable', 'string', 'max:255'],
            'delivery_method' => ['nullable', 'in:air,sea,hand_carry,road,courier,pickup'],
            'requirements' => ['nullable', 'string', 'max:5000'],
            'preferred_incoterm' => ['nullable', 'string', 'max:20'],
            'shipping_requirements' => ['nullable', 'string', 'max:5000'],
            'requester_id' => ['nullable', 'integer', 'exists:users,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'vendor_ids' => ['nullable', 'array'],
            'vendor_ids.*' => ['integer', 'distinct', 'exists:vendors,id'],
            'justification' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.budget_line_id' => ['required', 'integer', 'exists:budget_lines,id'],
            'lines.*.procurement_item_id' => ['nullable', 'integer', 'exists:procurement_items,id'],
            'lines.*.item_type' => ['required', 'in:goods,service,hotel'],
            'lines.*.item_description' => ['nullable', 'string', 'max:255'],
            'lines.*.account_code' => ['nullable', 'string', 'max:50'],
            'lines.*.budget_code' => ['nullable', 'string', 'max:100'],
            'lines.*.source_of_fund' => ['nullable', 'string', 'max:255'],
            'lines.*.unit' => ['nullable', 'string', 'max:50'],
            'lines.*.currency' => ['nullable', 'string', 'max:10'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0.01'],
        ]);

        foreach ($payload['lines'] as $index => $line) {
            $budgetLine = BudgetLine::withoutGlobalScope('fiscal_year_context')
                ->with(['glAccount:id,code,name', 'currency:id,code,name', 'grantAgreement' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'), 'grantAgreement.donor:id,code,name'])
                ->findOrFail($line['budget_line_id']);
            if (! empty($payload['project_id']) && $budgetLine->project_id && (int) $budgetLine->project_id !== (int) $payload['project_id']) {
                throw ValidationException::withMessages([
                    "lines.{$index}.budget_line_id" => 'Budget line harus berasal dari project yang dipilih.',
                ]);
            }
            if (! empty($line['procurement_item_id'])) {
                $item = ProcurementItem::query()
                    ->where('is_active', true)
                    ->findOrFail($line['procurement_item_id']);
                if (blank($line['item_description'])) {
                    $payload['lines'][$index]['item_description'] = $item->name;
                }
            }
            if (blank($payload['lines'][$index]['item_description'] ?? null)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.item_description" => 'Select an item or service from the master data, or enter an item description.',
                ]);
            }
            $quantity = round((float) $line['quantity'], 2);
            $unitPrice = round((float) $line['unit_price'], 2);
            $payload['lines'][$index]['quantity'] = $quantity;
            $payload['lines'][$index]['unit_price'] = $unitPrice;
            $payload['lines'][$index]['account_code'] = trim((string) ($line['account_code'] ?? '')) ?: $budgetLine->glAccount?->code;
            $payload['lines'][$index]['budget_code'] = trim((string) ($line['budget_code'] ?? '')) ?: $budgetLine->line_code;
            $payload['lines'][$index]['source_of_fund'] = trim((string) ($line['source_of_fund'] ?? ''))
                ?: ($budgetLine->grantAgreement?->donor?->name ?: $budgetLine->grantAgreement?->agreement_name);
            $payload['lines'][$index]['unit'] = trim((string) ($line['unit'] ?? '')) ?: null;
            $payload['lines'][$index]['currency'] = strtoupper(trim((string) ($line['currency'] ?? '')) ?: ($budgetLine->currency?->code ?: 'IDR'));
            $payload['lines'][$index]['total_amount'] = round($quantity * $unitPrice, 2);
            $payload['lines'][$index]['line_order'] = $index + 1;
        }

        $payload['vendor_ids'] = collect($payload['vendor_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $total = round((float) collect($payload['lines'])->sum('total_amount'), 2);
        if ($total <= ProcurementPolicyService::TIER_1_MAX) {
            throw ValidationException::withMessages([
                'lines' => 'Nominal 0 – Rp 2.000.000 menggunakan Direct Receipt / Invoice (Cash / EBT), tanpa Purchase Request.',
            ]);
        }

        $policy = app(ProcurementPolicyService::class)->resolve($total);
        $requiredVendorCount = (int) $policy['min_quotes'];
        if ($payload['vendor_ids'] !== [] && count($payload['vendor_ids']) < $requiredVendorCount) {
            throw ValidationException::withMessages([
                'vendor_ids' => "Nominal PR ini membutuhkan minimal {$requiredVendorCount} vendor quotation berbeda.",
            ]);
        }

        // The Business Justification input is intentionally no longer shown
        // on the PR form. Keep the legacy non-null database column populated
        // with a concise summary derived from the requested goods/services.
        if (blank($payload['justification'] ?? null)) {
            $descriptions = collect($payload['lines'])
                ->pluck('item_description')
                ->filter()
                ->unique()
                ->take(3)
                ->implode(', ');
            $payload['justification'] = $descriptions !== ''
                ? 'Purchase request: '.$descriptions
                : 'Purchase request';
        }

        return $payload;
    }

    private function hydrateTemplateFields(array $payload): array
    {
        if (! empty($payload['project_id'])) {
            $project = Project::withoutGlobalScope('fiscal_year_context')
                ->with(['program:id,code,name', 'grantAgreement' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'), 'grantAgreement.donor:id,code,name'])
                ->findOrFail($payload['project_id']);
            $payload['requester_program'] = trim((string) ($payload['requester_program'] ?? '')) ?: $project->program?->name;
            $payload['donor_name'] = trim((string) ($payload['donor_name'] ?? '')) ?: $project->grantAgreement?->donor?->name;
        }

        return $payload;
    }

    private function isProcurementStaff(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        return $user->hasAnyPermission([
            'procurement.po.create',
            'procurement.po.approve',
            'procurement.rfq.create',
            'procurement.cba.create',
            'procurement.pr.approve',
            'procurement.grn.create',
            'procurement.invoice.create',
            'procurement.invoice.match',
        ]) || in_array($user->role?->slug, ['super-admin', 'procurement-officer', 'procurement-manager', 'finance-manager'], true);
    }

    private function canAccessAll(Request $request): bool
    {
        return $this->isProcurementStaff($request);
    }

    private function canEditAsProcurement(Request $request): bool
    {
        return $request->user()->hasAnyPermission([
            'procurement.pr.update',
            'procurement.po.create',
            'procurement.rfq.create',
            'procurement.cba.create',
        ]);
    }

    private function authorizeScope(Request $request, PurchaseRequest $purchaseRequest): void
    {
        if ($this->canAccessAll($request) || (int) $purchaseRequest->requester_id === (int) $request->user()->id) {
            return;
        }
        $progress = app(ApprovalWorkflowService::class)->progressFor('procurement', $purchaseRequest, $request->user());
        if (($progress['can_approve'] ?? false) === true) {
            return;
        }
        abort(Response::HTTP_FORBIDDEN, 'Tidak boleh mengakses purchase request user lain.');
    }

    private function syncLines(PurchaseRequest $purchaseRequest, array $lines): void
    {
        foreach ($lines as $line) {
            $purchaseRequest->lines()->create($line);
        }
    }

    private function transition(PurchaseRequest $purchaseRequest, string $from, string $to, array $extra, string $message): JsonResponse
    {
        if ($purchaseRequest->status !== $from) {
            throw ValidationException::withMessages([
                'status' => "Purchase request harus berstatus {$from} untuk aksi ini.",
            ]);
        }

        $purchaseRequest->update([
            'status' => $to,
            ...$extra,
        ]);

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $this->format($purchaseRequest->fresh()->load($this->with)),
        ]);
    }

    private function releaseCommitments(PurchaseRequest $purchaseRequest, string $status): void
    {
        BudgetCommitment::query()
            ->where('source_type', PurchaseRequest::class)
            ->where('source_id', $purchaseRequest->id)
            ->where('status', 'open')
            ->update([
                'status' => $status,
                'released_by' => request()->user()->id,
                'released_at' => now(),
            ]);
    }

    private function nextNumber(): string
    {
        $datePrefix = 'PR-' . now()->format('Ymd') . '-';

        $latest = PurchaseRequest::withoutGlobalScope('fiscal_year_context')
            ->withTrashed()
            ->where('pr_number', 'LIKE', $datePrefix . '%')
            ->orderByDesc('id')
            ->value('pr_number');

        $nextSeq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        $candidate = $datePrefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);

        while (PurchaseRequest::withoutGlobalScope('fiscal_year_context')->withTrashed()->where('pr_number', $candidate)->exists()) {
            $nextSeq++;
            $candidate = $datePrefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function procurementChecklist(PurchaseRequest $purchaseRequest): array
    {
        $total = (float) $purchaseRequest->total_amount;
        $types = $purchaseRequest->lines
            ->map(fn ($line) => strtolower((string) ($line->item_type ?: $line->procurementItem?->item_type ?: 'goods')))
            ->unique()
            ->values()
            ->all();

        $isCompleted = $purchaseRequest->status === 'cancelled'
            || $purchaseRequest->supplierInvoices->contains(fn ($inv) => in_array($inv->status, ['paid', 'posted'], true))
            || $purchaseRequest->contracts->contains(fn ($contract) => $contract->status === 'completed');

        return app(ProcurementPolicyService::class)->resolve(
            $total,
            $types,
            $purchaseRequest->request_date ?: $purchaseRequest->created_at,
            $isCompleted,
        );
    }

    private function procurementRouteLabel(PurchaseRequest $purchaseRequest, array $checklist): string
    {
        if ($purchaseRequest->procurement_route === 'waiver') {
            return 'Waiver · Justification · Approval Pengurus · EBT';
        }
        if ($checklist['route'] === 'direct_receipt' && ! $purchaseRequest->procurement_route) {
            return 'Direct · Receipt/Invoice · Cash/EBT';
        }
        if ($checklist['route'] === 'direct_single_quote') {
            return 'Direct · Single Quote · PO/Contract · EBT';
        }
        if ($checklist['route'] === 'rfq_three_quotations_cba') {
            return 'Limited Tender · Min. 3 Quotations · CBA · RFQ · EBT';
        }
        if ($checklist['route'] === 'limited_tender_three_quotations') {
            return 'Limited Tender · Min. 3 Quotations · PO/Contract · EBT';
        }

        return match ($purchaseRequest->procurement_route) {
            'cba', 'rfq' => match ($checklist['route']) {
                'open_tender_cba' => 'Open Tender · Min. 5 Quotations · CBA (5 Committee) · RFQ · EBT',
                'rfq_five_quotations_cba' => 'Limited Tender · Min. 5 Quotations · CBA · RFQ · EBT',
                'rfq_three_quotations_cba' => 'Limited Tender · Min. 3 Quotations · CBA · RFQ · EBT',
                default => 'Direct · Single Quote · PO/Contract · EBT',
            },
            'direct_po' => 'Direct PO / PO Contract · EBT',
            'direct_receipt' => 'Direct · Receipt/Invoice · Cash/EBT',
            default => match ($checklist['route']) {
                'rfq_three_quotations_cba' => 'Limited Tender · Min. 3 Quotations · CBA · RFQ · EBT',
                'rfq_five_quotations_cba' => 'Limited Tender · Min. 5 Quotations · CBA · RFQ · EBT',
                default => 'Open Tender · Min. 5 Quotations · CBA (5 Committee) · RFQ · EBT',
            },
        };
    }

    private function format(PurchaseRequest $purchaseRequest): array
    {
        $purchaseRequest->loadMissing($this->with);
        $checklist = $this->procurementChecklist($purchaseRequest);

        return [
            'id' => $purchaseRequest->id,
            'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
            'fiscal_year' => $purchaseRequest->fiscalYear?->only(['id', 'year', 'name']),
            'pr_number' => $purchaseRequest->pr_number,
            'request_date' => $purchaseRequest->request_date?->toDateString(),
            'required_date' => $purchaseRequest->required_date?->toDateString(),
            'country' => $purchaseRequest->country,
            'office' => $purchaseRequest->office,
            'requester_id' => $purchaseRequest->requester_id,
            'requester_name' => $purchaseRequest->requester_name ?: $purchaseRequest->requester?->name,
            'requester_program' => $purchaseRequest->requester_program ?: $purchaseRequest->project?->program?->name,
            'requester_email' => $purchaseRequest->requester_email ?: $purchaseRequest->requester?->email,
            'requester_phone' => $purchaseRequest->requester_phone,
            'requester_position' => $purchaseRequest->requester?->employee?->position ?: $purchaseRequest->requester?->employee?->positionMaster?->name,
            'requester_signature_url' => $purchaseRequest->requester?->employee?->signature_path ? url($purchaseRequest->requester->employee->signature_path) : null,
            'requester_address' => $purchaseRequest->requester_address,
            'destination' => $purchaseRequest->destination,
            'donor_name' => $purchaseRequest->donor_name ?: $purchaseRequest->project?->grantAgreement?->donor?->name,
            'delivery_method' => $purchaseRequest->delivery_method,
            'requirements' => $purchaseRequest->requirements,
            'preferred_incoterm' => $purchaseRequest->preferred_incoterm,
            'shipping_requirements' => $purchaseRequest->shipping_requirements,
            'department_id' => $purchaseRequest->department_id,
            'department_name' => $purchaseRequest->department?->name,
            'project_id' => $purchaseRequest->project_id,
            'project_name' => $purchaseRequest->project?->name,
            'relation_no' => $purchaseRequest->project?->relation_no,
            'grant_name' => $purchaseRequest->project?->grantAgreement?->agreement_name,
            'vendor_id' => $purchaseRequest->vendor_id,
            'vendor_ids' => $purchaseRequest->vendor_ids ?: ($purchaseRequest->vendor_id ? [$purchaseRequest->vendor_id] : []),
            'vendor_name' => $purchaseRequest->vendor?->name,
            'vendor' => $purchaseRequest->vendor ? [
                'id' => $purchaseRequest->vendor->id,
                'code' => $purchaseRequest->vendor->code,
                'name' => $purchaseRequest->vendor->name,
                'contact_person' => $purchaseRequest->vendor->contact_person,
                'contact_person_title' => $purchaseRequest->vendor->contact_person_title,
                'email' => $purchaseRequest->vendor->email,
                'phone' => $purchaseRequest->vendor->phone,
                'address' => $purchaseRequest->vendor->address,
            ] : null,
            'justification' => $purchaseRequest->justification,
            'status' => $purchaseRequest->status,
            'procurement_route' => $purchaseRequest->procurement_route,
            'procurement_checklist' => $checklist,
            'procurement_route_label' => $this->procurementRouteLabel($purchaseRequest, $checklist),
            'rfqs' => $purchaseRequest->rfqs->map(fn ($rfq) => [
                'id' => $rfq->id,
                'cba_id' => $rfq->cba_id ?? $rfq->cba?->id,
                'rfq_number' => $rfq->rfq_number,
                'status' => $rfq->status,
                'quotation_count' => $rfq->quotations->count(),
                'document_count' => $rfq->quotations->whereNotNull('attachment_path')->count(),
                'cba_status' => $rfq->cba?->status,
            ])->values(),
            'cbas' => $purchaseRequest->cbas->map(fn ($cba) => [
                'id' => $cba->id,
                'rfq_id' => $cba->rfq_id,
                'cba_number' => $cba->cba_number,
                'status' => $cba->status,
                'selected_vendor_id' => $cba->selected_vendor_id,
                'selected_quotation_id' => $cba->selected_quotation_id,
                'is_complete' => (bool) ($cba->selected_quotation_id && $cba->quotations->count() >= (int) ($checklist['min_quotes'] ?? 0)),
                'quotation_count' => $cba->quotations->count(),
                'document_count' => $cba->quotations->whereNotNull('attachment_path')->count(),
            ])->values(),
            'purchase_orders' => $purchaseRequest->purchaseOrders->map(fn ($po) => [
                'id' => $po->id,
                'purchase_request_id' => $po->purchase_request_id,
                'po_number' => $po->po_number,
                'status' => $po->status,
                'approved_at' => $po->approved_at?->toISOString(),
                'goods_receipts' => $po->goodsReceipts->map(fn ($grn) => [
                    'id' => $grn->id,
                    'grn_number' => $grn->grn_number,
                    'status' => $grn->status,
                ])->values(),
            ])->values(),
            'contracts' => $purchaseRequest->contracts->map(fn ($contract) => [
                'id' => $contract->id,
                'contract_number' => $contract->contract_number,
                'status' => $contract->status,
                'total_value' => $contract->total_value,
                'payment_method' => $contract->payment_method,
            ])->values(),
            'scns' => $purchaseRequest->scns
                ->concat($purchaseRequest->purchaseOrders->flatMap(fn ($po) => $po->scns ?? collect()))
                ->concat($purchaseRequest->contracts->flatMap(fn ($contract) => $contract->scns ?? collect()))
                ->unique('id')
                ->filter(fn ($scn) => ! $scn->is_consultant_deliverable && strtolower((string) $scn->status) !== 'cancelled')
                ->map(fn ($scn) => [
                    'id' => $scn->id,
                    'scn_number' => $scn->scn_number,
                    'status' => $scn->status,
                    'issued_at' => $scn->issued_at?->toISOString(),
                ])->values(),
            'supplier_invoices' => $purchaseRequest->supplierInvoices->map(fn ($invoice) => [
                'id' => $invoice->id,
                'purchase_order_id' => $invoice->purchase_order_id,
                'contract_id' => $invoice->contract_id,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'match_status' => $invoice->match_status,
                'total_amount' => $invoice->total_amount,
            ])->values(),
            'waiver_status' => $purchaseRequest->waivers->sortByDesc('id')->first()?->status,
            'approval_progress' => app(ApprovalWorkflowService::class)->progressFor('procurement', $purchaseRequest, request()->user()),
            'decision_notes' => $purchaseRequest->decision_notes,
            'total_amount' => $purchaseRequest->total_amount,
            'lines' => $purchaseRequest->lines->map(fn ($line) => [
                'id' => $line->id,
                'budget_line_id' => $line->budget_line_id,
                'budget_line_code' => $line->budgetLine?->line_code,
                'budget_line_description' => $line->budgetLine?->description,
                'procurement_item_id' => $line->procurement_item_id,
                'procurement_item_code' => $line->procurementItem?->code,
                'procurement_item_name' => $line->procurementItem?->name,
                'item_type' => $line->item_type ?: $line->procurementItem?->item_type ?: 'goods',
                'unit_of_measure' => $line->procurementItem?->unitOfMeasure?->name,
                'item_description' => $line->item_description,
                'account_code' => $line->account_code ?: $line->budgetLine?->glAccount?->code,
                'budget_code' => $line->budget_code ?: $line->budgetLine?->line_code,
                'source_of_fund' => $line->source_of_fund ?: ($line->budgetLine?->grantAgreement?->donor?->name ?: $line->budgetLine?->grantAgreement?->agreement_name),
                'unit' => $line->unit ?: $line->procurementItem?->unitOfMeasure?->name,
                'currency' => $line->currency ?: ($line->budgetLine?->currency?->code ?: 'IDR'),
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'total_amount' => $line->total_amount,
                'line_order' => $line->line_order,
            ])->values(),
            'submitted_at' => $purchaseRequest->submitted_at?->toISOString(),
            'submitted_by_name' => $purchaseRequest->submittedBy?->name,
            'approved_at' => $purchaseRequest->approved_at?->toISOString(),
            'approved_by_name' => $purchaseRequest->approvedBy?->name,
            'rejected_at' => $purchaseRequest->rejected_at?->toISOString(),
            'created_at' => $purchaseRequest->created_at?->toISOString(),
        ];
    }
}
