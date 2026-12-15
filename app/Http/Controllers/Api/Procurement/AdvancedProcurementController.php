<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Master\Employee;
use App\Models\Procurement\ComparativeBidAnalysis;
use App\Models\Procurement\Contract;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\Rfq;
use App\Models\Procurement\VendorQuotation;
use App\Services\Approval\ApprovalWorkflowService;
use App\Services\Procurement\ProcurementPolicyService;
use App\Services\Rbac\DataScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AdvancedProcurementController extends Controller
{
    private function procurementThreshold(float $amount, ?PurchaseRequest $purchaseRequest = null): array
    {
        $itemTypes = $purchaseRequest?->lines
            ?->map(fn ($line) => strtolower((string) ($line->item_type ?: 'goods')))
            ->all() ?? [];
        $referenceDate = $purchaseRequest?->request_date ?: $purchaseRequest?->created_at;
        $isCompleted = $purchaseRequest ? $purchaseRequest->status === 'cancelled' : false;

        return app(ProcurementPolicyService::class)->resolve($amount, $itemTypes, $referenceDate, $isCompleted);
    }

    private function canAccessAllProcurement($user): bool
    {
        return app(DataScopeService::class)->canAccessAll($user)
            || in_array($user?->role?->slug, ['procurement-officer', 'procurement-manager'], true);
    }

    public function rfqs(Request $request): JsonResponse
    {
        $query = $this->rfqListingQuery($request);
        if (! $this->canAccessAllProcurement($request->user())) {
            app(DataScopeService::class)->applyRelatedProjectScope($query, $request->user(), 'created_by', 'purchaseRequest');
        }

        return $this->rfqResponse($query, $request);
    }

    public function cbas(Request $request): JsonResponse
    {
        $user = $request->user();
        $hasViewPermission = $user->hasPermission('procurement.cba.view');
        $canAccessAll = $this->canAccessAllProcurement($user);
        $assignedCbaIds = ($hasViewPermission && $canAccessAll)
            ? []
            : array_values(array_unique(array_merge(
                app(ApprovalWorkflowService::class)->assignedApprovableIdsFor($user, 'cba', ComparativeBidAnalysis::class),
                $this->panelistCbaIdsFor($user),
            )));

        if (! $hasViewPermission && $assignedCbaIds === []) {
            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 10, 'total' => 0],
            ]);
        }

        $cbaQuery = ComparativeBidAnalysis::with([
            'purchaseRequest.lines',
            'purchaseRequest.project:id,name',
            'purchaseRequest.vendor:id,code,name',
            'vendors:id,code,name,address',
            'quotations.vendor:id,code,name,address',
            'selectedVendor:id,code,name,address',
            'selectedQuotation.vendor:id,code,name,address',
            'rfq.purchaseRequest.lines',
            'rfq.purchaseRequest.project:id,name',
            'rfq.vendors:id,code,name,address',
            'rfq.quotations.vendor:id,code,name,address',
            'formalRfq.vendors:id,code,name,address',
            'formalRfq.quotations.vendor:id,code,name,address',
        ])
            ->when(! $hasViewPermission, fn ($q) => $q->whereIn('id', $assignedCbaIds))
            ->when($request->filled('fiscal_year_id'), function ($q) use ($request) {
                $fy = (int) $request->query('fiscal_year_id');
                $q->where(function ($sub) use ($fy) {
                    $sub->whereHas('purchaseRequest', fn ($pr) => $pr->where('fiscal_year_id', $fy))
                        ->orWhereHas('rfq', fn ($rfq) => $rfq->where('fiscal_year_id', $fy));
                });
            });

        $cbaQuery = $request->query('sort') === 'oldest' ? $cbaQuery->oldest('id') : $cbaQuery->latest('id');
        if ($hasViewPermission && ! $canAccessAll) {
            $projectIds = app(DataScopeService::class)->accessibleProjectIds($user);
            $cbaQuery->where(function ($scope) use ($user, $projectIds, $assignedCbaIds) {
                $scope->where('created_by', $user->id);
                if ($projectIds !== []) {
                    $scope->orWhereHas('purchaseRequest', fn ($pr) => $pr->whereIn('project_id', $projectIds))
                        ->orWhereHas('rfq.purchaseRequest', fn ($pr) => $pr->whereIn('project_id', $projectIds));
                }
                if ($assignedCbaIds !== []) {
                    $scope->orWhereIn('id', $assignedCbaIds);
                }
            });
        }
        $cbaQuery->when($request->filled('search'), function ($q) use ($request) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $q->where(function ($sub) use ($term) {
                $sub->where('cba_number', 'like', $term)
                    ->orWhereHas('purchaseRequest', fn ($pr) => $pr->where('pr_number', 'like', $term)->orWhere('justification', 'like', $term))
                    ->orWhereHas('formalRfq', fn ($rfq) => $rfq->where('rfq_number', 'like', $term));
            });
        })->when($request->query('status') === 'completed', fn ($q) => $q->where('status', 'approved'))
            ->when($request->query('status') === 'pending', fn ($q) => $q->where('status', '!=', 'approved'));

        $cbaRows = $cbaQuery->get()->map(fn (ComparativeBidAnalysis $cba) => $this->formatCbaRow($cba));

        $coveredRfqIds = $cbaRows->pluck('rfq_id')->filter()->values()->all();
        $legacyRfqs = collect();
        if ($hasViewPermission && ! $request->filled('search') && ! $request->filled('status')) {
            $legacyRfqs = $this->rfqListingQuery($request)
                ->whereHas('quotations')
                ->whereDoesntHave('cba')
                ->when($coveredRfqIds !== [], fn ($q) => $q->whereNotIn('id', $coveredRfqIds))
                ->latest('id')
                ->get()
                ->filter(function (Rfq $rfq) {
                    $policy = $this->procurementThreshold((float) ($rfq->purchaseRequest?->total_amount ?? 0), $rfq->purchaseRequest);

                    return (bool) ($policy['requires_cba'] ?? false);
                })
                ->map(fn (Rfq $rfq) => $this->formatRfq($rfq));
        }

        $allItems = $cbaRows->concat($legacyRfqs)->values();
        $total = $allItems->count();
        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min(100, max(1, (int) $request->query('per_page', 10)));
            $page = max(1, (int) $request->query('page', 1));
            $items = $allItems->forPage($page, $perPage)->values();
            $meta = [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ];
        } else {
            $items = $allItems;
            $meta = [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => max(1, $total),
                'total' => $total,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => $meta,
        ]);
    }

    public function showCba(Request $request, ComparativeBidAnalysis $cba): JsonResponse
    {
        $cba->load([
            'purchaseRequest.lines',
            'purchaseRequest.project:id,name',
            'purchaseRequest.vendor:id,code,name',
            'vendors:id,code,name,address',
            'quotations.vendor:id,code,name,address',
            'selectedVendor:id,code,name,address',
            'selectedQuotation.vendor:id,code,name,address',
            'rfq.purchaseRequest.lines',
            'rfq.purchaseRequest.project:id,name',
            'rfq.vendors:id,code,name,address',
            'rfq.quotations.vendor:id,code,name,address',
            'formalRfq.vendors:id,code,name,address',
            'formalRfq.quotations.vendor:id,code,name,address',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->formatCbaRow($cba),
        ]);
    }

    public function showRfq(Request $request, Rfq $rfq): JsonResponse
    {
        $rfq->load([
            'purchaseRequest.lines',
            'purchaseRequest.project:id,name',
            'purchaseRequest.vendor:id,code,name',
            'vendors:id,code,name,address',
            'quotations.vendor:id,code,name,address',
            'cba.selectedVendor:id,code,name',
            'cba.selectedQuotation.vendor:id,code,name',
            'sourceCba.selectedVendor:id,code,name',
            'sourceCba.selectedQuotation.vendor:id,code,name',
            'sourceCba.quotations.vendor:id,code,name,address',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->formatRfq($rfq),
        ]);
    }

    private function rfqResponse(Builder $query, Request $request): JsonResponse
    {
        $query = $request->query('sort') === 'oldest' ? $query->oldest('id') : $query->latest('id');
        $rows = $request->has('page') || $request->has('per_page')
            ? $query->paginate(min(100, max(1, (int) $request->query('per_page', 10))))
            : null;
        $items = $rows ? $rows->items() : $query->get();

        return response()->json([
            'success' => true,
            'data' => collect($items)->map(fn (Rfq $rfq) => $this->formatRfq($rfq)),
            'meta' => $rows ? [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ] : null,
        ]);
    }

    private function rfqListingQuery(Request $request): Builder
    {
        return Rfq::with([
            'purchaseRequest.lines',
            'purchaseRequest.project:id,name',
            'purchaseRequest.vendor:id,code,name',
            'vendors:id,code,name,address',
            'quotations.vendor:id,code,name,address',
            'cba.selectedVendor:id,code,name,address',
            'cba.selectedQuotation.vendor:id,code,name,address',
            'sourceCba.selectedVendor:id,code,name,address',
            'sourceCba.selectedQuotation.vendor:id,code,name,address',
            'sourceCba.vendors:id,code,name,address',
            'sourceCba.quotations.vendor:id,code,name,address',
        ])->when($request->filled('fiscal_year_id'), fn ($query) => $query->where('fiscal_year_id', (int) $request->query('fiscal_year_id')));
    }

    /**
     * Step 2 (Tier 3-6, > Rp 10 jt): Create or update CBA directly from an Approved PR BEFORE RFQ.
     */
    public function createCbaFromPurchaseRequest(PurchaseRequest $purchaseRequest, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'CBA hanya dapat dibuat dari Purchase Request berstatus approved.']);
        }
        if ($purchaseRequest->procurement_route && ! in_array($purchaseRequest->procurement_route, ['cba', 'rfq'], true)) {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini sudah menggunakan jalur procurement lain.']);
        }

        $purchaseRequest->loadMissing('lines');
        $policy = $this->procurementThreshold((float) $purchaseRequest->total_amount, $purchaseRequest);
        if (! $policy['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Nominal PR ini (≤ Rp 10.000.000) tidak menggunakan CBA; lanjutkan langsung melalui RFQ / Direct Receipt.']);
        }

        $existingCba = $this->findActiveCbaForPr($purchaseRequest);
        if ($existingCba && $existingCba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'CBA yang sudah disetujui/ditolak tidak dapat diubah lagi.']);
        }

        $data = $request->validate([
            'analysis_date' => ['required', 'date'],
            'vendor_ids' => [$existingCba ? 'nullable' : 'required', 'array', 'min:1'],
            'vendor_ids.*' => ['integer', 'exists:vendors,id'],
            'selected_vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'selected_quotation_id' => ['nullable', 'integer', 'exists:vendor_quotations,id'],
            'selection_reason' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'bidding_results' => ['nullable', 'string'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_by_position' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_position' => ['nullable', 'string', 'max:120'],
            'panelist_1_name' => ['nullable', 'string', 'max:120'],
            'panelist_1_position' => ['nullable', 'string', 'max:120'],
            'panelist_2_name' => ['nullable', 'string', 'max:120'],
            'panelist_2_position' => ['nullable', 'string', 'max:120'],
            'panelist_3_name' => ['nullable', 'string', 'max:120'],
            'panelist_3_position' => ['nullable', 'string', 'max:120'],
            'panelist_4_name' => ['nullable', 'string', 'max:120'],
            'panelist_4_position' => ['nullable', 'string', 'max:120'],
            'panelist_5_name' => ['nullable', 'string', 'max:120'],
            'panelist_5_position' => ['nullable', 'string', 'max:120'],
            'bid_comparison' => ['nullable', 'array'],
        ]);

        $vendorIds = isset($data['vendor_ids'])
            ? array_values(array_unique(array_map('intval', $data['vendor_ids'])))
            : ($existingCba ? $existingCba->vendors()->pluck('vendors.id')->map(fn ($id) => (int) $id)->all() : []);

        if (count($vendorIds) < $policy['min_quotes']) {
            throw ValidationException::withMessages([
                'vendor_ids' => "CBA membutuhkan minimal {$policy['min_quotes']} vendor kandidat sesuai threshold procurement.",
            ]);
        }

        if ($existingCba && ! empty($data['selected_quotation_id'])) {
            foreach (range(1, 5) as $index) {
                if (blank($data["panelist_{$index}_name"] ?? null)) {
                    $data["panelist_{$index}_name"] = $existingCba["panelist_{$index}_name"];
                }
                if (blank($data["panelist_{$index}_position"] ?? null)) {
                    $data["panelist_{$index}_position"] = $existingCba["panelist_{$index}_position"];
                }
            }
        }

        $panelistNames = $this->validatePanelistPayload($data, $policy);

        $quotation = null;
        if (! empty($data['selected_quotation_id'])) {
            if (! $existingCba) {
                throw ValidationException::withMessages(['status' => 'Simpan CBA, upload seluruh penawaran vendor, dan lengkapi nilai panelis terlebih dahulu sebelum memilih pemenang.']);
            }
            $data['bid_comparison'] = $existingCba->bid_comparison ?? [];
            $quotation = $this->validateAndResolveWinningQuotation($existingCba, $purchaseRequest, $policy, $data, count($panelistNames));
        }

        $cba = DB::transaction(function () use ($purchaseRequest, $existingCba, $vendorIds, $quotation, $data, $request) {
            if (! $purchaseRequest->procurement_route) {
                $purchaseRequest->update(['procurement_route' => 'cba']);
            }

            if ($existingCba) {
                $existingCba->update([
                    'purchase_request_id' => $purchaseRequest->id,
                    'analysis_date' => $data['analysis_date'],
                    'selected_vendor_id' => $quotation ? $quotation->vendor_id : $existingCba->selected_vendor_id,
                    'selected_quotation_id' => $quotation ? $quotation->id : $existingCba->selected_quotation_id,
                    'selection_reason' => array_key_exists('selection_reason', $data) ? $data['selection_reason'] : $existingCba->selection_reason,
                    'remarks' => array_key_exists('remarks', $data) ? $data['remarks'] : $existingCba->remarks,
                    'bidding_results' => array_key_exists('bidding_results', $data) ? $data['bidding_results'] : $existingCba->bidding_results,
                    'prepared_by' => array_key_exists('prepared_by', $data) ? $data['prepared_by'] : $existingCba->prepared_by,
                    'prepared_by_position' => array_key_exists('prepared_by_position', $data) ? $data['prepared_by_position'] : $existingCba->prepared_by_position,
                    'budget_holder_name' => array_key_exists('budget_holder_name', $data) ? $data['budget_holder_name'] : $existingCba->budget_holder_name,
                    'budget_holder_position' => array_key_exists('budget_holder_position', $data) ? $data['budget_holder_position'] : $existingCba->budget_holder_position,
                    'panelist_1_name' => $data['panelist_1_name'] ?? null,
                    'panelist_1_position' => $data['panelist_1_position'] ?? null,
                    'panelist_2_name' => $data['panelist_2_name'] ?? null,
                    'panelist_2_position' => $data['panelist_2_position'] ?? null,
                    'panelist_3_name' => $data['panelist_3_name'] ?? null,
                    'panelist_3_position' => $data['panelist_3_position'] ?? null,
                    'panelist_4_name' => $data['panelist_4_name'] ?? null,
                    'panelist_4_position' => $data['panelist_4_position'] ?? null,
                    'panelist_5_name' => $data['panelist_5_name'] ?? null,
                    'panelist_5_position' => $data['panelist_5_position'] ?? null,
                    'bid_comparison' => $data['bid_comparison'] ?? $existingCba->bid_comparison,
                    'status' => 'draft',
                    'updated_by' => $request->user()->id,
                ]);
                $cba = $existingCba;
            } else {
                $cba = ComparativeBidAnalysis::create([
                    'purchase_request_id' => $purchaseRequest->id,
                    'rfq_id' => null,
                    'cba_number' => $this->nextCbaNumber(),
                    'analysis_date' => $data['analysis_date'],
                    'selected_vendor_id' => null,
                    'selected_quotation_id' => null,
                    'selection_reason' => $data['selection_reason'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'bidding_results' => $data['bidding_results'] ?? null,
                    'prepared_by' => $data['prepared_by'] ?? null,
                    'prepared_by_position' => $data['prepared_by_position'] ?? null,
                    'budget_holder_name' => $data['budget_holder_name'] ?? null,
                    'budget_holder_position' => $data['budget_holder_position'] ?? null,
                    'panelist_1_name' => $data['panelist_1_name'] ?? null,
                    'panelist_1_position' => $data['panelist_1_position'] ?? null,
                    'panelist_2_name' => $data['panelist_2_name'] ?? null,
                    'panelist_2_position' => $data['panelist_2_position'] ?? null,
                    'panelist_3_name' => $data['panelist_3_name'] ?? null,
                    'panelist_3_position' => $data['panelist_3_position'] ?? null,
                    'panelist_4_name' => $data['panelist_4_name'] ?? null,
                    'panelist_4_position' => $data['panelist_4_position'] ?? null,
                    'panelist_5_name' => $data['panelist_5_name'] ?? null,
                    'panelist_5_position' => $data['panelist_5_position'] ?? null,
                    'bid_comparison' => $data['bid_comparison'] ?? null,
                    'status' => 'draft',
                    'created_by' => $request->user()->id,
                ]);
            }

            if (isset($data['vendor_ids'])) {
                $quotedVendorIds = $cba->quotations()->pluck('vendor_id')->map(fn ($id) => (int) $id)->all();
                $syncData = collect($vendorIds)->mapWithKeys(fn ($id) => [
                    $id => ['status' => in_array($id, $quotedVendorIds, true) ? 'responded' : 'invited'],
                ])->all();
                $cba->vendors()->sync($syncData);
            }

            if ($quotation) {
                $this->markWinningQuotation($cba, $quotation);
            }

            return $cba->fresh([
                'purchaseRequest.lines',
                'purchaseRequest.project:id,name',
                'vendors:id,code,name,address',
                'quotations.vendor:id,code,name,address',
                'selectedVendor:id,code,name,address',
                'selectedQuotation.vendor:id,code,name,address',
                'rfq',
                'formalRfq',
            ]);
        });

        if ($quotation && $cba->status === 'draft') {
            $workflow->start(
                'cba',
                $cba,
                (float) ($cba->selectedQuotation?->total_amount ?? $purchaseRequest->total_amount ?? 0),
                $request->user()->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => $quotation ? 'CBA berhasil difinalisasi dan diajukan ke Approval Matrix.' : 'Draft CBA berhasil dibuat. Lanjutkan upload penawaran vendor dan penilaian panelis.',
            'data' => $this->formatCbaRow($cba->fresh([
                'purchaseRequest.lines',
                'purchaseRequest.project:id,name',
                'vendors:id,code,name,address',
                'quotations.vendor:id,code,name,address',
                'selectedVendor:id,code,name,address',
                'selectedQuotation.vendor:id,code,name,address',
                'rfq',
                'formalRfq',
            ])),
        ], Response::HTTP_CREATED);
    }

    /**
     * Upload a vendor quotation (email/letter attachment) directly into a CBA before RFQ.
     */
    public function submitCbaQuotation(ComparativeBidAnalysis $cba, Request $request): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Penawaran vendor hanya dapat ditambahkan saat CBA berstatus draft.']);
        }

        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:vendors,id'],
            'quotation_number' => ['nullable', 'string', 'max:80'],
            'quotation_date' => ['required', 'date'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'terms' => ['nullable', 'string'],
            'delivery_terms' => ['nullable', 'string'],
            'technical_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'financial_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string'],
            'quotation_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
        ]);

        if (! $cba->vendors()->where('vendors.id', $data['vendor_id'])->exists()) {
            throw ValidationException::withMessages(['vendor_id' => 'Vendor belum terdaftar sebagai kandidat pada CBA ini.']);
        }

        if ($cba->quotations()->where('vendor_id', $data['vendor_id'])->exists()) {
            throw ValidationException::withMessages(['vendor_id' => 'Vendor ini sudah memiliki penawaran pada CBA ini. Pilih vendor lain.']);
        }

        $technical = (float) ($data['technical_score'] ?? 0);
        $financial = (float) ($data['financial_score'] ?? 0);
        $document = $request->file('quotation_document');
        $data['attachment_name'] = $document->getClientOriginalName();
        $data['attachment_path'] = $document->store('procurement/quotations', 'public');
        unset($data['quotation_document']);

        $quotation = VendorQuotation::create([
            'cba_id' => $cba->id,
            'rfq_id' => $cba->rfq_id,
            ...$data,
            'currency_code' => $data['currency_code'] ?? 'IDR',
            'technical_score' => $technical,
            'financial_score' => $financial,
            'total_score' => round(($technical * 0.4) + ($financial * 0.6), 2),
            'status' => 'submitted',
            'created_by' => $request->user()->id,
        ]);

        $cba->vendors()->updateExistingPivot($data['vendor_id'], ['status' => 'responded']);

        return response()->json([
            'success' => true,
            'message' => 'Penawaran vendor berhasil dicatat pada CBA.',
            'data' => $this->formatQuotation($quotation->load('vendor:id,code,name,address')),
        ], Response::HTTP_CREATED);
    }

    /**
     * Finalize CBA winner selection & submit to Approval Matrix CBA (with strict completeness check).
     */
    public function finalizeCba(ComparativeBidAnalysis $cba, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'CBA yang sudah disetujui/ditolak tidak dapat difinalisasi ulang.']);
        }

        $pr = $this->resolveCbaPurchaseRequest($cba);
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'CBA belum terhubung ke Purchase Request.']);
        }

        $policy = $this->procurementThreshold((float) $pr->total_amount, $pr);
        $data = $request->validate([
            'analysis_date' => ['nullable', 'date'],
            'selected_quotation_id' => ['required', 'integer', 'exists:vendor_quotations,id'],
            'selection_reason' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'bidding_results' => ['nullable', 'string'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_by_position' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_position' => ['nullable', 'string', 'max:120'],
            'bid_comparison' => ['nullable', 'array'],
        ]);

        $assignedPanelists = count(array_filter(array_map(fn ($i) => $cba->{"panelist_{$i}_name"}, range(1, 5))));
        $quotation = $this->validateAndResolveWinningQuotation($cba, $pr, $policy, $data, $assignedPanelists);

        // Merge non-score bid comparison edits (unit prices / availability) while preserving authoritative panelist_scores
        $mergedComparison = is_array($cba->bid_comparison) ? $cba->bid_comparison : [];
        if (isset($data['bid_comparison']) && is_array($data['bid_comparison'])) {
            foreach ($data['bid_comparison'] as $qKey => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $existingEntry = is_array($mergedComparison[$qKey] ?? null) ? $mergedComparison[$qKey] : [];
                $preservedScores = $existingEntry['panelist_scores'] ?? [];
                $mergedComparison[$qKey] = [
                    ...$existingEntry,
                    ...$entry,
                    'panelist_scores' => $preservedScores,
                ];
            }
        }

        DB::transaction(function () use ($cba, $quotation, $data, $request, $mergedComparison) {
            $this->markWinningQuotation($cba, $quotation);
            $cba->update([
                'analysis_date' => $data['analysis_date'] ?? $cba->analysis_date ?? now()->toDateString(),
                'selected_vendor_id' => $quotation->vendor_id,
                'selected_quotation_id' => $quotation->id,
                'selection_reason' => array_key_exists('selection_reason', $data) ? $data['selection_reason'] : $cba->selection_reason,
                'remarks' => array_key_exists('remarks', $data) ? $data['remarks'] : $cba->remarks,
                'bidding_results' => array_key_exists('bidding_results', $data) ? $data['bidding_results'] : $cba->bidding_results,
                'prepared_by' => array_key_exists('prepared_by', $data) ? $data['prepared_by'] : $cba->prepared_by,
                'prepared_by_position' => array_key_exists('prepared_by_position', $data) ? $data['prepared_by_position'] : $cba->prepared_by_position,
                'budget_holder_name' => array_key_exists('budget_holder_name', $data) ? $data['budget_holder_name'] : $cba->budget_holder_name,
                'budget_holder_position' => array_key_exists('budget_holder_position', $data) ? $data['budget_holder_position'] : $cba->budget_holder_position,
                'bid_comparison' => $mergedComparison,
                'updated_by' => $request->user()->id,
            ]);
        });

        $cba->refresh();
        $workflow->start(
            'cba',
            $cba,
            (float) ($quotation->total_amount ?? $pr->total_amount ?? 0),
            $request->user()->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'CBA berhasil difinalisasi dan diajukan ke Approval Matrix.',
            'data' => $this->formatCba($cba->fresh([
                'purchaseRequest.lines',
                'rfq.purchaseRequest.lines',
                'vendors:id,code,name,address',
                'quotations.vendor:id,code,name,address',
                'selectedVendor:id,code,name,address',
                'selectedQuotation.vendor:id,code,name,address',
                'formalRfq',
            ])),
        ]);
    }

    /**
     * Step 3 (Tier 3-6): Create formal RFQ from an Approved & 100% Complete CBA (NO approval workflow).
     */
    public function createRfqFromCba(ComparativeBidAnalysis $cba, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        $pr = $this->resolveCbaPurchaseRequest($cba);
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'CBA belum terhubung ke Purchase Request.']);
        }
        $request->merge(['cba_id' => $cba->id]);

        return $this->createRfq($pr, $request, $workflow);
    }

    /**
     * Create RFQ:
     * - Tier 2 (Rp 2-10 jt, Single Quote): direct from PR Approved with 1 vendor (NO approval).
     * - Tier 3-6 (> Rp 10 jt): STRICTLY requires Approved & 100% Complete CBA first, pulls winner from CBA (NO approval).
     */
    public function createRfq(PurchaseRequest $purchaseRequest, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'RFQ hanya dapat dibuat dari PR approved.']);
        }
        if ($purchaseRequest->procurement_route && ! in_array($purchaseRequest->procurement_route, ['rfq', 'cba'], true)) {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini sudah menggunakan jalur procurement lain.']);
        }

        $purchaseRequest->loadMissing('lines');
        $policy = $this->procurementThreshold((float) $purchaseRequest->total_amount, $purchaseRequest);
        if ($policy['min_quotes'] === 0) {
            throw ValidationException::withMessages(['status' => 'Nominal 0 – Rp 2.000.000 menggunakan Direct Receipt / Invoice, bukan RFQ.']);
        }

        $existingRfq = $purchaseRequest->rfqs()
            ->whereNotIn('status', ['cancelled'])
            ->latest('id')
            ->first();
        if ($existingRfq) {
            return response()->json([
                'success' => true,
                'message' => 'RFQ untuk PR ini sudah tersedia.',
                'data' => $this->formatRfq($existingRfq->load([
                    'purchaseRequest.lines',
                    'vendors',
                    'quotations.vendor',
                    'cba.selectedVendor',
                    'sourceCba.selectedVendor',
                    'sourceCba.selectedQuotation.vendor',
                ])),
            ]);
        }

        $approvedCba = null;
        if ($policy['requires_cba']) {
            $approvedCba = $request->filled('cba_id')
                ? ComparativeBidAnalysis::where('id', (int) $request->input('cba_id'))->first()
                : $this->findActiveCbaForPr($purchaseRequest);

            if ($approvedCba && (int) ($this->resolveCbaPurchaseRequest($approvedCba)?->id ?? 0) !== (int) $purchaseRequest->id) {
                throw ValidationException::withMessages(['cba_id' => 'CBA yang dipilih tidak terhubung dengan Purchase Request ini.']);
            }

            $this->assertCbaApprovedAndComplete($approvedCba, $purchaseRequest, $policy, $workflow, $request->user());
        }

        $data = $request->validate([
            'rfq_date' => ['required', 'date'],
            'submission_deadline' => ['nullable', 'date'],
            'required_delivery_date' => ['nullable', 'date'],
            'delivery_method' => ['nullable', 'string', 'max:30'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'supplier_vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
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
            'vendor_ids' => [$approvedCba ? 'nullable' : 'required', 'array', 'min:1'],
            'vendor_ids.*' => ['integer', 'exists:vendors,id'],
        ]);

        if ($approvedCba) {
            // Tier 3-6 formal RFQ targets the winning vendor from the approved CBA.
            $winnerVendorId = (int) $approvedCba->selected_vendor_id;
            $vendorIds = [$winnerVendorId];
            $data['supplier_vendor_id'] = $data['supplier_vendor_id'] ?? $winnerVendorId;
            $winnerVendor = $approvedCba->selectedVendor;
            if ($winnerVendor) {
                $data['supplier_contact_name'] = $data['supplier_contact_name'] ?? $winnerVendor->contact_person;
                $data['supplier_email'] = $data['supplier_email'] ?? $winnerVendor->email;
                $data['supplier_phone'] = $data['supplier_phone'] ?? $winnerVendor->phone;
                $data['supplier_address'] = $data['supplier_address'] ?? $winnerVendor->address;
            }
        } else {
            // Tier 2 Single Quote: strictly 1 vendor.
            $vendorIds = array_values(array_unique(array_map('intval', $data['vendor_ids'] ?? [])));
            if (count($vendorIds) < $policy['min_quotes']) {
                throw ValidationException::withMessages([
                    'vendor_ids' => "Nilai PR membutuhkan minimal {$policy['min_quotes']} quotation/vendor sesuai threshold procurement.",
                ]);
            }
            if ($policy['max_quotes'] !== null && count($vendorIds) > $policy['max_quotes']) {
                throw ValidationException::withMessages([
                    'vendor_ids' => "Proses Single Quote (Rp 2.000.001 – Rp 10.000.000) maksimal mengundang {$policy['max_quotes']} vendor.",
                ]);
            }
            $purchaseRequestVendorIds = collect($purchaseRequest->vendor_ids ?: ($purchaseRequest->vendor_id ? [$purchaseRequest->vendor_id] : []))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
            if ($purchaseRequestVendorIds->count() >= $policy['min_quotes'] && collect($vendorIds)->diff($purchaseRequestVendorIds)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'vendor_ids' => 'RFQ hanya boleh memakai vendor yang sudah dipilih pada Purchase Request.',
                ]);
            }
        }

        $rfq = DB::transaction(function () use ($purchaseRequest, $approvedCba, $vendorIds, $data) {
            if (! $purchaseRequest->procurement_route) {
                $purchaseRequest->update(['procurement_route' => 'rfq']);
            }
            $rfq = Rfq::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'purchase_request_id' => $purchaseRequest->id,
                'cba_id' => $approvedCba?->id,
                'rfq_number' => $this->nextRfqNumber(),
                'rfq_date' => $data['rfq_date'],
                'submission_deadline' => $data['submission_deadline'] ?? null,
                'required_delivery_date' => $data['required_delivery_date'] ?? null,
                'delivery_method' => $data['delivery_method'] ?? null,
                'payment_terms' => $data['payment_terms'] ?? null,
                'supplier_vendor_id' => $data['supplier_vendor_id'] ?? ($vendorIds[0] ?? null),
                'supplier_contact_name' => $data['supplier_contact_name'] ?? null,
                'supplier_email' => $data['supplier_email'] ?? null,
                'supplier_phone' => $data['supplier_phone'] ?? null,
                'supplier_fax' => $data['supplier_fax'] ?? null,
                'supplier_mobile' => $data['supplier_mobile'] ?? null,
                'supplier_address' => $data['supplier_address'] ?? null,
                'procurement_contact_name' => $data['procurement_contact_name'] ?? null,
                'procurement_contact_email' => $data['procurement_contact_email'] ?? null,
                'procurement_address' => $data['procurement_address'] ?? null,
                'other_tax' => $data['other_tax'] ?? 0,
                'other_charges' => $data['other_charges'] ?? 0,
                'checked_by' => $data['checked_by'] ?? null,
                'checked_by_title' => $data['checked_by_title'] ?? null,
                'budget_holder_name' => $data['budget_holder_name'] ?? null,
                'budget_holder_title' => $data['budget_holder_title'] ?? null,
                'supplier_acceptance_name' => $data['supplier_acceptance_name'] ?? null,
                'supplier_acceptance_title' => $data['supplier_acceptance_title'] ?? null,
                'terms' => $data['terms'] ?? null,
                'status' => 'issued',
                'created_by' => request()->user()->id,
            ]);

            $rfq->vendors()->sync(collect($vendorIds)->mapWithKeys(fn ($id) => [
                $id => ['status' => $approvedCba ? 'responded' : 'invited'],
            ])->all());

            if ($approvedCba) {
                $approvedCba->update(['rfq_id' => $rfq->id]);
                if ($approvedCba->selectedQuotation && ! $approvedCba->selectedQuotation->rfq_id) {
                    $approvedCba->selectedQuotation->update(['rfq_id' => $rfq->id]);
                }
            }

            return $rfq->load([
                'purchaseRequest.lines',
                'purchaseRequest.project:id,name',
                'vendors:id,code,name,address',
                'quotations.vendor:id,code,name,address',
                'cba.selectedVendor:id,code,name,address',
                'sourceCba.selectedVendor:id,code,name,address',
                'sourceCba.selectedQuotation.vendor:id,code,name,address',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => $approvedCba
                ? 'RFQ formal berhasil dibuat dari CBA yang disetujui (tanpa approval). Anda dapat melanjutkan ke penerbitan PO / Contract.'
                : 'RFQ berhasil dibuat sebagai dokumen internal (tanpa approval); tidak dikirim ke vendor melalui sistem.',
            'data' => $this->formatRfq($rfq),
        ], Response::HTTP_CREATED);
    }

    public function submitQuotation(Rfq $rfq, Request $request): JsonResponse
    {
        if (! in_array($rfq->status, ['issued', 'closed'], true)) {
            throw ValidationException::withMessages(['status' => 'Quotation hanya dapat dicatat untuk RFQ issued/closed.']);
        }
        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:vendors,id'],
            'quotation_number' => ['nullable', 'string', 'max:80'],
            'quotation_date' => ['required', 'date'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'terms' => ['nullable', 'string'],
            'delivery_terms' => ['nullable', 'string'],
            'technical_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'financial_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string'],
            'quotation_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
        ]);

        if (! $rfq->vendors()->where('vendors.id', $data['vendor_id'])->exists()) {
            throw ValidationException::withMessages(['vendor_id' => 'Vendor belum diundang dalam RFQ ini.']);
        }

        $rfq->loadMissing('purchaseRequest.lines');
        $policy = $this->procurementThreshold((float) ($rfq->purchaseRequest?->total_amount ?? 0), $rfq->purchaseRequest);
        if ($policy['min_quotes'] === 0) {
            throw ValidationException::withMessages(['status' => 'PR ini tidak menggunakan RFQ quotation.']);
        }
        if ($policy['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Untuk pengadaan di atas Rp 10.000.000, penawaran vendor diinput pada tahap CBA terlebih dahulu.']);
        }
        if ($policy['max_quotes'] !== null && $rfq->quotations()->count() >= $policy['max_quotes']) {
            throw ValidationException::withMessages([
                'quotations' => "Proses Single Quote (Rp 2.000.001 – Rp 10.000.000) hanya mengizinkan maksimal {$policy['max_quotes']} quotation.",
            ]);
        }
        if ($rfq->quotations()->where('vendor_id', $data['vendor_id'])->exists()) {
            throw ValidationException::withMessages([
                'vendor_id' => 'Vendor ini sudah memiliki quotation pada RFQ ini. Pilih vendor lain.',
            ]);
        }

        $technical = (float) ($data['technical_score'] ?? 0);
        $financial = (float) ($data['financial_score'] ?? 0);
        $document = $request->file('quotation_document');
        $data['attachment_name'] = $document->getClientOriginalName();
        $data['attachment_path'] = $document->store('procurement/quotations', 'public');
        unset($data['quotation_document']);

        $quotation = VendorQuotation::create([
            'rfq_id' => $rfq->id,
            ...$data,
            'currency_code' => $data['currency_code'] ?? 'IDR',
            'technical_score' => $technical,
            'financial_score' => $financial,
            'total_score' => round(($technical * 0.4) + ($financial * 0.6), 2),
            'status' => 'submitted',
            'created_by' => request()->user()->id,
        ]);
        $rfq->vendors()->updateExistingPivot($data['vendor_id'], ['status' => 'responded']);

        return response()->json([
            'success' => true,
            'message' => 'Quotation vendor berhasil dicatat.',
            'data' => $this->formatQuotation($quotation->load('vendor:id,code,name,address')),
        ], Response::HTTP_CREATED);
    }

    public function closeRfq(Rfq $rfq): JsonResponse
    {
        if (! in_array($rfq->status, ['issued', 'closed'], true)) {
            throw ValidationException::withMessages(['status' => 'RFQ hanya dapat ditutup dari status issued.']);
        }
        $rfq->update(['status' => 'closed']);

        return response()->json([
            'success' => true,
            'message' => 'RFQ berhasil ditutup.',
            'data' => $this->formatRfq($rfq->fresh(['purchaseRequest:id,pr_number,status', 'vendors:id,code,name', 'quotations.vendor:id,code,name', 'cba.selectedVendor:id,code,name', 'sourceCba.selectedVendor:id,code,name'])),
        ]);
    }

    public function cancelRfq(Rfq $rfq): JsonResponse
    {
        if (in_array($rfq->status, ['closed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['status' => 'RFQ tidak dapat dibatalkan dari status saat ini.']);
        }
        $rfq->update(['status' => 'cancelled']);

        return response()->json([
            'success' => true,
            'message' => 'RFQ berhasil dibatalkan.',
            'data' => $this->formatRfq($rfq->fresh(['purchaseRequest:id,pr_number,status', 'vendors:id,code,name', 'quotations.vendor:id,code,name', 'cba.selectedVendor:id,code,name', 'sourceCba.selectedVendor:id,code,name'])),
        ]);
    }

    /**
     * Backward-compatible legacy endpoint (if an existing RFQ creates/updates its CBA).
     */
    public function createCba(Rfq $rfq, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($rfq->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'CBA tidak dapat dibuat dari RFQ yang sudah dibatalkan.']);
        }
        $rfq->loadMissing('purchaseRequest.lines');
        $pr = $rfq->purchaseRequest;
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        if (! $policy['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Nilai PR ini tidak memerlukan CBA.']);
        }

        $existingCba = $rfq->cba()->first() ?? $rfq->sourceCba()->first();
        if ($existingCba && $existingCba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'CBA yang sudah disetujui/ditolak tidak dapat diubah lagi.']);
        }

        $data = $request->validate([
            'analysis_date' => ['required', 'date'],
            'selected_vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'selected_quotation_id' => ['nullable', 'integer', 'exists:vendor_quotations,id'],
            'selection_reason' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'bidding_results' => ['nullable', 'string'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_by_position' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_position' => ['nullable', 'string', 'max:120'],
            'panelist_1_name' => ['nullable', 'string', 'max:120'],
            'panelist_1_position' => ['nullable', 'string', 'max:120'],
            'panelist_2_name' => ['nullable', 'string', 'max:120'],
            'panelist_2_position' => ['nullable', 'string', 'max:120'],
            'panelist_3_name' => ['nullable', 'string', 'max:120'],
            'panelist_3_position' => ['nullable', 'string', 'max:120'],
            'panelist_4_name' => ['nullable', 'string', 'max:120'],
            'panelist_4_position' => ['nullable', 'string', 'max:120'],
            'panelist_5_name' => ['nullable', 'string', 'max:120'],
            'panelist_5_position' => ['nullable', 'string', 'max:120'],
            'bid_comparison' => ['nullable', 'array'],
        ]);

        if ($existingCba && ! empty($data['selected_quotation_id'])) {
            foreach (range(1, 5) as $index) {
                if (blank($data["panelist_{$index}_name"] ?? null)) {
                    $data["panelist_{$index}_name"] = $existingCba["panelist_{$index}_name"];
                }
                if (blank($data["panelist_{$index}_position"] ?? null)) {
                    $data["panelist_{$index}_position"] = $existingCba["panelist_{$index}_position"];
                }
            }
        }

        $panelistNames = $this->validatePanelistPayload($data, $policy);

        $quotation = null;
        if (! empty($data['selected_quotation_id'])) {
            if (! $existingCba) {
                throw ValidationException::withMessages(['status' => 'Simpan penugasan panelis terlebih dahulu. Nilai hanya diisi melalui akun panelis.']);
            }
            $data['bid_comparison'] = $existingCba->bid_comparison ?? [];
            $quotation = $this->validateAndResolveWinningQuotation($existingCba, $pr, $policy, $data, count($panelistNames));
        }

        $cba = DB::transaction(function () use ($rfq, $pr, $quotation, $data, $request) {
            $cba = ComparativeBidAnalysis::updateOrCreate(
                ['rfq_id' => $rfq->id],
                [
                    'purchase_request_id' => $pr?->id,
                    'cba_number' => $rfq->cba?->cba_number ?? $this->nextCbaNumber(),
                    'analysis_date' => $data['analysis_date'],
                    'selected_vendor_id' => $quotation?->vendor_id,
                    'selected_quotation_id' => $quotation?->id,
                    'selection_reason' => $data['selection_reason'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'bidding_results' => $data['bidding_results'] ?? null,
                    'prepared_by' => $data['prepared_by'] ?? null,
                    'prepared_by_position' => $data['prepared_by_position'] ?? null,
                    'budget_holder_name' => $data['budget_holder_name'] ?? null,
                    'budget_holder_position' => $data['budget_holder_position'] ?? null,
                    'panelist_1_name' => $data['panelist_1_name'] ?? null,
                    'panelist_1_position' => $data['panelist_1_position'] ?? null,
                    'panelist_2_name' => $data['panelist_2_name'] ?? null,
                    'panelist_2_position' => $data['panelist_2_position'] ?? null,
                    'panelist_3_name' => $data['panelist_3_name'] ?? null,
                    'panelist_3_position' => $data['panelist_3_position'] ?? null,
                    'panelist_4_name' => $data['panelist_4_name'] ?? null,
                    'panelist_4_position' => $data['panelist_4_position'] ?? null,
                    'panelist_5_name' => $data['panelist_5_name'] ?? null,
                    'panelist_5_position' => $data['panelist_5_position'] ?? null,
                    'bid_comparison' => $data['bid_comparison'] ?? null,
                    'status' => 'draft',
                    'created_by' => $rfq->cba?->created_by ?? $request->user()->id,
                    'updated_by' => $request->user()->id,
                ],
            );

            if ($quotation) {
                $this->markWinningQuotation($cba, $quotation);
            }

            return $cba->load(['rfq.purchaseRequest:id,pr_number', 'purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation']);
        });

        if ($quotation && $cba->status === 'draft') {
            $workflow->start(
                'cba',
                $cba,
                (float) ($cba->selectedQuotation?->total_amount ?? $pr?->total_amount ?? 0),
                $request->user()->id,
            );
        }

        return response()->json(['success' => true, 'message' => 'CBA berhasil dibuat.', 'data' => $this->formatCba($cba)], Response::HTTP_CREATED);
    }

    public function updatePanelistAssignments(Request $request, ComparativeBidAnalysis $cba): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Penugasan panelis hanya dapat diubah saat CBA berstatus draft.']);
        }
        $pr = $this->resolveCbaPurchaseRequest($cba);
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        $minimumPanelists = max(1, (int) ($policy['tender_committee_size'] ?? 0));

        $data = $request->validate([
            'panelist_count' => ['required', 'integer', 'min:1', 'max:5'],
            'panelist_1_name' => ['nullable', 'string', 'max:120'],
            'panelist_1_position' => ['nullable', 'string', 'max:120'],
            'panelist_2_name' => ['nullable', 'string', 'max:120'],
            'panelist_2_position' => ['nullable', 'string', 'max:120'],
            'panelist_3_name' => ['nullable', 'string', 'max:120'],
            'panelist_3_position' => ['nullable', 'string', 'max:120'],
            'panelist_4_name' => ['nullable', 'string', 'max:120'],
            'panelist_4_position' => ['nullable', 'string', 'max:120'],
            'panelist_5_name' => ['nullable', 'string', 'max:120'],
            'panelist_5_position' => ['nullable', 'string', 'max:120'],
        ]);

        $panelistCount = (int) $data['panelist_count'];
        if ($panelistCount < $minimumPanelists) {
            throw ValidationException::withMessages([
                'panelist_count' => "Threshold procurement ini membutuhkan minimal {$minimumPanelists} panelis.",
            ]);
        }

        $panelistNames = [];
        for ($index = 1; $index <= $panelistCount; $index++) {
            $name = trim((string) ($data["panelist_{$index}_name"] ?? ''));
            if ($name === '') {
                throw ValidationException::withMessages([
                    "panelist_{$index}_name" => 'Semua panelis yang ditampilkan wajib dipilih.',
                ]);
            }
            $panelistNames[] = $name;
        }

        if (count($panelistNames) !== count(array_unique($panelistNames))) {
            throw ValidationException::withMessages(['panelist_1_name' => 'Panelis tidak boleh sama.']);
        }

        $assignments = [];
        for ($index = 1; $index <= 5; $index++) {
            $assignments["panelist_{$index}_name"] = $index <= $panelistCount ? $panelistNames[$index - 1] : null;
            $assignments["panelist_{$index}_position"] = $index <= $panelistCount ? ($data["panelist_{$index}_position"] ?? null) : null;
        }

        $cba->update($assignments);

        return response()->json([
            'success' => true,
            'message' => 'Assignment panelis berhasil diperbarui.',
            'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
        ]);
    }

    public function savePanelistScores(Request $request, ComparativeBidAnalysis $cba): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Penilaian hanya dapat diisi pada CBA draft.']);
        }

        $data = $request->validate([
            'panelist_number' => ['required', 'integer', 'min:1', 'max:5'],
            'scores' => ['required', 'array', 'min:1'],
        ]);

        $user = $request->user()->loadMissing('employee');
        $panelistNumber = (int) $data['panelist_number'];
        $assignedName = trim((string) ($cba->{'panelist_'.$panelistNumber.'_name'} ?? ''));
        if ($assignedName === '' || ! $this->userMatchesPanelistName($user, $assignedName)) {
            abort(403, 'Hanya panelis yang ditugaskan yang dapat mengisi penilaian ini.');
        }

        $quotations = $this->resolveCbaQuotations($cba);
        if ($quotations->isEmpty()) {
            throw ValidationException::withMessages(['cba' => 'Upload penawaran vendor pada CBA terlebih dahulu sebelum mengisi penilaian panelis.']);
        }

        $quotationIds = $quotations->pluck('id')->map(fn ($id) => (string) $id)->all();
        $comparison = is_array($cba->bid_comparison) ? $cba->bid_comparison : [];
        foreach ($data['scores'] as $quotationId => $score) {
            if (! in_array((string) $quotationId, $quotationIds, true) || ! is_array($score)) {
                throw ValidationException::withMessages(['scores' => 'Quotation penilaian tidak valid untuk CBA ini.']);
            }

            $technical = $score['technical_score'] ?? null;
            $financial = $score['financial_score'] ?? null;
            if (! is_numeric($technical) || ! is_numeric($financial)
                || (float) $technical < 0 || (float) $technical > 100
                || (float) $financial < 0 || (float) $financial > 100) {
                throw ValidationException::withMessages(['scores' => 'Nilai Technical dan Financial harus di antara 0 sampai 100.']);
            }

            $quotationKey = (string) $quotationId;
            $bidder = is_array($comparison[$quotationKey] ?? null) ? $comparison[$quotationKey] : [];
            $panelistScores = is_array($bidder['panelist_scores'] ?? null) ? $bidder['panelist_scores'] : [];
            $panelistScores[(string) $panelistNumber] = [
                'technical_score' => (float) $technical,
                'financial_score' => (float) $financial,
            ];
            $bidder['panelist_scores'] = $panelistScores;
            $comparison[$quotationKey] = $bidder;
        }

        $cba->update([
            'bid_comparison' => $comparison,
            'updated_by' => $user->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Penilaian panelis berhasil disimpan.',
            'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
        ]);
    }

    public function submitCba(Request $request, ComparativeBidAnalysis $cba, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya CBA draft yang dapat diajukan approval.']);
        }
        $pr = $this->resolveCbaPurchaseRequest($cba);
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        $gaps = $this->cbaCompletionGaps($cba, $pr, $policy);
        if ($gaps !== []) {
            throw ValidationException::withMessages(['cba' => $gaps[0]]);
        }

        $amount = (float) ($cba->selectedQuotation?->total_amount ?? $pr?->total_amount ?? 0);
        $run = $workflow->start('cba', $cba, $amount, $cba->created_by ?: $request->user()->id);

        return response()->json([
            'success' => true,
            'workflow_managed' => (bool) $run,
            'message' => $run ? 'CBA diajukan ke Approval Matrix.' : 'Tidak ada Approval Matrix CBA aktif; CBA siap diapprove.',
            'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
        ]);
    }

    public function approveCba(Request $request, ComparativeBidAnalysis $cba, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya CBA draft yang dapat diapprove.']);
        }

        $pr = $this->resolveCbaPurchaseRequest($cba);
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        $gaps = $this->cbaCompletionGaps($cba, $pr, $policy);
        if ($gaps !== []) {
            throw ValidationException::withMessages(['status' => $gaps[0]]);
        }

        $amount = (float) ($cba->selectedQuotation?->total_amount ?? $pr?->total_amount ?? 0);
        $approvalProgress = $workflow->progressFor('cba', $cba, $request->user());
        if (($approvalProgress['requires_approval'] ?? false)
            && ($approvalProgress['status'] ?? null) === 'not_started') {
            $workflow->start('cba', $cba, $amount, $cba->created_by ?: $request->user()->id);
        }

        $approval = $workflow->approve('cba', $cba, $request->user(), $request->input('notes'));
        if (! $approval['managed'] && ! $request->user()->hasPermission('procurement.cba.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk menyetujui CBA ini.');
        }
        if (! $approval['managed'] && $workflow->requiresApproval('cba', $cba, $amount)) {
            throw ValidationException::withMessages(['approval' => 'CBA harus disubmit ke Approval Matrix sebelum approval.']);
        }
        if ($approval['managed'] && ! $approval['completed']) {
            return response()->json([
                'success' => true,
                'message' => "Approval CBA tahap selesai. Menunggu approver level {$approval['next_level']}.",
                'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
            ]);
        }

        $cba->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'CBA berhasil diapprove. Lanjutkan dengan membuat dokumen RFQ.',
            'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
        ]);
    }

    public function rejectCba(Request $request, ComparativeBidAnalysis $cba, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status === 'approved') {
            throw ValidationException::withMessages(['status' => 'CBA yang sudah disetujui tidak dapat direject.']);
        }
        $notes = trim((string) $request->input('notes', ''));
        $progress = $workflow->progressFor('cba', $cba, $request->user());
        if (($progress['status'] ?? null) === 'in_progress') {
            $workflow->reject('cba', $cba, $request->user(), $notes !== '' ? $notes : 'CBA direject oleh approver.');
        } elseif (! $request->user()->hasPermission('procurement.cba.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk mereject CBA ini.');
        }

        $cba->update([
            'status' => 'draft',
            'updated_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'CBA direject dan dikembalikan ke draft untuk revisi.',
            'data' => $this->formatCba($cba->fresh(['purchaseRequest.lines', 'rfq.purchaseRequest.lines', 'vendors', 'quotations.vendor', 'selectedVendor:id,code,name', 'selectedQuotation', 'formalRfq'])),
        ]);
    }

    /**
     * Step 4 (PO / Contract from CBA): STRICTLY requires Approved CBA AND formal RFQ created first!
     */
    public function createPoFromCba(ComparativeBidAnalysis $cba, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        $pr = $this->resolveCbaPurchaseRequest($cba);
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'CBA belum terhubung ke Purchase Request.']);
        }
        $pr->loadMissing(['lines.budgetLine.currency', 'project.grantAgreement.donor']);
        $policy = $this->procurementThreshold((float) ($pr->total_amount ?? 0), $pr);
        $this->assertCbaApprovedAndComplete($cba, $pr, $policy, $workflow, $request->user());

        $formalRfq = $this->resolveFormalRfqForCba($cba, $pr);
        if (! $formalRfq || $formalRfq->status === 'cancelled') {
            throw ValidationException::withMessages([
                'rfq' => 'Buat dokumen RFQ terlebih dahulu setelah CBA disetujui sebelum menerbitkan PO / Contract.',
            ]);
        }

        $data = $request->validate([
            'issue_type' => ['nullable', 'in:po,contract'],
            'po_date' => ['required', 'date'],
            'contract_number' => ['nullable', 'string', 'max:80'],
            'contract_title' => ['nullable', 'string', 'max:255'],
            'contract_type' => ['nullable', 'string', 'max:50'],
            'contract_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date'],
            'terms' => ['nullable', 'string'],
            'payment_method' => ['required', 'in:ebt'],
        ], [
            'payment_method.in' => 'Transaksi di atas Rp 2.000.000 hanya diperbolehkan menggunakan metode pembayaran EBT.',
        ]);

        $cba->loadMissing(['selectedQuotation.vendor']);
        if (! $cba->selectedQuotation) {
            throw ValidationException::withMessages(['selected_quotation_id' => 'Quotation pemenang pada CBA tidak ditemukan atau telah dihapus.']);
        }
        $issueType = $data['issue_type'] ?? 'po';

        return $this->issuePoOrContract(
            $pr,
            $formalRfq,
            $cba,
            $cba->selectedQuotation,
            $data,
            $issueType,
            $cba->selection_reason,
        );
    }

    /**
     * Step 4 (PO / Contract from RFQ):
     * - Tier 2: requires 1 quotation on RFQ.
     * - Tier 3-6: requires Approved & 100% Complete CBA linked to PR/RFQ + active formal RFQ.
     */
    public function createPoFromRfq(Rfq $rfq, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($rfq->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'PO/Contract tidak dapat dibuat dari RFQ yang sudah dibatalkan.']);
        }
        $rfq->load([
            'purchaseRequest.lines.budgetLine.currency',
            'purchaseRequest.project.grantAgreement.donor',
            'quotations.vendor',
            'sourceCba.selectedQuotation.vendor',
            'cba.selectedQuotation.vendor',
        ]);
        $pr = $rfq->purchaseRequest;
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'RFQ belum terhubung ke Purchase Request.']);
        }

        $amount = (float) ($pr->total_amount ?? 0);
        $policy = $this->procurementThreshold($amount, $pr);
        if ($amount <= ProcurementPolicyService::TIER_1_MAX) {
            throw ValidationException::withMessages(['status' => 'Nominal 0 – Rp 2.000.000 menggunakan Direct Receipt / Invoice, bukan PO/Contract.']);
        }

        if ($policy['requires_cba']) {
            $cba = $rfq->sourceCba ?? $rfq->cba ?? $this->findActiveCbaForPr($pr);
            $this->assertCbaApprovedAndComplete($cba, $pr, $policy, $workflow, $request->user());

            $data = $request->validate([
                'issue_type' => ['nullable', 'in:po,contract'],
                'po_date' => ['required', 'date'],
                'contract_number' => ['nullable', 'string', 'max:80'],
                'contract_title' => ['nullable', 'string', 'max:255'],
                'contract_type' => ['nullable', 'string', 'max:50'],
                'contract_date' => ['nullable', 'date'],
                'contract_end_date' => ['nullable', 'date'],
                'terms' => ['nullable', 'string'],
                'payment_method' => ['required', 'in:ebt'],
            ], [
                'payment_method.in' => 'Transaksi di atas Rp 2.000.000 hanya diperbolehkan menggunakan metode pembayaran EBT.',
            ]);

            $cba->loadMissing('selectedQuotation.vendor');
            $issueType = $data['issue_type'] ?? 'po';

            return $this->issuePoOrContract(
                $pr,
                $rfq,
                $cba,
                $cba->selectedQuotation,
                $data,
                $issueType,
                $cba->selection_reason,
            );
        }

        // Tier 2 Single Quote (Rp 2.000.001 - Rp 10.000.000)
        if ($rfq->quotations()->count() < $policy['min_quotes']) {
            throw ValidationException::withMessages(['quotations' => "Minimal {$policy['min_quotes']} quotation harus tercatat sebelum PO/Contract."]);
        }
        $data = $request->validate([
            'issue_type' => ['nullable', 'in:po,contract'],
            'selected_quotation_id' => ['required', 'integer', 'exists:vendor_quotations,id'],
            'justification_of_decision' => ['nullable', 'string', 'max:2000'],
            'po_date' => ['required', 'date'],
            'contract_number' => ['nullable', 'string', 'max:80'],
            'contract_title' => ['nullable', 'string', 'max:255'],
            'contract_type' => ['nullable', 'string', 'max:50'],
            'contract_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date'],
            'terms' => ['nullable', 'string'],
            'payment_method' => ['required', 'in:ebt'],
        ], [
            'payment_method.in' => 'Transaksi di atas Rp 2.000.000 hanya diperbolehkan menggunakan metode pembayaran EBT.',
        ]);

        $quotation = $rfq->quotations()->with('vendor')->whereKey($data['selected_quotation_id'])->firstOrFail();
        $issueType = $data['issue_type'] ?? 'po';

        return $this->issuePoOrContract(
            $pr,
            $rfq,
            null,
            $quotation,
            $data,
            $issueType,
            $data['justification_of_decision'] ?? null,
        );
    }

    private function issuePoOrContract(
        PurchaseRequest $pr,
        ?Rfq $rfq,
        ?ComparativeBidAnalysis $cba,
        VendorQuotation $quotation,
        array $data,
        string $issueType,
        ?string $justification,
    ): JsonResponse {
        $existingPo = $pr->purchaseOrders()
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->with(['vendor:id,code,name', 'lines'])
            ->first();
        $existingContract = $pr->contracts()
            ->whereNotIn('status', ['terminated', 'cancelled'])
            ->latest('id')
            ->with(['vendor:id,code,name'])
            ->first();

        if ($issueType === 'po' && $existingContract) {
            throw ValidationException::withMessages([
                'issue_type' => "PR ini sudah memiliki Contract aktif ({$existingContract->contract_number}). Satu PR hanya dapat diterbitkan sebagai PO atau Contract.",
            ]);
        }
        if ($issueType === 'contract' && $existingPo) {
            throw ValidationException::withMessages([
                'issue_type' => "PR ini sudah memiliki PO aktif ({$existingPo->po_number}). Satu PR hanya dapat diterbitkan sebagai PO atau Contract.",
            ]);
        }

        if ($issueType === 'po' && $existingPo) {
            return response()->json([
                'success' => true,
                'message' => 'PO untuk PR ini sudah tersedia.',
                'data' => [
                    'issue_type' => 'po',
                    'id' => $existingPo->id,
                    'po_number' => $existingPo->po_number,
                    'contract_number' => $existingPo->contract_number,
                    'vendor_name' => $existingPo->vendor?->name,
                    'payment_method' => $existingPo->payment_method,
                    'status' => $existingPo->status,
                    'total_amount' => $existingPo->total_amount,
                    'pr_estimated_total' => $existingPo->pr_estimated_total,
                    'price_variance' => $existingPo->price_variance,
                    'lines' => $existingPo->lines,
                ],
            ]);
        }

        if ($issueType === 'contract' && $existingContract) {
            return response()->json([
                'success' => true,
                'message' => 'Contract untuk PR ini sudah tersedia.',
                'data' => [
                    'issue_type' => 'contract',
                    'id' => $existingContract->id,
                    'contract_number' => $existingContract->contract_number,
                    'title' => $existingContract->title,
                    'vendor_name' => $existingContract->vendor?->name ?: $existingContract->vendor_name,
                    'payment_method' => $existingContract->payment_method,
                    'status' => $existingContract->status,
                    'total_value' => $existingContract->total_value,
                    'total_amount' => $existingContract->total_value,
                    'pr_estimated_total' => $existingContract->pr_estimated_total,
                    'price_variance' => $existingContract->price_variance,
                ],
            ]);
        }

        $quotationTotal = round((float) $quotation->total_amount, 2);
        $prEstimatedTotal = round((float) $pr->total_amount, 2);
        $priceVariance = round($quotationTotal - $prEstimatedTotal, 2);
        $vendor = $quotation->vendor;

        if ($issueType === 'contract') {
            $contractNumber = trim((string) ($data['contract_number'] ?? '')) ?: $this->nextContractNumber();
            if (Contract::withoutGlobalScopes()->withTrashed()->where('contract_number', $contractNumber)->exists()) {
                throw ValidationException::withMessages(['contract_number' => 'Nomor kontrak sudah digunakan.']);
            }
            $startDate = $data['contract_date'] ?? $data['po_date'];
            $endDate = $data['contract_end_date'] ?? ($pr->required_date?->toDateString() ?: $startDate);
            if ($endDate < $startDate) {
                $endDate = $startDate;
            }

            $contract = DB::transaction(function () use ($pr, $rfq, $cba, $quotation, $vendor, $data, $justification, $contractNumber, $startDate, $endDate, $quotationTotal, $prEstimatedTotal, $priceVariance) {
                if ($rfq && $rfq->status === 'issued') {
                    $rfq->update(['status' => 'closed']);
                }

                return Contract::create([
                    'fiscal_year_id' => $pr->fiscal_year_id,
                    'purchase_request_id' => $pr->id,
                    'rfq_id' => $rfq?->id,
                    'cba_id' => $cba?->id,
                    'selected_quotation_id' => $quotation->id,
                    'contract_number' => $contractNumber,
                    'contract_type' => trim((string) ($data['contract_type'] ?? '')) ?: 'procurement',
                    'title' => trim((string) ($data['contract_title'] ?? '')) ?: ($pr->justification ?: 'Contract for '.$pr->pr_number),
                    'vendor_id' => $quotation->vendor_id,
                    'vendor_name' => $vendor?->name,
                    'vendor_contact' => $vendor?->contact_person ?: $vendor?->email ?: $vendor?->phone,
                    'project_id' => $pr->project_id,
                    'project_name' => $pr->project?->name,
                    'donor_id' => $pr->project?->grantAgreement?->donor_id,
                    'donor_name' => $pr->donor_name ?: $pr->project?->grantAgreement?->donor?->name,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'total_value' => $quotationTotal,
                    'pr_estimated_total' => $prEstimatedTotal,
                    'price_variance' => $priceVariance,
                    'currency' => strtoupper((string) ($quotation->currency_code ?: 'IDR')),
                    'status' => 'draft',
                    'payment_terms' => $data['terms'] ?? $quotation->terms,
                    'payment_method' => 'ebt',
                    'scope_of_work' => $pr->justification,
                    'justification_of_decision' => $justification,
                    'notes' => trim(($data['terms'] ?? '').($justification ? "\nJustification of decision: ".$justification : '')),
                    'created_by' => request()->user()->id,
                ])->load(['vendor:id,code,name', 'purchaseRequest:id,pr_number', 'rfq:id,rfq_number']);
            });

            return response()->json([
                'success' => true,
                'message' => 'Contract berhasil dibuat dan ditautkan ke PR/RFQ.',
                'data' => [
                    'issue_type' => 'contract',
                    'id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'title' => $contract->title,
                    'purchase_request_id' => $contract->purchase_request_id,
                    'rfq_id' => $contract->rfq_id,
                    'cba_id' => $contract->cba_id,
                    'vendor_name' => $contract->vendor?->name ?: $contract->vendor_name,
                    'payment_method' => $contract->payment_method,
                    'status' => $contract->status,
                    'total_value' => $contract->total_value,
                    'total_amount' => $contract->total_value,
                    'pr_estimated_total' => $contract->pr_estimated_total,
                    'price_variance' => $contract->price_variance,
                ],
            ], Response::HTTP_CREATED);
        }

        $policyService = app(ProcurementPolicyService::class);
        $prLines = $pr->lines->values();
        $distributed = $policyService->distributeQuotationAmount(
            $prLines->map(fn ($line) => [
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'total_amount' => $line->total_amount,
            ])->all(),
            $quotationTotal,
        );

        $po = DB::transaction(function () use ($pr, $rfq, $cba, $quotation, $vendor, $data, $justification, $prLines, $distributed, $prEstimatedTotal, $priceVariance) {
            if ($rfq && $rfq->status === 'issued') {
                $rfq->update(['status' => 'closed']);
            }

            $po = PurchaseOrder::create([
                'fiscal_year_id' => $pr->fiscal_year_id,
                'purchase_request_id' => $pr->id,
                'rfq_id' => $rfq?->id,
                'cba_id' => $cba?->id,
                'selected_quotation_id' => $quotation->id,
                'vendor_id' => $quotation->vendor_id,
                'po_number' => $this->nextPoNumber(),
                'contract_number' => $data['contract_number'] ?? null,
                'po_date' => $data['po_date'],
                'contract_date' => $data['contract_date'] ?? null,
                'required_delivery_date' => $pr->required_date,
                'delivery_method' => $pr->delivery_method,
                'delivery_address' => $pr->destination,
                'supplier_company_name' => $vendor?->name,
                'supplier_contact_name' => $vendor?->contact_person,
                'supplier_email' => $vendor?->email,
                'supplier_phone' => $vendor?->phone,
                'supplier_address' => $vendor?->address,
                'payment_method' => 'ebt',
                'pr_estimated_total' => $prEstimatedTotal,
                'price_variance' => $priceVariance,
                'terms' => trim(($data['terms'] ?? $quotation->terms ?? '').($justification ? "\nJustification of decision: ".$justification : '')),
                'status' => 'draft',
                'created_by' => request()->user()->id,
            ]);

            foreach ($prLines as $index => $line) {
                $alloc = $distributed[$index] ?? [
                    'quantity' => (float) $line->quantity,
                    'unit_price' => (float) $line->unit_price,
                    'total_amount' => (float) $line->total_amount,
                ];
                $po->lines()->create([
                    'purchase_request_line_id' => $line->id,
                    'budget_line_id' => $line->budget_line_id,
                    'budget_code' => $line->budget_code ?: $line->budgetLine?->line_code,
                    'budget_line' => $line->budgetLine?->description,
                    'pr_line_item_no' => $line->line_order,
                    'item_description' => $line->item_description,
                    'unit' => $line->unit,
                    'currency' => strtoupper((string) ($quotation->currency_code ?: $line->currency ?: ($line->budgetLine?->currency?->code ?: 'IDR'))),
                    'quantity' => $alloc['quantity'],
                    'unit_price' => $alloc['unit_price'],
                    'total_amount' => $alloc['total_amount'],
                    'line_order' => $line->line_order,
                ]);
            }

            return $po->load(['purchaseRequest:id,pr_number', 'vendor:id,code,name', 'lines']);
        });

        return response()->json([
            'success' => true,
            'message' => $cba
                ? 'PO berhasil dibuat dari CBA & RFQ mengikuti harga quotation pemenang.'
                : 'PO berhasil dibuat dari RFQ mengikuti harga quotation pemenang.',
            'data' => [
                'issue_type' => 'po',
                'id' => $po->id,
                'po_number' => $po->po_number,
                'contract_number' => $po->contract_number,
                'vendor_name' => $po->vendor?->name,
                'payment_method' => $po->payment_method,
                'status' => $po->status,
                'total_amount' => $po->total_amount,
                'pr_estimated_total' => $po->pr_estimated_total,
                'price_variance' => $po->price_variance,
                'lines' => $po->lines,
            ],
        ], Response::HTTP_CREATED);
    }

    private function validatePanelistPayload(array $data, array $policy): array
    {
        $panelistNames = array_values(array_filter(array_map(
            fn ($index) => trim((string) ($data["panelist_{$index}_name"] ?? '')),
            range(1, 5),
        )));
        if (count($panelistNames) !== count(array_unique($panelistNames))) {
            throw ValidationException::withMessages(['panelist_1_name' => 'Panelis tidak boleh sama.']);
        }
        $requiredPanelistCount = max(1, (int) ($policy['tender_committee_size'] ?? 0), count($panelistNames));
        for ($index = 1; $index <= $requiredPanelistCount; $index++) {
            if (trim((string) ($data["panelist_{$index}_name"] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "panelist_{$index}_name" => 'Semua panelis yang ditampilkan wajib dipilih.',
                ]);
            }
        }

        return $panelistNames;
    }

    private function validateAndResolveWinningQuotation(
        ComparativeBidAnalysis $cba,
        ?PurchaseRequest $pr,
        array $policy,
        array $data,
        int $assignedPanelists,
    ): VendorQuotation {
        $vendors = $this->resolveCbaVendors($cba);
        $quotations = $this->resolveCbaQuotations($cba);

        if ($vendors->count() < $policy['min_quotes']) {
            throw ValidationException::withMessages([
                'vendor_ids' => "CBA membutuhkan minimal {$policy['min_quotes']} vendor kandidat sebelum difinalisasi.",
            ]);
        }
        if ($quotations->count() < $policy['min_quotes']) {
            throw ValidationException::withMessages([
                'quotations' => "CBA membutuhkan minimal {$policy['min_quotes']} penawaran vendor sebelum memilih pemenang.",
            ]);
        }
        $quotedVendorIds = $quotations->pluck('vendor_id')->map(fn ($id) => (int) $id)->unique();
        $missingVendorQuotes = $vendors->filter(fn ($v) => ! $quotedVendorIds->contains((int) $v->id));
        if ($missingVendorQuotes->isNotEmpty()) {
            throw ValidationException::withMessages([
                'quotations' => 'Seluruh vendor kandidat pada CBA wajib memiliki penawaran sebelum memilih pemenang.',
            ]);
        }

        $requiredPanelistCount = max(1, (int) ($policy['tender_committee_size'] ?? 0), $assignedPanelists);
        $this->validatePanelistEvaluations(
            is_array($cba->bid_comparison) ? $cba->bid_comparison : [],
            $quotations->pluck('id')->all(),
            $requiredPanelistCount,
        );

        if (! empty($policy['requires_justification']) && blank($data['selection_reason'] ?? $cba->selection_reason)) {
            throw ValidationException::withMessages([
                'selection_reason' => 'Alasan pemilihan (Justification of Decision) wajib diisi untuk pengadaan di atas Rp 50.000.000.',
            ]);
        }

        $selectedId = (int) ($data['selected_quotation_id'] ?? 0);
        $quotation = $quotations->firstWhere('id', $selectedId);
        if (! $quotation) {
            throw ValidationException::withMessages([
                'selected_quotation_id' => 'Quotation pemenang tidak valid untuk CBA ini.',
            ]);
        }

        return $quotation;
    }

    private function markWinningQuotation(ComparativeBidAnalysis $cba, VendorQuotation $quotation): void
    {
        $ids = $this->resolveCbaQuotations($cba)->pluck('id')->all();
        if ($ids !== []) {
            VendorQuotation::whereIn('id', $ids)->update(['status' => 'evaluated']);
        }
        $quotation->update(['status' => 'selected']);
    }

    /**
     * Strict completeness audit for a CBA. Any non-empty list blocks finalization, approval, RFQ, and PO/Contract.
     *
     * @return array<int, string>
     */
    private function cbaCompletionGaps(ComparativeBidAnalysis $cba, ?PurchaseRequest $pr, array $policy): array
    {
        $gaps = [];
        $vendors = $this->resolveCbaVendors($cba);
        $quotations = $this->resolveCbaQuotations($cba);

        if ($vendors->count() < (int) ($policy['min_quotes'] ?? 0)) {
            $gaps[] = "Vendor kandidat pada CBA belum memenuhi minimal {$policy['min_quotes']} vendor.";
        }
        if ($quotations->count() < (int) ($policy['min_quotes'] ?? 0)) {
            $gaps[] = "Penawaran vendor pada CBA belum lengkap ({$quotations->count()}/{$policy['min_quotes']}).";
        } elseif ($vendors->isNotEmpty()) {
            $quotedVendorIds = $quotations->pluck('vendor_id')->map(fn ($id) => (int) $id)->unique();
            $missingCount = $vendors->filter(fn ($v) => ! $quotedVendorIds->contains((int) $v->id))->count();
            if ($missingCount > 0) {
                $gaps[] = "Masih ada {$missingCount} vendor kandidat pada CBA yang belum memiliki dokumen penawaran.";
            }
        }

        $panelistNames = array_values(array_filter(array_map(fn ($i) => trim((string) ($cba->{"panelist_{$i}_name"} ?? '')), range(1, 5))));
        $requiredPanelists = max(1, (int) ($policy['tender_committee_size'] ?? 0), count($panelistNames));
        if (count($panelistNames) < $requiredPanelists) {
            $gaps[] = "Penugasan panelis CBA belum lengkap (minimal {$requiredPanelists} panelis).";
        } elseif ($quotations->isNotEmpty()) {
            $comparison = is_array($cba->bid_comparison) ? $cba->bid_comparison : [];
            $missingScores = false;
            foreach (range(1, $requiredPanelists) as $p) {
                foreach ($quotations as $q) {
                    $score = $comparison[$q->id]['panelist_scores'][$p] ?? $comparison[(string) $q->id]['panelist_scores'][(string) $p] ?? null;
                    $tech = $score['technical_score'] ?? null;
                    $fin = $score['financial_score'] ?? null;
                    if (! is_array($score) || $tech === null || $tech === '' || $fin === null || $fin === '') {
                        $missingScores = true;
                        break 2;
                    }
                }
            }
            if ($missingScores) {
                $gaps[] = 'Penilaian Technical dan Financial dari seluruh panelis belum lengkap untuk semua vendor.';
            }
        }

        if (! $cba->selected_quotation_id || ! $cba->selected_vendor_id) {
            $gaps[] = 'Vendor/quotation pemenang pada CBA belum dipilih.';
        }

        if (! empty($policy['requires_justification']) && blank($cba->selection_reason)) {
            $gaps[] = 'Alasan pemilihan (Justification of Decision) wajib diisi pada CBA untuk pengadaan di atas Rp 50.000.000.';
        }

        return $gaps;
    }

    private function assertCbaApprovedAndComplete(
        ?ComparativeBidAnalysis $cba,
        PurchaseRequest $pr,
        array $policy,
        ApprovalWorkflowService $workflow,
        $user,
    ): void {
        if (! $cba) {
            throw ValidationException::withMessages([
                'cba' => 'Untuk pengadaan di atas Rp 10.000.000, buat dan selesaikan CBA terlebih dahulu sebelum membuat RFQ.',
            ]);
        }

        $gaps = $this->cbaCompletionGaps($cba, $pr, $policy);
        if ($gaps !== []) {
            throw ValidationException::withMessages(['cba' => $gaps[0]]);
        }

        if ($cba->status !== 'approved') {
            throw ValidationException::withMessages([
                'cba' => 'CBA harus berstatus Approved melalui Approval Matrix terlebih dahulu sebelum lanjut ke tahap berikutnya.',
            ]);
        }

        $approvalProgress = $workflow->progressFor('cba', $cba, $user);
        if (($approvalProgress['requires_approval'] ?? false)
            && ! in_array($approvalProgress['status'] ?? null, ['approved', 'completed'], true)) {
            throw ValidationException::withMessages([
                'approval' => 'Seluruh tahap approval CBA harus selesai sebelum melanjutkan ke RFQ / PO.',
            ]);
        }
    }

    private function findActiveCbaForPr(PurchaseRequest $purchaseRequest): ?ComparativeBidAnalysis
    {
        return ComparativeBidAnalysis::query()
            ->where(function ($q) use ($purchaseRequest) {
                $q->where('purchase_request_id', $purchaseRequest->id)
                    ->orWhereHas('rfq', fn ($rfq) => $rfq->where('purchase_request_id', $purchaseRequest->id));
            })
            ->where('status', '!=', 'rejected')
            ->latest('id')
            ->first();
    }

    private function resolveCbaPurchaseRequest(ComparativeBidAnalysis $cba): ?PurchaseRequest
    {
        $cba->loadMissing(['purchaseRequest.lines', 'rfq.purchaseRequest.lines']);

        return $cba->purchaseRequest ?? $cba->rfq?->purchaseRequest;
    }

    private function resolveCbaVendors(ComparativeBidAnalysis $cba): Collection
    {
        $cba->loadMissing(['vendors:id,code,name,address', 'rfq.vendors:id,code,name,address']);
        if ($cba->vendors->isNotEmpty()) {
            return $cba->vendors;
        }

        return $cba->rfq?->vendors ?? collect();
    }

    private function resolveCbaQuotations(ComparativeBidAnalysis $cba): Collection
    {
        $cba->loadMissing(['quotations.vendor:id,code,name,address', 'rfq.quotations.vendor:id,code,name,address']);
        $merged = $cba->quotations->concat($cba->rfq?->quotations ?? collect());

        return $merged->unique('id')->values();
    }

    private function resolveFormalRfqForCba(ComparativeBidAnalysis $cba, ?PurchaseRequest $pr): ?Rfq
    {
        $cba->loadMissing(['formalRfq', 'rfq']);
        $rfq = $cba->formalRfq ?? $cba->rfq;
        if ($rfq && $rfq->status !== 'cancelled') {
            return $rfq;
        }
        if ($pr) {
            return $pr->rfqs()->where('status', '!=', 'cancelled')->latest('id')->first();
        }

        return null;
    }

    private function formatCbaRow(ComparativeBidAnalysis $cba): array
    {
        $pr = $this->resolveCbaPurchaseRequest($cba);
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        $vendors = $this->resolveCbaVendors($cba);
        $quotations = $this->resolveCbaQuotations($cba);
        $formalRfq = $this->resolveFormalRfqForCba($cba, $pr);
        $formattedCba = $this->formatCba($cba);
        $issuedPo = $pr?->purchaseOrders()->where('status', '!=', 'cancelled')->latest('id')->first(['id', 'po_number', 'status', 'payment_method']);
        $issuedContract = $pr?->contracts()->whereNotIn('status', ['terminated', 'cancelled'])->latest('id')->first(['id', 'contract_number', 'title', 'status', 'total_value', 'payment_method']);

        return [
            'id' => $cba->id,
            'cba_id' => $cba->id,
            'cba_number' => $cba->cba_number,
            'rfq_id' => $formalRfq?->id,
            'rfq_number' => $formalRfq?->rfq_number,
            'rfq_date' => $cba->analysis_date?->toDateString() ?: $formalRfq?->rfq_date?->toDateString(),
            'pr_number' => $pr?->pr_number,
            'purchase_request_id' => $pr?->id,
            'project_name' => $pr?->project?->name,
            'donor_name' => $pr?->donor_name,
            'vendor_name' => $cba->selectedVendor?->name ?: $pr?->vendor?->name,
            'total_amount' => $pr?->total_amount,
            'procurement_policy' => $policy,
            'status' => $cba->status,
            'is_complete' => $formattedCba['is_complete'],
            'completion_gaps' => $formattedCba['completion_gaps'],
            'purchase_request' => $pr,
            'vendors' => $vendors->map(fn ($vendor) => [
                'id' => $vendor->id,
                'code' => $vendor->code,
                'name' => $vendor->name,
                'address' => $vendor->address,
                'status' => $vendor->pivot?->status,
            ])->values(),
            'quotations' => $quotations->map(fn ($q) => $this->formatQuotation($q))->values(),
            'cba' => $formattedCba,
            'formal_rfq' => $formalRfq ? [
                'id' => $formalRfq->id,
                'rfq_number' => $formalRfq->rfq_number,
                'rfq_date' => $formalRfq->rfq_date?->toDateString(),
                'submission_deadline' => $formalRfq->submission_deadline?->toDateString(),
                'status' => $formalRfq->status,
            ] : null,
            'issued_po' => $issuedPo,
            'issued_contract' => $issuedContract,
        ];
    }

    private function formatRfq(Rfq $rfq): array
    {
        $procurementPolicy = $this->procurementThreshold((float) ($rfq->purchaseRequest?->total_amount ?? 0), $rfq->purchaseRequest);
        $linkedCba = $rfq->sourceCba ?? $rfq->cba;
        $issuedPo = $rfq->purchaseRequest?->purchaseOrders()
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->first(['id', 'po_number', 'status', 'payment_method']);
        $issuedContract = $rfq->purchaseRequest?->contracts()
            ->whereNotIn('status', ['terminated', 'cancelled'])
            ->latest('id')
            ->first(['id', 'contract_number', 'title', 'status', 'total_value', 'payment_method']);

        $quotations = $rfq->quotations->isNotEmpty()
            ? $rfq->quotations
            : ($linkedCba ? $this->resolveCbaQuotations($linkedCba) : collect());

        return [
            'id' => $rfq->id,
            'cba_id' => $rfq->cba_id ?? $linkedCba?->id,
            'fiscal_year_id' => $rfq->fiscal_year_id,
            'fiscal_year' => $rfq->fiscalYear?->only(['id', 'year', 'name']),
            'rfq_number' => $rfq->rfq_number,
            'pr_number' => $rfq->purchaseRequest?->pr_number,
            'purchase_request_id' => $rfq->purchase_request_id,
            'project_name' => $rfq->purchaseRequest?->project?->name,
            'donor_name' => $rfq->purchaseRequest?->donor_name,
            'vendor_name' => $linkedCba?->selectedVendor?->name ?: $rfq->purchaseRequest?->vendor?->name,
            'total_amount' => $rfq->purchaseRequest?->total_amount,
            'procurement_policy' => $procurementPolicy,
            'rfq_date' => $rfq->rfq_date?->toDateString(),
            'submission_deadline' => $rfq->submission_deadline?->toDateString(),
            'required_delivery_date' => $rfq->required_delivery_date?->toDateString(),
            'delivery_method' => $rfq->delivery_method,
            'payment_terms' => $rfq->payment_terms,
            'supplier_vendor_id' => $rfq->supplier_vendor_id,
            'supplier_contact_name' => $rfq->supplier_contact_name,
            'supplier_email' => $rfq->supplier_email,
            'supplier_phone' => $rfq->supplier_phone,
            'supplier_fax' => $rfq->supplier_fax,
            'supplier_mobile' => $rfq->supplier_mobile,
            'supplier_address' => $rfq->supplier_address,
            'procurement_contact_name' => $rfq->procurement_contact_name,
            'procurement_contact_email' => $rfq->procurement_contact_email,
            'procurement_address' => $rfq->procurement_address,
            'other_tax' => $rfq->other_tax,
            'other_charges' => $rfq->other_charges,
            'checked_by' => $rfq->checked_by,
            'checked_by_title' => $rfq->checked_by_title,
            'budget_holder_name' => $rfq->budget_holder_name,
            'budget_holder_title' => $rfq->budget_holder_title,
            'supplier_acceptance_name' => $rfq->supplier_acceptance_name,
            'supplier_acceptance_title' => $rfq->supplier_acceptance_title,
            'terms' => $rfq->terms,
            'status' => $rfq->status,
            'purchase_request' => $rfq->purchaseRequest,
            'vendors' => $rfq->vendors->map(fn ($vendor) => ['id' => $vendor->id, 'code' => $vendor->code, 'name' => $vendor->name, 'address' => $vendor->address, 'status' => $vendor->pivot?->status])->values(),
            'quotations' => $quotations->map(fn ($q) => $this->formatQuotation($q))->values(),
            'cba' => $linkedCba ? $this->formatCba($linkedCba) : null,
            'issued_po' => $issuedPo,
            'issued_contract' => $issuedContract,
        ];
    }

    private function formatQuotation(VendorQuotation $quotation): array
    {
        return [
            'id' => $quotation->id,
            'cba_id' => $quotation->cba_id,
            'rfq_id' => $quotation->rfq_id,
            'vendor_id' => $quotation->vendor_id,
            'vendor_name' => $quotation->vendor?->name,
            'vendor_address' => $quotation->vendor?->address,
            'vendor' => $quotation->vendor?->only(['id', 'code', 'name', 'address']),
            'quotation_number' => $quotation->quotation_number,
            'quotation_date' => $quotation->quotation_date?->toDateString(),
            'total_amount' => $quotation->total_amount,
            'currency_code' => $quotation->currency_code,
            'terms' => $quotation->terms,
            'delivery_terms' => $quotation->delivery_terms,
            'technical_score' => $quotation->technical_score,
            'financial_score' => $quotation->financial_score,
            'total_score' => $quotation->total_score,
            'status' => $quotation->status,
            'attachment_name' => $quotation->attachment_name,
            'attachment_path' => $quotation->attachment_path,
            'has_attachment' => filled($quotation->attachment_path),
        ];
    }

    private function formatCba(ComparativeBidAnalysis $cba): array
    {
        $pr = $this->resolveCbaPurchaseRequest($cba);
        $policy = $this->procurementThreshold((float) ($pr?->total_amount ?? 0), $pr);
        $gaps = $this->cbaCompletionGaps($cba, $pr, $policy);
        $formalRfq = $this->resolveFormalRfqForCba($cba, $pr);

        return [
            'id' => $cba->id,
            'fiscal_year_id' => $pr?->fiscal_year_id ?? $cba->rfq?->fiscal_year_id,
            'fiscal_year' => ($pr?->fiscalYear ?? $cba->rfq?->fiscalYear)?->only(['id', 'year', 'name']),
            'cba_number' => $cba->cba_number,
            'rfq_id' => $formalRfq?->id ?? $cba->rfq_id,
            'purchase_request_id' => $pr?->id ?? $cba->purchase_request_id,
            'rfq_number' => $formalRfq?->rfq_number ?? $cba->rfq?->rfq_number,
            'pr_number' => $pr?->pr_number,
            'analysis_date' => $cba->analysis_date?->toDateString(),
            'selected_vendor_id' => $cba->selected_vendor_id,
            'selected_vendor_name' => $cba->selectedVendor?->name,
            'selected_vendor' => $cba->selectedVendor?->only(['id', 'code', 'name']),
            'selected_quotation_id' => $cba->selected_quotation_id,
            'selected_quotation_amount' => $cba->selectedQuotation?->total_amount,
            'selected_quotation' => $cba->selectedQuotation ? [
                'id' => $cba->selectedQuotation->id,
                'quotation_number' => $cba->selectedQuotation->quotation_number,
                'total_amount' => $cba->selectedQuotation->total_amount,
            ] : null,
            'selection_reason' => $cba->selection_reason,
            'remarks' => $cba->remarks,
            'bidding_results' => $cba->bidding_results,
            'prepared_by' => $cba->prepared_by,
            'prepared_by_position' => $cba->prepared_by_position,
            'budget_holder_name' => $cba->budget_holder_name,
            'budget_holder_position' => $cba->budget_holder_position,
            'panelist_1_name' => $cba->panelist_1_name,
            'panelist_1_position' => $cba->panelist_1_position,
            'panelist_2_name' => $cba->panelist_2_name,
            'panelist_2_position' => $cba->panelist_2_position,
            'panelist_3_name' => $cba->panelist_3_name,
            'panelist_3_position' => $cba->panelist_3_position,
            'panelist_4_name' => $cba->panelist_4_name,
            'panelist_4_position' => $cba->panelist_4_position,
            'panelist_5_name' => $cba->panelist_5_name,
            'panelist_5_position' => $cba->panelist_5_position,
            'bid_comparison' => $cba->bid_comparison,
            'status' => $cba->status,
            'is_complete' => $gaps === [],
            'completion_gaps' => $gaps,
            'approval_progress' => app(ApprovalWorkflowService::class)->progressFor('cba', $cba, request()->user()),
        ];
    }

    private function normalizePanelistName(?string $name): string
    {
        return strtolower(trim(preg_replace('/\s+id\d+$/i', '', preg_replace('/\s*\([^)]*\)\s*$/', '', (string) $name))));
    }

    private function resolvedEmployeeNameFor($user): ?string
    {
        $user->loadMissing('employee');
        if ($user->employee?->name) {
            return trim((string) $user->employee->name);
        }

        if (! empty($user->email)) {
            $employeeName = Employee::query()
                ->whereRaw('LOWER(email) = ?', [strtolower(trim((string) $user->email))])
                ->value('name');
            if ($employeeName) {
                return trim((string) $employeeName);
            }
        }

        return null;
    }

    private function userMatchesPanelistName($user, ?string $assignedName): bool
    {
        $normalizedAssigned = $this->normalizePanelistName($assignedName);
        if ($normalizedAssigned === '') {
            return false;
        }
        $currentNames = array_filter([
            $this->resolvedEmployeeNameFor($user),
            trim((string) $user->name),
        ]);

        return collect($currentNames)->contains(
            fn ($name) => $this->normalizePanelistName($name) === $normalizedAssigned,
        );
    }

    /**
     * @return array<int, int>
     */
    private function panelistCbaIdsFor($user): array
    {
        $employeeName = $this->resolvedEmployeeNameFor($user);
        $currentNames = array_values(array_unique(array_filter([
            $this->normalizePanelistName($employeeName),
            $this->normalizePanelistName($user->name),
        ])));
        if ($currentNames === []) {
            return [];
        }

        $candidates = ComparativeBidAnalysis::query()
            ->select(['id', 'panelist_1_name', 'panelist_2_name', 'panelist_3_name', 'panelist_4_name', 'panelist_5_name'])
            ->where(function ($q) {
                $q->whereNotNull('panelist_1_name')
                    ->orWhereNotNull('panelist_2_name')
                    ->orWhereNotNull('panelist_3_name')
                    ->orWhereNotNull('panelist_4_name')
                    ->orWhereNotNull('panelist_5_name');
            })
            ->get();

        $ids = [];
        foreach ($candidates as $cba) {
            for ($i = 1; $i <= 5; $i++) {
                $normalized = $this->normalizePanelistName($cba->{"panelist_{$i}_name"});
                if ($normalized !== '' && in_array($normalized, $currentNames, true)) {
                    $ids[] = (int) $cba->id;
                    break;
                }
            }
        }

        return $ids;
    }

    private function validatePanelistEvaluations(array $comparison, array $quotationIds, int $panelistCount): void
    {
        foreach (range(1, $panelistCount) as $panelistNumber) {
            foreach ($quotationIds as $quotationId) {
                $bidder = is_array($comparison[$quotationId] ?? null)
                    ? $comparison[$quotationId]
                    : (is_array($comparison[(string) $quotationId] ?? null) ? $comparison[(string) $quotationId] : []);
                $panelistScores = is_array($bidder['panelist_scores'] ?? null) ? $bidder['panelist_scores'] : [];
                $score = $panelistScores[$panelistNumber] ?? $panelistScores[(string) $panelistNumber] ?? null;
                $technical = $score['technical_score'] ?? null;
                $financial = $score['financial_score'] ?? null;
                if (! is_array($score)
                    || $technical === null || $technical === ''
                    || $financial === null || $financial === ''
                    || (float) $technical < 0 || (float) $technical > 100
                    || (float) $financial < 0 || (float) $financial > 100) {
                    throw ValidationException::withMessages([
                        'bid_comparison' => 'Lengkapi nilai Technical dan Financial panelis untuk semua quotation (0–100).',
                    ]);
                }
            }
        }
    }

    private function nextRfqNumber(): string
    {
        $prefix = 'RFQ-'.now()->format('Ymd').'-';
        $latest = Rfq::withoutGlobalScopes()->where('rfq_number', 'LIKE', $prefix.'%')->orderByDesc('id')->value('rfq_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }
        $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (Rfq::withoutGlobalScopes()->where('rfq_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function nextCbaNumber(): string
    {
        $prefix = 'CBA-'.now()->format('Ymd').'-';
        $latest = ComparativeBidAnalysis::withoutGlobalScopes()->where('cba_number', 'LIKE', $prefix.'%')->orderByDesc('id')->value('cba_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }
        $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (ComparativeBidAnalysis::withoutGlobalScopes()->where('cba_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function nextPoNumber(): string
    {
        $prefix = 'PO-'.now()->format('Ymd').'-';
        $latest = PurchaseOrder::withoutGlobalScopes()->where('po_number', 'LIKE', $prefix.'%')->orderByDesc('id')->value('po_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }
        $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (PurchaseOrder::withoutGlobalScopes()->where('po_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function nextContractNumber(): string
    {
        $prefix = 'CTR-'.now()->format('Y').'-';
        $seq = Contract::withoutGlobalScopes()->withTrashed()->count() + 1;
        $candidate = $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        while (Contract::withoutGlobalScopes()->withTrashed()->where('contract_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
