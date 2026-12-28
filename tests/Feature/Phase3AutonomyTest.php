<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentSchedule;
use App\Models\AgentScheduleRun;
use App\Models\AiApproval;
use App\Models\AiConversation;
use App\Models\AiOperationRequest;
use App\Models\EmergencyControlEvent;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\TenantConnector;
use App\Services\Agents\AgentScheduleRunner;
use App\Services\Agents\ApprovalWorkflowService;
use App\Services\Agents\BusinessEventService;
use App\Services\Agents\EmergencyControlService;
use App\Services\Agents\ExecutionPolicyService;
use App\Services\Ai\ConfidenceEvaluator;
use App\Services\Ai\InstructionAnalyzer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\PlatformTestCase;

class Phase3AutonomyTest extends PlatformTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'agents-enabled' => '1',
            'agent-schedules-enabled' => '1',
            'business-events-enabled' => '1',
            'agent-playground-live-enabled' => '0',
        ] as $slug => $value) {
            Setting::query()->updateOrCreate(
                ['setting_slug' => $slug],
                [
                    'setting_name' => $slug,
                    'setting_value' => $value,
                    'setting_group' => 'ai',
                    'input_type' => 'boolean',
                    'sort_order' => 80,
                ],
            );
        }
        clearSettingsCache();
    }

    public function test_emergency_stop_blocks_execution_policy(): void
    {
        [$admin, $tenant, $agent] = $this->seedAgent();
        app(EmergencyControlService::class)->activate(
            $admin,
            EmergencyControlEvent::TYPE_READ_ONLY,
            'Freeze writes',
            'organization',
            $agent->organization_id,
            $tenant->id,
            null,
        );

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
        $score = app(ConfidenceEvaluator::class)->evaluate($analysis);
        $decision = app(ExecutionPolicyService::class)->decide(
            $admin,
            $tenant,
            $analysis,
            ['risk' => 'medium', 'read_only' => false, 'approval_required' => true],
            $score,
            $agent,
        );

        $this->assertSame('DENY', $decision['decision']);
        $this->assertStringContainsString('read-only', strtolower($decision['deny_reason']));
    }

    public function test_high_risk_never_auto_executes_even_with_high_confidence(): void
    {
        [$admin, $tenant, $agent] = $this->seedAgent();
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
        $score = [
            'understanding_confidence' => 0.99,
            'extraction_confidence' => 0.99,
            'calibrated' => true,
            'method' => 'forced',
        ];
        $decision = app(ExecutionPolicyService::class)->decide(
            $admin,
            $tenant,
            $analysis,
            ['risk' => 'high', 'read_only' => false, 'approval_required' => false],
            $score,
            $agent,
        );

        $this->assertFalse($decision['auto_execute_write']);
        $this->assertTrue($decision['requires_approval']);
    }

    public function test_critical_approval_requires_two_steps(): void
    {
        [$admin, $tenant] = [$this->makeAdmin(), $this->makeTenant('approval-sbu', true)];
        $conversation = new AiConversation;
        $conversation->tenant_id = $tenant->id;
        $conversation->user_id = $admin->id;
        $conversation->title = 'Approval test';
        $conversation->status = 'open';
        $conversation->save();

        $operation = new AiOperationRequest;
        $operation->tenant_id = $tenant->id;
        $operation->conversation_id = $conversation->id;
        $operation->initiated_by = $admin->id;
        $operation->original_instruction = 'Critical write';
        $operation->intent = 'booking.cancel';
        $operation->parameters = ['booking_id' => 'B-1'];
        $operation->parameter_hash = hash('sha256', 'x');
        $operation->status = 'awaiting_approval';
        $operation->risk_level = 'critical';
        $operation->correlation_id = (string) Str::uuid();
        $operation->save();

        $approval = new AiApproval;
        $approval->tenant_id = $tenant->id;
        $approval->operation_request_id = $operation->id;
        $approval->requested_by = $admin->id;
        $approval->status = 'pending';
        $approval->risk_level = 'critical';
        $approval->parameter_hash = $operation->parameter_hash;
        $approval->approval_snapshot = ['risk_level' => 'critical'];
        $approval->expires_at = now()->addDay();
        $approval->save();

        $workflow = app(ApprovalWorkflowService::class);
        $workflow->ensureSteps($approval);
        $this->assertSame(2, (int) $approval->fresh()->required_steps);

        $complete = $workflow->recordStepDecision($approval->fresh(), $admin, 'approved', 'step 1');
        $this->assertFalse($complete);
        $this->assertSame(1, (int) $approval->fresh()->completed_steps);

        $complete = $workflow->recordStepDecision($approval->fresh(), $admin, 'approved', 'step 2');
        $this->assertTrue($complete);
    }

    public function test_schedule_runner_does_not_double_fire(): void
    {
        Queue::fake();
        [$admin, $tenant, $agent] = $this->seedAgent();
        $agent->status = Agent::STATUS_ACTIVE;
        $agent->save();

        $scheduledFor = CarbonImmutable::now('UTC')->seconds(0);
        $schedule = new AgentSchedule;
        $schedule->organization_id = $agent->organization_id;
        $schedule->tenant_id = $tenant->id;
        $schedule->agent_id = $agent->id;
        $schedule->name = 'Morning digest';
        $schedule->slug = 'morning-digest';
        $schedule->schedule_type = 'cron';
        $schedule->cron_expression = '0 8 * * *';
        $schedule->timezone = 'Asia/Manila';
        $schedule->task_template = ['objective' => 'Summarize overnight bookings'];
        $schedule->overlap_policy = 'skip';
        $schedule->is_active = true;
        $schedule->next_run_at = $scheduledFor;
        $schedule->created_by = $admin->id;
        $schedule->save();

        $runner = app(AgentScheduleRunner::class);
        $first = $runner->runOne($schedule->fresh(), $scheduledFor->addMinute());
        $second = $runner->runOne($schedule->fresh(), $scheduledFor->addMinute());

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(1, AgentScheduleRun::query()->where('schedule_id', $schedule->id)->count());
    }

    public function test_business_event_webhook_rejects_bad_signature(): void
    {
        $tenant = $this->makeTenant('events-sbu', true);
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $connector->encrypted_credentials = ['webhook_secret' => 'test-secret'];
        $connector->save();

        $this->postJson('/api/v1/webhooks/business-events/'.$connector->id, [
            'event_type' => 'booking.created',
            'external_event_id' => 'ext-1',
            'payload' => ['id' => 1],
        ], [
            'X-Gekko-Timestamp' => (string) time(),
            'X-Gekko-Nonce' => (string) Str::uuid(),
            'X-Gekko-Signature' => 'bad',
        ])->assertUnauthorized();
    }

    public function test_business_event_ingest_is_idempotent(): void
    {
        [$admin, $tenant] = [$this->makeAdmin(), $this->makeTenant('events-idem', true)];
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $connector->encrypted_credentials = ['webhook_secret' => 'test-secret'];
        $connector->save();

        $service = app(BusinessEventService::class);
        $first = $service->ingest($tenant, 'booking.created', 'ext-99', ['ok' => true]);
        $second = $service->ingest($tenant, 'booking.created', 'ext-99', ['ok' => true]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('ignored', $first->fresh()->status);
    }

    public function test_playground_mock_does_not_require_live_flag(): void
    {
        [$admin, $tenant, $agent] = $this->seedAgent();
        $agent->status = Agent::STATUS_ACTIVE;
        $agent->save();

        $this->actingAs($admin, 'admin')
            ->post('/admin/agents/'.$agent->id.'/test', [
                'instruction' => 'Check availability for 2027-12-15 to 2027-12-17 for two guests.',
                'mode' => 'MOCK',
            ])
            ->assertOk()
            ->assertSee('MOCK');
    }

    public function test_approval_center_tabs_render(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'admin')
            ->get('/admin/approvals?tab=pending')
            ->assertOk()
            ->assertSee('Approval Center');
    }

    public function test_emergency_ui_renders_for_superadmin(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'admin')
            ->get('/admin/emergency')
            ->assertOk()
            ->assertSee('Emergency controls');
    }

    /**
     * @return array{0: Admin, 1: Tenant, 2: Agent}
     */
    private function seedAgent(): array
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'Org '.Str::random(4),
            'slug' => 'org-'.Str::lower(Str::random(6)),
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('sbu-'.Str::lower(Str::random(5)), true);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $agent = new Agent;
        $agent->organization_id = $org->id;
        $agent->tenant_id = $tenant->id;
        $agent->name = 'Phase3 Agent';
        $agent->slug = 'phase3-'.Str::lower(Str::random(4));
        $agent->autonomy_level = Agent::AUTONOMY_OPERATOR;
        $agent->status = Agent::STATUS_ACTIVE;
        $agent->timezone = 'Asia/Manila';
        $agent->created_by = $admin->id;
        $agent->save();

        return [$admin, $tenant, $agent];
    }
}
