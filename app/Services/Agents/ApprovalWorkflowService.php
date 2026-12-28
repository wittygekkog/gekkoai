<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\AiApproval;
use App\Models\ApprovalStep;
use Illuminate\Support\Facades\DB;

/**
 * Multi-level approval steps for high/critical operations.
 * Material payload changes still invalidate via parameter_hash (InstructionPipeline).
 */
final class ApprovalWorkflowService
{
    public function ensureSteps(AiApproval $approval): void
    {
        if ($approval->steps()->exists()) {
            return;
        }

        $risk = strtolower((string) ($approval->risk_level ?: $approval->approval_snapshot['risk_level'] ?? 'medium'));
        $steps = match ($risk) {
            'critical' => [
                ['step_number' => 1, 'required_role' => 'human_reviewer'],
                ['step_number' => 2, 'required_role' => 'sbu_administrator'],
            ],
            'high' => [
                ['step_number' => 1, 'required_role' => 'human_reviewer'],
            ],
            default => [
                ['step_number' => 1, 'required_role' => null],
            ],
        };

        foreach ($steps as $definition) {
            $step = new ApprovalStep;
            $step->approval_id = $approval->id;
            $step->step_number = $definition['step_number'];
            $step->required_role = $definition['required_role'];
            $step->status = 'pending';
            $step->save();
        }

        $approval->required_steps = count($steps);
        $approval->completed_steps = 0;
        $approval->risk_level = $risk;
        $approval->save();
    }

    /**
     * Records a step decision. Returns true when the approval is fully satisfied.
     */
    public function recordStepDecision(AiApproval $approval, Admin $admin, string $decision, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($approval, $admin, $decision, $reason): bool {
            $this->ensureSteps($approval);
            $step = ApprovalStep::query()
                ->where('approval_id', $approval->id)
                ->where('status', 'pending')
                ->orderBy('step_number')
                ->lockForUpdate()
                ->first();

            if (! $step instanceof ApprovalStep) {
                return $approval->fresh()->status === 'approved';
            }

            $step->status = $decision === 'approved' ? 'approved' : 'rejected';
            $step->decision = $decision;
            $step->decision_reason = $reason;
            $step->decided_by = $admin->id;
            $step->decided_at = now();
            $step->save();

            if ($decision !== 'approved') {
                $approval->completed_steps = (int) $approval->completed_steps + 1;
                $approval->decision = $decision;
                $approval->save();

                return false;
            }

            $approval->completed_steps = (int) $approval->completed_steps + 1;
            $approval->save();

            $remaining = ApprovalStep::query()
                ->where('approval_id', $approval->id)
                ->where('status', 'pending')
                ->exists();

            return ! $remaining;
        });
    }
}
