<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\Agents\ExecutionPolicyService;
use App\Services\Ai\AnalysisResult;
use App\Services\Ai\ConfidenceEvaluator;
use App\Services\Ai\InstructionAnalyzer;
use Tests\PlatformTestCase;

class ExecutionPolicyServiceTest extends PlatformTestCase
{
    public function test_disabled_agent_is_denied(): void
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'Org',
            'slug' => 'policy-org',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('policy-sbu', true);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $agent = new Agent();
        $agent->organization_id = $org->id;
        $agent->tenant_id = $tenant->id;
        $agent->name = 'Denied';
        $agent->slug = 'denied';
        $agent->autonomy_level = 3;
        $agent->status = Agent::STATUS_DISABLED;
        $agent->save();

        $analysis = app(InstructionAnalyzer::class)->analyze([
            'instruction' => 'Create a booking for Maria Santos from 2027-12-15 to 2027-12-17 for six guests. Email maria@example.test mobile 09171234567.',
            'draft_parameters' => [],
            'draft_intent' => null,
            'reference_at' => '2026-11-30T10:00:00+08:00',
            'timezone' => 'Asia/Manila',
            'operations' => [],
            'has_open_draft' => false,
            'knowledge' => [],
        ]);
        $score = app(ConfidenceEvaluator::class)->evaluate($analysis, false);
        $decision = app(ExecutionPolicyService::class)->decide(
            $admin,
            $tenant,
            $analysis,
            ['risk' => 'medium', 'read_only' => false, 'approval_required' => true],
            $score,
            $agent,
        );

        $this->assertSame('DENY', $decision['decision']);
        $this->assertFalse($decision['authorized']);
    }

    public function test_observer_cannot_auto_execute_writes(): void
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'Org',
            'slug' => 'policy-org-2',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = Tenant::query()->findOrFail($this->makeTenant('policy-sbu-2', true)->id);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $agent = new Agent();
        $agent->organization_id = $org->id;
        $agent->tenant_id = $tenant->id;
        $agent->name = 'Observer';
        $agent->slug = 'observer';
        $agent->autonomy_level = Agent::AUTONOMY_OBSERVER;
        $agent->status = Agent::STATUS_ACTIVE;
        $agent->save();

        $analysis = new AnalysisResult(
            intent: 'booking.create',
            parameters: ['name' => 'Maria', 'arrival' => '2027-12-15', 'departure' => '2027-12-17', 'guests' => 6],
            missingFields: [],
            ambiguities: [],
            candidateOperations: ['booking.create'],
            requiresValidation: true,
            supported: true,
            extractionConsistent: true,
            cancelDraft: false,
            promptInjectionDetected: false,
            isQuestion: false,
            analyzer: 'deterministic',
        );
        $decision = app(ExecutionPolicyService::class)->decide(
            $admin,
            $tenant,
            $analysis,
            ['risk' => 'medium', 'read_only' => false, 'approval_required' => false],
            ['understanding_confidence' => 0.95, 'calibrated' => true],
            $agent,
        );

        $this->assertFalse($decision['auto_execute_write']);
        $this->assertTrue($decision['requires_approval']);
    }
}
