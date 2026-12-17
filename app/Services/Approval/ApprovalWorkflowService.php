<?php

namespace App\Services\Approval;

use App\Models\ApprovalWorkflowAction;
use App\Models\ApprovalWorkflowRun;
use App\Models\ApprovalWorkflowEvent;
use App\Models\Notification;
use App\Models\Master\ApprovalMatrix;
use App\Models\Master\FiscalYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalWorkflowService
{
    private function eligibleMatricesFor(string $module, Model $entity, float $amount, ?int $submittedBy = null, bool $filterByAmount = true)
    {
        $matrices = $this->matricesFor($module, $entity, $amount, $filterByAmount);
        $requesterId = $submittedBy ?? $entity->getAttribute('submitted_by');
        if ($requesterId) {
            $requester = User::with('employee')->find($requesterId);
            if ($requester) {
                // A role is not a person. Do not remove an entire role stage
                // just because the requester has the same role; remove only
                // matrix rows that resolve to the requester themselves.
                $matrices = $matrices->reject(fn ($matrix) => $this->matrixBelongsToUser($matrix, $requester))->values();
            }
        }
        // A person may be represented by both an explicit user and employee
        // matrix row. Keep the first matching row so one person never appears
        // twice in a single approval chain.
        $seenPeople = [];
        return $matrices->filter(function ($matrix) use (&$seenPeople) {
            $identity = $this->matrixPersonKey($matrix);
            if ($identity === null) return true;
            if (isset($seenPeople[$identity])) return false;
            $seenPeople[$identity] = true;
            return true;
        })->values();
    }

    public function start(string $module, Model $entity, float $amount, ?int $submittedBy = null): ?ApprovalWorkflowRun
    {
        $matrices = $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy);
        if ($matrices->isEmpty()) return null;

        return DB::transaction(function () use ($module, $entity, $matrices, $submittedBy) {
            $run = ApprovalWorkflowRun::firstOrCreate(
                ['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()],
                ['status' => 'in_progress', 'current_level' => $matrices->min('level'), 'submitted_by' => $submittedBy],
            );
            $returnedForRevision = $entity->getAttribute('status') === 'returned_for_revision';
            if ($returnedForRevision) {
                // Resubmission starts a fresh approval version while the old
                // return event remains preserved in approval_workflow_events.
                $entity->forceFill(['status' => 'draft'])->save();
            }
            // A rejected document may be corrected and submitted again. Reset
            // the historical run actions so its next approval starts cleanly.
            // Also refresh unacted in_progress runs when the resolved matrix
            // chain changed (e.g. after fixing project/dimension inheritance).
            $existingMatrixIds = $run->actions()->orderBy('level')->pluck('approval_matrix_id')->map(fn ($id) => (int) $id)->all();
            $targetMatrixIds = $matrices->sortBy('level')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $unactedRunChanged = $run->status === 'in_progress'
                && $run->actions()->whereIn('status', ['approved', 'rejected'])->doesntExist()
                && $existingMatrixIds !== $targetMatrixIds;
            if (in_array($run->status, ['rejected', 'returned_for_revision'], true) || $returnedForRevision || $unactedRunChanged) {
                $run->actions()->delete();
                $run->update(['status' => 'in_progress', 'current_level' => $matrices->min('level'), 'submitted_by' => $submittedBy, 'completed_at' => null]);
            }
            if ($run->actions()->doesntExist()) {
                $firstLevel = $matrices->min('level');
                foreach ($matrices as $matrix) {
                    $run->actions()->create([
                        'approval_matrix_id' => $matrix->id,
                        'level' => $matrix->level,
                        'role_id' => $matrix->role_id,
                        'user_id' => $matrix->user_id,
                        'employee_id' => $matrix->employee_id,
                        'status' => $matrix->level === $firstLevel ? 'pending' : 'queued',
                    ]);
                }
            }

            $run = $run->fresh('actions');
            // Also protect legacy runs that were created before the
            // requester/self-approval rule was enabled.
            $this->skipRequesterActions($run, $entity);
            $run = $run->fresh('actions');
            $this->recordEvent($run, 'resubmitted', null, $run->current_level, $submittedBy, 'Document submitted or resubmitted for approval.');
            $this->notifyCurrentApprovers($run, $entity, $module);
            return $run;
        });
    }

    public function requiresApproval(string $module, Model $entity, float $amount, ?User $viewer = null): bool
    {
        $currentUser = $viewer ?? (function_exists('request') ? request()->user() : null);
        if ($currentUser instanceof User
            && $this->isSuperAdmin($currentUser)
            && $module !== 'cba') {
            return false;
        }

        return $this->eligibleMatricesFor($module, $entity, $amount)->isNotEmpty();
    }

    public function previewFor(string $module, Model $entity, float $amount, ?User $viewer = null, bool $includeAllConfiguredSteps = false): array
    {
        $submittedBy = $entity->getAttribute('submitted_by')
            ?: $entity->getAttribute('created_by')
            ?: $viewer?->id;
        $matrices = $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy, ! $includeAllConfiguredSteps);
        $eligibleMatrices = $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy);
        $firstMatrix = $matrices->first();
        $firstLevelRows = $firstMatrix ? $matrices->where('level', $firstMatrix->level) : collect();

        return [
            'status' => 'not_started',
            'requires_approval' => $eligibleMatrices->isNotEmpty(),
            'configured_stages_count' => $this->stageCountFor($matrices),
            'configured_stage' => $this->stageLabelFor($firstLevelRows),
            'configured_approvers' => $firstLevelRows->flatMap(fn ($m) => $this->approversFor($m, $entity, $module))->unique('user_id')->values()->all(),
            'configured_steps' => $this->approvalChainSteps($matrices, $entity, $module),
        ];
    }

    /** @return array{managed: bool, completed: bool, next_level: int|null} */
    public function approve(string $module, Model $entity, User $user, ?string $notes = null): array
    {
        return DB::transaction(function () use ($module, $entity, $user, $notes) {
            $run = ApprovalWorkflowRun::query()
                ->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])
                ->lockForUpdate()->first();
            if (! $run) {
                if (in_array($module, ['procurement', 'pr'], true)) {
                    throw ValidationException::withMessages(['approval' => 'Approval workflow belum dibuat untuk dokumen ini. Dokumen harus disubmit ulang.']);
                }

                return ['managed' => false, 'completed' => true, 'next_level' => null];
            }
            if ($run->status === 'approved') return ['managed' => true, 'completed' => true, 'next_level' => null];
            if ($run->status !== 'in_progress') throw ValidationException::withMessages(['approval' => 'Workflow approval tidak aktif.']);
            $run->load('actions.approvalMatrix');


            $actions = $run->actions()->where('level', $run->current_level)->where('status', 'pending')->get();
            $action = $actions->first(fn ($item) => $this->matchesApprover($item, $user, $entity));
            if (! $action) throw ValidationException::withMessages(['approval' => 'You are not the approver for the current approval stage.']);
            $action->update(['status' => 'approved', 'action_by' => $user->id, 'action_at' => now(), 'notes' => $notes]);
            $this->closeApprovalNotification($run, $user->id, (int) $run->current_level);
            $this->recordEvent($run, 'approved', $run->current_level, $run->current_level, $user->id, $notes);

            if (($action->approvalMatrix?->approval_mode ?? 'all') === 'any') {
                $run->actions()
                    ->where('level', $run->current_level)
                    ->where('status', 'pending')
                    ->where('id', '!=', $action->id)
                    ->update([
                        'status' => 'skipped',
                        'notes' => 'Disetujui oleh '.$user->name,
                    ]);
                $this->closeLevelApprovalNotifications($run, (int) $run->current_level);
            }

            if ($run->actions()->where('level', $run->current_level)->where('status', 'pending')->exists()) {
                return ['managed' => true, 'completed' => false, 'next_level' => $run->current_level];
            }
            $nextLevel = $run->actions()->where('level', '>', $run->current_level)->where('status', 'queued')->min('level');
            if ($nextLevel) {
                $run->actions()->where('level', $nextLevel)->where('status', 'queued')->update(['status' => 'pending']);
                $run->update(['current_level' => $nextLevel]);
                $this->notifyCurrentApprovers($run->fresh('actions'), $entity, $module);
                return ['managed' => true, 'completed' => false, 'next_level' => $nextLevel];
            }
            $run->update(['status' => 'approved', 'completed_at' => now()]);
            $this->closeAllApprovalNotifications($run);
            $this->recordEvent($run, 'completed', $run->current_level, null, $user->id, $notes);
            return ['managed' => true, 'completed' => true, 'next_level' => null];
        });
    }

    public function reject(string $module, Model $entity, User $user, string $notes, bool $asReviewer = false): void
    {
        DB::transaction(function () use ($module, $entity, $user, $notes, $asReviewer) {
            $run = ApprovalWorkflowRun::query()
                ->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])
                ->lockForUpdate()->first();
            if (! $run) {
                if (in_array($module, ['procurement', 'pr'], true)) {
                    throw ValidationException::withMessages(['approval' => 'Approval workflow belum dibuat untuk dokumen ini. Dokumen harus disubmit ulang.']);
                }

                return;
            }
            $run->load('actions.approvalMatrix');
            $currentActions = $run->actions()->where('level', $run->current_level)->where('status', 'pending')->get();
            if ($asReviewer && $this->isRequester($entity, $user)) {
                throw ValidationException::withMessages(['approval' => 'Requester cannot reject their own document as reviewer.']);
            }
            $action = $asReviewer
                ? $currentActions->first()
                : $currentActions->first(fn ($item) => $this->matchesApprover($item, $user, $entity));
            if (! $asReviewer && ! $action) throw ValidationException::withMessages(['approval' => 'You are not the approver for the current approval stage.']);
            if ($action) {
                $action->update(['status' => 'rejected', 'action_by' => $user->id, 'action_at' => now(), 'notes' => $notes]);
                if (($action->approvalMatrix?->approval_mode ?? 'all') === 'any') {
                    $run->actions()
                        ->where('level', $run->current_level)
                        ->where('status', 'pending')
                        ->where('id', '!=', $action->id)
                        ->update([
                            'status' => 'skipped',
                            'notes' => 'Ditolak oleh '.$user->name,
                        ]);
                }
            }
            $run->update(['status' => 'rejected', 'completed_at' => now()]);
            $this->closeAllApprovalNotifications($run);
            $this->recordEvent($run, 'rejected', $run->current_level, null, $user->id, $notes);
        });
    }

    /** Assign or reassign an active eligible user to approve the active stage of a workflow run. */
    public function assignCurrentStageApprover(string $module, Model $entity, User $targetUser, User $actor, ?string $notes = null): array
    {
        if ($targetUser->is_active === false) {
            throw ValidationException::withMessages(['user_id' => 'User approver yang dipilih tidak aktif.']);
        }
        if ($this->isRequester($entity, $targetUser)) {
            throw ValidationException::withMessages(['user_id' => 'Requester atau pembuat dokumen tidak dapat ditugaskan sebagai approver.']);
        }
        if ($module === 'journal' && ! $targetUser->hasPermission('accounting.journal.post')) {
            throw ValidationException::withMessages(['user_id' => 'User yang dipilih tidak memiliki izin accounting.journal.post untuk approve/post journal.']);
        }

        return DB::transaction(function () use ($module, $entity, $targetUser, $actor, $notes) {
            $resolver = app(ApprovalIdentityResolver::class);
            $resolvedEmployeeId = $resolver->employeeId($targetUser);
            $run = ApprovalWorkflowRun::query()
                ->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])
                ->lockForUpdate()
                ->first();

            if (! $run) {
                $run = ApprovalWorkflowRun::create([
                    'module' => $module,
                    'approvable_type' => $entity::class,
                    'approvable_id' => $entity->getKey(),
                    'status' => 'in_progress',
                    'current_level' => 1,
                    'submitted_by' => $entity->getAttribute('submitted_by') ?: $entity->getAttribute('created_by') ?: $actor->id,
                ]);
                $run->actions()->create([
                    'approval_matrix_id' => null,
                    'level' => 1,
                    'role_id' => $targetUser->role_id,
                    'user_id' => $targetUser->id,
                    'employee_id' => $resolvedEmployeeId,
                    'status' => 'pending',
                ]);
            } else {
                if ($run->status !== 'in_progress') {
                    throw ValidationException::withMessages(['approval' => 'Approver hanya dapat ditetapkan saat workflow berstatus in_progress.']);
                }
                $run->load('actions.approvalMatrix');
                $action = $run->actions()
                    ->where('level', $run->current_level)
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->first();

                if (! $action) {
                    $action = $run->actions()->create([
                        'approval_matrix_id' => null,
                        'level' => $run->current_level ?: 1,
                        'role_id' => $targetUser->role_id,
                        'user_id' => $targetUser->id,
                        'employee_id' => $resolvedEmployeeId,
                        'status' => 'pending',
                    ]);
                } else {
                    $action->update([
                        'user_id' => $targetUser->id,
                        'employee_id' => $resolvedEmployeeId,
                        'role_id' => $action->role_id ?: $targetUser->role_id,
                    ]);
                }
            }

            $level = (int) ($run->current_level ?: 1);
            $auditNote = trim((string) $notes) !== ''
                ? trim((string) $notes)
                : "Approver tahap {$level} ditetapkan ke {$targetUser->name}.";

            $this->recordEvent($run, 'approver_assigned', $level, $level, $actor->id, $auditNote, [
                'assigned_user_id' => $targetUser->id,
                'assigned_user_name' => $targetUser->name,
                'assigned_employee_id' => $resolvedEmployeeId,
            ]);
            $this->notifyCurrentApprovers($run->fresh('actions'), $entity, $module);

            return [
                'level' => $level,
                'assigned_user_id' => $targetUser->id,
                'assigned_user_name' => $targetUser->name,
                'message' => $auditNote,
            ];
        });
    }

    public function returnToLevel(string $module, Model $entity, User $user, int $targetLevel, string $notes): array
    {
        if (trim($notes) === '') throw ValidationException::withMessages(['notes' => 'A return reason is required.']);
        return DB::transaction(function () use ($module, $entity, $user, $targetLevel, $notes) {
            $run = ApprovalWorkflowRun::query()->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])->lockForUpdate()->first();
            if (! $run || ! in_array($run->status, ['in_progress', 'approved'], true)) throw ValidationException::withMessages(['approval' => 'Workflow approval tidak aktif.']);
            if ($targetLevel < 1 || $targetLevel >= (int) $run->current_level) throw ValidationException::withMessages(['target_level' => 'A document can only be returned to a previous level.']);
            $run->load('actions.approvalMatrix');
            $fromLevel = (int) $run->current_level;
            $current = $run->actions()->where('level', $run->current_level)->whereIn('status', ['pending', 'approved'])->first();
            if (! $current || (! $this->isSuperAdmin($user) && ! $this->matchesApprover($current, $user, $entity))) throw ValidationException::withMessages(['approval' => 'You are not the approver for this stage.']);
            $current->update(['notes' => trim(($current->notes ? $current->notes."\n" : '').'Returned to level '.$targetLevel.': '.$notes), 'action_by' => $user->id, 'action_at' => now()]);
            $run->actions()->where('level', $targetLevel)->update(['status' => 'pending', 'action_by' => null, 'action_at' => null, 'notes' => 'Returned for revision: '.$notes]);
            $run->actions()->where('level', '>', $targetLevel)->update(['status' => 'queued', 'action_by' => null, 'action_at' => null]);
            $run->update(['status' => 'in_progress', 'current_level' => $targetLevel, 'completed_at' => null]);
            $this->skipRequesterActions($run->fresh('actions'), $entity);
            $run = $run->fresh('actions');
            if ($entity->getAttribute('status')) $entity->forceFill(['status' => 'returned_for_revision'])->save();
            $this->recordEvent($run, 'returned_for_revision', $fromLevel, $targetLevel, $user->id, $notes, [
                'reason' => $notes,
                'target_level' => $targetLevel,
            ]);
            $this->closeAllApprovalNotifications($run);
            $this->notifyCurrentApprovers($run->fresh('actions'), $entity, $module);
            return ['target_level' => $targetLevel, 'message' => 'Document returned for revision.'];
        });
    }

    public function returnToRequester(string $module, Model $entity, User $user, string $notes): array
    {
        if (trim($notes) === '') throw ValidationException::withMessages(['notes' => 'A return reason is required.']);

        return DB::transaction(function () use ($module, $entity, $user, $notes) {
            $run = ApprovalWorkflowRun::query()
                ->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])
                ->lockForUpdate()->first();
            if (! $run) throw ValidationException::withMessages(['approval' => 'Workflow approval belum tersedia.']);

            $fromLevel = (int) $run->current_level;
            $run->actions()->update([
                'status' => 'queued',
                'action_by' => null,
                'action_at' => null,
                'notes' => 'Returned to requester: '.$notes,
            ]);
            $run->update([
                'status' => 'returned_for_revision',
                'current_level' => 1,
                'completed_at' => null,
                'submitted_by' => $entity->getAttribute('requester_id') ?: $entity->getAttribute('submitted_by'),
            ]);
            $this->recordEvent($run, 'returned_for_revision', $fromLevel ?: null, null, $user->id, $notes, [
                'reason' => $notes,
                'returned_to' => 'requester',
            ]);
            $this->closeAllApprovalNotifications($run);

            return ['message' => 'Document returned to the requester for correction.', 'status' => 'draft'];
        });
    }

    private function recordEvent(ApprovalWorkflowRun $run, string $event, ?int $fromLevel, ?int $toLevel, ?int $actorId, ?string $notes = null, array $metadata = []): void
    {
        $actor = $actorId ? User::with('employee.positionMaster')->find($actorId) : null;
        $version = ((int) $run->events()->max('version')) + 1;
        ApprovalWorkflowEvent::create([
            'approval_workflow_run_id' => $run->id,
            'approval_workflow_action_id' => $run->actions()->where('level', $fromLevel ?: $toLevel)->latest('id')->value('id'),
            'event' => $event,
            'from_level' => $fromLevel,
            'to_level' => $toLevel,
            'version' => $version,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'actor_position' => $actor?->employee?->position_name ?: $actor?->employee?->positionMaster?->name,
            'notes' => $notes,
            'metadata' => $metadata ?: null,
        ]);
    }

    private function notifyCurrentApprovers(ApprovalWorkflowRun $run, Model $entity, string $module): void
    {
        if ($run->status !== 'in_progress') return;

        $run->loadMissing('actions.approvalMatrix.role');
        $level = (int) $run->current_level;
        $actions = $run->actions->filter(fn ($action) => (int) $action->level === $level && $action->status === 'pending');
        $label = $this->moduleLabel($module);
        $reference = $this->entityReference($entity);
        $actionUrl = $this->approvalActionUrl($module, (int) $entity->getKey(), $level);
        $legacyActionUrl = '/expenses-approvals/approvals?module='.rawurlencode($module).'&id='.(int) $entity->getKey().'&level='.$level;

        $userIds = $actions->flatMap(fn ($action) => collect($this->approversFor($action, $entity, $module))->pluck('user_id'))
            ->filter()
            ->unique();

        foreach ($userIds as $userId) {
            // A resubmission can leave the legacy approval URL unread beside
            // the canonical URL. Close that stale alert before upserting the
            // single current approval notification.
            Notification::query()
                ->where('user_id', (int) $userId)
                ->where('type', 'approval')
                ->where('action_url', $legacyActionUrl)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
            Notification::query()->updateOrCreate(
                [
                    'user_id' => (int) $userId,
                    'type' => 'approval',
                    'action_url' => $actionUrl,
                ],
                [
                    'title' => "Approval diperlukan · {$label}",
                    'message' => "{$reference} menunggu persetujuan Anda pada tahap {$level}.",
                    'read_at' => null,
                ],
            );
        }
    }

    private function closeApprovalNotification(ApprovalWorkflowRun $run, int $userId, int $level): void
    {
        $newActionUrl = $this->approvalActionUrl($run->module, (int) $run->approvable_id, $level);
        $legacyActionUrl = '/expenses-approvals/approvals?module='.rawurlencode($run->module).'&id='.(int) $run->approvable_id.'&level='.$level;

        Notification::query()
            ->where('user_id', $userId)
            ->where('type', 'approval')
            ->whereIn('action_url', [$newActionUrl, $legacyActionUrl])
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function closeLevelApprovalNotifications(ApprovalWorkflowRun $run, int $level): void
    {
        $newActionUrl = $this->approvalActionUrl($run->module, (int) $run->approvable_id, $level);
        $legacyActionUrl = '/expenses-approvals'.$newActionUrl;

        Notification::query()
            ->where('type', 'approval')
            ->whereIn('action_url', [$newActionUrl, $legacyActionUrl])
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function closeAllApprovalNotifications(ApprovalWorkflowRun $run): void
    {
        $newPattern = '/approvals?module='.rawurlencode($run->module).'&id='.(int) $run->approvable_id.'&level=%';
        $legacyPattern = '/expenses-approvals/approvals?module='.rawurlencode($run->module).'&id='.(int) $run->approvable_id.'&level=%';

        Notification::query()
            ->where('type', 'approval')
            ->where(function ($query) use ($newPattern, $legacyPattern) {
                $query->where('action_url', 'like', $newPattern)
                    ->orWhere('action_url', 'like', $legacyPattern);
            })
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function approvalActionUrl(string $module, int $entityId, int $level): string
    {
        return '/approvals?module='.rawurlencode($module).'&id='.$entityId.'&level='.$level;
    }

    private function moduleLabel(string $module): string
    {
        return [
            'expense' => 'Expense Request', 'payment' => 'Payment', 'settlement' => 'Settlement',
            'pr' => 'Purchase Request', 'po' => 'Purchase Order', 'cba' => 'Competitive Bid Analysis',
            'scn' => 'Services Completion Note', 'consultant_deliverable' => 'Consultant Deliverables Form', 'journal' => 'Journal', 'ap' => 'Accounts Payable',
            'ar' => 'Accounts Receivable', 'timesheet' => 'Timesheet', 'asset' => 'Fixed Asset',
            'asset_disposal' => 'Asset Disposal', 'tax_transaction' => 'Tax Transaction',
            'bank_reconciliation' => 'Bank Reconciliation', 'period_closing' => 'Period Closing',
            'budget_reallocation' => 'Budget Reallocation',
        ][$module] ?? ucwords(str_replace('_', ' ', $module));
    }

    private function entityReference(Model $entity): string
    {
        foreach (['request_number', 'pr_number', 'po_number', 'cba_number', 'scn_number', 'journal_number', 'invoice_number', 'reallocation_number', 'relation_no', 'code'] as $field) {
            if ($value = $entity->getAttribute($field)) return (string) $value;
        }
        return class_basename($entity).' #'.$entity->getKey();
    }

    public function userCanApproveAction(\App\Models\ApprovalWorkflowAction $action, User $user, ?Model $entity = null): bool
    {
        return $action->status === 'pending' && $action->run?->status === 'in_progress'
            && (int)$action->level === (int)$action->run->current_level
            && $this->matchesApprover($action, $user, $entity);
    }

    /**
     * Return the approval progress visible to the current viewer. Future
     * queued stages are intentionally hidden from normal users; the requester
     * can see completed stages and the current stage, while Super Admin can
     * inspect the complete chain.
     */
    public function progressFor(string $module, Model $entity, ?User $viewer = null, bool $includeAllConfiguredSteps = false): array
    {
        $run = $this->runFor($module, $entity);
        if (! $run && $module !== 'journal') {
            $amount = $this->resolveEntityAmount($module, $entity);
            // Super Admin may bypass approval when acting, but the configured
            // approval chain must still be visible to users as a preview.
            $submittedBy = $entity->getAttribute('submitted_by') ?: $entity->getAttribute('created_by');
            $eligibleMatrices = $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy);
            $previewMatrices = $includeAllConfiguredSteps
                ? $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy, false)
                : $eligibleMatrices;
            $requiresApproval = $eligibleMatrices->isNotEmpty();
            $firstMatrix = $previewMatrices->first();
            $firstLevelRows = $firstMatrix ? $previewMatrices->where('level', $firstMatrix->level) : collect();
            $configuredStage = $this->stageLabelFor($firstLevelRows);
            $configuredApprovers = $firstLevelRows
                ->flatMap(fn ($m) => $this->approversFor($m, $entity, $module))
                ->unique('user_id')
                ->values()
                ->all();
            $configuredSteps = $this->approvalChainSteps($previewMatrices, $entity, $module);

            return [
                'status' => 'not_started',
                'document_status' => $entity->getAttribute('status'),
                'current_level' => null,
                'current_stage' => null,
                'completed_count' => 0,
                'total_count' => 0,
                'can_approve' => false,
                'can_post' => false,
                // A configured matrix is a valid preview state, not a missing
                // workflow. The document still needs submit, but users should
                // see the planned next approver instead of "No approval".
                'unavailable_reason' => null,
                'can_approve_reason' => $requiresApproval ? 'approval_not_started' : null,
                'can_post_reason' => $requiresApproval ? 'approval_pending' : null,
                'needs_approver_assignment' => false,
                'requires_approval' => $requiresApproval,
                'configured_stages_count' => $this->stageCountFor($previewMatrices),
                'configured_stage' => $configuredStage,
                'configured_approvers' => $configuredApprovers,
                'configured_steps' => $configuredSteps,
                'steps' => [],
            ];
        }
        $actions = $run?->actions ?? collect();
        $active = $run?->status === 'in_progress'
            ? $actions->filter(fn ($a) => $a->status === 'pending' && (int)$a->level === (int)$run->current_level)
            : collect();
        $isPostedJournal = $module === 'journal' && $entity->getAttribute('status') === 'posted';
        $ready = true;
        $reason = null;
        if ($module === 'journal') {
            if ($isPostedJournal) {
                $ready = false;
            } elseif (!$viewer) { $ready = false; $reason = 'authentication_required'; }
            else {
                try { $entity = clone $entity; $entity->fiscal_year_id = app(\App\Services\Accounting\JournalPostingGuard::class)->assertReady($entity, $viewer); }
                catch (ValidationException $error) { $ready = false; $reason = $error->validator->errors()->first(); }
                catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $ready = false; $reason = $error->getMessage(); }
            }
        }
        $canApprove = $ready && $viewer && $active->contains(fn ($a) => $this->matchesApprover($a, $viewer, $entity));
        $amount = $this->resolveEntityAmount($module, $entity);
        $canPost = $module === 'journal' && $ready && $viewer && ($run?->status === 'approved' || (!$run && !$this->requiresApproval($module, $entity, $amount, $viewer)));
        if (!$canApprove && !$canPost && !$reason && !$isPostedJournal) {
            $reason = $run?->status === 'in_progress' ? 'not_current_approver' : ($run ? 'workflow_not_active' : 'approval_not_started');
        }
        $visible = $viewer && $this->isSuperAdmin($viewer) ? $actions : $actions->filter(fn ($a) => in_array($a->status, ['approved', 'pending', 'rejected', 'skipped'], true));
        $steps = $visible->map(function ($action) use ($entity, $viewer, $active, $module, $ready) {
            $approvers = $this->approversFor($action, $entity, $module);
            $isActive = $active->contains('id', $action->id);
            $missingReason = empty($approvers) ? $this->missingApproverReason($action, $entity, $module) : null;
            return [
                'id' => $action->id,
                'level' => (int)$action->level,
                'label' => $action->approvalMatrix?->approver_title ?: 'Approval Level '.$action->level,
                'status' => $action->status,
                'approval_mode' => $action->approvalMatrix?->approval_mode ?: 'all',
                'scope_type' => $action->approvalMatrix?->scope_type ?: 'any',
                'notes' => $action->notes,
                'user_id' => $action->user_id,
                'employee_id' => $action->employee_id,
                'role_id' => $action->role_id,
                'approvers' => $approvers,
                'missing_reason' => $missingReason,
                'approver_name' => $action->actionBy?->name ?: (count($approvers) === 1 ? $approvers[0]['name'] : null),
                'approver_position' => $action->approvalMatrix?->approver_title,
                'approved_at' => $action->action_at?->toISOString(),
                'action_by' => $action->action_by,
                'signature_url' => $action->actionBy?->employee?->signature_path ? url($action->actionBy->employee->signature_path) : null,
                'can_approve' => (bool)($ready && $viewer && $isActive && $this->matchesApprover($action, $viewer, $entity)),
            ];
        })->values()->all();

        $configuredStage = null;
        $configuredApprovers = [];
        $configuredStagesCount = 0;
        $configuredSteps = $this->approvalChainSteps($actions, $entity, $module);
        if ($includeAllConfiguredSteps && $module !== 'journal') {
            $submittedBy = $run?->submitted_by
                ?: $entity->getAttribute('submitted_by')
                ?: $entity->getAttribute('created_by');
            $configuredMatrices = $this->eligibleMatricesFor($module, $entity, $amount, $submittedBy, false);
            $actionSteps = collect($configuredSteps)->keyBy('matrix_id');
            $configuredSteps = collect($this->approvalChainSteps($configuredMatrices, $entity, $module))
                ->map(function (array $step) use ($actionSteps): array {
                    $action = $actionSteps->get($step['matrix_id']);
                    return $action ? [...$step, ...$action, 'matrix_id' => $step['matrix_id']] : $step;
                })->values()->all();
        }
        if (! $run && $module === 'journal') {
            $previewMatrices = $this->matricesFor($module, $entity, $amount);
            $configuredStagesCount = $previewMatrices->count();
            $firstMatrix = $previewMatrices->first();
            if ($firstMatrix) {
                $configuredStage = $firstMatrix->approver_title ?: ($firstMatrix->role?->name ?: 'Approval Level '.$firstMatrix->level);
                $configuredApprovers = $this->approversFor($firstMatrix, $entity, $module);
            }
            $configuredSteps = $this->approvalChainSteps($previewMatrices, $entity, $module);
        }
        if ($isPostedJournal && empty($steps)) {
            $steps = $this->journalLifecycleSteps($entity, $configuredStage);
        }

        $needsApproverAssignment = $run?->status === 'in_progress'
            && collect($steps)->contains(fn ($step) => in_array($step['status'], ['pending', 'current'], true) && empty($step['approvers']));

        return [
            'status' => $run?->status ?? 'not_started',
            'document_status' => $entity->getAttribute('status'),
            'current_level' => $active->isNotEmpty() ? (int)$run->current_level : null,
            'current_stage' => $active->isNotEmpty() ? $this->stageLabelFor($active, (int)$run->current_level) : null,
            'completed_count' => $actions->where('status', 'approved')->count(),
            'total_count' => $this->stageCountFor($actions),
            'can_approve' => (bool)$canApprove,
            'can_post' => (bool)$canPost,
            'unavailable_reason' => $reason,
            'can_approve_reason' => $canApprove ? null : ($reason ?: 'no_pending_approval'),
            'can_post_reason' => $canPost ? null : ($reason ?: 'approval_pending'),
            'needs_approver_assignment' => $needsApproverAssignment,
            'requires_approval' => $module === 'journal' ? $this->requiresApproval($module, $entity, $amount, $viewer) : ($actions->isNotEmpty()),
            'configured_stages_count' => $configuredStagesCount,
            'configured_stage' => $configuredStage,
            'configured_approvers' => $configuredApprovers,
            'configured_steps' => $configuredSteps,
            'steps' => $steps,
        ];
    }

    /**
     * Resolve the monetary amount for any approvable entity (handles CBA, Contract, SCN, Journal, etc.).
     */
    private function resolveEntityAmount(string $module, Model $entity): float
    {
        if ($module === 'journal') {
            return (float) $entity->lines()->sum('debit');
        }

        if ($entity instanceof \App\Models\Procurement\ComparativeBidAnalysis) {
            return (float) (
                $entity->selectedQuotation?->total_amount
                ?? $entity->purchaseRequest?->total_amount
                ?? $entity->rfq?->purchaseRequest?->total_amount
                ?? 0
            );
        }

        if ($entity instanceof \App\Models\Procurement\Contract) {
            return (float) ($entity->total_value ?? 0);
        }

        if ($entity instanceof \App\Models\Procurement\SupplierContractNotification) {
            return (float) (
                $entity->getAttribute('total_amount')
                ?? $entity->contract?->total_value
                ?? $entity->purchaseOrder?->total_amount
                ?? $entity->purchaseRequest?->total_amount
                ?? 0
            );
        }

        return (float) (
            $entity->getAttribute('total_amount')
            ?? $entity->getAttribute('amount')
            ?? $entity->getAttribute('total_value')
            ?? $entity->getAttribute('tax_amount')
            ?? $entity->getAttribute('acquisition_cost')
            ?? 0
        );
    }

    /** Include every assigned person in the approval chain preview, including queued levels. */
    private function approvalChainSteps($rows, Model $entity, string $module): array
    {
        return collect($rows)->map(function ($row) use ($entity, $module) {
            $isAction = $row instanceof ApprovalWorkflowAction;
            $matrix = $isAction ? $row->approvalMatrix : $row;
            $approvers = $this->approversFor($row, $entity, $module);
            $status = $isAction
                ? match ($row->status) {
                    'pending' => 'current',
                    'approved' => 'approved',
                    'rejected' => 'rejected',
                    'skipped' => 'skipped',
                    default => 'upcoming',
                }
                : 'upcoming';

            return [
                'id' => $row->id,
                'matrix_id' => $isAction ? $row->approval_matrix_id : $row->id,
                'level' => (int) $row->level,
                'label' => $matrix?->approver_title ?: ($matrix?->role?->name ?: 'Approval Level '.$row->level),
                'status' => $status,
                'approval_mode' => $matrix?->approval_mode ?: 'all',
                'scope_type' => $matrix?->scope_type ?: 'any',
                'notes' => $isAction ? $row->notes : null,
                'approvers' => $approvers,
                'approver_name' => $isAction
                    ? ($row->actionBy?->name ?: (count($approvers) === 1 ? $approvers[0]['name'] : null))
                    : (count($approvers) === 1 ? $approvers[0]['name'] : null),
                'action_by' => $isAction ? $row->action_by : null,
                'actor_name' => $isAction ? $row->actionBy?->name : null,
                'approved_at' => $isAction ? $row->action_at?->toISOString() : null,
                'missing_reason' => empty($approvers) ? $this->missingApproverReason($row, $entity, $module) : null,
            ];
        })->values()->all();
    }

    private function journalLifecycleSteps(Model $entity, ?string $configuredStage): array
    {
        $userIds = array_values(array_filter(array_unique([
            $entity->getAttribute('submitted_by'),
            $entity->getAttribute('reviewed_by'),
            $entity->getAttribute('posted_by'),
        ])));
        $users = empty($userIds) ? collect() : User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $stages = [];
        $pushStage = function (string $key, string $label, string $actionStatus, ?int $userId, $at, ?string $notes = null) use (&$stages, $users) {
            $name = $userId ? $users->get($userId)?->name : null;
            $stages[] = [
                'id' => $key,
                'level' => count($stages) + 1,
                'label' => $label,
                'status' => 'approved',
                'action_by' => $userId,
                'approver_name' => $name,
                'actor_name' => $name,
                'approved_at' => $at?->toISOString(),
                'action_status' => $actionStatus,
                'notes' => $notes,
                'can_approve' => false,
            ];
        };
        if ($entity->getAttribute('submitted_at') || $entity->getAttribute('submitted_by')) {
            $pushStage('journal-submit', 'Submit Journal', 'Submitted', $entity->getAttribute('submitted_by'), $entity->getAttribute('submitted_at'));
        }
        if ($entity->getAttribute('reviewed_at') || $entity->getAttribute('reviewed_by')) {
            $pushStage('journal-review', 'Review Journal', 'Reviewed', $entity->getAttribute('reviewed_by'), $entity->getAttribute('reviewed_at'));
        }
        $postNote = $configuredStage ? "Direct post tanpa multi-stage approval ({$configuredStage})" : 'Posted langsung ke ledger';
        $pushStage('journal-post', 'Post to Ledger', 'Posted to Ledger', $entity->getAttribute('posted_by'), $entity->getAttribute('posted_at'), $postNote);
        return $stages;
    }

    private function missingApproverReason($action, Model $entity, string $module): string
    {
        if ($action->user_id || $action->employee_id) {
            $candidate = $action->user_id
                ? User::with('role.permissions')->find($action->user_id)
                : User::with('role.permissions')->where('employee_id', $action->employee_id)->first();
            if (! $candidate) {
                return 'Employee/jabatan pada matrix ini belum memiliki akun login user yang terhubung.';
            }
            if ($candidate->is_active === false) {
                return "User {$candidate->name} berstatus nonaktif.";
            }
            if ($this->isRequester($entity, $candidate)) {
                return "User {$candidate->name} adalah requester dokumen ini sehingga tidak dapat melakukan self-approval.";
            }
            if ($module === 'journal' && ! $candidate->hasPermission('accounting.journal.post')) {
                return "User {$candidate->name} belum memiliki izin accounting.journal.post.";
            }
            return 'User approver tidak memenuhi scope atau matriks approval dokumen ini.';
        }

        $role = $action->role_id ? \App\Models\Role::find($action->role_id) : null;
        if ($action->approvalMatrix?->is_conditional_project_manager || in_array($role?->slug, ['budget-holder', 'budget-holder-project-manager'], true)) {
            $projects = $this->dimensionIds($entity, 'project_id');
            if (empty($projects)) {
                return 'Dokumen tidak mencantumkan Project sehingga Project Manager kondisional tidak dapat ditentukan.';
            }
            return 'Belum ada Project Manager atau Budget Holder aktif pada Project Assignment yang memenuhi scope.';
        }

        if ($role) {
            return $module === 'journal'
                ? "Belum ada user aktif pada role {$role->name} dengan izin accounting.journal.post."
                : "Belum ada user aktif pada role {$role->name}.";
        }

        return 'Approver belum ditetapkan pada tahap approval ini.';
    }

    private function approversFor($action, Model $entity, string $module): array
    {
        $query = User::query()->where('is_active', true);
        if ($action->user_id) $query->whereKey($action->user_id);
        elseif (!$action->employee_id) $query->where('role_id', $action->role_id);
        // Employee links are resolved by the same canonical resolver, including
        // unique legacy email links. Never substitute a matrix display name.
        return $query->get()->filter(fn ($user) => $this->matchesApprover($action, $user, $entity)
                && ($module !== 'journal' || $user->hasPermission('accounting.journal.post')))
            ->map(fn ($user) => ['user_id' => $user->id, 'employee_id' => app(ApprovalIdentityResolver::class)->employeeId($user), 'name' => $user->name, 'role_id' => $user->role_id])
            ->values()->all();
    }

    private function runFor(string $module, Model $entity): ?ApprovalWorkflowRun
    {
        return ApprovalWorkflowRun::query()->with([
            'actions.approvalMatrix.role',
            'actions.approvalMatrix.user.employee.positionMaster',
            'actions.approvalMatrix.employee.positionMaster',
            'actions.actionBy.employee.positionMaster',
        ])->where(['module' => $module, 'approvable_type' => $entity::class, 'approvable_id' => $entity->getKey()])->first();
    }

    private function resolveEntityFiscalYearId(Model $entity): ?int
    {
        $fiscalYearId = $entity->getAttribute('fiscal_year_id');
        if (! $fiscalYearId) {
            foreach ($this->relatedDimensionSources($entity) as $source) {
                if ($source->getAttribute('fiscal_year_id')) {
                    $fiscalYearId = $source->getAttribute('fiscal_year_id');
                    break;
                }
            }
        }
        if (! $fiscalYearId) {
            $date = $entity->getAttribute('request_date')
                ?: $entity->getAttribute('analysis_date')
                ?: $entity->getAttribute('transaction_date')
                ?: $entity->getAttribute('journal_date')
                ?: $entity->getAttribute('created_at');
            if ($date) {
                $fiscalYearId = FiscalYear::query()
                    ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)
                    ->get()->pipe(fn ($years) => $years->count() === 1 ? $years->first()->id : null);
            }
        }
        return $fiscalYearId ? (int) $fiscalYearId : null;
    }

    /** Return parent procurement/finance records that carry project/donor/department/fiscal_year dimensions. */
    private function relatedDimensionSources(Model $entity): array
    {
        $sources = [];
        if ($entity instanceof \App\Models\Procurement\ComparativeBidAnalysis) {
            $pr = $entity->purchase_request_id
                ? \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_request_id)
                : null;
            $rfq = $entity->rfq_id
                ? \App\Models\Procurement\Rfq::withoutGlobalScope('fiscal_year_context')->find($entity->rfq_id)
                : null;
            if (! $pr && $rfq?->purchase_request_id) {
                $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($rfq->purchase_request_id);
            }
            if ($pr) $sources[] = $pr;
            if ($rfq) $sources[] = $rfq;
        } elseif ($entity instanceof \App\Models\Procurement\PurchaseOrder) {
            if ($entity->purchase_request_id) {
                $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_request_id);
                if ($pr) $sources[] = $pr;
            }
        } elseif ($entity instanceof \App\Models\Procurement\SupplierContractNotification) {
            if ($entity->purchase_request_id) {
                $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_request_id);
                if ($pr) $sources[] = $pr;
            }
            if ($entity->purchase_order_id) {
                $po = \App\Models\Procurement\PurchaseOrder::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_order_id);
                if ($po) {
                    $sources[] = $po;
                    if ($po->purchase_request_id) {
                        $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($po->purchase_request_id);
                        if ($pr) $sources[] = $pr;
                    }
                }
            }
            if ($entity->contract_id) {
                $contract = \App\Models\Procurement\Contract::withoutGlobalScope('fiscal_year_context')->find($entity->contract_id);
                if ($contract) $sources[] = $contract;
            }
        } elseif ($entity instanceof \App\Models\Procurement\SupplierInvoice) {
            if ($entity->purchase_request_id) {
                $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_request_id);
                if ($pr) $sources[] = $pr;
            }
            if ($entity->purchase_order_id) {
                $po = \App\Models\Procurement\PurchaseOrder::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_order_id);
                if ($po) {
                    $sources[] = $po;
                    if ($po->purchase_request_id) {
                        $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($po->purchase_request_id);
                        if ($pr) $sources[] = $pr;
                    }
                }
            }
            if ($entity->contract_id) {
                $contract = \App\Models\Procurement\Contract::withoutGlobalScope('fiscal_year_context')->find($entity->contract_id);
                if ($contract) $sources[] = $contract;
            }
        } elseif ($entity instanceof \App\Models\Procurement\ProcurementWaiver) {
            if ($entity->purchase_request_id) {
                $pr = \App\Models\Procurement\PurchaseRequest::withoutGlobalScope('fiscal_year_context')->find($entity->purchase_request_id);
                if ($pr) $sources[] = $pr;
            }
        }
        return $sources;
    }

    private function matricesFor(string $module, Model $entity, float $amount, bool $filterByAmount = true)
    {
        $fiscalYearId = $this->resolveEntityFiscalYearId($entity);

        // The nominal threshold determines the highest level reached. Every
        // lower level must then be completed in sequence before that level.
        // Example: a 120m transaction matches level 4 and therefore runs
        // levels 1, 2, 3, and 4 instead of jumping directly to level 4.
        $hasProjectScope = $this->isProjectBudgetScope($entity);
        $singleProjectId = count($this->dimensionIds($entity, 'project_id')) === 1 ? $this->dimensionIds($entity, 'project_id')[0] : null;
        $scopeMatrix = function ($query) use ($module, $fiscalYearId, $entity, $hasProjectScope, $singleProjectId) {
            $query->where('module', $module)->where('is_active', true)
                ->where(function ($scope) use ($fiscalYearId) {
                // A transaction without a fiscal year may only use global matrices.
                // This prevents a 2025/2026-specific rule from being applied ambiguously.
                $scope->whereNull('fiscal_year_id');
                if ($fiscalYearId) {
                    $scope->orWhere('fiscal_year_id', $fiscalYearId);
                }
                })
                ->where(fn ($q) => $q->whereNull('scope_type')
                    ->orWhere('scope_type', 'any')
                    ->orWhere('scope_type', $hasProjectScope ? 'project' : 'internal'))
                ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $singleProjectId))
                ->where(fn ($q) => $q->whereNull('donor_id')->orWhere('donor_id', (count($this->dimensionIds($entity, 'donor_id')) === 1 ? $this->dimensionIds($entity, 'donor_id')[0] : null)))
                ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', (count($this->dimensionIds($entity, 'department_id')) === 1 ? $this->dimensionIds($entity, 'department_id')[0] : null)));
            return $query;
        };

        $matrixQuery = $scopeMatrix(ApprovalMatrix::withoutGlobalScope('fiscal_year_context'));
        $projectId = (count($this->dimensionIds($entity, 'project_id')) === 1 ? $this->dimensionIds($entity, 'project_id')[0] : null);
        $hasProjectSpecificMatrix = $projectId && (clone $matrixQuery)->where('project_id', $projectId)->exists();
        if ($hasProjectSpecificMatrix) {
            // A project-specific chain replaces the generic entity chain.
            // This keeps Abil project-only and prevents Denny's internal chain
            // from being merged into project approvals.
            $matrixQuery->where('project_id', $projectId);
        }

        if (! $filterByAmount) {
            return $matrixQuery->orderBy('level')->orderBy('id')->get();
        }

        $highestLevel = (clone $matrixQuery)
            ->where('min_amount', '<=', $amount)
            ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>=', $amount))
            ->max('level');

        if (! $highestLevel) return collect();

        $matrices = $matrixQuery
            ->where('level', '<=', $highestLevel)
            ->orderBy('level')->orderBy('id')->get();

        $matrices = $matrices->filter(function ($matrix) use ($amount, $entity) {
            if ((int) $matrix->level !== 1) return true;

            return (float) $matrix->min_amount <= $amount
                && ($matrix->max_amount === null || (float) $matrix->max_amount >= $amount);
        })->values();

        return $matrices;
    }

    /**
     * Treat an expense as a project budget when it references a project OR a
     * non-internal donor (e.g. FCDO, FGMC, Waterloo). Empty donor/project or
     * donors marked Internal ("620001 - INTERNAL") resolve to Internal KT scope.
     */
    private function isProjectBudgetScope(Model $entity): bool
    {
        if (count($this->dimensionIds($entity, 'project_id')) > 0) {
            return true;
        }

        $donorIds = $this->dimensionIds($entity, 'donor_id');
        if (count($donorIds) === 0) {
            return false;
        }

        return \App\Models\Master\Donor::withoutGlobalScope('fiscal_year_context')
            ->whereIn('id', $donorIds)
            ->get(['id', 'code', 'name', 'type'])
            ->contains(function ($donor) {
                $type = strtolower(trim((string) ($donor->type ?? '')));
                $name = strtolower(trim((string) ($donor->name ?? '')));
                return $type !== 'internal' && $name !== 'internal';
            });
    }

    private function dimensionIds(Model $entity, string $field): array
    {
        if ($entity instanceof \App\Models\Accounting\Journal) {
            return $entity->lines()->whereNotNull($field)->reorder()->distinct()->pluck($field)->map(fn ($id) => (int)$id)->all();
        }
        if ($entity->getAttribute($field)) {
            return [(int) $entity->getAttribute($field)];
        }
        foreach ($this->relatedDimensionSources($entity) as $source) {
            if ($source->getAttribute($field)) {
                return [(int) $source->getAttribute($field)];
            }
        }
        return [];
    }

    private function matchesApprover($action, User $user, ?Model $entity = null): bool
    {
        if (!$entity) return false;
        if ($user->is_active === false || ($entity && $this->isRequester($entity, $user))) return false;
        $matrix = $action->approvalMatrix;
        // Legacy runs may point to a soft-deleted matrix after a reseed. If
        // the workflow action already snapshots an explicit approver, keep
        // that assignment usable; role-only actions still require a matrix.
        if ($action->approval_matrix_id && !$matrix && !($action->user_id || $action->employee_id)) return false;
        // Preserve the configured document scope even for explicit assignments.
        if ($entity && $matrix) {
            foreach (['project_id', 'donor_id', 'department_id'] as $field) {
                if ($matrix->$field && $this->dimensionIds($entity, $field) !== [(int)$matrix->$field]) return false;
            }
            $entityFiscalYearId = $this->resolveEntityFiscalYearId($entity);
            if ($matrix->fiscal_year_id && (int)$matrix->fiscal_year_id !== (int)$entityFiscalYearId) return false;
        }
        // CBA approval must follow its configured committee/approval matrix;
        // Super Admin may inspect it but must not bypass the designated approver.
        if ($this->isSuperAdmin($user)
            && ! ($entity instanceof \App\Models\Procurement\ComparativeBidAnalysis)) {
            return true;
        }
        if (!app(ApprovalIdentityResolver::class)->matches($action, $user)) return false;
        // An explicit workflow person is authoritative; role titles/names do not
        // override that assignment. The action snapshot, not a mutable matrix,
        // determines who is assigned to an existing run.
        if ($action->user_id || $action->employee_id) return true;
        $roleSlug = \App\Models\Role::find($action->role_id)?->slug;
        if ($matrix?->is_conditional_project_manager || in_array($roleSlug, ['budget-holder', 'budget-holder-project-manager'], true)) {
            $projects = $entity ? $this->dimensionIds($entity, 'project_id') : [];
            if (!$projects) return false;
            $assigned = \App\Models\ProjectAssignment::query()->where('user_id', $user->id)->where('is_active', true)
                ->whereIn('project_id', $projects)->whereIn('role', ['project-manager', 'budget-holder', 'budget-holder-project-manager'])
                ->where(fn ($q) => $q->whereNull('assigned_from')->orWhereDate('assigned_from', '<=', today()))
                ->where(fn ($q) => $q->whereNull('assigned_to')->orWhereDate('assigned_to', '>=', today()))
                ->distinct()->pluck('project_id')->all();
            return count(array_intersect($projects, $assigned)) === count($projects);
        }
        return true;
    }
    private function matrixBelongsToUser($matrix, User $user): bool
    {
        if (! $matrix) return false;
        return ($matrix->user_id || $matrix->employee_id) && app(ApprovalIdentityResolver::class)->matches($matrix, $user);
    }
    private function matrixPersonKey($matrix): ?string
    {
        if (! $matrix) return null;
        if ($matrix->employee_id) return 'employee:' . (int) $matrix->employee_id;
        if (! $matrix->user_id) return null;

        // Prefer the employee identity when an explicit user is linked to an
        // employee. This prevents the same person from appearing once through
        // user_id and again through employee_id in the same chain.
        $employeeId = $matrix->relationLoaded('user')
            ? $matrix->user?->employee_id
            : User::query()->whereKey($matrix->user_id)->value('employee_id');
        return $employeeId
            ? 'employee:' . (int) $employeeId
            : 'user:' . (int) $matrix->user_id;
    }

    private function isRequester(Model $entity, User $user): bool
    {
        $requesterIds = array_filter([$entity->getAttribute('requester_id'), $entity->getAttribute('submitted_by'), $entity->getAttribute('created_by')]);
        if (in_array((int)$user->id, array_map('intval', $requesterIds), true)) return true;
        $identity = app(ApprovalIdentityResolver::class);
        $employeeId = $identity->employeeId($user);
        if (!$employeeId) return false;
        $requesterEmployeeIds = array_filter([$entity->getAttribute('requester_employee_id'), $entity->getAttribute('submitted_by_employee_id'), $entity->getAttribute('employee_id')]);
        foreach (User::whereIn('id', $requesterIds)->get() as $requester) $requesterEmployeeIds[] = $identity->employeeId($requester);
        return in_array($employeeId, array_map('intval', $requesterEmployeeIds), true);
    }
    private function skipRequesterActions(ApprovalWorkflowRun $run, Model $entity): void
    {
        $requesterId = $entity->getAttribute('requester_id')
            ?? $entity->getAttribute('submitted_by')
            ?? $entity->getAttribute('created_by');
        $requesterEmployeeId = $entity->getAttribute('requester_employee_id')
            ?? $entity->getAttribute('submitted_by_employee_id')
            ?? $entity->getAttribute('employee_id');
        $requester = $requesterId ? User::with('employee')->find($requesterId) : null;
        if (! $requester && ! $requesterEmployeeId) return;

        $run->loadMissing('actions.approvalMatrix');
        while (true) {
            $current = $run->actions->first(function ($action) use ($run, $requester, $requesterEmployeeId) {
                if ((int) $action->level !== (int) $run->current_level || $action->status !== 'pending') {
                    return false;
                }
                return $requester
                    ? $this->matrixBelongsToUser($action, $requester)
                    : ($action->employee_id && (int) $action->employee_id === (int) $requesterEmployeeId);
            });
            if (! $current) return;

            $level = (int) $current->level;
            $current->update([
                'status' => 'skipped',
                'notes' => 'Skipped: requester cannot approve their own document.',
            ]);
            if ($run->actions()->where('level', $level)->where('status', 'pending')->exists()) {
                $run->refresh()->load('actions.approvalMatrix');
                continue;
            }
            $nextLevel = $run->actions->where('level', '>', $level)->where('status', 'queued')->min('level');
            if ($nextLevel) {
                $run->actions()->where('level', $nextLevel)->where('status', 'queued')->update(['status' => 'pending']);
                $run->update(['current_level' => $nextLevel]);
                $run->refresh()->load('actions.approvalMatrix');
                continue;
            }

            $run->update(['status' => 'approved', 'completed_at' => now()]);
            return;
        }
    }

    /** Return IDs of active in-progress documents whose current level is assigned to the given user. */
    public function assignedApprovableIdsFor(User $user, string $module, string $modelClass): array
    {
        $employeeId = app(ApprovalIdentityResolver::class)->employeeId($user);

        return ApprovalWorkflowAction::query()
            ->select('approval_workflow_actions.*')
            ->join('approval_workflow_runs', 'approval_workflow_runs.id', '=', 'approval_workflow_actions.approval_workflow_run_id')
            ->where('approval_workflow_runs.module', $module)
            ->where('approval_workflow_runs.approvable_type', $modelClass)
            ->where('approval_workflow_runs.status', 'in_progress')
            ->where('approval_workflow_actions.status', 'pending')
            ->whereColumn('approval_workflow_actions.level', 'approval_workflow_runs.current_level')
            ->where(fn ($query) => $query
                ->where('approval_workflow_actions.user_id', $user->id)
                ->orWhere('approval_workflow_actions.role_id', $user->role_id)
                ->when($employeeId, fn ($q) => $q->orWhere('approval_workflow_actions.employee_id', $employeeId)))
            ->with(['approvalMatrix', 'run:id,module,approvable_type,approvable_id,status,current_level'])
            ->get()
            ->filter(function (ApprovalWorkflowAction $action) use ($user, $modelClass) {
                $entity = $modelClass::withoutGlobalScope('fiscal_year_context')->find($action->run?->approvable_id);
                return $entity !== null && $this->userCanApproveAction($action, $user, $entity);
            })
            ->pluck('run.approvable_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Return IDs of documents currently assigned to the user OR previously acted on by the user. */
    public function visibleApprovableIdsFor(User $user, string $module, string $modelClass): array
    {
        $assignedIds = $this->assignedApprovableIdsFor($user, $module, $modelClass);

        $actedIds = ApprovalWorkflowAction::query()
            ->join('approval_workflow_runs', 'approval_workflow_runs.id', '=', 'approval_workflow_actions.approval_workflow_run_id')
            ->where('approval_workflow_runs.module', $module)
            ->where('approval_workflow_runs.approvable_type', $modelClass)
            ->where('approval_workflow_actions.action_by', $user->id)
            ->whereIn('approval_workflow_actions.status', ['approved', 'rejected', 'returned_for_revision'])
            ->pluck('approval_workflow_runs.approvable_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($assignedIds, $actedIds)));
    }

    private function stageCountFor($rows): int
    {
        return (int) collect($rows)->groupBy('level')->sum(function ($group) {
            $hasAny = $group->contains(function ($row) {
                $matrix = $row instanceof ApprovalWorkflowAction ? $row->approvalMatrix : $row;
                return ($matrix?->approval_mode ?? 'all') === 'any';
            });
            return $hasAny ? 1 : $group->count();
        });
    }

    private function stageLabelFor($rows, ?int $level = null): ?string
    {
        $collection = collect($rows);
        if ($collection->isEmpty()) return null;
        $first = $collection->first();
        $resolvedLevel = $level ?? (int) ($first->level ?? 1);
        $firstMatrix = $first instanceof ApprovalWorkflowAction ? $first->approvalMatrix : $first;
        $isAnyGroup = $collection->count() > 1 && $collection->contains(function ($row) {
            $matrix = $row instanceof ApprovalWorkflowAction ? $row->approvalMatrix : $row;
            return ($matrix?->approval_mode ?? 'all') === 'any';
        });
        if ($isAnyGroup) {
            return $resolvedLevel === 1
                ? 'Budget Holder (salah satu)'
                : 'Approval Level '.$resolvedLevel.' (salah satu)';
        }
        return $firstMatrix?->approver_title ?: ($firstMatrix?->role?->name ?: 'Approval Level '.$resolvedLevel);
    }

    private function isSuperAdmin(User $user): bool
    {
        $slug = strtolower((string) ($user->role?->slug ?? ''));
        return in_array($slug, ['super-admin', 'super_admin', 'superadmin'], true)
            || (bool) ($user->is_super_admin ?? false);
    }
}
