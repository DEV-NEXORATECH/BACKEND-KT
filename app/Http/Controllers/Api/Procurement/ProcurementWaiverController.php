<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Procurement\ProcurementWaiver;
use App\Models\Procurement\PurchaseRequest;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProcurementWaiverController extends Controller
{
    private array $with = [
        'fiscalYear:id,year,name',
        'purchaseRequest:id,pr_number',
        'project:id,code,name',
        'vendor:id,code,name',
        'approver:id,name,email',
        'creator:id,name,email',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = ProcurementWaiver::query()->with($this->with);

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('waiver_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('justification', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('project_name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            $status === 'completed'
                ? $query->whereIn('status', ['approved', 'completed'])
                : ($status === 'pending' ? $query->whereNotIn('status', ['approved', 'completed']) : $query->where('status', $status));
        }

        $sort = $request->query('sort', 'newest');
        if ($sort === 'oldest') {
            $query->orderBy('date', 'asc')->orderBy('id', 'asc');
        } else {
            $query->orderBy('date', 'desc')->orderBy('id', 'desc');
        }

        $perPage = (int) $request->query('per_page', 50);
        $perPage = $perPage < 1 || $perPage > 200 ? 50 : $perPage;

        $waivers = $query->paginate($perPage);

        $workflow = app(ApprovalWorkflowService::class);
        $items = collect($waivers->items())->map(function (ProcurementWaiver $w) use ($workflow, $request) {
            $arr = $w->toArray();
            $arr['amount'] = (float) $w->total_amount;
            $arr['pr_id'] = $w->purchase_request_id;
            $arr['pr_number'] = $w->purchaseRequest?->pr_number;
            $arr['approval_progress'] = $workflow->progressFor('waiver', $w, $request->user());
            return $arr;
        });

        return response()->json([
            'success' => true,
            'message' => 'Daftar waiver berhasil dimuat.',
            'data' => $items,
            'meta' => [
                'current_page' => $waivers->currentPage(),
                'last_page' => $waivers->lastPage(),
                'per_page' => $waivers->perPage(),
                'total' => $waivers->total(),
            ],
        ]);
    }

    public function show(ProcurementWaiver $waiver): JsonResponse
    {
        $data = $waiver->load($this->with)->toArray();
        $data['amount'] = (float) $waiver->total_amount;
        $data['pr_id'] = $waiver->purchase_request_id;
        $data['pr_number'] = $waiver->purchaseRequest?->pr_number;
        $data['approval_progress'] = app(ApprovalWorkflowService::class)->progressFor('waiver', $waiver, request()->user());

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->all();
        if (isset($input['pr_id']) && !isset($input['purchase_request_id'])) {
            $input['purchase_request_id'] = $input['pr_id'];
        }
        if (isset($input['amount']) && !isset($input['total_amount'])) {
            $input['total_amount'] = $input['amount'];
        }

        $data = validator($input, [
            'waiver_number' => ['nullable', 'string', 'max:80', 'unique:procurement_waivers,waiver_number'],
            'purchase_request_id' => ['nullable', 'integer', 'exists:purchase_requests,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'project_name' => ['nullable', 'string', 'max:200'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'total_amount' => ['required', 'numeric', 'min:0'],
            'description' => ['required', 'string', 'max:255'],
            'justification' => ['required', 'string', 'min:20'],
            'attachment_name' => ['nullable', 'string', 'max:255'],
            'attachment_path' => ['nullable', 'string', 'max:255'],
            'date' => ['nullable', 'date'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'vendor_rows' => ['nullable', 'array', 'max:5'],
            'vendor_rows.*.vendor_name' => ['nullable', 'string', 'max:200'],
            'vendor_rows.*.vendor_information' => ['nullable', 'string', 'max:255'],
            'vendor_rows.*.description' => ['nullable', 'string', 'max:255'],
            'vendor_rows.*.amount' => ['nullable', 'numeric', 'min:0'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_title' => ['nullable', 'string', 'max:120'],
            'prepared_date' => ['nullable', 'date'],
            'authorised_by' => ['nullable', 'string', 'max:120'],
            'authorised_title' => ['nullable', 'string', 'max:120'],
            'authorised_date' => ['nullable', 'date'],
            'verified_by' => ['nullable', 'string', 'max:120'],
            'verified_title' => ['nullable', 'string', 'max:120'],
            'verified_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string'],
        ])->validate();

        if (empty($data['waiver_number'])) {
            $prefix = 'WVR-' . now()->format('Y') . '-';
            $seq = ProcurementWaiver::withoutGlobalScopes()->withTrashed()->count() + 1;
            $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            while (ProcurementWaiver::withoutGlobalScopes()->withTrashed()->where('waiver_number', $candidate)->exists()) {
                $seq++;
                $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            }
            $data['waiver_number'] = $candidate;
        }

        if (empty($data['date'])) {
            $data['date'] = now()->toDateString();
        }

        $data['status'] = 'pending';
        $data['created_by'] = $request->user()?->id;

        if (!empty($data['purchase_request_id'])) {
            $purchaseRequest = PurchaseRequest::withoutGlobalScope('fiscal_year_context')->findOrFail($data['purchase_request_id']);
            if ($purchaseRequest->status !== 'approved') {
                throw ValidationException::withMessages(['purchase_request_id' => 'Waiver hanya dapat dibuat dari PR approved.']);
            }
            if ($purchaseRequest->procurement_route && $purchaseRequest->procurement_route !== 'waiver') {
                throw ValidationException::withMessages(['purchase_request_id' => 'PR ini sudah menggunakan jalur procurement lain.']);
            }
            $existingWaiver = ProcurementWaiver::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('purchase_request_id', $purchaseRequest->id)
                ->whereIn('status', ['pending', 'approved', 'completed'])
                ->latest('id')
                ->first();
            if ($existingWaiver) {
                throw ValidationException::withMessages([
                    'purchase_request_id' => "Waiver {$existingWaiver->waiver_number} untuk PR ini sudah tersedia.",
                ]);
            }
            $data['fiscal_year_id'] = $data['fiscal_year_id'] ?? $purchaseRequest->fiscal_year_id;
            $purchaseRequest->update(['procurement_route' => 'waiver']);
        }

        $waiver = ProcurementWaiver::create($data);
        app(ApprovalWorkflowService::class)->start('waiver', $waiver, (float) $waiver->total_amount, $waiver->created_by ?: $request->user()?->id);
        $result = $waiver->load($this->with)->toArray();
        $result['amount'] = (float) $waiver->total_amount;
        $result['pr_id'] = $waiver->purchase_request_id;
        $result['pr_number'] = $waiver->purchaseRequest?->pr_number;

        return response()->json([
            'success' => true,
            'message' => 'Waiver berhasil diajukan.',
            'data' => $result,
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, ProcurementWaiver $waiver): JsonResponse
    {
        if ($waiver->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Waiver hanya dapat diubah saat berstatus pending.']);
        }

        $input = $request->all();
        if (isset($input['pr_id']) && !isset($input['purchase_request_id'])) {
            $input['purchase_request_id'] = $input['pr_id'];
        }
        if (isset($input['amount']) && !isset($input['total_amount'])) {
            $input['total_amount'] = $input['amount'];
        }

        $data = validator($input, [
            'waiver_number' => ['sometimes', 'string', 'max:80', 'unique:procurement_waivers,waiver_number,' . $waiver->id],
            'purchase_request_id' => ['nullable', 'integer', 'exists:purchase_requests,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'project_name' => ['nullable', 'string', 'max:200'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'total_amount' => ['sometimes', 'numeric', 'min:0'],
            'description' => ['sometimes', 'string', 'max:255'],
            'justification' => ['sometimes', 'string', 'min:20'],
            'attachment_name' => ['nullable', 'string', 'max:255'],
            'date' => ['sometimes', 'date'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'vendor_rows' => ['nullable', 'array', 'max:5'],
            'vendor_rows.*.vendor_name' => ['nullable', 'string', 'max:200'],
            'vendor_rows.*.vendor_information' => ['nullable', 'string', 'max:255'],
            'vendor_rows.*.description' => ['nullable', 'string', 'max:255'],
            'vendor_rows.*.amount' => ['nullable', 'numeric', 'min:0'],
            'prepared_by' => ['nullable', 'string', 'max:120'],
            'prepared_title' => ['nullable', 'string', 'max:120'],
            'prepared_date' => ['nullable', 'date'],
            'authorised_by' => ['nullable', 'string', 'max:120'],
            'authorised_title' => ['nullable', 'string', 'max:120'],
            'authorised_date' => ['nullable', 'date'],
            'verified_by' => ['nullable', 'string', 'max:120'],
            'verified_title' => ['nullable', 'string', 'max:120'],
            'verified_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string'],
        ])->validate();

        $waiver->update($data);

        $result = $waiver->fresh($this->with)->toArray();
        $result['amount'] = (float) $waiver->total_amount;
        $result['pr_id'] = $waiver->purchase_request_id;
        $result['pr_number'] = $waiver->purchaseRequest?->pr_number;

        return response()->json([
            'success' => true,
            'message' => 'Waiver berhasil diperbarui.',
            'data' => $result,
        ]);
    }

    public function destroy(ProcurementWaiver $waiver): JsonResponse
    {
        $waiver->delete();

        return response()->json([
            'success' => true,
            'message' => 'Waiver berhasil dihapus.',
        ]);
    }

    public function approve(Request $request, ProcurementWaiver $waiver, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($waiver->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Hanya waiver berstatus pending yang dapat disetujui.']);
        }
        $progress = $workflow->progressFor('waiver', $waiver, $request->user());
        if (($progress['requires_approval'] ?? false) && ($progress['status'] ?? null) === 'not_started') {
            $workflow->start('waiver', $waiver, (float) $waiver->total_amount, $waiver->created_by ?: $request->user()?->id);
        }
        $approval = $workflow->approve('waiver', $waiver, $request->user(), $request->input('notes'));
        if (! $approval['managed'] && ! $request->user()->hasPermission('procurement.pr.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk menyetujui waiver ini.');
        }
        if ($approval['managed'] && ! $approval['completed']) {
            return response()->json([
                'success' => true,
                'message' => "Waiver approval tahap selesai. Menunggu approver level {$approval['next_level']}.",
                'data' => $waiver->fresh($this->with),
            ]);
        }
        $waiver->update([
            'status' => 'approved',
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
        ]);

        $result = $waiver->fresh($this->with)->toArray();
        $result['amount'] = (float) $waiver->total_amount;
        $result['pr_id'] = $waiver->purchase_request_id;
        $result['pr_number'] = $waiver->purchaseRequest?->pr_number;

        return response()->json([
            'success' => true,
            'message' => 'Waiver berhasil disetujui (approved).',
            'data' => $result,
        ]);
    }

    public function reject(Request $request, ProcurementWaiver $waiver, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($waiver->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Hanya waiver berstatus pending yang dapat ditolak.']);
        }
        $canReject = (bool) ($workflow->progressFor('waiver', $waiver, $request->user())['can_approve'] ?? false);
        if (! $canReject && ! $request->user()->hasPermission('procurement.pr.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk menolak waiver ini.');
        }
        $workflow->reject('waiver', $waiver, $request->user(), $request->input('notes') ?: 'Waiver ditolak.');
        $waiver->update([
            'status' => 'rejected',
            'notes' => $request->input('notes'),
        ]);

        if ($waiver->purchase_request_id) {
            $hasOtherActiveWaiver = ProcurementWaiver::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('purchase_request_id', $waiver->purchase_request_id)
                ->where('id', '!=', $waiver->id)
                ->whereIn('status', ['pending', 'approved', 'completed'])
                ->exists();
            if (! $hasOtherActiveWaiver) {
                $pr = PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($waiver->purchase_request_id);
                if ($pr && $pr->procurement_route === 'waiver') {
                    $pr->update(['procurement_route' => null]);
                }
            }
        }

        $result = $waiver->fresh($this->with)->toArray();
        $result['amount'] = (float) $waiver->total_amount;
        $result['pr_id'] = $waiver->purchase_request_id;
        $result['pr_number'] = $waiver->purchaseRequest?->pr_number;

        return response()->json([
            'success' => true,
            'message' => 'Waiver ditolak (rejected).',
            'data' => $result,
        ]);
    }
}
