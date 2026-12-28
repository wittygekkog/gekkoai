<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\Tenant;
use App\Services\Ai\AnalysisResult;
use App\Services\Operations\ExecutionPolicy;

/**
 * Central execution gate. Wraps the existing ExecutionPolicy and adds agent lifecycle checks.
 * Fail closed when required policy information is missing.
 *
 * Outcomes (Phase 1 vocabulary aligned with the product specification):
 * ALLOW | REQUIRE_CLARIFICATION | REQUIRE_APPROVAL | ESCALATE | DENY
 */
final class ExecutionPolicyService
{
    public function __construct(
        private readonly ExecutionPolicy $policy,
        private readonly EmergencyControlService $emergency,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $confidence
     * @return array<string, mixed>
     */
    public function decide(
        Admin $admin,
        Tenant $tenant,
        AnalysisResult $analysis,
        array $meta,
        array $confidence,
        ?Agent $agent = null,
    ): array {
        $risk = strtolower((string) ($meta['risk'] ?? 'medium'));
        $isWrite = ! (bool) ($meta['read_only'] ?? false);
        $isFinancial = in_array($risk, ['high', 'critical'], true)
            || str_contains((string) ($analysis->intent ?? ''), 'finance.')
            || str_contains((string) ($analysis->intent ?? ''), 'payment');
        $isComms = str_starts_with((string) ($analysis->intent ?? ''), 'communication.');

        $emergency = $this->emergency->evaluate(
            $tenant->organization,
            $tenant,
            $agent,
            $isWrite,
            $isFinancial,
            $isComms,
        );
        if ($emergency['blocked']) {
            return [
                'decision' => 'DENY',
                'authorized' => false,
                'risk' => $risk,
                'read_only' => (bool) ($meta['read_only'] ?? false),
                'requires_approval' => true,
                'auto_execute_read' => false,
                'auto_execute_write' => false,
                'threshold' => (float) ($confidence['understanding_confidence'] ?? 0),
                'kill_switch' => getSetting('ai-auto-execution-enabled', '0') === '1',
                'deny_reason' => implode(' ', $emergency['reasons']),
            ];
        }

        if ($agent instanceof Agent && ! $agent->canAcceptNewExecutions()) {
            return [
                'decision' => 'DENY',
                'authorized' => false,
                'risk' => (string) ($meta['risk'] ?? 'critical'),
                'read_only' => (bool) ($meta['read_only'] ?? false),
                'requires_approval' => true,
                'auto_execute_read' => false,
                'auto_execute_write' => false,
                'threshold' => (float) ($confidence['understanding_confidence'] ?? 0),
                'kill_switch' => getSetting('ai-auto-execution-enabled', '0') === '1',
                'deny_reason' => 'The selected agent is not active or is under emergency stop.',
            ];
        }

        if ($agent instanceof Agent && $agent->tenant_id !== null && $agent->tenant_id !== $tenant->id) {
            return [
                'decision' => 'DENY',
                'authorized' => false,
                'risk' => 'critical',
                'read_only' => true,
                'requires_approval' => true,
                'auto_execute_read' => false,
                'auto_execute_write' => false,
                'threshold' => 0.0,
                'kill_switch' => false,
                'deny_reason' => 'The agent is not authorized for this business unit.',
            ];
        }

        $base = $this->policy->decide($admin, $tenant, $analysis, $meta, $confidence);

        // High AI confidence must never auto-execute high/critical risk.
        if (in_array($risk, ['high', 'critical'], true)) {
            $base['auto_execute_write'] = false;
            $base['requires_approval'] = true;
        }

        // Autonomy Observer: never mutate or send externally via auto-exec.
        if ($agent instanceof Agent && (int) $agent->autonomy_level <= Agent::AUTONOMY_OBSERVER) {
            $base['auto_execute_write'] = false;
            if (! ($base['read_only'] ?? false)) {
                $base['requires_approval'] = true;
            }
        }

        // Assistant may draft but writes always need approval unless separately authorized later.
        if ($agent instanceof Agent && (int) $agent->autonomy_level === Agent::AUTONOMY_ASSISTANT) {
            $base['auto_execute_write'] = false;
            if (! ($base['read_only'] ?? false)) {
                $base['requires_approval'] = true;
            }
        }

        // Tool allow-list: if the agent has tool assignments, the intent must be enabled.
        if ($agent instanceof Agent && is_string($analysis->intent) && $analysis->intent !== '') {
            $assignments = $agent->toolAssignments()->where('enabled', true)->pluck('tool_slug');
            if ($assignments->isNotEmpty() && ! $assignments->contains($analysis->intent)) {
                $base['authorized'] = false;
                $base['auto_execute_read'] = false;
                $base['auto_execute_write'] = false;
                $base['requires_approval'] = true;
                $base['deny_reason'] = 'The agent is not assigned this tool.';
            }
        }

        $base['decision'] = $this->mapDecision($base, $analysis, $confidence);

        return $base;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $confidence
     */
    private function mapDecision(array $base, AnalysisResult $analysis, array $confidence): string
    {
        if (($base['authorized'] ?? false) !== true || isset($base['deny_reason'])) {
            return 'DENY';
        }
        if ($analysis->missingFields !== [] || $analysis->ambiguities !== []) {
            return 'REQUIRE_CLARIFICATION';
        }
        if (($base['requires_approval'] ?? false) === true && ! ($base['auto_execute_write'] ?? false) && ! ($base['auto_execute_read'] ?? false)) {
            return 'REQUIRE_APPROVAL';
        }
        if (($base['auto_execute_read'] ?? false) || ($base['auto_execute_write'] ?? false)) {
            return 'ALLOW';
        }
        $score = (float) ($confidence['understanding_confidence'] ?? 0);
        if ($score < 0.70) {
            return 'ESCALATE';
        }

        return 'REQUIRE_APPROVAL';
    }
}
