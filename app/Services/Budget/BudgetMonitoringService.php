<?php

namespace App\Services\Budget;

use App\Models\Accounting\JournalLine;
use App\Models\Budget\BudgetCommitment;
use App\Models\Master\BudgetLine;
use App\Models\Master\GrantAgreement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BudgetMonitoringService
{
    public function summary(array $filters = []): Collection
    {
        $budgetLines = BudgetLine::withoutGlobalScope('fiscal_year_context')
            ->with([
                'grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                'grantAgreement.donor:id,code,name',
                'grantAgreement.fundingSource:id,code,name',
                'grantAgreement.currency:id,code,name',
                'grantAgreement.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'grantAgreement.bankAccount.glAccount:id,code,name',
                'grantAgreement.disbursementRequests' => fn ($q) => $q->whereNotNull('received_bank_account_id')->latest('received_date')->latest('id'),
                'grantAgreement.disbursementRequests.receivedBankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'grantAgreement.disbursementRequests.receivedBankAccount.glAccount:id,code,name',
                'grantAgreement.fiscalYear:id,year,name',
                'project' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                'project.program:id,code,name',
                'project.partners:id,code,name',
                'project.fundingSources:id,code,name',
                'project.budgetCurrency:id,code,name',
                'project.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'project.bankAccount.glAccount:id,code,name',
                'project.grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                'project.grantAgreement.donor:id,code,name',
                'project.grantAgreement.fundingSource:id,code,name',
                'project.grantAgreement.currency:id,code,name',
                'project.grantAgreement.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'project.grantAgreement.bankAccount.glAccount:id,code,name',
                'project.grantAgreement.disbursementRequests' => fn ($q) => $q->whereNotNull('received_bank_account_id')->latest('received_date')->latest('id'),
                'project.grantAgreement.disbursementRequests.receivedBankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'project.grantAgreement.disbursementRequests.receivedBankAccount.glAccount:id,code,name',
                'project.fiscalYears:id,year,name',
                'fiscalYear:id,year,name',
                'currency:id,code,name',
                'budgetCategory:id,code,name',
                'glAccount:id,code,name',
                'activity:id,project_id,code,name,target_output',
            ])
            ->when($filters['budget_line_id'] ?? null, fn (Builder $query, $budgetLineId) => $query->whereKey($budgetLineId))
            ->when($filters['project_id'] ?? null, fn (Builder $query, $projectId) => $query->where('project_id', $projectId))
            ->when($filters['fiscal_year_id'] ?? null, function (Builder $query, $id) {
                $query->where(function (Builder $sub) use ($id) {
                    $sub->where('fiscal_year_id', $id)
                        ->orWhere(function (Builder $q) use ($id) {
                            $q->whereNull('fiscal_year_id')
                                ->where(function (Builder $nested) use ($id) {
                                    $nested->whereHas('project.fiscalYears', fn (Builder $year) => $year->whereKey($id))
                                        ->orWhereHas('grantAgreement', fn (Builder $g) => $g->withoutGlobalScope('fiscal_year_context')->where('fiscal_year_id', $id));
                                });
                        });
                });
            })
            ->when($filters['grant_agreement_id'] ?? null, fn (Builder $query, $grantId) => $query->where('grant_agreement_id', $grantId))
            ->when($filters['bank_account_id'] ?? null, function (Builder $query, $bankAccountId) {
                $query->where(function (Builder $scope) use ($bankAccountId) {
                    $scope->whereHas('project', fn (Builder $project) => $project->withoutGlobalScope('fiscal_year_context')->where('bank_account_id', $bankAccountId))
                        ->orWhereHas('grantAgreement', fn (Builder $grant) => $grant->withoutGlobalScope('fiscal_year_context')->where('bank_account_id', $bankAccountId))
                        ->orWhereHas('grantAgreement.disbursementRequests', fn (Builder $dr) => $dr->where('received_bank_account_id', $bankAccountId));
                });
            })
            ->when($filters['relation_no'] ?? null, fn (Builder $query, $relationNo) => $query->whereRaw("COALESCE(NULLIF(budget_lines.relation_no, ''),
                (SELECT NULLIF(relation_no, '') FROM projects WHERE projects.id = budget_lines.project_id AND deleted_at IS NULL),
                (SELECT relation_no FROM grant_agreements WHERE grant_agreements.id = budget_lines.grant_agreement_id AND deleted_at IS NULL)) = ?", [$relationNo]))
            ->when($filters['budget_category_id'] ?? null, fn (Builder $query, $categoryId) => $query->where('budget_category_id', $categoryId))
            ->when(array_key_exists('budget_line_ids', $filters), fn (Builder $query) => $query->whereIn('id', $filters['budget_line_ids']))
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->where(function (Builder $inner) use ($search) {
                    $inner->where('line_code', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->orderBy('line_code')
            ->get();

        $ids = $budgetLines->pluck('id');

        $actuals = JournalLine::query()
            ->selectRaw('budget_line_id, COALESCE(SUM(debit - credit), 0) as actual_amount')
            ->whereIn('budget_line_id', $ids)
            ->whereHas('account', fn (Builder $query) => $query->withoutGlobalScope('fiscal_year_context')->where('account_type', 'expense'))
            ->whereHas('journal', fn (Builder $query) => $query->withoutGlobalScope('fiscal_year_context')->where('status', 'posted')
                ->when($filters['fiscal_year_id'] ?? null, fn (Builder $q, $id) => $q->where('fiscal_year_id', $id)))
            ->when($filters['relation_no'] ?? null, fn (Builder $q, $value) => $q->whereRaw("COALESCE(NULLIF(journal_lines.relation_no, ''),
                (SELECT NULLIF(relation_no, '') FROM projects WHERE projects.id = journal_lines.project_id AND deleted_at IS NULL),
                (SELECT NULLIF(relation_no, '') FROM grant_agreements WHERE grant_agreements.id = journal_lines.grant_agreement_id AND deleted_at IS NULL),
                (SELECT COALESCE(NULLIF(bl.relation_no, ''), p.relation_no, g.relation_no) FROM budget_lines bl LEFT JOIN projects p ON p.id = bl.project_id AND p.deleted_at IS NULL LEFT JOIN grant_agreements g ON g.id = bl.grant_agreement_id AND g.deleted_at IS NULL WHERE bl.id = journal_lines.budget_line_id AND bl.deleted_at IS NULL)) = ?", [$value]))
            ->when($filters['project_id'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $scope) => $scope->where('project_id', $id)->orWhereNull('project_id')))
            ->when($filters['grant_agreement_id'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $scope) => $scope->where('grant_agreement_id', $id)->orWhereNull('grant_agreement_id')))
            ->groupBy('budget_line_id')
            ->pluck('actual_amount', 'budget_line_id');

        $commitments = BudgetCommitment::query()
            ->selectRaw('budget_line_id, COALESCE(SUM(amount), 0) as committed_amount')
            ->whereIn('budget_line_id', $ids)
            ->where('status', 'open')
            ->groupBy('budget_line_id')
            ->pluck('committed_amount', 'budget_line_id');

        return $budgetLines->map(function (BudgetLine $line) use ($actuals, $commitments) {
            $approved = round((float) ($line->base_amount ?? $line->total_amount), 2);
            $actual = round((float) ($actuals[$line->id] ?? 0), 2);
            $committed = round((float) ($commitments[$line->id] ?? 0), 2);
            $available = round($approved - $actual - $committed, 2);
            $utilization = $approved > 0 ? round((($actual + $committed) / $approved) * 100, 2) : 0;
            $totalSpent = round($actual + $committed, 2);
            $variance = round($approved - $actual, 2); // Budget vs Actual variance
            $carriedBalance = round($approved - $totalSpent, 2); // Sisa dana yang terbawa (carried forward)
            $available = $carriedBalance;
            $utilization = $approved > 0 ? round(($totalSpent / $approved) * 100, 2) : 0;
            $variancePercent = $approved > 0 ? round(($variance / $approved) * 100, 2) : 0;

            $effectiveGrant = $line->grantAgreement ?: $line->project?->grantAgreement;
            if (! $effectiveGrant) {
                $grantId = $line->grant_agreement_id ?: $line->project?->grant_agreement_id;
                $relationNo = $line->relation_no ?: $line->project?->relation_no;
                $effectiveGrant = GrantAgreement::withoutGlobalScope('fiscal_year_context')
                    ->when($grantId, fn ($query) => $query->whereKey($grantId))
                    ->when(! $grantId && $relationNo, fn ($query) => $query->where('relation_no', $relationNo))
                    ->first();
            }
            $effectiveCurrency = $line->currency ?: $effectiveGrant?->currency ?: $line->project?->budgetCurrency;
            $fiscalYearId = $line->fiscal_year_id ?: ($line->project?->fiscalYears?->first()?->id ?: $effectiveGrant?->fiscal_year_id);
            $fiscalYearYear = $line->fiscalYear?->year ?: ($line->project?->fiscalYears?->first()?->year ?: ($effectiveGrant?->fiscalYear?->year ?: null));
            if (! $fiscalYearYear && ! empty($filters['fiscal_year_id'])) {
                $fiscalYearYear = \App\Models\Master\FiscalYear::where('id', $filters['fiscal_year_id'])->value('year');
            }
            if (! $fiscalYearYear) {
                $fiscalYearYear = \App\Models\Master\FiscalYear::where('is_active', true)->value('year');
            }

            $bank = $line->project?->bankAccount
                ?: $line->grantAgreement?->bankAccount
                ?: $line->project?->grantAgreement?->bankAccount
                ?: $line->grantAgreement?->disbursementRequests?->first()?->receivedBankAccount
                ?: $line->project?->grantAgreement?->disbursementRequests?->first()?->receivedBankAccount;
            $bankSource = $line->project?->bankAccount ? 'project'
                : ($line->grantAgreement?->bankAccount ? 'grant_agreement'
                    : ($line->project?->grantAgreement?->bankAccount ? 'project_grant_agreement'
                        : ($line->grantAgreement?->disbursementRequests?->first()?->receivedBankAccount ? 'grant_receipt'
                            : ($line->project?->grantAgreement?->disbursementRequests?->first()?->receivedBankAccount ? 'project_grant_receipt' : null))));

            return [
                'budget_line_id' => $line->id,
                'fiscal_year_id' => $fiscalYearId ?: ($filters['fiscal_year_id'] ?? null),
                'fiscal_year_year' => $fiscalYearYear,
                'relation_no' => $line->relation_no ?: ($line->project?->relation_no ?: $effectiveGrant?->relation_no),
                'line_code' => $line->line_code,
                'description' => $line->description,
                'activity' => $line->activity ? ['id' => $line->activity->id, 'code' => $line->activity->code, 'name' => $line->activity->name, 'target_output' => $line->activity->target_output] : null,
                'activity_code' => $line->activity_code ?: ($line->activity->code ?? null),
                'activity_name' => $line->activity_name ?: ($line->activity->name ?? 'General Activity'),
                'sub_output_code' => $line->sub_output_code,
                'sub_output_name' => $line->sub_output_name ?: 'General Framework',
                'cost_category' => $line->glAccount ? "{$line->glAccount->code} - {$line->glAccount->name}" : ($line->budgetCategory?->name ?? 'General Category'),
                'variance' => round($variance, 2),
                'carried_balance' => round($carriedBalance, 2),
                'approved_budget' => $approved,
                'actual' => $actual,
                'committed' => $committed,
                'total_spent' => $totalSpent,
                'variance' => $variance,
                'variance_percent' => $variancePercent,
                'carried_balance' => $carriedBalance,
                'available' => $available,
                'utilization_percent' => $utilization,
                'status' => $available < 0 ? 'over_budget' : ($utilization >= 90 ? 'warning' : 'healthy'),
                'donor' => $effectiveGrant?->donor ? [
                    'id' => $effectiveGrant->donor->id,
                    'code' => $effectiveGrant->donor->code,
                    'name' => $effectiveGrant->donor->name,
                ] : null,
                'grant_agreement' => $effectiveGrant ? [
                    'id' => $effectiveGrant->id,
                    'code' => $effectiveGrant->grant_no,
                    'name' => $effectiveGrant->agreement_name,
                    'relation_no' => $effectiveGrant->relation_no,
                    'bank_account_id' => $effectiveGrant->bank_account_id,
                ] : null,
                'funding_source' => $effectiveGrant?->fundingSource ? [
                    'id' => $effectiveGrant->fundingSource->id,
                    'code' => $effectiveGrant->fundingSource->code,
                    'name' => $effectiveGrant->fundingSource->name,
                ] : null,
                'program' => $line->project?->program ? [
                    'id' => $line->project->program->id,
                    'code' => $line->project->program->code,
                    'name' => $line->project->program->name,
                ] : null,
                'project' => $line->project ? [
                    'id' => $line->project->id,
                    'code' => $line->project->code,
                    'name' => $line->project->name,
                    'relation_no' => $line->project->relation_no,
                    'budget_holder' => $line->project->manager_name,
                    'bank_account_id' => $line->project->bank_account_id,
                    'partners' => $line->project->partners->map(fn ($partner) => ['id' => $partner->id, 'code' => $partner->code, 'name' => $partner->name])->values()->all(),
                    'funding_sources' => $line->project->fundingSources->map(fn ($source) => ['id' => $source->id, 'code' => $source->code, 'name' => $source->name, 'amount' => $source->pivot?->amount])->values()->all(),
                ] : null,
                'budget_category' => $line->budgetCategory ? [
                    'id' => $line->budgetCategory->id,
                    'code' => $line->budgetCategory->code,
                    'name' => $line->budgetCategory->name,
                ] : null,
                'currency_id' => $effectiveCurrency?->id,
                'currency' => $effectiveCurrency ? [
                    'id' => $effectiveCurrency->id,
                    'code' => $effectiveCurrency->code,
                    'name' => $effectiveCurrency->name,
                ] : null,
                'gl_account' => $line->glAccount ? [
                    'id' => $line->glAccount->id,
                    'code' => $line->glAccount->code,
                    'name' => $line->glAccount->name,
                ] : null,
                'bank_account_id' => $bank?->id,
                'bank_link_source' => $bankSource,
                'bank_link_status' => $bank ? ($bank->resolveGlAccountId($line->project_id, null, $line->fiscal_year_id) ? 'connected' : 'missing_gl_account') : 'unlinked',
                'bank_account' => $bank ? [
                    'id' => $bank->id,
                    'bank_name' => $bank->bank_name,
                    'account_number' => $bank->account_number,
                    'account_name' => $bank->account_name,
                    'gl_account_id' => $bank->resolveGlAccountId($line->project_id, null, $line->fiscal_year_id),
                    'gl_account' => $bank->glAccount ? [
                        'id' => $bank->glAccount->id,
                        'code' => $bank->glAccount->code,
                        'name' => $bank->glAccount->name,
                    ] : null,
                ] : null,
            ];
        });
    }

    public function validate(int $budgetLineId, float $amount): array
    {
        $item = $this->summary(['budget_line_id' => $budgetLineId])
            ->firstWhere('budget_line_id', $budgetLineId);

        if (! $item) {
            $line = BudgetLine::withoutGlobalScope('fiscal_year_context')->findOrFail($budgetLineId);
            $item = $this->summary(['project_id' => $line->project_id])
                ->firstWhere('budget_line_id', $budgetLineId);
        }

        $requestedAmount = round($amount, 2);
        $availableBefore = round((float) ($item['available'] ?? 0), 2);
        $availableAfter = round($availableBefore - $requestedAmount, 2);
        $shortfall = max(0, round($requestedAmount - $availableBefore, 2));
        $currencyCode = $item['currency']['code'] ?? 'IDR';
        $lineLabel = trim(implode(' - ', array_filter([
            $item['line_code'] ?? null,
            $item['description'] ?? null,
        ])));
        $amountLabel = static fn (float $value): string => $currencyCode.' '.number_format($value, 0, ',', '.');

        if (($item['grant_agreement']['id'] ?? null)) {
            $grant = \App\Models\Master\GrantAgreement::query()->find($item['grant_agreement']['id']);
            if ($grant && in_array($grant->status, ['closed', 'suspended'], true)) {
                return [
                    ...$item,
                    'requested_amount' => $requestedAmount,
                    'available_before' => $availableBefore,
                    'available_after' => $availableAfter,
                    'shortfall' => $shortfall,
                    'allowed' => false,
                    'severity' => 'blocked',
                    'message' => sprintf(
                        'Grant sudah closed atau suspended; transaksi baru tidak diperbolehkan. Nilai transaksi: %s; budget tersedia: %s; kekurangan: %s.',
                        $amountLabel($requestedAmount),
                        $amountLabel($availableBefore),
                        $amountLabel($shortfall),
                    ),
                ];
            }
        }

        return [
            ...$item,
            'requested_amount' => $requestedAmount,
            'available_before' => $availableBefore,
            'available_after' => $availableAfter,
            'shortfall' => $shortfall,
            'allowed' => $availableAfter >= 0,
            'severity' => $availableAfter >= 0 ? 'ok' : 'blocked',
            'message' => $availableAfter >= 0
                ? 'Budget tersedia untuk transaksi ini.'
                : sprintf(
                    'Nilai transaksi %s melebihi budget tersedia %s%s. Kekurangan: %s; sisa setelah transaksi: %s.',
                    $amountLabel($requestedAmount),
                    $amountLabel($availableBefore),
                    $lineLabel !== '' ? ' pada '.$lineLabel : '',
                    $amountLabel($shortfall),
                    $amountLabel($availableAfter),
                ),
        ];
    }

    /**
     * Create an open budget commitment for a given source document.
     */
    public function commit(int $budgetLineId, string $sourceType, ?int $sourceId, float $amount, string $reference, int $userId): BudgetCommitment
    {
        return BudgetCommitment::query()->updateOrCreate(
            [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'budget_line_id' => $budgetLineId,
            ],
            [
                'reference' => $reference,
                'amount' => round($amount, 2),
                'status' => 'open',
                'created_by' => $userId,
            ],
        );
    }

    /**
     * Flag an existing open commitment as released so the committed amount
     * returns to the available budget.
     */
    public function release(BudgetCommitment $commitment, string $status = 'released', ?int $userId = null): BudgetCommitment
    {
        if ($commitment->status === 'open') {
            $commitment->update([
                'status' => $status,
                'released_by' => $userId,
                'released_at' => now(),
            ]);
        }

        return $commitment;
    }

    /**
     * Release all open commitments scoped to a source document.
     */
    public function releaseForSource(string $sourceType, int $sourceId, string $status = 'released', ?int $userId = null): int
    {
        return BudgetCommitment::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'open')
            ->update([
                'status' => $status,
                'released_by' => $userId,
                'released_at' => now(),
            ]);
    }

    public function adjustCommitmentForSource(string $sourceType, int $sourceId, float $amount, int $userId): int
    {
        return BudgetCommitment::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'open')
            ->update(['amount' => round($amount, 2), 'created_by' => $userId]);
    }

    /**
     * Mark an open commitment as converted, meaning budget was actually
     * consumed (actual expense has been posted against the budget line).
     */
    public function convert(BudgetCommitment $commitment, int $userId): BudgetCommitment
    {
        $this->release($commitment, 'converted', $userId);

        return $commitment;
    }
}
