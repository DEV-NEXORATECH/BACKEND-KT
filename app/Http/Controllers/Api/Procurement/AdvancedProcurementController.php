<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Procurement\ComparativeBidAnalysis;
use App\Models\Procurement\Contract;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\Rfq;
use App\Models\Procurement\VendorQuotation;
use App\Services\Procurement\ProcurementPolicyService;
use App\Services\Rbac\DataScopeService;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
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

    public function rfqs(Request $request): JsonResponse
    {
        $query = $this->rfqListingQuery($request);
        app(DataScopeService::class)->applyRelatedProjectScope($query, $request->user(), 'created_by', 'purchaseRequest');
        return $this->rfqResponse($query, $request);
    }

    public function cbas(Request $request): JsonResponse
    {
        $user = $request->user();
        $hasViewPermission = $user->hasPermission('procurement.cba.view');
        $assignedCbaIds = $hasViewPermission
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

        $query = $this->rfqListingQuery($request)->whereHas('quotations');
        if (! $hasViewPermission) {
            $query->whereHas('cba', fn ($q) => $q->whereIn('id', $assignedCbaIds));
        }
        // CBA viewers/panelists need to see the RFQs assigned for evaluation,
        // even when they did not create the RFQ or own its project.
        $rfqRows = $query->latest('id')->get()->map(function ($rfq) {
            /** @var Rfq $rfq */
            return $this->formatRfq($rfq);
        });
        $standalone = ComparativeBidAnalysis::with(['purchaseRequest.lines', 'selectedVendor:id,code,name', 'selectedQuotation'])
            ->whereNull('rfq_id')
            ->whereNotNull('purchase_request_id')
            ->when(! $hasViewPermission, fn ($q) => $q->whereIn('id', $assignedCbaIds))
            ->when($request->filled('fiscal_year_id'), fn ($q) => $q->whereHas('purchaseRequest', fn ($pr) => $pr->where('fiscal_year_id', (int) $request->query('fiscal_year_id'))))
            ->get()
            ->map(function ($cba) {
                /** @var ComparativeBidAnalysis $cba */
                return [
                    'id' => null,
                    'rfq_number' => null,
                    'rfq_date' => $cba->analysis_date?->toDateString(),
                    'purchase_request' => $cba->purchaseRequest,
                    'quotations' => [],
                    'cba' => $this->formatCba($cba),
                ];
            });
        $items = $rfqRows->concat($standalone)->sortByDesc('rfq_date')->values();
        return response()->json(['success' => true, 'data' => $items, 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $items->count(), 'total' => $items->count()]]);
    }

    private function rfqResponse(Builder $query, Request $request): JsonResponse
    {
        $query = $request->query('sort') === 'oldest' ? $query->oldest('id') : $query->latest('id');
        $rows = $request->has('page') || $request->has('per_page')
            ? $query->paginate(min(100, max(1, (int) $request->query('per_page', 10))))
            : null;
        $items = $rows ? $rows->items() : $query->get();
        return response()->json(['success' => true, 'data' => collect($items)->map(fn (Rfq $rfq) => $this->formatRfq($rfq)), 'meta' => $rows ? ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()] : null]);
    }

    private function rfqListingQuery(Request $request): Builder
    {
        return Rfq::with(['purchaseRequest.lines', 'purchaseRequest.project:id,name', 'purchaseRequest.vendor:id,code,name', 'vendors:id,code,name,address', 'quotations.vendor:id,code,name,address', 'cba.selectedVendor:id,code,name,address'])
            ->when($request->filled('fiscal_year_id'), fn ($query) => $query->where('fiscal_year_id', (int) $request->query('fiscal_year_id')));
    }

    public function createRfq(PurchaseRequest $purchaseRequest, Request $request): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'RFQ hanya dapat dibuat dari PR approved.']);
        }
        if ($purchaseRequest->procurement_route && $purchaseRequest->procurement_route !== 'rfq') {
            throw ValidationException::withMessages(['procurement_route' => 'PR ini sudah menggunakan jalur procurement lain.']);
        }

        $existingRfq = $purchaseRequest->rfqs()
            ->whereNotIn('status', ['cancelled'])
            ->latest('id')
            ->first();
        if ($existingRfq) {
            return response()->json([
                'success' => true,
                'message' => 'RFQ untuk PR ini sudah tersedia.',
                'data' => $this->formatRfq($existingRfq->load(['purchaseRequest.lines', 'vendors', 'quotations.vendor', 'cba.selectedVendor'])),
            ]);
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
            'vendor_ids' => ['required', 'array', 'min:1'],
            'vendor_ids.*' => ['integer', 'exists:vendors,id'],
        ]);

        $policy = $this->procurementThreshold((float) $purchaseRequest->total_amount);
        if ($policy['min_quotes'] === 0) {
            throw ValidationException::withMessages(['status' => 'Nominal 0 – Rp 2.000.000 menggunakan Direct Receipt / Invoice, bukan RFQ.']);
        }
        if (count($data['vendor_ids']) < $policy['min_quotes']) {
            throw ValidationException::withMessages([
                'vendor_ids' => "Nilai PR membutuhkan minimal {$policy['min_quotes']} quotation/vendor sesuai threshold procurement.",
            ]);
        }
        if ($policy['max_quotes'] !== null && count($data['vendor_ids']) > $policy['max_quotes']) {
            throw ValidationException::withMessages([
                'vendor_ids' => "Proses Single Quote (Rp 2.000.001 – Rp 10.000.000) maksimal mengundang {$policy['max_quotes']} vendor.",
            ]);
        }

        $purchaseRequestVendorIds = collect($purchaseRequest->vendor_ids ?: ($purchaseRequest->vendor_id ? [$purchaseRequest->vendor_id] : []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        if ($purchaseRequestVendorIds->count() >= $policy['min_quotes'] && collect($data['vendor_ids'])->diff($purchaseRequestVendorIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'vendor_ids' => 'RFQ hanya boleh memakai vendor yang sudah dipilih pada Purchase Request.',
            ]);
        }

        $rfq = DB::transaction(function () use ($purchaseRequest, $data) {
            $purchaseRequest->update(['procurement_route' => 'rfq']);
            $rfq = Rfq::create([
                'fiscal_year_id' => $purchaseRequest->fiscal_year_id,
                'purchase_request_id' => $purchaseRequest->id,
                'rfq_number' => $this->nextRfqNumber(),
                'rfq_date' => $data['rfq_date'],
                'submission_deadline' => $data['submission_deadline'] ?? null,
                'required_delivery_date' => $data['required_delivery_date'] ?? null,
                'delivery_method' => $data['delivery_method'] ?? null,
                'payment_terms' => $data['payment_terms'] ?? null,
                'supplier_vendor_id' => $data['supplier_vendor_id'] ?? null,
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
            $rfq->vendors()->sync(collect($data['vendor_ids'])->mapWithKeys(fn ($id) => [$id => ['status' => 'invited']])->all());

            return $rfq->load(['purchaseRequest:id,pr_number,status', 'vendors:id,code,name', 'quotations.vendor:id,code,name', 'cba.selectedVendor:id,code,name']);
        });

        return response()->json(['success' => true, 'message' => 'RFQ berhasil dibuat sebagai dokumen internal; tidak dikirim ke vendor melalui sistem.', 'data' => $this->formatRfq($rfq)], Response::HTTP_CREATED);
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

        $rfq->loadMissing('purchaseRequest');
        $policy = $this->procurementThreshold((float) ($rfq->purchaseRequest?->total_amount ?? 0));
        $existingQuotation = $rfq->quotations()->where('vendor_id', $data['vendor_id'])->exists();
        if ($policy['min_quotes'] === 0) {
            throw ValidationException::withMessages(['status' => 'PR ini tidak menggunakan RFQ quotation.']);
        }
        if ($policy['max_quotes'] !== null && $rfq->quotations()->count() >= $policy['max_quotes']) {
            throw ValidationException::withMessages([
                'quotations' => "Proses Single Quote (Rp 2.000.001 – Rp 10.000.000) hanya mengizinkan maksimal {$policy['max_quotes']} quotation.",
            ]);
        }
        if ($existingQuotation) {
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

        return response()->json(['success' => true, 'message' => 'Quotation vendor berhasil dicatat.', 'data' => $this->formatQuotation($quotation->load('vendor:id,code,name'))], Response::HTTP_CREATED);
    }

    public function closeRfq(Rfq $rfq): JsonResponse
    {
        if (! in_array($rfq->status, ['issued', 'closed'], true)) throw ValidationException::withMessages(['status' => 'RFQ hanya dapat ditutup dari status issued.']);
        $rfq->update(['status' => 'closed']);
        return response()->json(['success' => true, 'message' => 'RFQ berhasil ditutup.', 'data' => $this->formatRfq($rfq->fresh(['purchaseRequest:id,pr_number,status', 'vendors:id,code,name', 'quotations.vendor:id,code,name', 'cba.selectedVendor:id,code,name']))]);
    }

    public function cancelRfq(Rfq $rfq): JsonResponse
    {
        if (in_array($rfq->status, ['closed', 'cancelled'], true)) throw ValidationException::withMessages(['status' => 'RFQ tidak dapat dibatalkan dari status saat ini.']);
        $rfq->update(['status' => 'cancelled']);
        return response()->json(['success' => true, 'message' => 'RFQ berhasil dibatalkan.', 'data' => $this->formatRfq($rfq->fresh(['purchaseRequest:id,pr_number,status', 'vendors:id,code,name', 'quotations.vendor:id,code,name', 'cba.selectedVendor:id,code,name']))]);
    }

    public function createCba(Rfq $rfq, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($rfq->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'CBA tidak dapat dibuat dari RFQ yang sudah dibatalkan.']);
        }
        $rfq->loadMissing('purchaseRequest');
        $policy = $this->procurementThreshold((float) $rfq->purchaseRequest?->total_amount);
        if (! $policy['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Nilai PR ini menggunakan RFQ + quotation langsung ke PO, tanpa CBA.']);
        }
        if ($rfq->quotations()->count() < $policy['min_quotes']) {
            throw ValidationException::withMessages([
                'quotations' => "CBA membutuhkan minimal {$policy['min_quotes']} quotation yang tercatat.",
            ]);
        }
        $existingCba = $rfq->cba()->first();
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

        // Preserve existing panelist assignments when finalizing winner selection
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

        $panelistNames = array_values(array_filter(array_map(
            fn ($index) => $data["panelist_{$index}_name"] ?? null,
            range(1, 5),
        )));
        if (count($panelistNames) !== count(array_unique($panelistNames))) {
            throw ValidationException::withMessages(['panelist_1_name' => 'Panelis tidak boleh sama.']);
        }
        $requiredPanelistCount = max(1, (int) ($policy['tender_committee_size'] ?? 0), count($panelistNames));
        for ($index = 1; $index <= $requiredPanelistCount; $index++) {
            if (empty($data["panelist_{$index}_name"])) {
                throw ValidationException::withMessages([
                    "panelist_{$index}_name" => 'Semua panelis yang ditampilkan wajib dipilih.',
                ]);
            }
        }
        $quotation = null;
        if (! empty($data['selected_quotation_id'])) {
            if (! $existingCba) {
                throw ValidationException::withMessages(['status' => 'Simpan penugasan panelis terlebih dahulu. Nilai hanya diisi melalui akun panelis.']);
            }
            $data['bid_comparison'] = $existingCba->bid_comparison ?? [];
            if (blank($data['selection_reason'] ?? null)) {
                throw ValidationException::withMessages(['selection_reason' => 'Alasan pemilihan wajib diisi saat menentukan pemenang.']);
            }
            $this->validatePanelistEvaluations(
                $data['bid_comparison'] ?? [],
                $rfq->quotations()->pluck('id')->all(),
                $requiredPanelistCount,
            );
            $quotation = VendorQuotation::where('rfq_id', $rfq->id)->findOrFail($data['selected_quotation_id']);
        }

        $cba = DB::transaction(function () use ($rfq, $quotation, $data) {
            if ($quotation) {
                VendorQuotation::where('rfq_id', $rfq->id)->update(['status' => 'evaluated']);
                $quotation->update(['status' => 'selected']);
                $rfq->update(['status' => 'closed']);
            }

            return ComparativeBidAnalysis::updateOrCreate(
                ['rfq_id' => $rfq->id],
                [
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
                ],
            )->load(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation']);
        });

        // Generating the scored CBA is also the submission point for its
        // approval workflow. A panelist assignment-only save must not start
        // approval before a winning quotation has been generated.
        if ($quotation && $cba->status === 'draft') {
            $workflow->start(
                'cba',
                $cba,
                (float) ($cba->selectedQuotation?->total_amount ?? 0),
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
        $cba->loadMissing('rfq.purchaseRequest');
        $policy = $this->procurementThreshold((float) $cba->rfq?->purchaseRequest?->total_amount);
        $minimumPanelists = max(1, (int) ($policy['tender_committee_size'] ?? 0));

        $data = $request->validate([
            'panelist_count' => ['required', 'integer', 'min:1', 'max:5'],
            'panelist_1_name' => ['nullable', 'string', 'max:120'],
            'panelist_2_name' => ['nullable', 'string', 'max:120'],
            'panelist_3_name' => ['nullable', 'string', 'max:120'],
            'panelist_4_name' => ['nullable', 'string', 'max:120'],
            'panelist_5_name' => ['nullable', 'string', 'max:120'],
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
            $assignments["panelist_{$index}_name"] = $index <= $panelistCount
                ? $panelistNames[$index - 1]
                : null;
            $assignments["panelist_{$index}_position"] = null;
        }

        $cba->update($assignments);

        return response()->json([
            'success' => true,
            'message' => 'Assignment panelis berhasil diperbarui.',
            'data' => $this->formatCba($cba->fresh(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation'])),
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
        $isAssignedPanelist = $this->userMatchesPanelistName($user, $assignedName);
        if ($assignedName === '' || ! $isAssignedPanelist) {
            abort(403, 'Hanya panelis yang ditugaskan yang dapat mengisi penilaian ini.');
        }

        $rfq = $cba->loadMissing('rfq')->rfq;
        if (! $rfq) {
            throw ValidationException::withMessages(['cba' => 'CBA ini belum terhubung ke RFQ vendor.']);
        }

        $quotationIds = $rfq->quotations()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $comparison = is_array($cba->bid_comparison) ? $cba->bid_comparison : [];
        foreach ($data['scores'] as $quotationId => $score) {
            if (! in_array((string) $quotationId, $quotationIds, true) || ! is_array($score)) {
                throw ValidationException::withMessages(['scores' => 'Quotation penilaian tidak valid untuk RFQ ini.']);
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
            'data' => $this->formatCba($cba->fresh(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation'])),
        ]);
    }

    public function createCbaFromPurchaseRequest(PurchaseRequest $purchaseRequest, Request $request): JsonResponse
    {
        if ($purchaseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'CBA hanya dapat dibuat dari PR approved.']);
        }
        if (! $this->procurementThreshold((float) $purchaseRequest->total_amount)['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Nilai PR ini tidak memerlukan CBA.']);
        }

        $policy = $this->procurementThreshold((float) $purchaseRequest->total_amount);
        $rfq = $purchaseRequest->rfqs()
            ->where('status', '!=', 'cancelled')
            ->withCount('quotations')
            ->latest('id')
            ->first();
        if ($purchaseRequest->procurement_route !== 'rfq' || ! $rfq || $rfq->quotations_count < $policy['min_quotes']) {
            throw ValidationException::withMessages(['status' => "CBA hanya dapat dibuat setelah minimal {$policy['min_quotes']} quotation vendor tersedia."]);
        }

        $data = $request->validate([
            'analysis_date' => ['required', 'date'],
            'selection_reason' => ['required', 'string'],
            'remarks' => ['nullable', 'string'],
            'bidding_results' => ['nullable', 'string'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_by_position' => ['nullable', 'string', 'max:120'],
            'budget_holder_name' => ['nullable', 'string', 'max:120'],
            'budget_holder_position' => ['nullable', 'string', 'max:120'],
            'bid_comparison' => ['nullable', 'array'],
        ]);

        $cba = ComparativeBidAnalysis::updateOrCreate(
            ['purchase_request_id' => $purchaseRequest->id, 'rfq_id' => null],
            [...$data, 'selected_vendor_id' => $data['selected_vendor_id'] ?? null, 'cba_number' => $this->nextCbaNumber(), 'status' => 'draft', 'created_by' => $request->user()->id],
        );

        return response()->json(['success' => true, 'message' => 'CBA berhasil dibuat setelah proses RFQ dan quotation selesai.', 'data' => $this->formatCba($cba->load('purchaseRequest'))], Response::HTTP_CREATED);
    }

    public function submitCba(Request $request, ComparativeBidAnalysis $cba, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'draft') throw ValidationException::withMessages(['status' => 'Hanya CBA draft yang dapat diajukan approval.']);
        $run = $workflow->start('cba', $cba, (float) ($cba->selectedQuotation?->total_amount ?? 0), $cba->created_by ?: $request->user()->id);
        return response()->json(['success' => true, 'workflow_managed' => (bool) $run, 'message' => $run ? 'CBA diajukan ke Approval Matrix.' : 'Tidak ada Approval Matrix CBA aktif; CBA siap diapprove.', 'data' => $this->formatCba($cba->fresh(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation']))]);
    }

    public function approveCba(Request $request, ComparativeBidAnalysis $cba, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya CBA draft yang dapat diapprove.']);
        }
        $cba->loadMissing(['rfq.purchaseRequest', 'rfq.quotations', 'purchaseRequest.lines']);
        $purchaseRequest = $cba->rfq?->purchaseRequest ?? $cba->purchaseRequest;
        $policy = $this->procurementThreshold((float) ($purchaseRequest?->total_amount ?? 0));
        $quotationIds = $cba->rfq?->quotations?->pluck('id')->all() ?? [];
        if (! $cba->selected_quotation_id || ! $cba->selected_vendor_id) {
            throw ValidationException::withMessages(['status' => 'CBA belum memiliki quotation pemenang. Lengkapi nilai panelis dan Generate CBA terlebih dahulu.']);
        }
        $assignedPanelists = count(array_filter(array_map(fn ($index) => $cba->{"panelist_{$index}_name"}, range(1, 5))));
        $requiredPanelistCount = max(1, (int) ($policy['tender_committee_size'] ?? 0), $assignedPanelists);
        $this->validatePanelistEvaluations(
            is_array($cba->bid_comparison) ? $cba->bid_comparison : [],
            $quotationIds,
            $requiredPanelistCount,
        );
        $amount = (float) ($cba->selectedQuotation?->total_amount ?? 0);
        $approvalProgress = $workflow->progressFor('cba', $cba, $request->user());
        if (($approvalProgress['requires_approval'] ?? false)
            && ($approvalProgress['status'] ?? null) === 'not_started') {
            $workflow->start('cba', $cba, $amount, $cba->created_by ?: $request->user()->id);
        }
        $approval = $workflow->approve('cba', $cba, $request->user(), $request->input('notes'));
        if (! $approval['managed'] && ! $request->user()->hasPermission('procurement.cba.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk menyetujui CBA ini.');
        }
        if (! $approval['managed'] && $workflow->requiresApproval('cba', $cba, $amount)) throw ValidationException::withMessages(['approval' => 'CBA harus disubmit ke Approval Matrix sebelum approval.']);
        if ($approval['managed'] && ! $approval['completed']) return response()->json(['success' => true, 'message' => "Approval CBA tahap selesai. Menunggu approver level {$approval['next_level']}.", 'data' => $this->formatCba($cba->fresh(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation']))]);
        $cba->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);

        return response()->json(['success' => true, 'message' => 'CBA berhasil diapprove.', 'data' => $this->formatCba($cba->fresh(['rfq.purchaseRequest:id,pr_number', 'selectedVendor:id,code,name', 'selectedQuotation']))]);
    }

    public function createPoFromCba(ComparativeBidAnalysis $cba, Request $request, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($cba->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'PO hanya dapat dibuat dari CBA approved.']);
        }
        $approvalProgress = $workflow->progressFor('cba', $cba, $request->user());
        if (($approvalProgress['requires_approval'] ?? false)
            && ! in_array($approvalProgress['status'] ?? null, ['approved', 'completed'], true)) {
            throw ValidationException::withMessages(['approval' => 'PO belum dapat dibuat sebelum seluruh approval CBA selesai.']);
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

        $cba->load([
            'rfq.purchaseRequest.lines.budgetLine.currency',
            'rfq.purchaseRequest.project.grantAgreement.donor',
            'rfq.quotations',
            'purchaseRequest.lines.budgetLine.currency',
            'purchaseRequest.project.grantAgreement.donor',
            'selectedQuotation.vendor',
        ]);
        $pr = $cba->rfq?->purchaseRequest ?? $cba->purchaseRequest;
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'CBA belum terhubung ke Purchase Request.']);
        }
        if (! $cba->selected_vendor_id || ! $cba->selectedQuotation) {
            throw ValidationException::withMessages(['vendor' => 'Vendor dan quotation pemenang wajib dipilih sebelum PO/Contract dibuat dari CBA.']);
        }

        $policy = $this->procurementThreshold((float) ($pr->total_amount ?? 0), $pr);
        $prVendorIds = collect($pr->vendor_ids ?: ($pr->vendor_id ? [$pr->vendor_id] : []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $rfqQuotationVendorIds = $cba->rfq?->quotations
            ?->pluck('vendor_id')
            ->map(fn ($id) => (int) $id)
            ?? collect();
        if ($prVendorIds->count() >= $policy['min_quotes'] && ! $prVendorIds->contains((int) $cba->selected_vendor_id)) {
            throw ValidationException::withMessages(['vendor' => 'Vendor PO/Contract harus berasal dari daftar vendor pada Purchase Request.']);
        }
        if ($rfqQuotationVendorIds->isNotEmpty() && ! $rfqQuotationVendorIds->contains((int) $cba->selected_vendor_id)) {
            throw ValidationException::withMessages(['vendor' => 'Vendor PO/Contract harus berasal dari quotation RFQ yang sudah dinilai.']);
        }

        $issueType = $data['issue_type'] ?? 'po';
        return $this->issuePoOrContract(
            $pr,
            $cba->rfq,
            $cba,
            $cba->selectedQuotation,
            $data,
            $issueType,
            $cba->selection_reason,
        );
    }

    public function createPoFromRfq(Rfq $rfq, Request $request): JsonResponse
    {
        if ($rfq->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'PO/Contract tidak dapat dibuat dari RFQ yang sudah dibatalkan.']);
        }
        $rfq->load([
            'purchaseRequest.lines.budgetLine.currency',
            'purchaseRequest.project.grantAgreement.donor',
            'quotations.vendor',
        ]);
        $pr = $rfq->purchaseRequest;
        if (! $pr) {
            throw ValidationException::withMessages(['purchase_request' => 'RFQ belum terhubung ke Purchase Request.']);
        }
        $amount = (float) ($pr->total_amount ?? 0);
        $policy = $this->procurementThreshold($amount, $pr);
        if ($amount <= ProcurementPolicyService::TIER_1_MAX || $policy['requires_cba']) {
            throw ValidationException::withMessages(['status' => 'Threshold ini tidak menggunakan jalur PO/Contract langsung dari RFQ.']);
        }
        if ($rfq->quotations()->count() < $policy['min_quotes']) {
            throw ValidationException::withMessages(['quotations' => "Minimal {$policy['min_quotes']} quotation harus tercatat sebelum PO/Contract."]);
        }
        $data = $request->validate([
            'issue_type' => ['nullable', 'in:po,contract'],
            'selected_quotation_id' => ['required', 'integer', 'exists:vendor_quotations,id'],
            'justification_of_decision' => [$amount > ProcurementPolicyService::TIER_2_MAX ? 'required' : 'nullable', 'string', 'max:2000'],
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
        $prVendorIds = collect($pr->vendor_ids ?: ($pr->vendor_id ? [$pr->vendor_id] : []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        if ($prVendorIds->count() >= $policy['min_quotes'] && ! $prVendorIds->contains((int) $quotation->vendor_id)) {
            throw ValidationException::withMessages(['selected_quotation_id' => 'Quotation yang dipilih harus berasal dari vendor pada Purchase Request.']);
        }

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
            'message' => $cba ? 'PO berhasil dibuat dari CBA mengikuti harga quotation pemenang.' : 'PO berhasil dibuat dari RFQ mengikuti harga quotation pemenang.',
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

    private function formatRfq(Rfq $rfq): array
    {
        $procurementPolicy = $this->procurementThreshold((float) ($rfq->purchaseRequest?->total_amount ?? 0), $rfq->purchaseRequest);
        $issuedPo = $rfq->purchaseRequest?->purchaseOrders()
            ->where('status', '!=', 'cancelled')
            ->latest('id')
            ->first(['id', 'po_number', 'status', 'payment_method']);
        $issuedContract = $rfq->purchaseRequest?->contracts()
            ->whereNotIn('status', ['terminated', 'cancelled'])
            ->latest('id')
            ->first(['id', 'contract_number', 'title', 'status', 'total_value', 'payment_method']);

        return [
            'id' => $rfq->id,
            'fiscal_year_id' => $rfq->fiscal_year_id,
            'fiscal_year' => $rfq->fiscalYear?->only(['id', 'year', 'name']),
            'rfq_number' => $rfq->rfq_number,
            'pr_number' => $rfq->purchaseRequest?->pr_number,
            'purchase_request_id' => $rfq->purchase_request_id,
            'project_name' => $rfq->purchaseRequest?->project?->name,
            'donor_name' => $rfq->purchaseRequest?->donor_name,
            'vendor_name' => $rfq->purchaseRequest?->vendor?->name,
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
            'status' => $rfq->status,
            'purchase_request' => $rfq->purchaseRequest,
            'vendors' => $rfq->vendors->map(fn ($vendor) => ['id' => $vendor->id, 'code' => $vendor->code, 'name' => $vendor->name, 'address' => $vendor->address, 'status' => $vendor->pivot?->status])->values(),
            'quotations' => $rfq->quotations->map(fn ($q) => $this->formatQuotation($q))->values(),
            'cba' => $rfq->cba ? $this->formatCba($rfq->cba) : null,
            'issued_po' => $issuedPo,
            'issued_contract' => $issuedContract,
        ];
    }

    private function formatQuotation(VendorQuotation $quotation): array
    {
        return [
            'id' => $quotation->id,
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
        return [
            'id' => $cba->id,
            'fiscal_year_id' => $cba->rfq?->fiscal_year_id,
            'fiscal_year' => $cba->rfq?->fiscalYear?->only(['id', 'year', 'name']),
            'cba_number' => $cba->cba_number,
            'rfq_id' => $cba->rfq_id,
            'purchase_request_id' => $cba->purchase_request_id,
            'rfq_number' => $cba->rfq?->rfq_number,
            'pr_number' => $cba->rfq?->purchaseRequest?->pr_number ?? $cba->purchaseRequest?->pr_number,
            'analysis_date' => $cba->analysis_date?->toDateString(),
            'selected_vendor_id' => $cba->selected_vendor_id,
            'selected_vendor_name' => $cba->selectedVendor?->name,
            'selected_quotation_id' => $cba->selected_quotation_id,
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
            'approval_progress' => app(\App\Services\Approval\ApprovalWorkflowService::class)->progressFor('cba', $cba, request()->user()),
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
            $employeeName = \App\Models\Master\Employee::query()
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
                $bidder = is_array($comparison[$quotationId] ?? null) ? $comparison[$quotationId] : [];
                $panelistScores = is_array($bidder['panelist_scores'] ?? null) ? $bidder['panelist_scores'] : [];
                $score = $panelistScores[$panelistNumber] ?? null;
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
        $prefix = 'RFQ-' . now()->format('Ymd') . '-';
        $latest = Rfq::withoutGlobalScopes()->where('rfq_number', 'LIKE', $prefix . '%')->orderByDesc('id')->value('rfq_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) $seq = ((int) $m[1]) + 1;
        $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (Rfq::withoutGlobalScopes()->where('rfq_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }

    private function nextCbaNumber(): string
    {
        $prefix = 'CBA-' . now()->format('Ymd') . '-';
        $latest = ComparativeBidAnalysis::withoutGlobalScopes()->where('cba_number', 'LIKE', $prefix . '%')->orderByDesc('id')->value('cba_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) $seq = ((int) $m[1]) + 1;
        $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (ComparativeBidAnalysis::withoutGlobalScopes()->where('cba_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }

    private function nextPoNumber(): string
    {
        $prefix = 'PO-' . now()->format('Ymd') . '-';
        $latest = PurchaseOrder::withoutGlobalScopes()->where('po_number', 'LIKE', $prefix . '%')->orderByDesc('id')->value('po_number');
        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) $seq = ((int) $m[1]) + 1;
        $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (PurchaseOrder::withoutGlobalScopes()->where('po_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }

    private function nextContractNumber(): string
    {
        $prefix = 'CTR-' . now()->format('Y') . '-';
        $seq = Contract::withoutGlobalScopes()->withTrashed()->count() + 1;
        $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        while (Contract::withoutGlobalScopes()->withTrashed()->where('contract_number', $candidate)->exists()) {
            $seq++;
            $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        }
        return $candidate;
    }
}
