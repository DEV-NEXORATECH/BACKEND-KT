<?php

namespace App\Http\Controllers\Api\Expense;

use App\Http\Controllers\Controller;
use App\Models\Accounting\Journal;
use App\Models\Expense\ExpenseRequest;
use App\Models\Expense\CashAdvanceReimbursement;
use App\Models\Expense\CashAdvanceReturn;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Payment;
use App\Models\Finance\TaxTransaction;
use App\Models\Master\BankAccount;
use App\Models\Notification;
use App\Models\AuditLog;
use App\Models\ApprovalWorkflowRun;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\BudgetLine;
use App\Models\Master\Donor;
use App\Models\Master\ExpenseCategory;
use App\Models\Master\FiscalYear;
use App\Models\Master\HolidayCalendar;
use App\Services\Accounting\AccountingPeriodService;
use App\Services\Budget\BudgetMonitoringService;
use App\Services\Settings\SystemPolicyService;
use App\Services\Approval\ApprovalWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ExpenseRequestController extends Controller
{
    private array $with = ['requester.employee', 'verifiedBy.employee', 'approvedBy.employee', 'payments', 'fiscalYear:id,year,name', 'donor:id,code,name', 'secondDonor:id,code,name', 'grantAgreement', 'program:id,code,name', 'secondProgram:id,code,name', 'project:id,code,name', 'department:id,code,name', 'fundingSource:id,code,name', 'documentType:id,code,name', 'tax:id,code,name', 'parentExpenseRequest:id,request_number,paid_amount,settlement_due_date,project_id', 'parentExpenseRequest.lines:id,expense_request_id,amount', 'parentExpenseRequest.project:id,code,name', 'fundings.donor:id,code,name', 'fundings.program:id,code,name', 'fundings.budgetLine:id,line_code,description,gl_account_id,activity_id,sub_output_code,budget_category_id,project_id,grant_agreement_id', 'fundings.budgetLine.project:id,code,name', 'fundings.budgetLine.grantAgreement:id,donor_id', 'fundings.budgetLine.activity:id,project_id,code,name,target_output', 'fundings.budgetLine.budgetCategory:id,code,name', 'fundings.budgetLine.glAccount:id,code,name', 'lines.expenseCategory:id,code,name,default_gl_account_id', 'lines.budgetLine:id,line_code,description,gl_account_id,activity_id,sub_output_code,budget_category_id,project_id,grant_agreement_id', 'lines.budgetLine.project:id,code,name', 'lines.budgetLine.grantAgreement:id,donor_id', 'lines.budgetLine.activity:id,project_id,code,name,target_output', 'lines.budgetLine.budgetCategory:id,code,name', 'lines.budgetLine.glAccount:id,code,name'];

    public function paymentTypes(): JsonResponse
    {
        $types = [
            [
                'code' => 'settlement_advance',
                'value' => 'settlement_advance',
                'label' => 'Settlement Advance',
                'description' => 'Settle an existing Cash Advance with actual expenses and supporting evidence.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => true,
            ],
            [
                'code' => 'cash_advance',
                'value' => 'cash_advance',
                'label' => 'Cash Advance',
                'description' => 'Request advance funds before an activity takes place.',
                'requires_activity_dates' => true,
                'requires_parent_advance' => false,
            ],
            [
                'code' => 'supplier_payment',
                'value' => 'supplier_payment',
                'label' => 'Supplier Payment',
                'description' => 'Pay a vendor or supplier based on invoice and terms of reference.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => false,
            ],
            [
                'code' => 'reimbursement',
                'value' => 'reimbursement',
                'label' => 'Staff Reimbursement',
                'description' => 'Reimburse staff for out-of-pocket expenses already paid.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => false,
            ],
            [
                'code' => 'cash_received',
                'value' => 'cash_received',
                'label' => 'Cash Received',
                'description' => 'Record incoming cash receipt or cash return.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => false,
            ],
            [
                'code' => 'cash_disbursement',
                'value' => 'cash_disbursement',
                'label' => 'Cash Disbursement',
                'description' => 'Direct cash disbursement for approved program or operational needs.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => false,
            ],
            [
                'code' => 'loan',
                'value' => 'loan',
                'label' => 'Loan of the employee',
                'description' => 'Employee loan request recorded against Employee Loan Receivable.',
                'requires_activity_dates' => false,
                'requires_parent_advance' => false,
            ],
        ];

        return response()->json([
            'success' => true,
            'data' => $types,
        ]);
    }

    public function quickCreateDonor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'unique:donors,code'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['nullable', 'string', 'max:50'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        $donor = Donor::withoutGlobalScope('fiscal_year_context')->create([
            'code' => trim($data['code']),
            'name' => trim($data['name']),
            'type' => trim((string) ($data['type'] ?? 'Institutional')) ?: 'Institutional',
            'country' => ! empty($data['country']) ? trim($data['country']) : null,
            'fiscal_year_id' => null,
            'status' => 'active',
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Donor berhasil ditambahkan.',
            'data' => [
                'id' => $donor->id,
                'code' => $donor->code,
                'name' => $donor->name,
                'type' => $donor->type,
                'country' => $donor->country,
                'status' => $donor->status,
                'is_active' => (bool) $donor->is_active,
            ],
        ], Response::HTTP_CREATED);
    }

    public function index(Request $request): JsonResponse
    {
        $items = ExpenseRequest::with($this->with)
            ->when(! $this->canAccessAll($request), fn ($query) => $query->where('requester_id', $request->user()->id))
            ->when($request->filled('donor_id'), fn ($query) => $query->where('donor_id', $request->integer('donor_id')))
            ->when($request->filled('grant_agreement_id'), fn ($query) => $query->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->when($request->filled('program_id'), fn ($query) => $query->where('program_id', $request->integer('program_id')))
            ->when($request->filled('project_id'), fn ($query) => $query->where('project_id', $request->integer('project_id')))
            ->when($request->filled('fiscal_year_id'), fn ($query) => $query->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->when($request->filled('status_in'), fn ($query) => $query->whereIn('status', array_filter(explode(',', (string) $request->query('status_in')))))
            ->when($request->filled('expense_type'), fn ($query) => $query->where('expense_type', $request->query('expense_type')))
            ->when($request->boolean('open_cash_advance'), fn ($query) => $query->where(function ($nested) {
                $nested->whereNull('settlement_status')->orWhereNotIn('settlement_status', ['settled', 'closed']);
            }))
            ->when($request->boolean('settlement_open'), fn ($query) => $query->where('expense_type', 'cash_advance')->whereIn('status', ['posted', 'paid'])->where(function ($nested) {
                $nested->whereNull('settlement_state')->orWhere('settlement_state', '!=', 'settled');
            }))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%'.$request->query('search').'%';
                $query->where(function ($nested) use ($search) {
                    $nested->where('request_number', 'like', $search)
                        ->orWhere('description', 'like', $search);
                });
            })
            ->when($request->input('sort') === 'oldest', fn ($query) => $query->oldest('request_date')->oldest('id'), fn ($query) => $query->latest('request_date')->latest('id'))
            ->when($request->has('page') || $request->has('per_page'), function ($query) use ($request) {
                return $query->paginate(min(100, max(1, (int) $request->query('per_page', 10))));
            }, fn ($query) => $query->get());

        $isPaginated = $items instanceof \Illuminate\Pagination\LengthAwarePaginator;
        $rows = $isPaginated ? $items->items() : $items;

        return response()->json([
            'success' => true,
            'data' => collect($rows)->map(fn (ExpenseRequest $expense) => $this->format($expense))->values(),
            'meta' => $isPaginated ? [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ] : null,
        ]);
    }

    public function show(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);

        return response()->json(['success' => true, 'data' => $this->format($expenseRequest->load($this->with))]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $query = ExpenseRequest::query()
            ->when(! $this->canAccessAll($request), fn ($builder) => $builder->where('requester_id', $request->user()->id))
            ->when($request->filled('donor_id'), fn ($builder) => $builder->where('donor_id', $request->integer('donor_id')))
            ->when($request->filled('project_id'), fn ($builder) => $builder->where('project_id', $request->integer('project_id')))
            ->when($request->filled('start_date'), fn ($builder) => $builder->whereDate('request_date', '>=', $request->date('start_date')))
            ->when($request->filled('end_date'), fn ($builder) => $builder->whereDate('request_date', '<=', $request->date('end_date')));

        $amount = fn ($builder) => (float) $builder->withSum('lines', 'amount')->get()->sum('lines_sum_amount');
        $cashAdvances = (clone $query)->where('expense_type', 'cash_advance');
        $openAdvances = (clone $cashAdvances)->where(function ($builder) {
            $builder->whereNull('settlement_status')->orWhere('settlement_status', '!=', 'settled');
        });
        $overdue = (clone $openAdvances)->whereIn('status', ['posted', 'paid'])
            ->whereNotNull('settlement_due_date')->whereDate('settlement_due_date', '<', now()->toDateString());

        return response()->json([
            'success' => true,
            'filters' => $request->only(['donor_id', 'project_id', 'start_date', 'end_date']),
            'summary' => [
                'total_requests' => (clone $query)->count(),
                'pending_approval' => (clone $query)->whereIn('status', ['submitted', 'verified'])->count(),
                'total_spending' => $amount((clone $query)->whereIn('status', ['posted', 'paid'])),
                'paid_amount' => (float) (clone $query)->sum('paid_amount'),
                'outstanding_advances' => $amount($openAdvances),
                'overdue_settlement' => $overdue->count(),
                'overdue_settlement_amount' => $amount($overdue),
                'reimbursement_requests' => (clone $query)->where('expense_type', 'reimbursement')->count(),
                'cash_advance_requests' => $cashAdvances->count(),
                'by_status' => (clone $query)->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->pluck('total', 'status'),
            ],
        ]);
    }

    public function monitoring(Request $request): JsonResponse
    {
        $query = ExpenseRequest::query()
            ->when(! $this->canAccessAll($request), fn ($builder) => $builder->where('requester_id', $request->user()->id))
            ->when($request->filled('fiscal_year_id'), fn ($builder) => $builder->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($request->filled('search'), function ($builder) use ($request) {
                $term = '%'.trim((string) $request->input('search')).'%';
                $builder->whereHas('project', fn ($project) => $project->where('name', 'like', $term)->orWhere('code', 'like', $term));
            })
            ->when($request->input('flag_filter') === 'flagged', fn ($builder) => $builder->where(function ($scope) {
                $scope->where('category_mismatch_flag', true)->orWhereIn('status', ['returned', 'returned_for_revision', 'rejected'])
                    ->orWhere(fn ($overdue) => $overdue->where('expense_type', 'cash_advance')->whereNotNull('settlement_due_date')->whereDate('settlement_due_date', '<', today())->whereNotIn('settlement_status', ['settled', 'closed']));
            }))
            ->when($request->input('flag_filter') === 'clear', fn ($builder) => $builder->where('category_mismatch_flag', false)->whereNotIn('status', ['returned', 'returned_for_revision', 'rejected']))
            ->selectRaw('project_id, COUNT(*) as request_count, COALESCE(SUM(total_amount), 0) as committed, COALESCE(SUM(paid_amount), 0) as paid, SUM(CASE WHEN category_mismatch_flag = 1 OR status IN (\'returned\', \'returned_for_revision\', \'rejected\') OR (expense_type = \'cash_advance\' AND settlement_due_date < ? AND settlement_status NOT IN (\'settled\', \'closed\')) THEN 1 ELSE 0 END) as flags', [today()->toDateString()])
            ->with('project:id,code,name')
            ->groupBy('project_id');

        $sort = $request->input('sort', 'newest');
        if ($sort === 'amount_high') $query->orderByDesc('committed');
        elseif ($sort === 'amount_low') $query->orderBy('committed');
        elseif ($sort === 'project') $query->orderBy('project_id');
        else $query->orderByDesc('project_id');

        $paginator = $query->paginate(min(100, max(1, (int) $request->input('per_page', 10))));
        $rows = collect($paginator->items())->map(fn ($row) => [
            'project' => $row->project?->name ?? 'Unassigned',
            'project_code' => $row->project?->code,
            'count' => (int) $row->request_count,
            'committed' => (float) $row->committed,
            'paid' => (float) $row->paid,
            'flags' => (int) $row->flags,
        ])->values();

        return response()->json(['success' => true, 'data' => $rows, 'meta' => [
            'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(), 'total' => $paginator->total(),
        ]]);
    }

    public function approvalPreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'donor_id' => ['nullable', 'integer', 'exists:donors,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'total_amount' => ['required', 'numeric', 'min:0'],
            'include_all_configured_steps' => ['sometimes', 'boolean'],
        ]);

        $expense = new ExpenseRequest();
        $expense->setAttribute('fiscal_year_id', $data['fiscal_year_id'] ?? null);
        $expense->setAttribute('project_id', $data['project_id'] ?? null);
        $expense->setAttribute('donor_id', $data['donor_id'] ?? null);
        $expense->setAttribute('department_id', $data['department_id'] ?? null);
        $expense->setAttribute('requester_id', $request->user()->id);
        $expense->setAttribute('created_by', $request->user()->id);

        $progress = app(ApprovalWorkflowService::class)->previewFor(
            'expense',
            $expense,
            (float) $data['total_amount'],
            $request->user(),
            (bool) ($data['include_all_configured_steps'] ?? false),
        );

        return response()->json(['success' => true, 'data' => $progress], Response::HTTP_OK);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->validatePayload($request);
        $this->applyFinanceRules($payload);
        if (! $this->canAccessAll($request)) {
            $payload['requester_id'] = $request->user()->id;
        }

        $expense = DB::transaction(function () use ($payload, $request) {
            $lines = $payload['lines'];
            $fundings = $payload['funding_allocations'] ?? [];
            unset($payload['lines']);
            unset($payload['funding_allocations']);

            $expense = ExpenseRequest::create([
                ...$payload,
                'request_number' => $payload['request_number'] ?? $this->nextDocumentNumber($payload),
                'requester_id' => $payload['requester_id'] ?? $request->user()->id,
                'status' => 'draft',
            ]);

            foreach ($lines as $index => $line) {
                $expense->lines()->create([...$line, 'line_order' => $index + 1]);
            }
            foreach ($fundings as $funding) {
                $expense->fundings()->create([...$funding, 'currency_code' => $payload['currency_code'] ?? 'IDR', 'exchange_rate' => $payload['exchange_rate'] ?? 1]);
            }

            return $expense->load($this->with);
        });

        return response()->json(['success' => true, 'message' => 'Expense request created successfully.', 'data' => $this->format($expense)], Response::HTTP_CREATED);
    }

    public function updateDraft(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        if ((int) $expenseRequest->requester_id !== (int) $request->user()->id) {
            abort(Response::HTTP_FORBIDDEN, 'You can only edit your own expense drafts.');
        }

        if ($expenseRequest->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Only draft expense requests can be edited.',
            ]);
        }

        $payload = $this->validatePayload($request);
        $this->applyFinanceRules($payload);

        $expense = DB::transaction(function () use ($payload, $request, $expenseRequest) {
            $lines = $payload['lines'];
            $fundings = $payload['funding_allocations'] ?? [];
            unset(
                $payload['lines'],
                $payload['funding_allocations'],
                $payload['request_number'],
                $payload['external_request_id'],
                $payload['requester_id'],
                $payload['attachments'],
            );

            $expenseRequest->fill([...$payload, 'updated_by' => $request->user()->id])->save();
            $expenseRequest->lines()->delete();
            foreach ($lines as $index => $line) {
                $expenseRequest->lines()->create([...$line, 'line_order' => $index + 1]);
            }

            $expenseRequest->fundings()->delete();
            foreach ($fundings as $funding) {
                $expenseRequest->fundings()->create([
                    ...$funding,
                    'currency_code' => $payload['currency_code'] ?? 'IDR',
                    'exchange_rate' => $payload['exchange_rate'] ?? 1,
                ]);
            }

            return $expenseRequest->fresh($this->with);
        });

        return response()->json([
            'success' => true,
            'message' => 'Expense draft updated successfully.',
            'data' => $this->format($expense),
        ]);
    }

    public function destroy(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);

        if ($expenseRequest->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Only draft expense requests can be deleted.',
            ]);
        }

        $expenseRequest->forceFill(['deleted_by' => $request->user()?->id])->saveQuietly();
        $expenseRequest->delete();

        return response()->json([
            'success' => true,
            'message' => 'Draft expense request deleted successfully.',
        ]);
    }

    public function submit(Request $request, ExpenseRequest $expenseRequest, SystemPolicyService $policies, ApprovalWorkflowService $workflow): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        $rules = [
            'expense_type' => $expenseRequest->expense_type,
            'payment_type' => $expenseRequest->payment_type,
            'currency_code' => $expenseRequest->currency_code,
            'exchange_rate' => $expenseRequest->exchange_rate,
            'activity_start_date' => $expenseRequest->activity_start_date?->toDateString(),
            'activity_end_date' => $expenseRequest->activity_end_date?->toDateString(),
            'settlement_due_date' => $expenseRequest->settlement_due_date?->toDateString(),
            'parent_expense_request_id' => $expenseRequest->parent_expense_request_id,
            'category_mismatch_reason' => $expenseRequest->category_mismatch_reason,
            'funding_mode' => $expenseRequest->funding_mode,
            'funding_allocations' => $expenseRequest->fundings->map(fn ($funding) => [
                'donor_id' => $funding->donor_id,
                'program_id' => $funding->program_id,
                'budget_line_id' => $funding->budget_line_id,
                'amount' => $funding->amount,
            ])->all(),
            'lines' => $expenseRequest->lines->map(fn ($line) => [
                'amount' => $line->amount,
                'quantity' => $line->quantity,
                'frequency' => $line->frequency,
                'unit_price' => $line->unit_price,
                'unit' => $line->unit,
                'budget_line_id' => $line->budget_line_id,
                'expense_category_id' => $line->expense_category_id,
            ])->all(),
        ];
        $this->applyFinanceRules($rules);
        $expenseRequest->update(collect($rules)->only(['settlement_due_date', 'category_mismatch_flag'])->all());
        $this->ensureReceiptIfRequired($expenseRequest, $policies);
        $workflow->start('expense', $expenseRequest, (float) $expenseRequest->total_amount, $request->user()->id);

        return $this->transition($expenseRequest, 'draft', 'submitted', [
            'submitted_by' => request()->user()->id,
            'submitted_at' => now(),
        ], 'Expense request submitted successfully.');
    }

    public function overrideSettlementDueDate(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        $roleSlug = strtolower((string) ($request->user()->role?->slug ?? ''));
        $position = strtolower((string) ($request->user()->employee?->position_name ?? $request->user()->employee?->position ?? ''));
        if (! in_array($roleSlug, ['finance-manager', 'finance', 'super-admin'], true) && ! str_contains($position, 'finance manager')) {
            abort(403, 'Only the Finance Manager can override the settlement due date.');
        }
        $data = $request->validate([
            'settlement_due_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        if ($expenseRequest->activity_end_date && $data['settlement_due_date'] < $expenseRequest->activity_end_date->toDateString()) {
            throw ValidationException::withMessages(['settlement_due_date' => 'The due date cannot be before the activity end date.']);
        }
        $before = ['settlement_due_date' => $expenseRequest->settlement_due_date?->toDateString()];
        $expenseRequest->update([
            'settlement_due_date' => $data['settlement_due_date'],
            'settlement_due_override_reason' => $data['reason'],
            'settlement_due_overridden_by' => $request->user()->id,
            'settlement_due_overridden_at' => now(),
        ]);
        AuditLog::create([
            'user_id' => $request->user()->id,
            'module' => 'expense',
            'platform' => strtolower($request->header('X-Client-Platform', 'web')),
            'action' => 'OVERRIDE_SETTLEMENT_DUE_DATE',
            'entity_type' => ExpenseRequest::class,
            'entity_id' => $expenseRequest->id,
            'previous_values' => $before,
            'new_values' => ['settlement_due_date' => $data['settlement_due_date'], 'reason' => $data['reason']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        return response()->json(['success' => true, 'data' => $this->format($expenseRequest->fresh($this->with))]);
    }

    public function uploadAttachment(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        if ($expenseRequest->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Attachments can only be added while the expense is a draft.']);
        }

        $data = $request->validate([
            'file' => ['required', 'file', 'max:20480', 'mimes:pdf,png,jpg,jpeg,webp,gif,svg,doc,docx,xls,xlsx,csv,ppt,pptx,txt,zip,rar,7z'],
        ]);
        $file = $data['file'];
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = Str::uuid().'_'.Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).'.'.$extension;
        $path = $file->storeAs("expense-attachments/{$expenseRequest->id}", $filename, 'local');
        $prefix = "expense-attachments/{$expenseRequest->id}/";
        $existingAttachments = collect((array) $expenseRequest->attachments)
            ->filter(fn ($attachment) => is_string($attachment)
                && str_starts_with($attachment, $prefix)
                && Storage::disk('local')->exists($attachment))
            ->values()->all();
        $attachments = array_values(array_unique([...$existingAttachments, $path]));
        $expenseRequest->update(['attachments' => $attachments]);

        return response()->json(['success' => true, 'message' => 'Attachment uploaded successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))], Response::HTTP_CREATED);
    }

    public function downloadAttachment(Request $request, ExpenseRequest $expenseRequest, int $index): StreamedResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        $prefix = "expense-attachments/{$expenseRequest->id}/";
        // Keep the download index aligned with the filtered attachment list
        // returned by format(). Older requests can still contain client-side
        // filename placeholders before the real stored file.
        $path = collect((array) $expenseRequest->attachments)
            ->filter(function ($attachment) use ($prefix) {
                $candidate = is_array($attachment) ? ($attachment['path'] ?? null) : $attachment;
                return is_string($candidate)
                    && str_starts_with($candidate, $prefix)
                    && Storage::disk('local')->exists($candidate);
            })
            ->values()
            ->get($index);
        if (! is_string($path) || ! str_starts_with($path, $prefix) || ! Storage::disk('local')->exists($path)) {
            abort(Response::HTTP_NOT_FOUND, 'Attachment not found.');
        }

        $filename = basename($path);
        $downloadName = str_contains($filename, '_') ? Str::after($filename, '_') : $filename;

        return Storage::disk('local')->download($path, $downloadName);
    }

    public function approve(Request $request, ExpenseRequest $expenseRequest, BudgetMonitoringService $budgetService, SystemPolicyService $policies, ApprovalWorkflowService $workflow): JsonResponse
    {
        if ($expenseRequest->status !== 'submitted') {
            throw ValidationException::withMessages(['status' => 'The expense must be submitted before Budget Holder approval.']);
        }
        $approval = $workflow->approve('expense', $expenseRequest, $request->user(), $request->input('notes'));
        if ($approval['managed'] && ! $approval['completed']) {
            return response()->json(['success' => true, 'message' => "Approval stage completed. Waiting for level {$approval['next_level']} approver.", 'data' => $this->format($expenseRequest->fresh($this->with))]);
        }

        $aggregated = $expenseRequest->lines
            ->where('budget_line_id')
            ->groupBy('budget_line_id')
            ->map(fn ($lines) => round((float) $lines->sum('amount'), 2));

        foreach ($aggregated as $budgetLineId => $amount) {
            $validation = $budgetService->validate($budgetLineId, $amount);
            if (! $validation['allowed'] && $policies->blocksOverBudget()) {
                throw ValidationException::withMessages(['budget_line_id' => "Budget line {$budgetLineId}: {$validation['message']}"]);
            }
        }

        $expense = $this->transition($expenseRequest, 'submitted', 'approved', [
            'approved_by' => request()->user()->id,
            'approved_at' => now(),
            'decision_notes' => request('notes'),
        ], 'Expense request approved successfully.');

        DB::transaction(function () use ($expenseRequest, $budgetService, $request) {
            foreach ($expenseRequest->lines as $line) {
                if (! $line->budget_line_id) {
                    continue;
                }
                $budgetService->commit(
                    $line->budget_line_id,
                    ExpenseRequest::class,
                    $expenseRequest->id,
                    (float) $line->amount,
                    $expenseRequest->request_number,
                    $request->user()->id,
                );
            }
        });

        return $expense;
    }

    public function verify(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        if ($expenseRequest->status !== 'approved') throw ValidationException::withMessages(['status' => 'The expense must be approved before Finance verification.']);
        $checklist = $request->input('checklist', []);
        $requiredChecks = ['documents_verified'];
        // The web and PWA clients send the checklist explicitly. Older API
        // clients did not have this field, so an omitted checklist remains a
        // legacy verification call; an explicitly supplied checklist is
        // always validated in full.
        $missingChecks = $request->has('checklist')
            ? collect($requiredChecks)->filter(fn ($key) => ($checklist[$key] ?? false) !== true)->values()->all()
            : [];
        if ($missingChecks) {
            throw ValidationException::withMessages(['checklist' => 'Every Finance checklist item must be checked before verification.']);
        }
        return DB::transaction(function () use ($request, $expenseRequest, $checklist) {
            $verifiedAt = now();
            $expenseRequest->loadMissing('grantAgreement', 'donor');
            $cdv = $expenseRequest->cdv_number ?: $this->assignCdvNumber($expenseRequest, $verifiedAt);
            $expenseRequest->forceFill(['status' => 'verified', 'verified_by' => $request->user()->id, 'verified_at' => $verifiedAt, 'verification_checklist' => json_encode($checklist), 'cdv_number' => $cdv, 'decision_notes' => $request->input('notes')])->save();
            return response()->json(['success' => true, 'message' => 'Expense verified by Finance successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
        });
    }

    public function returnForRevision(Request $request, ExpenseRequest $expenseRequest, ApprovalWorkflowService $workflow): JsonResponse
    {
        $data = $request->validate([
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        if (! in_array($expenseRequest->status, ['approved', 'submitted'], true)) {
            throw ValidationException::withMessages(['status' => 'The expense can only be returned during Finance Review.']);
        }

        $workflow->returnToRequester('expense', $expenseRequest, $request->user(), $data['notes']);
        $expenseRequest->forceFill([
            'status' => 'draft',
            'decision_notes' => $data['notes'],
            'updated_by' => $request->user()->id,
        ])->save();

        Notification::create([
            'user_id' => $expenseRequest->requester_id,
            'title' => 'Expense returned for revision',
            'message' => "{$expenseRequest->request_number} was returned for revision: {$data['notes']}",
            'type' => 'alert',
            'action_url' => '/expenses-approvals/expenses',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Expense returned to the requester as a draft.',
            'data' => $this->format($expenseRequest->fresh($this->with)),
        ]);
    }

    public function reject(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $data = $request->validate([
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        if (! in_array($expenseRequest->status, ['submitted', 'approved'], true)) {
            throw ValidationException::withMessages(['status' => 'The expense cannot be rejected from its current status.']);
        }
app(ApprovalWorkflowService::class)->reject('expense', $expenseRequest, $request->user(), $data['notes']);

        $expenseRequest->update([
            'status' => 'rejected',
            'rejected_by' => $request->user()->id,
            'rejected_at' => now(),
            'decision_notes' => $data['notes'],
        ]);
        app(\App\Services\Budget\BudgetMonitoringService::class)
            ->releaseForSource(ExpenseRequest::class, $expenseRequest->id, 'released', $request->user()->id);
        Notification::create(['user_id' => null, 'title' => 'Expense rejected', 'message' => "{$expenseRequest->request_number}: {$data['notes']}", 'type' => 'alert', 'action_url' => '/expenses-approvals/expenses']);

        return response()->json(['success' => true, 'message' => 'Expense request rejected successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
    }

    public function resubmit(Request $request, ExpenseRequest $expenseRequest, SystemPolicyService $policies, ApprovalWorkflowService $workflow): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        if (! in_array($expenseRequest->status, ['draft', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'The expense must be a draft or rejected before resubmission.']);
        }
        $this->ensureReceiptIfRequired($expenseRequest, $policies);
        $workflow->start('expense', $expenseRequest, (float) $expenseRequest->total_amount, $request->user()->id);

        return $this->transition($expenseRequest, $expenseRequest->status, 'submitted', [
            'submitted_by' => $request->user()->id,
            'submitted_at' => now(),
        ], 'Expense request resubmitted successfully.');
    }

    public function post(ExpenseRequest $expenseRequest): JsonResponse
    {
        app(AccountingPeriodService::class)->ensureOpen($expenseRequest->request_date->toDateString(), 'request_date');
        if ($expenseRequest->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'The expense must be approved before posting.']);
        }

        // Cash Advance is a disbursement, not an accrual. Keep the budget commitment
        // open and create the only accounting entry when the bank payment is made.
        if ($expenseRequest->expense_type === 'cash_advance') {
            $expenseRequest->update(['status' => 'posted', 'settlement_state' => 'outstanding', 'settlement_status' => 'outstanding']);
            return response()->json(['success' => true, 'message' => 'Cash Advance is ready for payment; the Staff Advance journal will be created at disbursement.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
        }

        if ($expenseRequest->expense_type === 'loan') {
            $loanReceivable = $this->loanReceivableAccount();
            $payableAccount = ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'liability')->where('is_header', false)->first();
            if (! $loanReceivable || ! $payableAccount) throw ValidationException::withMessages(['account' => 'Employee Loan Receivable and payable COA must be configured before posting a loan.']);
            $journal = DB::transaction(function () use ($expenseRequest, $loanReceivable, $payableAccount) {
                $journal = Journal::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'journal_number' => 'LOAN-'.now()->format('YmdHis').'-'.random_int(100, 999), 'journal_date' => $expenseRequest->request_date, 'journal_type' => 'accrual', 'reference' => $expenseRequest->voucher_number ?: $expenseRequest->request_number, 'description' => 'Employee loan '.$expenseRequest->request_number, 'status' => 'posted', 'posted_by' => request()->user()->id, 'posted_at' => now(), 'source_type' => 'employee_loan', 'source_id' => $expenseRequest->id]);
                $journal->lines()->create(['account_id' => $loanReceivable->id, 'line_description' => 'Employee Loan Receivable '.$expenseRequest->request_number, 'debit' => $expenseRequest->total_amount, 'credit' => 0, 'line_order' => 1]);
                $journal->lines()->create(['account_id' => $payableAccount->id, 'line_description' => 'Employee loan payable '.$expenseRequest->request_number, 'debit' => 0, 'credit' => $expenseRequest->total_amount, 'line_order' => 2]);
                $expenseRequest->update(['status' => 'posted', 'journal_id' => $journal->id, 'loan_receivable_journal_id' => $journal->id]);
                return $journal;
            });
            return response()->json(['success' => true, 'message' => 'Loan posted to Employee Loan Receivable.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
        }

        $payable = ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'liability')->where('is_header', false)->first();
        if (! $payable) {
            throw ValidationException::withMessages(['account' => 'A liability/payable CoA is not configured.']);
        }

        $isCashAdvance = $expenseRequest->expense_type === 'cash_advance';
        $staffAdvance = $isCashAdvance ? $this->staffAdvanceAccount() : null;
        if ($isCashAdvance && ! $staffAdvance) {
            throw ValidationException::withMessages(['account' => 'The Employee Advances / Staff Receivable CoA is not configured.']);
        }

        $expense = DB::transaction(function () use ($expenseRequest, $payable, $isCashAdvance, $staffAdvance) {
            $journal = Journal::create([
                'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                'journal_number' => 'EXP-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'journal_date' => $expenseRequest->request_date,
                'journal_type' => 'accrual',
                'reference' => $expenseRequest->external_request_id ?: $expenseRequest->request_number,
                'description' => $expenseRequest->description,
                'status' => 'posted',
                'posted_by' => request()->user()->id,
                'posted_at' => now(),
                'source_type' => 'expense_request', 'source_id' => $expenseRequest->id,
            ]);

            $lineOrder = 1;
            if ($isCashAdvance) {
                $journal->lines()->create([
                    'account_id' => $staffAdvance->id,
                    'line_description' => 'Staff Advance '.$expenseRequest->request_number,
                    'debit' => $expenseRequest->total_amount,
                    'credit' => 0,
                    'line_order' => $lineOrder++,
                ]);
            }
            $linesToPost = $isCashAdvance ? collect() : $expenseRequest->lines;
            foreach ($linesToPost as $line) {
                $account = $line->glAccount
                    ?? $line->budgetLine?->glAccount
                    ?? $line->expenseCategory?->defaultGlAccount
                    ?? ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'expense')->where('is_header', false)->first();
                if (! $account) {
                    throw ValidationException::withMessages(['account' => 'An expense CoA is not configured.']);
                }
                $journal->lines()->create([
                    'account_id' => $account->id,
                    'donor_id' => $line->budgetLine?->grantAgreement?->donor_id ?? $expenseRequest->donor_id,
                    'program_id' => $expenseRequest->program_id,
                    'project_id' => $line->budgetLine?->project_id ?? $expenseRequest->project_id,
                    'budget_line_id' => $line->budget_line_id,
                    'department_id' => $expenseRequest->department_id,
                    'line_description' => $line->description,
                    'debit' => $line->amount,
                    'credit' => 0,
                    'line_order' => $lineOrder++,
                ]);
            }
            $journal->lines()->create([
                'account_id' => $payable->id,
                'donor_id' => $expenseRequest->donor_id,
                'program_id' => $expenseRequest->program_id,
                'project_id' => $expenseRequest->project_id,
                'line_description' => 'Expense payable '.$expenseRequest->request_number,
                'debit' => 0,
                'credit' => $expenseRequest->total_amount,
                'line_order' => 999,
            ]);

            $expenseRequest->update(['status' => 'posted', 'journal_id' => $journal->id]);

            if (! $isCashAdvance && $expenseRequest->tax_id) {
                $tax = $expenseRequest->tax;
                $taxableAmount = (float) $expenseRequest->total_amount;
                $taxAmount = round($taxableAmount * ((float) $tax->rate_percent / 100), 2);
                TaxTransaction::firstOrCreate(
                    ['source_type' => ExpenseRequest::class, 'source_id' => $expenseRequest->id],
                    [
                        'tax_id' => $tax->id,
                        'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                        'transaction_type' => 'expense',
                        'reference' => $expenseRequest->request_number,
                        'transaction_date' => $expenseRequest->request_date,
                        'direction' => 'purchase',
                        'taxable_amount' => $taxableAmount,
                        'tax_rate' => $tax->rate_percent,
                        'tax_amount' => $taxAmount,
                        'net_amount' => $taxableAmount,
                        'gross_amount' => round($taxableAmount + $taxAmount, 2),
                        'status' => 'draft',
                        'created_by' => request()->user()->id,
                    ]
                );
            }

            if (! $isCashAdvance) {
                app(\App\Services\Budget\BudgetMonitoringService::class)
                    ->releaseForSource(ExpenseRequest::class, $expenseRequest->id, 'converted', request()->user()->id);
            }

            return $expenseRequest->fresh($this->with);
        });

        return response()->json(['success' => true, 'message' => 'Expense posted to Accounting successfully.', 'data' => $this->format($expense)]);
    }

    public function pay(Request $request, ExpenseRequest $expenseRequest, ApprovalWorkflowService $workflow): JsonResponse
    {
        if (! in_array($expenseRequest->status, ['ready_for_payment', 'partially_paid'], true)) {
            throw ValidationException::withMessages(['status' => 'The Finance Manager must acknowledge the expense before payment.']);
        }

        $data = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            'reference' => ['nullable', 'string', 'max:100'],
            'payment_proof' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
        ]);
        $approval = $workflow->approve('payment', $expenseRequest, $request->user(), $request->input('notes'));
        if (! $approval['managed']) {
            $workflow->start('payment', $expenseRequest, (float) $data['amount'], $request->user()->id);
            $approval = $workflow->approve('payment', $expenseRequest, $request->user(), $request->input('notes'));
        }
        if ($approval['managed'] && ! $approval['completed']) return response()->json(['success' => true, 'message' => "Payment is waiting for level {$approval['next_level']} approval.", 'data' => $this->format($expenseRequest->fresh($this->with))]);
        app(AccountingPeriodService::class)->ensureOpen($data['payment_date'], 'payment_date');

        $outstanding = round((float) $expenseRequest->total_amount - (float) $expenseRequest->paid_amount, 2);
        if ((float) $data['amount'] > $outstanding) {
            throw ValidationException::withMessages(['amount' => 'Payment exceeds the outstanding expense amount.']);
        }

        $bank = BankAccount::withoutGlobalScope('fiscal_year_context')->findOrFail($data['bank_account_id']);
        $bankGlAccountId = $bank->resolveGlAccountId($expenseRequest->project_id, $data['payment_date'], $expenseRequest->fiscal_year_id);
        if (! $bankGlAccountId) {
            throw ValidationException::withMessages(['bank_account_id' => 'The bank account is not linked to a GL account.']);
        }
        $isCashAdvance = $expenseRequest->expense_type === 'cash_advance';
        $payable = $isCashAdvance ? $this->staffAdvanceAccount() : ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'liability')->where('is_header', false)->first();
        if (! $payable) {
            throw ValidationException::withMessages(['account' => 'A liability/payable CoA is not configured.']);
        }

        $expense = DB::transaction(function () use ($expenseRequest, $data, $bank, $bankGlAccountId, $payable, $isCashAdvance, $request) {
            $requestRate = max((float) ($expenseRequest->exchange_rate ?: 1), 0.000001);
            $paymentRate = max((float) ($data['exchange_rate'] ?? $requestRate), 0.000001);
            $functionalAmount = round((float) $data['amount'] * $paymentRate, 2);
            $requestFunctionalAmount = round((float) $data['amount'] * $requestRate, 2);
            $fxGainLoss = round($functionalAmount - $requestFunctionalAmount, 2);
            $fxAccount = $fxGainLoss > 0 ? ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('code', 'FX-LOSS')->first() : ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('code', 'FX-GAIN')->first();
            $journal = Journal::create([
                'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                'journal_number' => 'EXPPAY-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'journal_date' => $data['payment_date'],
                'journal_type' => 'manual',
                'reference' => $data['reference'] ?? $expenseRequest->request_number,
                'description' => $isCashAdvance ? 'Staff Advance disbursement '.$expenseRequest->request_number : 'Expense payment '.$expenseRequest->request_number,
                'status' => 'posted',
                'posted_by' => request()->user()->id,
                'posted_at' => now(),
                'source_type' => 'expense_request', 'source_id' => $expenseRequest->id,
                'original_amount' => $data['amount'], 'converted_amount' => $functionalAmount, 'exchange_rate' => $paymentRate, 'rate_date' => $data['payment_date'], 'rate_source' => 'payment_snapshot', 'fx_gain_loss' => $fxGainLoss,
            ]);
            $lineContext = ['donor_id' => $expenseRequest->donor_id, 'program_id' => $expenseRequest->program_id, 'project_id' => $expenseRequest->project_id, 'department_id' => $expenseRequest->department_id];
            $journal->lines()->create(array_merge(['account_id' => $payable->id, 'line_description' => $isCashAdvance ? 'Staff Advance disbursement' : 'Expense payable payment', 'debit' => $requestFunctionalAmount, 'credit' => 0, 'line_order' => 1], $lineContext));
            $journal->lines()->create(array_merge(['account_id' => $bankGlAccountId, 'line_description' => 'Bank payment', 'debit' => 0, 'credit' => $functionalAmount, 'line_order' => 2], $lineContext));
            if (abs($fxGainLoss) >= 0.01 && $fxAccount) $journal->lines()->create(['account_id' => $fxAccount->id, 'line_description' => $fxGainLoss > 0 ? 'FX loss on expense payment' : 'FX gain on expense payment', 'debit' => $fxGainLoss > 0 ? $fxGainLoss : 0, 'credit' => $fxGainLoss < 0 ? abs($fxGainLoss) : 0, 'line_order' => 3]);

            $payment = Payment::create([
                'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                'payment_number' => 'EXPPAY-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'expense_request_id' => $expenseRequest->id,
                'bank_account_id' => $bank->id,
                'project_id' => $expenseRequest->project_id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'payment_date' => $data['payment_date'],
                'amount' => $data['amount'],
                'exchange_rate' => $paymentRate, 'original_amount' => $data['amount'], 'converted_amount' => $functionalAmount, 'fx_gain_loss' => $fxGainLoss, 'rate_source' => 'payment_snapshot', 'rate_date' => $data['payment_date'],
                'reference' => $data['reference'] ?? null,
                'status' => 'paid',
                'journal_id' => $journal->id,
                'created_by' => request()->user()->id,
            ]);
            if ($request->hasFile('payment_proof')) {
                $payment->update(['attachments' => [['name' => $request->file('payment_proof')->getClientOriginalName(), 'path' => $request->file('payment_proof')->store('expense-payment-proofs', 'public')]]]);
            }

            BankTransaction::create([
                'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                'bank_account_id' => $bank->id,
                'project_id' => $expenseRequest->project_id,
                'payment_id' => $payment->id,
                'journal_id' => $journal->id,
                'transaction_date' => $data['payment_date'],
                'reference' => $payment->payment_number,
                'description' => 'Expense payment '.$expenseRequest->request_number,
                'debit' => 0,
                'credit' => $data['amount'],
                'status' => 'matched',
            ]);

            $paid = round((float) $expenseRequest->paid_amount + (float) $data['amount'], 2);
            $updates = ['paid_amount' => $paid, 'status' => $paid >= (float) $expenseRequest->total_amount ? 'fully_paid' : 'partially_paid'];
            if ($isCashAdvance && (float) $paid > 0) $updates['settlement_status'] = 'outstanding';
            if ($isCashAdvance && (float) $paid > 0) $updates['settlement_state'] = 'outstanding';
            $expenseRequest->update($updates);

            return $expenseRequest->fresh($this->with);
        });

        return response()->json(['success' => true, 'message' => 'Expense payment recorded successfully.', 'data' => $this->format($expense)], Response::HTTP_CREATED);
    }

    public function acknowledgeFinance(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        if ($expenseRequest->status !== 'verified') throw ValidationException::withMessages(['status' => 'Only verified expenses can be acknowledged.']);
        $expenseRequest->update(['status' => 'ready_for_payment', 'finance_acknowledged_by' => $request->user()->id, 'finance_acknowledged_at' => now()]);
        return response()->json(['success' => true, 'message' => 'Finance Manager acknowledgement recorded. Expense is ready for payment.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
    }

    public function settle(Request $request, ExpenseRequest $expenseRequest, \App\Services\Approval\ApprovalWorkflowService $workflow): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        if ($expenseRequest->expense_type !== 'cash_advance') {
            throw ValidationException::withMessages(['expense_type' => 'Only Cash Advance requests can be settled.']);
        }
        if (! in_array($expenseRequest->status, ['posted', 'paid'], true) || (float) $expenseRequest->paid_amount <= 0) {
            throw ValidationException::withMessages(['status' => 'Cash Advance must be paid before settlement.']);
        }
        $data = $request->validate(['actual_expense_amount' => ['nullable', 'numeric', 'min:0.01'], 'amount' => ['nullable', 'numeric', 'min:0.01'], 'exchange_rate' => ['nullable', 'numeric', 'min:0.000001']]);
        $actual = round((float) ($data['actual_expense_amount'] ?? $data['amount'] ?? 0), 2);
        $approval = $workflow->approve('settlement', $expenseRequest, $request->user(), $request->input('notes'));
        if ($approval['managed'] && ! $approval['completed']) {
            return response()->json(['success' => true, 'message' => "Settlement is waiting for level {$approval['next_level']} approval.", 'data' => $this->format($expenseRequest->fresh($this->with))]);
        }
        if (! $approval['managed']) {
            $workflow->start('settlement', $expenseRequest, $actual, $request->user()->id);
            $approval = $workflow->approve('settlement', $expenseRequest, $request->user(), $request->input('notes'));
            if ($approval['managed'] && ! $approval['completed']) return response()->json(['success' => true, 'message' => "Settlement is waiting for level {$approval['next_level']} approval.", 'data' => $this->format($expenseRequest->fresh($this->with))]);
        }
        $finalize = filter_var($request->input('finalize', true), FILTER_VALIDATE_BOOLEAN);
        $previousActual = round((float) ($expenseRequest->actual_expense_amount ?? 0), 2);
        if ($actual <= $previousActual) throw ValidationException::withMessages(['actual_expense_amount' => 'Actual expense must be greater than the previous settlement amount.']);
        $advance = round((float) $expenseRequest->paid_amount, 2);
        $deltaActual = round($actual - $previousActual, 2);
        $settlementRate = max((float) ($data['exchange_rate'] ?? 1), 0.000001);
        $cleared = min($actual, $advance);
        $previousCleared = round((float) $expenseRequest->settled_amount, 2);
        $deltaCleared = round($cleared - $previousCleared, 2);
        if ($deltaCleared < 0) throw ValidationException::withMessages(['actual_expense_amount' => 'Settlement amount is not valid.']);
        $returnRequired = round(max($advance - $actual, 0), 2);
        $reimbursementRequired = round(max($actual - $advance, 0), 2);
        $status = $returnRequired > 0 ? ($finalize ? 'awaiting_return' : 'partially_settled') : ($reimbursementRequired > 0 ? 'awaiting_reimbursement' : 'settled');
        $settlementJournal = DB::transaction(function () use ($expenseRequest, $actual, $deltaActual, $settlementRate, $cleared, $deltaCleared, $returnRequired, $reimbursementRequired, $status, $finalize) {
            $staffAdvance = $this->staffAdvanceAccount();
            if (! $staffAdvance) throw ValidationException::withMessages(['account' => 'The Employee Advances / Staff Receivable CoA is not configured.']);
            $journal = Journal::create([
                'fiscal_year_id' => $expenseRequest->fiscal_year_id,
                'journal_number' => 'EXPSET-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'journal_date' => now()->toDateString(),
                'journal_type' => 'manual',
                'reference' => $expenseRequest->request_number,
                'description' => 'Cash Advance settlement '.$expenseRequest->request_number,
                'status' => 'posted',
                'posted_by' => request()->user()->id,
                'posted_at' => now(),
                'source_type' => 'cash_advance_settlement', 'source_id' => $expenseRequest->id,
                'original_amount' => $deltaActual, 'converted_amount' => round($deltaActual * $settlementRate, 2), 'exchange_rate' => $settlementRate, 'rate_date' => now()->toDateString(), 'rate_source' => 'settlement_snapshot',
            ]);
            $remaining = $deltaActual;
            $total = max((float) $expenseRequest->total_amount, 0.01);
            foreach ($expenseRequest->lines as $index => $line) {
                $amount = $index === $expenseRequest->lines->count() - 1
                    ? $remaining
                    : round($deltaActual * ((float) $line->amount / $total), 2);
                $amount = min($amount, $remaining);
                if ($amount <= 0) continue;
                $account = $line->budgetLine?->glAccount ?? $line->expenseCategory?->defaultGlAccount ?? ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'expense')->where('is_header', false)->first();
                if (! $account) throw ValidationException::withMessages(['account' => 'An expense CoA is not configured for settlement.']);
                $journal->lines()->create(['account_id' => $account->id, 'donor_id' => $expenseRequest->donor_id, 'program_id' => $expenseRequest->program_id, 'project_id' => $expenseRequest->project_id, 'budget_line_id' => $line->budget_line_id, 'department_id' => $expenseRequest->department_id, 'line_description' => 'Settlement '.$line->description, 'debit' => $amount, 'credit' => 0, 'line_order' => $index + 1]);
                $remaining = round($remaining - $amount, 2);
            }
            if ($deltaCleared > 0) $journal->lines()->create(['account_id' => $staffAdvance->id, 'line_description' => 'Clear Staff Advance '.$expenseRequest->request_number, 'debit' => 0, 'credit' => $deltaCleared, 'line_order' => 999]);
            if ($reimbursementRequired > 0 && $reimbursementRequired > (float) ($expenseRequest->additional_reimbursement_amount ?? 0)) {
                $payable = ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'liability')->where('is_header', false)->first();
                if (! $payable) throw ValidationException::withMessages(['account' => 'A payable CoA is not configured for the additional reimbursement.']);
                $journal->lines()->create(['account_id' => $payable->id, 'line_description' => 'Additional reimbursement payable', 'debit' => 0, 'credit' => round($reimbursementRequired - (float) ($expenseRequest->additional_reimbursement_amount ?? 0), 2), 'line_order' => 1000]);
                CashAdvanceReimbursement::create(['expense_request_id' => $expenseRequest->id, 'employee_id' => $expenseRequest->requester_id, 'project_id' => $expenseRequest->project_id, 'amount' => $reimbursementRequired, 'status' => 'pending', 'journal_id' => $journal->id, 'created_by' => request()->user()->id]);
            }
            $expenseRequest->update(['actual_expense_amount' => $actual, 'settled_amount' => $cleared, 'return_amount' => $returnRequired, 'additional_reimbursement_amount' => $reimbursementRequired, 'settlement_status' => $status === 'settled' ? 'settled' : 'partially_settled', 'settlement_state' => $status, 'settlement_journal_id' => $journal->id]);
            $budget = app(\App\Services\Budget\BudgetMonitoringService::class);
            if ($finalize || $status === 'settled' || $status === 'awaiting_reimbursement') $budget->releaseForSource(ExpenseRequest::class, $expenseRequest->id, 'converted', request()->user()->id);
            else $budget->adjustCommitmentForSource(ExpenseRequest::class, $expenseRequest->id, max(0, (float) $expenseRequest->total_amount - $actual), request()->user()->id);
            return $journal;
        });
        Notification::create(['user_id' => null, 'title' => 'Cash Advance settlement recorded', 'message' => "{$expenseRequest->request_number}: actual {$actual}, state {$status}.", 'type' => 'info', 'action_url' => '/expenses-approvals/cash-advance']);
        return response()->json(['success' => true, 'message' => 'Cash Advance settlement recorded successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))]);
    }

    public function returnAdvance(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        if ($expenseRequest->expense_type !== 'cash_advance') throw ValidationException::withMessages(['expense_type' => 'This request is not a Cash Advance.']);
        $data = $request->validate(['bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'], 'return_date' => ['required', 'date'], 'amount' => ['required', 'numeric', 'min:0.01'], 'reference' => ['nullable', 'string', 'max:100']]);
        $received = (float) $expenseRequest->cashAdvanceReturns()->where('status', 'received')->sum('return_amount');
        $remaining = round((float) ($expenseRequest->return_amount ?? 0) - $received, 2);
        if ((float) $data['amount'] > $remaining) throw ValidationException::withMessages(['amount' => 'The return amount exceeds the remaining balance.']);
        $bank = BankAccount::withoutGlobalScope('fiscal_year_context')->findOrFail($data['bank_account_id']);
        if (! $bank->gl_account_id) throw ValidationException::withMessages(['bank_account_id' => 'The bank account is not linked to a GL account.']);
        $return = DB::transaction(function () use ($expenseRequest, $data, $bank) {
            $staffAdvance = $this->staffAdvanceAccount();
            if (! $staffAdvance) throw ValidationException::withMessages(['account' => 'The Employee Advances / Staff Receivable CoA is not configured.']);
            $journal = Journal::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'journal_number' => 'CAR-'.now()->format('YmdHis').'-'.random_int(100,999), 'journal_date' => $data['return_date'], 'journal_type' => 'manual', 'reference' => $data['reference'] ?? $expenseRequest->request_number.'-RETURN', 'description' => 'Cash Advance return '.$expenseRequest->request_number, 'status' => 'posted', 'posted_by' => request()->user()->id, 'posted_at' => now(), 'source_type' => 'cash_advance_return', 'source_id' => $expenseRequest->id, 'original_amount' => $data['amount'], 'converted_amount' => $data['amount'], 'exchange_rate' => 1, 'rate_date' => $data['return_date'], 'rate_source' => 'return_snapshot']);
            $journal->lines()->create(['account_id' => $bank->gl_account_id, 'line_description' => 'Cash Advance return received', 'debit' => $data['amount'], 'credit' => 0, 'line_order' => 1]);
            $journal->lines()->create(['account_id' => $staffAdvance->id, 'line_description' => 'Clear Staff Advance return', 'debit' => 0, 'credit' => $data['amount'], 'line_order' => 2]);
            $return = CashAdvanceReturn::create(['expense_request_id' => $expenseRequest->id, 'employee_id' => $expenseRequest->requester_id, 'bank_account_id' => $bank->id, 'return_amount' => $data['amount'], 'payment_method' => 'bank_transfer', 'return_date' => $data['return_date'], 'reference_no' => $data['reference'] ?? null, 'status' => 'received', 'journal_id' => $journal->id, 'created_by' => request()->user()->id]);
            $txn = BankTransaction::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'bank_account_id' => $bank->id, 'project_id' => $expenseRequest->project_id, 'journal_id' => $journal->id, 'cash_advance_return_id' => $return->id, 'transaction_date' => $data['return_date'], 'reference' => $data['reference'] ?? $expenseRequest->request_number, 'description' => 'Cash Advance return '.$expenseRequest->request_number, 'debit' => $data['amount'], 'credit' => 0, 'status' => 'matched', 'created_by' => request()->user()->id]);
            $return->update(['bank_transaction_id' => $txn->id]);
            $totalReturned = (float) $expenseRequest->cashAdvanceReturns()->where('status', 'received')->sum('return_amount') + (float) $data['amount'];
            $state = $totalReturned >= (float) ($expenseRequest->return_amount ?? 0) ? 'settled' : 'awaiting_return';
            $expenseRequest->update(['settlement_state' => $state, 'settlement_status' => $state === 'settled' ? 'settled' : 'partially_settled']);
            return $return;
        });
        return response()->json(['success' => true, 'message' => 'Cash Advance return recorded successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))], Response::HTTP_CREATED);
    }

    public function payReimbursement(Request $request, ExpenseRequest $expenseRequest): JsonResponse
    {
        $this->authorizeScope($request, $expenseRequest);
        $reimbursement = $expenseRequest->cashAdvanceReimbursements()->where('status', 'pending')->latest('id')->first();
        if (! $reimbursement) throw ValidationException::withMessages(['reimbursement' => 'No additional reimbursement is waiting for payment.']);
        $data = $request->validate(['bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'], 'payment_date' => ['required', 'date'], 'reference' => ['nullable', 'string', 'max:100']]);
        $bank = BankAccount::withoutGlobalScope('fiscal_year_context')->findOrFail($data['bank_account_id']);
        if (! $bank->gl_account_id) throw ValidationException::withMessages(['bank_account_id' => 'The bank account is not linked to a GL account.']);
        $payable = ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('account_type', 'liability')->where('is_header', false)->first();
        if (! $payable) throw ValidationException::withMessages(['account' => 'A payable CoA is not configured.']);
        DB::transaction(function () use ($expenseRequest, $reimbursement, $data, $bank, $payable) {
            $journal = Journal::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'journal_number' => 'CARPAY-'.now()->format('YmdHis').'-'.random_int(100,999), 'journal_date' => $data['payment_date'], 'journal_type' => 'manual', 'reference' => $data['reference'] ?? $expenseRequest->request_number.'-REIMBURSEMENT', 'description' => 'Additional reimbursement '.$expenseRequest->request_number, 'status' => 'posted', 'posted_by' => request()->user()->id, 'posted_at' => now(), 'source_type' => 'cash_advance_reimbursement', 'source_id' => $expenseRequest->id, 'original_amount' => $reimbursement->amount, 'converted_amount' => $reimbursement->amount, 'exchange_rate' => 1, 'rate_date' => $data['payment_date'], 'rate_source' => 'reimbursement_snapshot']);
            $journal->lines()->create(['account_id' => $payable->id, 'line_description' => 'Additional reimbursement payable', 'debit' => $reimbursement->amount, 'credit' => 0, 'line_order' => 1]);
            $journal->lines()->create(['account_id' => $bank->gl_account_id, 'line_description' => 'Additional reimbursement payment', 'debit' => 0, 'credit' => $reimbursement->amount, 'line_order' => 2]);
            $payment = Payment::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'payment_number' => 'CARPAY-'.now()->format('YmdHis').'-'.random_int(100,999), 'expense_request_id' => $expenseRequest->id, 'bank_account_id' => $bank->id, 'payment_date' => $data['payment_date'], 'amount' => $reimbursement->amount, 'reference' => $data['reference'] ?? null, 'status' => 'paid', 'journal_id' => $journal->id, 'created_by' => request()->user()->id]);
            BankTransaction::create(['fiscal_year_id' => $expenseRequest->fiscal_year_id, 'bank_account_id' => $bank->id, 'project_id' => $expenseRequest->project_id, 'payment_id' => $payment->id, 'journal_id' => $journal->id, 'transaction_date' => $data['payment_date'], 'reference' => $payment->payment_number, 'description' => 'Additional reimbursement '.$expenseRequest->request_number, 'debit' => 0, 'credit' => $reimbursement->amount, 'status' => 'matched', 'created_by' => request()->user()->id]);
            $reimbursement->update(['status' => 'paid', 'payment_id' => $payment->id, 'journal_id' => $journal->id, 'paid_at' => now(), 'updated_by' => request()->user()->id]);
            $expenseRequest->update(['settlement_state' => 'settled', 'settlement_status' => 'settled']);
        });
        return response()->json(['success' => true, 'message' => 'Additional reimbursement paid successfully.', 'data' => $this->format($expenseRequest->fresh($this->with))], Response::HTTP_CREATED);
    }

    private function validatePayload(Request $request): array
    {
        return $request->validate([
            'request_number' => ['nullable', 'string', 'max:40', 'unique:expense_requests,request_number'],
            'external_request_id' => ['nullable', 'string', 'max:80', 'unique:expense_requests,external_request_id'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'requester_id' => ['nullable', 'integer', 'exists:users,id'],
            'donor_id' => ['nullable', 'integer', 'exists:donors,id'],
            'second_donor_id' => ['nullable', 'integer', 'exists:donors,id', 'different:donor_id'],
            'grant_agreement_id' => ['nullable', 'integer', 'exists:grant_agreements,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'second_program_id' => ['nullable', 'integer', 'exists:programs,id', 'different:program_id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'funding_source_id' => ['nullable', 'integer', 'exists:funding_sources,id'],
            'document_type_id' => ['nullable', 'integer', 'exists:document_types,id'],
            'tax_id' => ['nullable', 'integer', 'exists:taxes,id'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['string', 'max:255'],
            'expense_type' => ['required', 'in:reimbursement,supplier_payment,loan,cash_advance,settlement_advance,cash_received,cash_disbursement'],
            'payment_type' => ['nullable', 'in:Transfer,Petty Cash,transfer,petty_cash'],
            'funding_mode' => ['nullable', 'in:solo,joint'],
            'request_date' => ['required', 'date'],
            'settlement_due_date' => ['nullable', 'date', 'after_or_equal:request_date'],
            'activity_start_date' => ['nullable', 'date'],
            'activity_end_date' => ['nullable', 'date', 'after_or_equal:activity_start_date'],
            'parent_expense_request_id' => ['nullable', 'integer', 'exists:expense_requests,id'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            'description' => ['required', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'funding_allocations' => ['nullable', 'array'],
            'funding_allocations.*.donor_id' => ['nullable', 'integer', 'exists:donors,id'],
            'funding_allocations.*.program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'funding_allocations.*.budget_line_id' => ['nullable', 'integer', 'exists:budget_lines,id'],
            'funding_allocations.*.amount' => ['required_with:funding_allocations', 'numeric', 'min:0.01'],
            'lines.*.expense_category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'lines.*.budget_line_id' => ['nullable', 'integer', 'exists:budget_lines,id'],
            'lines.*.gl_account_id' => ['nullable', 'integer', 'exists:chart_of_accounts,id'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.unit' => ['nullable', 'string', 'max:40'],
            'lines.*.frequency' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0'],
            'category_mismatch_reason' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function applyFinanceRules(array &$payload): void
    {
        $payload['payment_type'] = strtolower((string) ($payload['payment_type'] ?? 'transfer')) === 'petty_cash'
            ? 'Petty Cash'
            : 'Transfer';
        $payload['currency_code'] = strtoupper($payload['currency_code'] ?? 'IDR');
        // The requester cannot submit a manual FX rate in Step 2.
        $payload['exchange_rate'] = 1;

        $total = collect($payload['lines'])->sum(fn (array $line) => (float) ($line['amount'] ?? 0));
        if ($payload['payment_type'] === 'Petty Cash' && $total > 500000) {
            throw ValidationException::withMessages(['payment_type' => 'Petty Cash is limited to Rp 500,000 per transaction.']);
        }

        if ($payload['expense_type'] === 'cash_advance') {
            if (empty($payload['activity_start_date']) || empty($payload['activity_end_date'])) {
                throw ValidationException::withMessages(['activity_start_date' => 'Activity start and end dates are required for Cash Advance.']);
            }
            $payload['settlement_due_date'] = $this->addWorkingDays($payload['activity_end_date'], 14);
        }
        if ($payload['expense_type'] === 'settlement_advance') {
            if (empty($payload['parent_expense_request_id']) || ! ExpenseRequest::withoutGlobalScope('fiscal_year_context')->whereKey($payload['parent_expense_request_id'])->where('expense_type', 'cash_advance')->exists()) {
                throw ValidationException::withMessages(['parent_expense_request_id' => 'Settlement Advance must reference an existing Cash Advance.']);
            }
        }

        $mismatch = false;
        $inferredFiscalYearId = null;
        foreach ($payload['lines'] as $index => &$line) {
            if ($payload['expense_type'] === 'cash_advance') {
                foreach (['quantity', 'frequency', 'unit', 'unit_price'] as $field) {
                    if ($field === 'unit' ? blank($line[$field] ?? null) : ! isset($line[$field]) || (float) $line[$field] <= 0) {
                        throw ValidationException::withMessages(["lines.{$index}.{$field}" => "Cash Advance manual lines require {$field}."]);
                    }
                }
            }
            if (isset($line['quantity'], $line['frequency'], $line['unit_price']) && $line['quantity'] !== null && $line['frequency'] !== null && $line['unit_price'] !== null) {
                $line['amount'] = round((float) $line['quantity'] * (float) $line['frequency'] * (float) $line['unit_price'], 2);
            }
            $amount = (float) ($line['amount'] ?? 0);
            if ($amount <= 0) throw ValidationException::withMessages(["lines.{$index}.amount" => 'Expense line amount must be greater than zero.']);
            if (! empty($line['budget_line_id'])) {
                $budget = BudgetLine::withoutGlobalScope('fiscal_year_context')
                    ->with([
                        'glAccount' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                        'grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select('id', 'donor_id'),
                    ])
                    ->findOrFail($line['budget_line_id']);
                if (! $inferredFiscalYearId && $budget->fiscal_year_id) {
                    $inferredFiscalYearId = (int) $budget->fiscal_year_id;
                }
                if (! $budget->glAccount || strtolower((string) $budget->glAccount->account_type) !== 'expense' || $budget->glAccount->is_header) {
                    throw ValidationException::withMessages(["lines.{$index}.budget_line_id" => 'Budget Line must be linked to an active expense CoA.']);
                }
                if (($payload['project_id'] ?? null) && $budget->project_id && (int) $budget->project_id !== (int) $payload['project_id']) {
                    throw ValidationException::withMessages(["lines.{$index}.budget_line_id" => 'Budget Line must belong to the selected Project.']);
                }
                if (($payload['grant_agreement_id'] ?? null) && $budget->grant_agreement_id && (int) $budget->grant_agreement_id !== (int) $payload['grant_agreement_id']) {
                    throw ValidationException::withMessages(["lines.{$index}.budget_line_id" => 'Budget Line must belong to the selected Grant.']);
                }
                if (($payload['donor_id'] ?? null) && $budget->grantAgreement?->donor_id && (int) $budget->grantAgreement->donor_id !== (int) $payload['donor_id']) {
                    throw ValidationException::withMessages(["lines.{$index}.budget_line_id" => 'Budget Line donor does not match the selected Donor.']);
                }
                if (! empty($line['expense_category_id'])) {
                    $category = ExpenseCategory::find($line['expense_category_id']);
                    if ($category?->cost_type && $budget->cost_type && strcasecmp($category->cost_type, $budget->cost_type) !== 0) $mismatch = true;
                }
            }
        }
        unset($line);
        $allocations = $payload['funding_allocations'] ?? [];
        if (($payload['funding_mode'] ?? 'solo') === 'joint') {
            if (count($allocations) < 2) {
                throw ValidationException::withMessages(['funding_allocations' => 'Co-Funding requires at least two funding allocations.']);
            }
            $allocationTotal = 0.0;
            foreach ($allocations as $index => $allocation) {
                if (empty($allocation['donor_id']) && empty($allocation['program_id'])) {
                    throw ValidationException::withMessages(["funding_allocations.{$index}" => 'Each allocation must have a donor or program.']);
                }
                if (empty($allocation['budget_line_id'])) {
                    throw ValidationException::withMessages(["funding_allocations.{$index}.budget_line_id" => 'Each allocation must have a Budget Line.']);
                }
                $allocationTotal += (float) ($allocation['amount'] ?? 0);
            }
            if (abs($allocationTotal - $total) > 0.01) {
                throw ValidationException::withMessages(['funding_allocations' => 'The funding allocation total must equal the expense Amount.']);
            }
        }
        if ($mismatch && empty($payload['category_mismatch_reason'])) {
            throw ValidationException::withMessages(['category_mismatch_reason' => 'Explain why the expense category does not match the Budget Line cost type.']);
        }
        if (empty($payload['fiscal_year_id'])) {
            $resolvedFiscalYearId = $inferredFiscalYearId;
            if (! $resolvedFiscalYearId && ! empty($payload['request_date'])) {
                $resolvedFiscalYearId = FiscalYear::query()
                    ->where('year', \Illuminate\Support\Carbon::parse($payload['request_date'])->year)
                    ->value('id');
            }
            if ($resolvedFiscalYearId) {
                $payload['fiscal_year_id'] = (int) $resolvedFiscalYearId;
            }
        }
        $payload['category_mismatch_flag'] = $mismatch;
    }

    private function addWorkingDays(string $date, int $days): string
    {
        $cursor = \Illuminate\Support\Carbon::parse($date);
        $holidays = HolidayCalendar::query()->where('is_active', true)->whereBetween('date', [$cursor->copy()->addDay(), $cursor->copy()->addDays($days * 3 + 14)])->pluck('date')->map(fn ($value) => \Illuminate\Support\Carbon::parse($value)->toDateString())->all();
        $holidaySet = array_flip($holidays);
        while ($days > 0) {
            $cursor->addDay();
            if ($cursor->isWeekend() || isset($holidaySet[$cursor->toDateString()])) continue;
            $days--;
        }
        return $cursor->toDateString();
    }

    private function assignCdvNumber(ExpenseRequest $expense, $verifiedAt): string
    {
        $grantCode = strtoupper((string) ($expense->grantAgreement?->grant_no ?? $expense->grantAgreement?->agreement_number ?? 'GEN'));
        $grantCode = preg_replace('/[^A-Z0-9]+/', '-', $grantCode) ?: 'GEN';
        $year = $verifiedAt->format('Y');
        $month = $verifiedAt->format('m');
        $prefix = "CDV-{$grantCode}-{$year}-{$month}-";
        $last = ExpenseRequest::withoutGlobalScope('fiscal_year_context')->withTrashed()->where(function ($query) use ($prefix) {
            $query->where('cdv_number', 'like', $prefix.'%')->orWhere('voucher_number', 'like', $prefix.'%');
        })->lockForUpdate()->get(['cdv_number', 'voucher_number'])->flatMap(fn ($row) => [$row->cdv_number, $row->voucher_number])->filter()->map(fn ($value) => (int) substr((string) $value, -3))->max() ?? 0;
        $number = $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
        $expense->update(['cdv_number' => $number, 'voucher_number' => $number]);
        return $number;
    }

    private function staffAdvanceAccount(): ?ChartOfAccount
    {
        return ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('is_header', false)->where('account_type', 'asset')->where(function ($query) {
            $query->where('name', 'like', '%employee%advance%')
                ->orWhere('name', 'like', '%staff%receivable%')
                ->orWhere('name', 'like', '%piutang%staff%');
        })->first();
    }

    private function loanReceivableAccount(): ?ChartOfAccount
    {
        return ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('is_header', false)->where('account_type', 'asset')->where(function ($query) {
            $query->where('name', 'like', '%employee%loan%receivable%')
                ->orWhere('name', 'like', '%loan%receivable%')
                ->orWhere('name', 'like', '%piutang%pinjaman%');
        })->first() ?: $this->staffAdvanceAccount();
    }

    private function canAccessAll(Request $request): bool
    {
        return (bool) $request->user()?->hasAnyPermission([
            'expense.approve',
            'expense.post',
            'expense.pay',
        ]);
    }

    private function authorizeScope(Request $request, ExpenseRequest $expenseRequest): void
    {
        if (! $this->canAccessAll($request) && (int) $expenseRequest->requester_id !== (int) $request->user()->id) {
            abort(Response::HTTP_FORBIDDEN, 'You cannot access another user\'s expense request.');
        }
    }

    private function ensureReceiptIfRequired(ExpenseRequest $expenseRequest, SystemPolicyService $policies): void
    {
        $attachments = collect((array) $expenseRequest->attachments)->map(function ($attachment) {
            if (is_array($attachment)) return strtolower((string) ($attachment['name'] ?? $attachment['path'] ?? ''));
            return strtolower((string) $attachment);
        })->filter()->values();
        if ($attachments->isEmpty()) {
            throw ValidationException::withMessages([
                'attachments' => 'At least one supporting document is required before submission.',
            ]);
        }

        $has = static fn (array $terms) => $attachments->contains(fn ($name) => collect($terms)->contains(fn ($term) => str_contains($name, $term)));
        // Requests created before Document Type was introduced only carried
        // expense_type. Keep those records compatible while enforcing the
        // stricter per-document checklist for new typed requests.
        $required = match ($expenseRequest->expense_type) {
            'reimbursement' => $expenseRequest->document_type_id
                ? [
                    'receipt' => $has(['receipt', 'nota', 'kwitansi', 'proof']),
                    'tor_invitation' => $has(['tor', 'terms', 'invitation', 'undangan']),
                ]
                : ['receipt' => $has(['receipt', 'nota', 'kwitansi', 'proof'])],
            'supplier_payment' => [
                'invoice' => $has(['invoice', 'faktur', 'bill', 'tagihan']),
                'tor_sow' => $has(['tor', 'sow', 'terms', 'scope']),
            ],
            'loan' => ['loan_or_supporting_document' => $attachments->isNotEmpty()],
            'cash_advance' => ['activity_plan' => $has(['activity', 'plan', 'tor', 'terms', 'proposal'])],
            'cash_received' => ['receipt_or_proof' => $attachments->isNotEmpty()],
            'cash_disbursement' => ['disbursement_supporting_document' => $attachments->isNotEmpty()],
            'settlement_advance' => [
                'settlement_evidence' => $has(['settlement', 'actual', 'realization', 'realisasi', 'receipt', 'nota', 'kwitansi']),
            ],
            default => [],
        };
        $missing = array_keys(array_filter($required, static fn ($present) => ! $present));
        if ($missing) {
            throw ValidationException::withMessages([
                'attachments' => 'Required supporting documents are missing: '.implode(', ', str_replace('_', ' ', $missing)).'.',
            ]);
        }
        // A cash advance is submitted before the spend occurs. Its activity
        // plan is the required pre-disbursement evidence; receipts belong to
        // the later settlement report.
        if (! in_array($expenseRequest->expense_type, ['cash_advance', 'cash_received', 'cash_disbursement'], true)
            && $policies->requiresExpenseReceipt()
            && ! $has(['receipt', 'nota', 'kwitansi', 'invoice', 'faktur', 'proof'])) {
            throw ValidationException::withMessages(['attachments' => 'A receipt or invoice is required before submission.']);
        }
    }

    private function transition(ExpenseRequest $expenseRequest, string $from, string $to, array $extra, string $message): JsonResponse
    {
        if ($expenseRequest->status !== $from) {
            throw ValidationException::withMessages(['status' => "Expense must be {$from} for this action."]);
        }

        $expenseRequest->update(['status' => $to, ...$extra]);
        $labels = ['submitted' => 'submitted', 'approved' => 'approved', 'posted' => 'posted', 'rejected' => 'rejected'];
        $label = $labels[$to] ?? $to;
        Notification::create(['user_id' => null, 'title' => 'Expense status changed', 'message' => "{$expenseRequest->request_number} was {$label}.", 'type' => 'info', 'action_url' => '/expenses-approvals/expenses']);

        return response()->json(['success' => true, 'message' => $message, 'data' => $this->format($expenseRequest->fresh($this->with))]);
    }

    private function nextDocumentNumber(array $payload): string
    {
        $year = ! empty($payload['request_date'])
            ? \Carbon\CarbonImmutable::parse($payload['request_date'])->year
            : now()->year;
        $numberPrefix = "REQ-{$year}-";
        $lastSequence = ExpenseRequest::withoutGlobalScope('fiscal_year_context')
            ->withTrashed()
            ->where('request_number', 'like', $numberPrefix.'%')
            ->lockForUpdate()
            ->pluck('request_number')
            ->map(fn ($number) => (int) preg_replace('/^'.preg_quote($numberPrefix, '/').'/', '', (string) $number))
            ->max() ?: 0;

        return $numberPrefix.str_pad((string) ($lastSequence + 1), 6, '0', STR_PAD_LEFT);
    }

    private function format(ExpenseRequest $expense): array
    {
        $expense->loadMissing($this->with);
        $project = $expense->project;
        if (! $project && $expense->relationLoaded('fundings')) {
            $project = $expense->fundings
                ->map(fn ($funding) => $funding->budgetLine?->project)
                ->filter()
                ->first();
        }
        if (! $project && $expense->relationLoaded('lines')) {
            $project = $expense->lines
                ->map(fn ($line) => $line->budgetLine?->project)
                ->filter()
                ->first();
        }
        if (! $project) {
            $project = $expense->parentExpenseRequest?->project;
        }
        $approvalHistory = ApprovalWorkflowRun::query()
            ->with(['actions.actionBy.employee', 'actions.approvalMatrix.role'])
            ->where(['module' => 'expense', 'approvable_type' => ExpenseRequest::class, 'approvable_id' => $expense->id])
            ->first()?->actions
            ->filter(fn ($action) => $action->status === 'approved')
            ->map(fn ($action) => [
                'stage' => ((int) $action->level === 1 && $action->approvalMatrix?->project_id)
                    ? 'Budget Holder'
                    : ($action->approvalMatrix?->approver_title ?: ($action->approvalMatrix?->role?->name ?: 'Approval Level '.$action->level)),
                'approver_name' => $action->actionBy?->name ?: $action->actionBy?->employee?->name,
                'approver_position' => $action->actionBy?->employee?->position_name ?: $action->approvalMatrix?->approver_title,
                'signature_url' => $action->actionBy?->employee?->signature_path ? url($action->actionBy->employee->signature_path) : null,
                'approved_at' => $action->action_at ? \Illuminate\Support\Carbon::parse($action->action_at)->toISOString() : null,
                'status' => $action->status,
            ])->values()->all() ?? [];
        if ($expense->verifiedBy && $expense->verified_at) {
            $approvalHistory[] = [
                'stage' => 'Finance Verification',
                'approver_name' => $expense->verifiedBy->name ?: $expense->verifiedBy->employee?->name,
                'approver_position' => $expense->verifiedBy->employee?->position_name ?: $expense->verifiedBy->employee?->position ?: 'Finance',
                'signature_url' => $expense->verifiedBy->employee?->signature_path ? url($expense->verifiedBy->employee->signature_path) : null,
                'approved_at' => $expense->verified_at ? \Illuminate\Support\Carbon::parse($expense->verified_at)->toISOString() : null,
                'status' => 'verified',
            ];
        }
        // The legacy approved_by column represents the budget-holder approval,
        // while Finance Verification is represented by verified_by. Keep the
        // PDF/API roles separate so a budget-holder signature is never shown
        // as Finance Approval.
        $budgetApproval = collect($approvalHistory)->first(function (array $entry) {
            return ($entry['status'] ?? null) === 'approved'
                && ! str_contains(strtolower((string) ($entry['stage'] ?? '')), 'finance');
        });
        $financeApproval = collect($approvalHistory)->first(fn (array $entry) => ($entry['status'] ?? null) === 'verified');
        $financeApproval ??= $expense->verifiedBy && $expense->verified_at ? [
            'approver_name' => $expense->verifiedBy->name ?: $expense->verifiedBy->employee?->name,
            'approver_position' => $expense->verifiedBy->employee?->position_name ?: $expense->verifiedBy->employee?->position ?: 'Finance Manager',
            'signature_url' => $expense->verifiedBy->employee?->signature_path ? url($expense->verifiedBy->employee->signature_path) : null,
            'approved_at' => \Illuminate\Support\Carbon::parse($expense->verified_at)->toISOString(),
            'status' => 'verified',
        ] : null;
        $returnedAmount = $expense->relationLoaded('cashAdvanceReturns')
            ? (float) $expense->cashAdvanceReturns->where('status', 'received')->sum('return_amount')
            : (float) $expense->cashAdvanceReturns()->where('status', 'received')->sum('return_amount');
        $approvalProgress = app(ApprovalWorkflowService::class)->progressFor(
            'expense',
            $expense,
            request()->user(),
            request()->boolean('include_all_configured_steps'),
        );
        $submittedAt = $expense->submitted_at ?: $expense->request_date ?: $expense->created_at;
        $completedAt = $expense->paid_at ?: $expense->approved_at ?: $expense->verified_at;
        $processingDays = $submittedAt ? (int) max(0, \Illuminate\Support\Carbon::parse($submittedAt)->diffInDays($completedAt ? \Illuminate\Support\Carbon::parse($completedAt) : now())) : 0;
        $isOpenAdvance = $expense->expense_type === 'cash_advance' && ! in_array(strtolower((string) ($expense->settlement_status ?: $expense->settlement_state)), ['settled', 'closed'], true);
        $isOverdueAdvance = $isOpenAdvance && $expense->settlement_due_date && \Illuminate\Support\Carbon::parse($expense->settlement_due_date)->isPast();
        $monitoringFlags = [];
        if ($expense->category_mismatch_flag) $monitoringFlags[] = ['code' => 'category_mismatch', 'label' => 'Cost category mismatch', 'reason' => $expense->category_mismatch_reason];
        if ($isOverdueAdvance) $monitoringFlags[] = ['code' => 'overdue_advance', 'label' => 'Overdue advance', 'reason' => 'Settlement due date has passed.'];
        if (in_array($expense->status, ['returned', 'returned_for_revision', 'rejected'], true)) $monitoringFlags[] = ['code' => 'workflow_attention', 'label' => 'Workflow attention', 'reason' => $expense->decision_notes];
        return [
            'id' => $expense->id,
            'fiscal_year_id' => $expense->fiscal_year_id,
            'fiscal_year' => $expense->fiscalYear ? ['id' => $expense->fiscalYear->id, 'year' => $expense->fiscalYear->year, 'name' => $expense->fiscalYear->name] : null,
            'request_number' => $expense->request_number,
            'document_no' => $expense->request_number,
            'external_request_id' => $expense->external_request_id,
            'requester_name' => $expense->requester?->name,
            'requester_position' => $expense->requester?->employee?->position_name ?: $expense->requester?->employee?->position,
            'requester_signature_url' => $expense->requester?->employee?->signature_path ? url($expense->requester->employee->signature_path) : null,
            'approver_name' => $financeApproval['approver_name'] ?? null,
            'approver_position' => $financeApproval['approver_position'] ?? null,
            'approver_signature_url' => $financeApproval['signature_url'] ?? null,
            'approver_approved_at' => $financeApproval['approved_at'] ?? null,
            'budget_holder_name' => $budgetApproval['approver_name'] ?? ($expense->approvedBy?->name ?: $expense->approvedBy?->employee?->name),
            'budget_holder_position' => $budgetApproval['approver_position'] ?? ($expense->approvedBy?->employee?->position_name ?: $expense->approvedBy?->employee?->position ?: 'Budget Holder'),
            'budget_holder_signature_url' => $budgetApproval['signature_url'] ?? ($expense->approvedBy?->employee?->signature_path ? url($expense->approvedBy->employee->signature_path) : null),
            'budget_holder_approved_at' => $budgetApproval['approved_at'] ?? ($expense->approved_at ? \Illuminate\Support\Carbon::parse($expense->approved_at)->toISOString() : null),
            'finance_approval_name' => $financeApproval['approver_name'] ?? null,
            'finance_approval_position' => $financeApproval['approver_position'] ?? null,
            'finance_approval_signature_url' => $financeApproval['signature_url'] ?? null,
            'finance_approval_at' => $financeApproval['approved_at'] ?? null,
            'approval_history' => $approvalHistory,
            'approval_progress' => $approvalProgress,
            'donor' => $expense->donor ? ['id' => $expense->donor->id, 'code' => $expense->donor->code, 'name' => $expense->donor->name] : null,
            'second_donor' => $expense->secondDonor ? ['id' => $expense->secondDonor->id, 'code' => $expense->secondDonor->code, 'name' => $expense->secondDonor->name] : null,
            'grant' => $expense->grantAgreement ? ['id' => $expense->grantAgreement->id, 'code' => $expense->grantAgreement->grant_no ?? $expense->grantAgreement->agreement_no ?? null, 'number' => $expense->grantAgreement->grant_no ?? $expense->grantAgreement->agreement_no ?? null, 'title' => $expense->grantAgreement->agreement_name ?? $expense->grantAgreement->title ?? null] : null,
            'grant_code' => $expense->grantAgreement?->grant_no ?? $expense->grantAgreement?->agreement_no,
            'program' => $expense->program ? ['id' => $expense->program->id, 'code' => $expense->program->code, 'name' => $expense->program->name] : null,
            'second_program' => $expense->secondProgram ? ['id' => $expense->secondProgram->id, 'code' => $expense->secondProgram->code, 'name' => $expense->secondProgram->name] : null,
            'funding_source' => $expense->fundingSource ? ['id' => $expense->fundingSource->id, 'code' => $expense->fundingSource->code, 'name' => $expense->fundingSource->name] : null,
            'document_type' => $expense->documentType ? ['id' => $expense->documentType->id, 'code' => $expense->documentType->code, 'name' => $expense->documentType->name] : null,
            'tax' => $expense->tax ? ['id' => $expense->tax->id, 'code' => $expense->tax->code, 'name' => $expense->tax->name] : null,
            'attachments' => collect((array) ($expense->attachments ?? []))
                ->filter(function ($item) use ($expense) {
                    $path = is_array($item) ? ($item['path'] ?? null) : $item;
                    $prefix = "expense-attachments/{$expense->id}/";
                    return is_string($path)
                        && str_starts_with($path, $prefix)
                        && Storage::disk('local')->exists($path);
                })->values()->map(function ($item, $index) use ($expense) {
                if (is_array($item)) {
                    return $item;
                }
                $filename = basename((string) $item);
                $cleanName = str_contains($filename, '_') ? \Illuminate\Support\Str::after($filename, '_') : $filename;
                $isImage = in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif']);
                $url = url("/api/v1/expenses/requests/{$expense->id}/attachments/{$index}");

                return [
                    'index' => $index,
                    'name' => $cleanName,
                    'path' => (string) $item,
                    'url' => $url,
                    'download_url' => $url,
                    'is_image' => $isImage,
                ];
            })->values()->all(),
            'project' => $project ? ['id' => $project->id, 'code' => $project->code, 'name' => $project->name] : null,
            'project_id' => $project?->id ?: $expense->project_id,
            'project_name' => $project?->name ?: $project?->code,
            'project_code' => $project?->code,
            'department_name' => $expense->department?->name,
            'expense_type' => $expense->expense_type,
            'payment_type' => $expense->payment_type ?? 'Transfer',
            'voucher_number' => $expense->voucher_number,
            'cdv_number' => $expense->cdv_number,
            'verification_checklist' => is_array($expense->verification_checklist) ? $expense->verification_checklist : (json_decode((string) $expense->verification_checklist, true) ?: []),
            'payment_history' => $expense->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'payment_date' => $payment->payment_date?->toDateString(),
                'amount' => (float) $payment->amount,
                'reference' => $payment->reference,
                'proof' => collect((array) $payment->attachments)->map(fn ($file) => [
                    'name' => $file['name'] ?? basename((string) ($file['path'] ?? 'Payment Proof')),
                    'url' => ! empty($file['path']) ? url('/storage/' . ltrim($file['path'], '/')) : null,
                ])->values()->all(),
            ])->values()->all(),
            'activity_start_date' => $expense->activity_start_date?->toDateString(),
            'activity_end_date' => $expense->activity_end_date?->toDateString(),
            'category_mismatch_flag' => (bool) $expense->category_mismatch_flag,
            'category_mismatch_reason' => $expense->category_mismatch_reason,
            'funding_mode' => $expense->funding_mode ?? 'solo',
            'funding_mode_label' => in_array(strtolower((string) ($expense->funding_mode ?? 'solo')), ['joint', 'co-funding', 'co_funding'], true) ? 'Co-Funding' : 'Solo Funding',
            'donor_id' => $expense->donor_id,
            'second_donor_id' => $expense->second_donor_id,
            'program_id' => $expense->program_id,
            'second_program_id' => $expense->second_program_id,
            'funding_allocations' => $expense->fundings->map(fn ($funding) => [
                'id' => $funding->id,
                'donor_id' => $funding->donor_id,
                'donor' => $funding->donor ? ['id' => $funding->donor->id, 'code' => $funding->donor->code, 'name' => $funding->donor->name] : null,
                'program_id' => $funding->program_id,
                'program' => $funding->program ? ['id' => $funding->program->id, 'code' => $funding->program->code, 'name' => $funding->program->name] : null,
                'budget_line_id' => $funding->budget_line_id,
                'budget_line' => $funding->budgetLine ? ['id' => $funding->budgetLine->id, 'code' => $funding->budgetLine->line_code, 'description' => $funding->budgetLine->description, 'coa_code' => $funding->budgetLine->glAccount?->code, 'coa_name' => $funding->budgetLine->glAccount?->name, 'activity' => $funding->budgetLine->activity?->name ?: $funding->budgetLine->activity?->code, 'sub_output_code' => $funding->budgetLine->sub_output_code, 'cost_category' => $funding->budgetLine->budgetCategory?->name] : null,
                'coa_code' => $funding->budgetLine?->glAccount?->code,
                'coa_name' => $funding->budgetLine?->glAccount?->name,
                'amount' => $funding->amount,
                'currency_code' => $funding->currency_code,
                'exchange_rate' => $funding->exchange_rate,
            ])->values()->all(),
            'request_date' => $expense->request_date?->toDateString(),
            'currency_code' => $expense->currency_code,
            'exchange_rate' => $expense->exchange_rate,
            'description' => $expense->description,
            'status' => $expense->status,
            'approval_stage' => $approvalProgress['current_stage'] ?? null,
            'approval_level' => $approvalProgress['current_level'] ?? null,
            'processing_days' => $processingDays,
            'aging_stage' => $expense->status === 'paid' ? 'Paid' : ($expense->status === 'approved' ? 'Approved' : ($expense->status === 'verified' ? 'Finance Verification' : 'Pending')),
            'is_overdue_advance' => $isOverdueAdvance,
            'monitoring_flags' => $monitoringFlags,
            'total_amount' => $expense->total_amount,
            'paid_amount' => $expense->paid_amount,
            'outstanding_amount' => max(0, round((float) $expense->total_amount - (float) $expense->paid_amount, 2)),
            'settled_amount' => $expense->settled_amount,
            'staff_advance_outstanding' => max(0, round((float) $expense->paid_amount - (float) $expense->settled_amount - $returnedAmount, 2)),
            'actual_expense_amount' => $expense->actual_expense_amount ?? 0,
            'return_amount' => $expense->return_amount ?? 0,
            'additional_reimbursement_amount' => $expense->additional_reimbursement_amount ?? 0,
            'settlement_state' => $expense->settlement_state ?? $expense->settlement_status,
            'settlement_status' => $expense->settlement_status,
            'settlement_journal_id' => $expense->settlement_journal_id,
            'parent_expense_request_id' => $expense->parent_expense_request_id,
            'parent_expense_request' => $expense->parentExpenseRequest ? [
                'id' => $expense->parentExpenseRequest->id,
                'request_number' => $expense->parentExpenseRequest->request_number,
                'total_amount' => $expense->parentExpenseRequest->total_amount,
                'paid_amount' => $expense->parentExpenseRequest->paid_amount,
                'settlement_due_date' => $expense->parentExpenseRequest->settlement_due_date?->toDateString(),
            ] : null,
            'cash_advance_requested_amount' => $expense->parentExpenseRequest ? (float) ($expense->parentExpenseRequest->paid_amount ?: $expense->parentExpenseRequest->total_amount) : null,
            'settlement_difference' => $expense->parentExpenseRequest ? round((float) ($expense->actual_expense_amount ?? $expense->total_amount ?? 0) - (float) ($expense->parentExpenseRequest->paid_amount ?: $expense->parentExpenseRequest->total_amount), 2) : null,
            'settlement_due_date' => $expense->settlement_due_date?->toDateString(),
            'settlement_due_override_reason' => $expense->settlement_due_override_reason,
            'settlement_due_overridden_by' => $expense->settlement_due_overridden_by,
            'settlement_due_overridden_at' => $expense->settlement_due_overridden_at?->toISOString(),
            'decision_notes' => $expense->decision_notes,
            'submitted_at' => $expense->submitted_at ? \Illuminate\Support\Carbon::parse($expense->submitted_at)->toISOString() : null,
            'rejected_at' => $expense->rejected_at ? \Illuminate\Support\Carbon::parse($expense->rejected_at)->toISOString() : null,
            'rejected_by' => $expense->rejected_by,
            'approved_at' => $expense->approved_at ? \Illuminate\Support\Carbon::parse($expense->approved_at)->toISOString() : null,
            'approved_by' => $expense->approved_by,
            'payment_status' => ((float) $expense->paid_amount >= (float) $expense->total_amount && (float) $expense->total_amount > 0) ? 'paid' : (((float) $expense->paid_amount > 0) ? 'partial' : 'unpaid'),
            'lines' => $expense->lines->map(fn ($line) => [
                'id' => $line->id,
                'expense_category_id' => $line->expense_category_id,
                'expense_category_name' => $line->expenseCategory?->name,
                'budget_line_id' => $line->budget_line_id,
                'budget_line_code' => $line->budgetLine?->line_code,
                'budget_line_name' => $line->budgetLine?->description,
                'budget_activity' => $line->budgetLine?->activity?->name ?: $line->budgetLine?->activity?->code,
                'budget_sub_output' => $line->budgetLine?->sub_output_code,
                'budget_cost_category' => $line->budgetLine?->budgetCategory?->name,
                'coa_code' => $line->budgetLine?->glAccount?->code,
                'coa_name' => $line->budgetLine?->glAccount?->name,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'frequency' => $line->frequency,
                'unit_price' => $line->unit_price,
                'amount' => $line->amount,
            ])->values(),
        ];
    }

    public function template(): \Symfony\Component\HttpFoundation\Response
    {
        $columns = [
            'request_number', 'expense_type', 'request_date', 'description',
            'project_id', 'department_id', 'donor_id', 'grant_agreement_id',
            'currency_code', 'exchange_rate',
            'expense_category_id', 'budget_line_id', 'line_description', 'amount'
        ];

        return response("\xEF\xBB\xBF".implode(',', $columns)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="expense-requests-template.csv"',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:10240']]);

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $headers = array_map(fn ($header) => ltrim(trim((string) $header), "\xEF\xBB\xBF"), fgetcsv($handle) ?: []);

        $created = 0;
        $skipped = 0;
        $errors = [];
        $currentExpense = null;

        while (($row = fgetcsv($handle)) !== false) {
            $data = [];
            foreach ($headers as $index => $header) {
                if ($header !== '') {
                    $val = $row[$index] ?? null;
                    $data[$header] = is_string($val) ? trim($val) : $val;
                }
            }

            if (empty(array_filter($data))) continue;

            try {
                $reqNum = !empty($data['request_number']) ? $data['request_number'] : null;
                $expenseType = $data['expense_type'] ?? 'reimbursement';
                $requestDate = !empty($data['request_date']) ? $data['request_date'] : now()->toDateString();
                $description = $data['description'] ?? 'Imported Expense';

                if (!$currentExpense || ($reqNum && $currentExpense->request_number !== $reqNum)) {
                    $generatedReqNum = $reqNum ?: $this->nextDocumentNumber([
                        'request_date' => $requestDate,
                    ]);
                    $currentExpense = ExpenseRequest::create([
                        'request_number' => $generatedReqNum,
                        'requester_id' => $request->user()->id,
                        'expense_type' => in_array($expenseType, ['reimbursement', 'cash_advance', 'supplier_payment', 'loan', 'settlement_advance', 'cash_received', 'cash_disbursement'], true) ? $expenseType : 'reimbursement',
                        'request_date' => $requestDate,
                        'description' => $description,
                        'project_id' => !empty($data['project_id']) ? (int) $data['project_id'] : null,
                        'department_id' => !empty($data['department_id']) ? (int) $data['department_id'] : null,
                        'donor_id' => !empty($data['donor_id']) ? (int) $data['donor_id'] : null,
                        'grant_agreement_id' => !empty($data['grant_agreement_id']) ? (int) $data['grant_agreement_id'] : null,
                        'currency_code' => $data['currency_code'] ?? 'IDR',
                        'exchange_rate' => !empty($data['exchange_rate']) ? (float) $data['exchange_rate'] : 1.0,
                        'status' => 'draft',
                        'created_by' => $request->user()->id,
                    ]);
                    $created++;
                }

                $amount = !empty($data['amount']) ? (float) $data['amount'] : 0.0;
                $lineDesc = $data['line_description'] ?? $description;
                $catId = !empty($data['expense_category_id']) ? (int) $data['expense_category_id'] : null;
                $bLineId = !empty($data['budget_line_id']) ? (int) $data['budget_line_id'] : null;

                $currentExpense->lines()->create([
                    'expense_category_id' => $catId,
                    'budget_line_id' => $bLineId,
                    'description' => $lineDesc,
                    'amount' => $amount,
                    'line_order' => $currentExpense->lines()->count() + 1,
                ]);
            } catch (\Throwable $e) {
                $skipped++;
                if (count($errors) < 5) {
                    $errors[] = $e->getMessage();
                }
            }
        }
        fclose($handle);

        return response()->json([
            'success' => true,
            'message' => "{$created} expense requests imported successfully; {$skipped} invalid rows were skipped.",
            'data' => [
                'created' => $created,
                'skipped' => $skipped,
                'errors' => $errors,
            ],
        ]);
    }
}
