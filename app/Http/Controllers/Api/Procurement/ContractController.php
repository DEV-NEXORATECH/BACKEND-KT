<?php

namespace App\Http\Controllers\Api\Procurement;

use App\Http\Controllers\Controller;
use App\Models\Procurement\Contract;
use App\Models\Procurement\SupplierInvoice;
use App\Models\Master\ChartOfAccount;
use App\Services\Rbac\DataScopeService;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ContractController extends Controller
{
    private array $with = [
        'fiscalYear:id,year,name',
        'purchaseRequest:id,pr_number,project_id',
        'rfq:id,rfq_number',
        'cba:id,cba_number',
        'selectedQuotation:id,quotation_number,total_amount',
        'vendor:id,code,name',
        'project:id,code,name',
        'donor:id,code,name',
        'creator:id,name,email',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = Contract::query()->with($this->with);

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('contract_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('vendor_name', 'like', "%{$search}%")
                    ->orWhere('project_name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('contract_type', $request->query('type'));
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status === 'expiring_soon') {
                $query->where('status', 'active')
                    ->whereNotNull('end_date')
                    ->whereBetween('end_date', [now()->toDateString(), now()->addDays(60)->toDateString()]);
            } else {
                $query->where('status', $status);
            }
        }

        $sort = $request->query('sort', 'newest');
        match ($sort) {
            'oldest' => $query->orderBy('start_date', 'asc')->orderBy('id', 'asc'),
            'ending_soon' => $query->orderBy('end_date', 'asc'),
            'value_high' => $query->orderBy('total_value', 'desc'),
            'value_low' => $query->orderBy('total_value', 'asc'),
            default => $query->orderBy('start_date', 'desc')->orderBy('id', 'desc'),
        };

        $perPage = (int) $request->query('per_page', 100);
        $perPage = $perPage < 1 || $perPage > 200 ? 100 : $perPage;

        $summaryQuery = clone $query;
        $summary = [
            'total' => (clone $summaryQuery)->count(),
            'active' => (clone $summaryQuery)->where('status', 'active')->count(),
            'expiring_soon' => (clone $summaryQuery)->where('status', 'active')->whereNotNull('end_date')->whereBetween('end_date', [now()->toDateString(), now()->addDays(60)->toDateString()])->count(),
            'total_value' => (float) (clone $summaryQuery)->whereIn('status', ['active', 'draft'])->sum('total_value'),
        ];

        $contracts = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Daftar kontrak berhasil dimuat.',
            'data' => $contracts->items(),
            'summary' => $summary,
            'meta' => [
                'current_page' => $contracts->currentPage(),
                'last_page' => $contracts->lastPage(),
                'per_page' => $contracts->perPage(),
                'total' => $contracts->total(),
            ],
        ]);
    }

    public function show(Contract $contract): JsonResponse
    {
        $contract->setAttribute('signature_url', $contract->signature_path ? Storage::disk('public')->url($contract->signature_path) : null);
        $contract->setAttribute('approval_progress', app(ApprovalWorkflowService::class)->progressFor('procurement', $contract, request()->user()));
        return response()->json([
            'success' => true,
            'data' => $contract->load($this->with),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contract_number' => ['nullable', 'string', 'max:80', 'unique:procurement_contracts,contract_number'],
            'contract_type' => ['required', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:255'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'vendor_contact' => ['nullable', 'string', 'max:200'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'project_name' => ['nullable', 'string', 'max:200'],
            'donor_id' => ['nullable', 'integer', 'exists:donors,id'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'total_value' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:10'],
            'signature_file' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:5120'],
            'payment_terms' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string', 'in:cash,ebt'],
            'scope_of_work' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        if ((float) ($data['total_value'] ?? 0) > 2000000 && ($data['payment_method'] ?? null) === 'cash') {
            throw ValidationException::withMessages(['payment_method' => 'Transaksi di atas Rp 2.000.000 hanya diperbolehkan menggunakan metode pembayaran EBT.']);
        }
        if (empty($data['payment_method']) && (float) ($data['total_value'] ?? 0) > 2000000) {
            $data['payment_method'] = 'ebt';
        }

        if (empty($data['contract_number'])) {
            $prefix = 'CTR-' . now()->format('Y') . '-';
            $seq = Contract::withoutGlobalScopes()->withTrashed()->count() + 1;
            $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            while (Contract::withoutGlobalScopes()->withTrashed()->where('contract_number', $candidate)->exists()) {
                $seq++;
                $candidate = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            }
            $data['contract_number'] = $candidate;
        }

        $data['status'] = 'draft';
        $data['created_by'] = $request->user()?->id;

        if ($request->hasFile('signature_file')) {
            $data['signature_path'] = $request->file('signature_file')->store('procurement-contract-signatures', 'public');
        }

        $contract = Contract::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Kontrak berhasil dibuat.',
            'data' => $contract->load($this->with),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, Contract $contract): JsonResponse
    {
        if ($contract->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Kontrak hanya dapat diubah saat berstatus draft.']);
        }

        $data = $request->validate([
            'contract_number' => ['sometimes', 'string', 'max:80', 'unique:procurement_contracts,contract_number,' . $contract->id],
            'contract_type' => ['sometimes', 'string', 'max:50'],
            'title' => ['sometimes', 'string', 'max:255'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'vendor_contact' => ['nullable', 'string', 'max:200'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'project_name' => ['nullable', 'string', 'max:200'],
            'donor_id' => ['nullable', 'integer', 'exists:donors,id'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'date', 'after_or_equal:start_date'],
            'total_value' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:10'],
            'payment_terms' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string', 'in:cash,ebt'],
            'scope_of_work' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $effectiveTotal = (float) ($data['total_value'] ?? $contract->total_value ?? 0);
        $effectivePaymentMethod = $data['payment_method'] ?? $contract->payment_method;
        if ($effectiveTotal > 2000000 && $effectivePaymentMethod === 'cash') {
            throw ValidationException::withMessages(['payment_method' => 'Transaksi di atas Rp 2.000.000 hanya diperbolehkan menggunakan metode pembayaran EBT.']);
        }
        if ($effectiveTotal > 2000000 && empty($effectivePaymentMethod)) {
            $data['payment_method'] = 'ebt';
        }

        $contract->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Kontrak berhasil diperbarui.',
            'data' => $contract->fresh($this->with),
        ]);
    }

    public function destroy(Contract $contract): JsonResponse
    {
        $contract->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kontrak berhasil dihapus.',
        ]);
    }

    public function activate(Contract $contract): JsonResponse
    {
        if ($contract->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Kontrak hanya dapat diaktifkan dari status draft.']);
        }
        $contract->update(['status' => 'active']);

        return response()->json([
            'success' => true,
            'message' => 'Kontrak berhasil diaktifkan.',
            'data' => $contract->fresh($this->with),
        ]);
    }

    public function submit(Request $request, Contract $contract, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($contract->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya kontrak draft yang dapat diajukan untuk approval.']);
        }
        $contract->update(['status' => 'pending_approval']);
        $workflow->start('procurement', $contract, (float) $contract->total_value, $request->user()?->id);
        return response()->json(['success' => true, 'message' => 'Kontrak diajukan untuk approval.', 'data' => $contract->fresh($this->with)]);
    }

    public function approve(Request $request, Contract $contract, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($contract->status !== 'pending_approval') {
            throw ValidationException::withMessages(['status' => 'Kontrak belum berstatus pending approval.']);
        }
        $result = $workflow->approve('procurement', $contract, $request->user(), $request->input('notes'));
        if (! $result['managed'] && ! $request->user()->hasPermission('procurement.po.approve')) {
            abort(Response::HTTP_FORBIDDEN, 'Tidak memiliki izin untuk menyetujui kontrak ini.');
        }
        if ($result['managed'] && ! $result['completed']) {
            return response()->json(['success' => true, 'message' => 'Approval tersimpan dan menunggu level berikutnya.', 'data' => $contract->fresh($this->with)]);
        }
        $contract->update(['status' => 'active']);
        return response()->json(['success' => true, 'message' => 'Kontrak disetujui dan menjadi active.', 'data' => $contract->fresh($this->with)]);
    }

    public function terminate(Contract $contract): JsonResponse
    {
        if ($contract->status !== 'active') {
            throw ValidationException::withMessages(['status' => 'Kontrak hanya dapat dihentikan dari status active.']);
        }
        $contract->update(['status' => 'terminated']);

        return response()->json([
            'success' => true,
            'message' => 'Kontrak berhasil dihentikan (terminated).',
            'data' => $contract->fresh($this->with),
        ]);
    }

    public function ongoing(Contract $contract): JsonResponse
    {
        if (! in_array($contract->status, ['active', 'ongoing'], true)) {
            throw ValidationException::withMessages(['status' => 'Kontrak harus aktif sebelum ditandai ongoing.']);
        }
        $contract->update(['status' => 'ongoing']);
        return response()->json(['success' => true, 'message' => 'Kontrak ditandai ongoing.', 'data' => $contract->fresh($this->with)]);
    }

    public function completed(Contract $contract): JsonResponse
    {
        if (! in_array($contract->status, ['active', 'ongoing'], true)) {
            throw ValidationException::withMessages(['status' => 'Hanya kontrak aktif atau ongoing yang dapat diselesaikan.']);
        }

        [$invoice, $linkedExisting] = DB::transaction(function () use ($contract) {
            // Cegah invoice ganda untuk Contract yang sama: cari berdasarkan contract_id
            // maupun reference_number (contract_completed), lintas fiscal year.
            $invoice = SupplierInvoice::withoutGlobalScopes()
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

            $linkedExisting = false;
            if ($invoice) {
                $linkedExisting = true;
                if (! $invoice->contract_id) {
                    $invoice->update(['contract_id' => $contract->id]);
                }
            } else {
                $coa = ChartOfAccount::query()
                    ->whereIn('account_type', ['expense', 'EXPENSE'])
                    ->where('is_header', false)
                    ->orderBy('id')
                    ->first();
                if (! $coa) {
                    throw ValidationException::withMessages(['coa_id' => 'COA Expense detail belum tersedia untuk membuat AP otomatis.']);
                }

                $baseNumber = substr('AP-' . $contract->contract_number, 0, 72);
                $invoiceNumber = $baseNumber;
                $suffix = 1;
                while (SupplierInvoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->exists()) {
                    $suffix++;
                    $invoiceNumber = substr($baseNumber, 0, 72) . '-' . $suffix;
                }

                $invoice = SupplierInvoice::create([
                    'fiscal_year_id' => $contract->fiscal_year_id,
                    'purchase_request_id' => $contract->purchase_request_id,
                    'purchase_order_id' => null,
                    'contract_id' => $contract->id,
                    'vendor_id' => $contract->vendor_id,
                    'coa_id' => $coa->id,
                    'invoice_number' => $invoiceNumber,
                    'reference_number' => $contract->contract_number,
                    'invoice_date' => now()->toDateString(),
                    'due_date' => $contract->end_date?->toDateString(),
                    'currency_code' => $contract->currency ?: 'IDR',
                    'payment_method' => $contract->payment_method ?: ((float) $contract->total_value > 2000000 ? 'ebt' : null),
                    'exchange_rate' => 1,
                    'original_amount' => $contract->total_value,
                    'converted_amount' => $contract->total_value,
                    'total_amount' => $contract->total_value,
                    'paid_amount' => 0,
                    'status' => 'draft',
                    'match_status' => 'unchecked',
                    'notes' => 'Automatically created from completed contract ' . $contract->contract_number,
                    'source_type' => 'contract_completed',
                    'created_by' => request()->user()?->id,
                    'updated_by' => request()->user()?->id,
                ]);

                $invoice->lines()->create([
                    'purchase_order_line_id' => null,
                    'item_description' => $contract->title ?: ('Contract ' . $contract->contract_number),
                    'quantity' => 1,
                    'unit_price' => $contract->total_value,
                    'total_amount' => $contract->total_value,
                ]);
            }

            $contract->update(['status' => 'completed']);

            return [$invoice, $linkedExisting];
        });

        return response()->json([
            'success' => true,
            'message' => $linkedExisting
                ? "Kontrak completed dan ditautkan ke invoice {$invoice->invoice_number} yang sudah ada."
                : 'Kontrak completed dan AP draft otomatis dibuat.',
            'data' => $contract->fresh($this->with),
            'ap_invoice_id' => $invoice->id,
        ]);
    }
}
