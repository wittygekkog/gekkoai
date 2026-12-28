<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Services\Ai\ConfidenceEvaluator;
use App\Services\Ai\InstructionAnalyzer;
use App\Services\Connectors\OperationCatalog;
use RuntimeException;

/**
 * Safe agent test harness. LIVE mode stays gated by settings + config.
 */
final class AgentPlaygroundService
{
    public const MODE_MOCK = 'MOCK';

    public const MODE_DRY_RUN = 'DRY_RUN';

    public const MODE_SANDBOX = 'SANDBOX';

    public const MODE_LIVE = 'LIVE';

    public function __construct(
        private readonly InstructionAnalyzer $analyzer,
        private readonly ConfidenceEvaluator $confidence,
        private readonly ExecutionPolicyService $policy,
        private readonly EmergencyControlService $emergency,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function run(Admin $admin, Agent $agent, string $instruction, string $mode): array
    {
        $mode = strtoupper(trim($mode));
        if (! in_array($mode, [self::MODE_MOCK, self::MODE_DRY_RUN, self::MODE_SANDBOX, self::MODE_LIVE], true)) {
            throw new RuntimeException('Unknown playground mode.');
        }

        if ($mode === self::MODE_LIVE) {
            if (! config('gekko.allow_live_connectors')) {
                throw new RuntimeException('Live playground is disabled by platform configuration.');
            }
            if (getSetting('agent-playground-live-enabled', '0') !== '1') {
                throw new RuntimeException('Live playground is disabled in Settings (agent-playground-live-enabled).');
            }
        }

        $tenant = $agent->tenant;
        if ($tenant === null) {
            throw new RuntimeException('Playground requires an agent bound to an SBU.');
        }

        $emergency = $this->emergency->evaluate($agent->organization, $tenant, $agent, true, false, false);
        if ($emergency['blocked'] && $mode === self::MODE_LIVE) {
            throw new RuntimeException(implode(' ', $emergency['reasons']));
        }

        $definitions = [];
        foreach (OperationCatalog::definitions() as $definition) {
            $definitions[$definition->name] = [
                'required' => $definition->requiredFields,
                'read_only' => $definition->readOnly,
            ];
        }

        $analysis = $this->analyzer->analyze([
            'instruction' => $instruction,
            'draft_parameters' => [],
            'draft_intent' => null,
            'reference_at' => now()->toIso8601String(),
            'timezone' => $tenant->timezone ?: 'Asia/Manila',
            'operations' => $definitions,
            'has_open_draft' => false,
            'knowledge' => [],
        ]);

        $score = $this->confidence->evaluate($analysis, [
            'knowledge_hits' => 0,
            'tool_unavailable' => false,
        ]);

        $meta = [
            'risk' => 'medium',
            'read_only' => (bool) ($definitions[$analysis->intent ?? '']['read_only'] ?? false),
            'approval_required' => true,
        ];
        if (is_string($analysis->intent) && $analysis->intent !== '') {
            foreach (OperationCatalog::definitions() as $definition) {
                if ($definition->name === $analysis->intent) {
                    $meta['risk'] = $definition->risk;
                    $meta['read_only'] = $definition->readOnly;
                    $meta['approval_required'] = $definition->approvalRequired;
                    break;
                }
            }
        }

        $decision = null;
        if ($mode !== self::MODE_MOCK) {
            $decision = $this->policy->decide($admin, $tenant, $analysis, $meta, $score, $agent);
        }

        return [
            'mode' => $mode,
            'side_effects' => false,
            'note' => match ($mode) {
                self::MODE_MOCK => 'Analysis only. No policy evaluation and no connector call.',
                self::MODE_DRY_RUN => 'Policy evaluated. No connector write was performed.',
                self::MODE_SANDBOX => 'Sandbox mode. Connector writes remain simulated; nothing was committed live.',
                self::MODE_LIVE => 'Live mode is gated. This harness still does not auto-execute writes from the playground.',
                default => '',
            },
            'analysis' => [
                'intent' => $analysis->intent,
                'parameters' => $analysis->parameters,
                'missing_fields' => $analysis->missingFields,
                'ambiguities' => $analysis->ambiguities,
                'supported' => $analysis->supported,
                'prompt_injection_detected' => $analysis->promptInjectionDetected,
            ],
            'confidence' => $score,
            'policy' => $decision,
            'emergency' => $emergency,
            'agent' => [
                'id' => $agent->id,
                'name' => $agent->name,
                'autonomy_level' => $agent->autonomy_level,
                'status' => $agent->status,
            ],
        ];
    }
}
