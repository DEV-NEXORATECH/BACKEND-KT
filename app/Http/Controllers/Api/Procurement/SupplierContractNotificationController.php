<?php
namespace App\Http\Controllers\Api\Procurement;
use App\Http\Controllers\Controller;
use App\Models\Procurement\Contract;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\SupplierContractNotification;
use App\Services\Rbac\DataScopeService;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
class SupplierContractNotificationController extends Controller
{
    private array $scnRelations = [
        'fiscalYear:id,year,name',
        'vendor:id,code,name,type',
        'purchaseRequest:id,pr_number,project_id,donor_name',
        'purchaseRequest.project:id,code,name',
        'purchaseOrder:id,po_number,purchase_request_id,other_tax,other_charges',
        'purchaseOrder.lines:id,purchase_order_id,total_amount',
        'purchaseOrder.purchaseRequest:id,pr_number,project_id,donor_name',
        'purchaseOrder.purchaseRequest.project:id,code,name',
        'contract:id,contract_number,title,status,total_value,project_id,project_name,donor_name',
        'contract.project:id,code,name',
    ];

    private function decorateScn(SupplierContractNotification $item): SupplierContractNotification
    {
        $module = $item->is_consultant_deliverable ? 'consultant_deliverable' : 'scn';
        $item->setAttribute('total_amount', $this->approvalAmount($item));
        $item->setAttribute('approval_progress', app(ApprovalWorkflowService::class)->progressFor($module, $item, request()->user()));
        $item->setAttribute('fund_grant', $item->donor_name
            ?: $item->purchaseRequest?->donor_name
            ?: $item->purchaseOrder?->purchaseRequest?->donor_name
            ?: $item->contract?->donor_name
            ?: $item->purchaseRequest?->project?->name
            ?: $item->purchaseOrder?->purchaseRequest?->project?->name
            ?: $item->contract?->project?->name
            ?: $item->contract?->project_name);
        return $item;
    }

    public function index(Request $request): JsonResponse
    {
        $query = SupplierContractNotification::with($this->scnRelations);
        $canAccessAll = app(DataScopeService::class)->canAccessAll($request->user())
            || in_array($request->user()?->role?->slug, ['procurement-officer', 'procurement-manager'], true);
        if (! $canAccessAll) {
            $projectIds = app(DataScopeService::class)->accessibleProjectIds($request->user());
            $workflow = app(ApprovalWorkflowService::class);
            $visibleScnIds = array_unique(array_merge(
                $workflow->visibleApprovableIdsFor($request->user(), 'scn', SupplierContractNotification::class),
                $workflow->visibleApprovableIdsFor($request->user(), 'consultant_deliverable', SupplierContractNotification::class),
            ));
            $query->where(function ($inner) use ($request, $projectIds, $visibleScnIds) {
                $inner->where('created_by', $request->user()->id);
                if ($projectIds !== []) {
                    $inner->orWhereHas('purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('purchaseOrder.purchaseRequest', fn ($q) => $q->whereIn('project_id', $projectIds))
                        ->orWhereHas('contract', fn ($q) => $q->whereIn('project_id', $projectIds));
                }
                if ($visibleScnIds !== []) {
                    $inner->orWhereIn('id', $visibleScnIds);
                }
            });
        }
        $query->when($request->boolean('consultant_deliverables'), fn ($q) => $q->where('is_consultant_deliverable', true));
        $query->when($request->filled('search'), fn ($q) => $q->where(function ($nested) use ($request) { $term = '%'.$request->query('search').'%'; $nested->where('scn_number', 'like', $term)->orWhere('subject', 'like', $term); }));
        $query->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')));
        $rows = $query->latest('id')->when($request->has('page') || $request->has('per_page'), fn ($q) => $q->paginate(min(100, max(1, (int) $request->query('per_page', 10)))), fn ($q) => $q->get());
        $items = collect($rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? $rows->items() : $rows)->map(fn ($item) => $this->decorateScn($item));
        return response()->json(['success' => true, 'data' => $items, 'meta' => $rows instanceof \Illuminate\Pagination\LengthAwarePaginator ? ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()] : null]);
    }
    public function show(SupplierContractNotification $supplierContractNotification): JsonResponse { $item = $this->decorateScn($supplierContractNotification->load($this->scnRelations)); return response()->json(['success'=>true,'data'=>$item]); }
    public function update(Request $request, SupplierContractNotification $supplierContractNotification): JsonResponse { if ($supplierContractNotification->status !== 'draft') throw ValidationException::withMessages(['status'=>'SCN hanya dapat diubah saat draft.']); $data=$request->validate(['notification_date'=>['sometimes','date'],'completion_date'=>['nullable','date'],'subject'=>['sometimes','string','max:200'],'notes'=>['nullable','string'],'supplier_reference_number'=>['nullable','string','max:100'],'receiving_location'=>['nullable','string','max:255'],'donor_name'=>['nullable','string','max:255'],'remarks'=>['nullable','string'],'acceptable_for_payment'=>['nullable','boolean'],'receipt_by_name'=>['nullable','string','max:255'],'receipt_by_position'=>['nullable','string','max:255'],'requester_name'=>['nullable','string','max:255'],'requester_position'=>['nullable','string','max:255'],'service_lines'=>['nullable','array']]); $supplierContractNotification->update($data); return response()->json(['success'=>true,'message'=>'SCN berhasil diperbarui.','data'=>$this->decorateScn($supplierContractNotification->fresh($this->scnRelations))]); }
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchase_request_id' => ['nullable', 'integer', 'exists:purchase_requests,id'],
            'purchase_order_id' => ['nullable', 'integer', 'exists:purchase_orders,id'],
            'contract_id' => ['nullable', 'integer', 'exists:procurement_contracts,id'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'notification_date' => ['required', 'date'],
            'completion_date' => ['nullable', 'date'],
            'supplier_reference_number' => ['nullable', 'string', 'max:100'],
            'receiving_location' => ['nullable', 'string', 'max:255'],
            'donor_name' => ['nullable', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:200'],
            'notes' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'acceptable_for_payment' => ['nullable', 'boolean'],
            'receipt_by_name' => ['nullable', 'string', 'max:255'],
            'receipt_by_position' => ['nullable', 'string', 'max:255'],
            'requester_name' => ['nullable', 'string', 'max:255'],
            'requester_position' => ['nullable', 'string', 'max:255'],
            'service_lines' => ['nullable', 'array'],
            'consultant_deliverable' => ['nullable', 'boolean'],
        ]);

        $isConsultantDeliverable = (bool) ($data['consultant_deliverable'] ?? false);
        unset($data['consultant_deliverable']);
        if ($isConsultantDeliverable && empty($data['contract_id'])) {
            throw ValidationException::withMessages(['contract_id' => 'Consultant deliverable harus ditautkan ke kontrak konsultan.']);
        }

        if (! empty($data['purchase_order_id']) && ! empty($data['contract_id'])) {
            throw ValidationException::withMessages([
                'contract_id' => 'SCN hanya boleh ditautkan ke Purchase Order atau Contract, tidak keduanya.',
            ]);
        }

        if (! empty($data['purchase_order_id'])) {
            $purchaseOrder = PurchaseOrder::withoutGlobalScope('fiscal_year_context')->with('purchaseRequest.lines.procurementItem')->findOrFail($data['purchase_order_id']);
            if ($purchaseOrder->status !== 'approved') {
                throw ValidationException::withMessages(['purchase_order_id' => 'SCN hanya dapat dibuat dari PO approved.']);
            }
            $hasServiceLine = $purchaseOrder->purchaseRequest?->lines?->contains(
                fn ($line) => in_array(strtolower((string) ($line->item_type ?: $line->procurementItem?->item_type ?: 'goods')), ['service', 'hotel'], true),
            );
            if (! $hasServiceLine) {
                throw ValidationException::withMessages(['purchase_order_id' => 'PO barang harus menggunakan GRN, bukan SCN.']);
            }
            $data['vendor_id'] = $data['vendor_id'] ?? $purchaseOrder->vendor_id;
            $data['purchase_request_id'] = $data['purchase_request_id'] ?? $purchaseOrder->purchase_request_id;
            $data['donor_name'] = $data['donor_name'] ?? $purchaseOrder->purchaseRequest?->donor_name;
            $data['fiscal_year_id'] = $data['fiscal_year_id'] ?? $purchaseOrder->fiscal_year_id;
        }

        if (! empty($data['contract_id'])) {
            $contract = Contract::withoutGlobalScope('fiscal_year_context')->with(['purchaseRequest.lines.procurementItem', 'vendor'])->findOrFail($data['contract_id']);
            if (! in_array($contract->status, ['active', 'ongoing'], true)) {
                throw ValidationException::withMessages(['contract_id' => 'SCN hanya dapat dibuat dari Contract berstatus active atau ongoing.']);
            }
            if ($isConsultantDeliverable && strtolower((string) $contract->vendor?->type) !== 'consultant') {
                throw ValidationException::withMessages(['contract_id' => 'Pilih kontrak dengan vendor bertipe consultant.']);
            }
            if ($contract->purchaseRequest && ! $contract->purchaseRequest->lines->contains(fn ($line) => in_array(strtolower((string) ($line->item_type ?: $line->procurementItem?->item_type ?: 'goods')), ['service', 'hotel'], true))) {
                throw ValidationException::withMessages(['contract_id' => 'Contract barang harus menggunakan GRN, bukan SCN.']);
            }
            $data['vendor_id'] = $data['vendor_id'] ?? $contract->vendor_id;
            $data['purchase_request_id'] = $data['purchase_request_id'] ?? $contract->purchase_request_id;
            $data['donor_name'] = $data['donor_name'] ?? $contract->donor_name;
            $data['fiscal_year_id'] = $data['fiscal_year_id'] ?? $contract->fiscal_year_id;
        }

        $existing = null;
        if (! $isConsultantDeliverable && (! empty($data['purchase_order_id']) || ! empty($data['contract_id']) || ! empty($data['purchase_request_id']))) {
            $existingQuery = SupplierContractNotification::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['cancelled']);
            if (! empty($data['purchase_order_id'])) {
                $existingQuery->where('purchase_order_id', $data['purchase_order_id']);
            } elseif (! empty($data['contract_id'])) {
                $existingQuery->where('contract_id', $data['contract_id']);
            } else {
                $existingQuery->where('purchase_request_id', $data['purchase_request_id']);
            }
            $existing = $existingQuery->latest('id')->first();
        }
        if ($existing) {
            throw ValidationException::withMessages([
                'purchase_order_id' => "SCN {$existing->scn_number} untuk dokumen ini sudah tersedia.",
            ]);
        }

        $item = SupplierContractNotification::create([
            ...$data,
            'is_consultant_deliverable' => $isConsultantDeliverable,
            'scn_number' => 'SCN-'.now()->format('YmdHis').'-'.random_int(100, 999),
            'created_by' => $request->user()->id,
        ]);
        $label = $isConsultantDeliverable ? 'Consultant Deliverable' : 'Services Completion Note';
        return response()->json([
            'success' => true,
            'message' => "{$label} berhasil dibuat.",
            'data' => $this->decorateScn($item->load($this->scnRelations)),
        ], Response::HTTP_CREATED);
    }
    public function submit(Request $request, SupplierContractNotification $supplierContractNotification, ApprovalWorkflowService $workflow): JsonResponse {
        if ($supplierContractNotification->status !== 'draft') throw ValidationException::withMessages(['status' => $supplierContractNotification->is_consultant_deliverable ? 'Consultant deliverable hanya dapat diajukan dari draft.' : 'SCN hanya dapat diajukan dari draft.']);
        $module = $supplierContractNotification->is_consultant_deliverable ? 'consultant_deliverable' : 'scn';
        $run = $workflow->start($module, $supplierContractNotification, $this->approvalAmount($supplierContractNotification), $supplierContractNotification->created_by ?: $request->user()->id);
        $label = $supplierContractNotification->is_consultant_deliverable ? 'Consultant Deliverables' : 'SCN';
        return response()->json(['success' => true, 'workflow_managed' => (bool) $run, 'message' => $run ? "{$label} diajukan ke Approval Matrix." : "Tidak ada Approval Matrix {$label} aktif; dokumen siap diterbitkan.", 'data' => $this->decorateScn($supplierContractNotification->fresh($this->scnRelations))]);
    }
    public function issue(Request $request, SupplierContractNotification $supplierContractNotification, ApprovalWorkflowService $workflow): JsonResponse {
        if ($supplierContractNotification->status !== 'draft') throw ValidationException::withMessages(['status' => $supplierContractNotification->is_consultant_deliverable ? 'Consultant deliverable hanya dapat diproses dari draft.' : 'SCN hanya dapat diterbitkan dari draft.']);
        $amount = $this->approvalAmount($supplierContractNotification);
        $module = $supplierContractNotification->is_consultant_deliverable ? 'consultant_deliverable' : 'scn';
        $approval = $workflow->approve($module, $supplierContractNotification, $request->user(), $request->input('notes'));
        if (! $approval['managed'] && ! $request->user()->hasPermission('procurement.pr.approve')) {
            abort(Response::HTTP_FORBIDDEN, $supplierContractNotification->is_consultant_deliverable ? 'Tidak memiliki izin untuk menyetujui consultant deliverable ini.' : 'Tidak memiliki izin untuk menerbitkan SCN ini.');
        }
        if (! $approval['managed'] && $workflow->requiresApproval($module, $supplierContractNotification, $amount)) throw ValidationException::withMessages(['approval' => $supplierContractNotification->is_consultant_deliverable ? 'Dokumen harus disubmit ke Approval Matrix Consultant Deliverables sebelum disetujui.' : 'Dokumen harus disubmit ke Approval Matrix sebelum diterbitkan.']);
        if ($approval['managed'] && ! $approval['completed']) return response()->json(['success' => true, 'message' => "Approval tahap selesai. Menunggu approver level {$approval['next_level']}.", 'data' => $this->decorateScn($supplierContractNotification->fresh($this->scnRelations))]);
        $supplierContractNotification->update(['status'=>'issued','issued_at'=>now()]);
        $message = $supplierContractNotification->is_consultant_deliverable
            ? 'Consultant deliverable berhasil disetujui.'
            : 'SCN berhasil diterbitkan.';
        return response()->json(['success'=>true,'message'=>$message,'data'=>$this->decorateScn($supplierContractNotification->fresh($this->scnRelations))]);
    }
    private function approvalAmount(SupplierContractNotification $scn): float { return (float) ($scn->purchaseOrder?->total_amount ?? $scn->contract?->total_value ?? 0); }
    public function cancel(SupplierContractNotification $supplierContractNotification): JsonResponse { if (!in_array($supplierContractNotification->status, ['draft','issued'], true)) throw ValidationException::withMessages(['status'=>'SCN tidak dapat dibatalkan dari status saat ini.']); $supplierContractNotification->update(['status'=>'cancelled']); return response()->json(['success'=>true,'message'=>'SCN berhasil dibatalkan.','data'=>$supplierContractNotification->fresh()]); }
}
