<?php

namespace Tests\Feature;

use App\Jobs\ProcessAgentTaskJob;
use App\Models\Agent;
use App\Models\AgentTask;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Agents\AgentDelegationService;
use App\Services\Agents\AgentOrchestrator;
use App\Services\Agents\AgentService;
use Illuminate\Support\Facades\Queue;
use Tests\PlatformTestCase;

class AgentTaskOrchestrationTest extends PlatformTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Setting::query()->updateOrCreate(
            ['setting_slug' => 'agents-enabled'],
            [
                'setting_name' => 'Agent management module',
                'setting_value' => '1',
                'setting_group' => 'ai',
                'input_type' => 'boolean',
                'sort_order' => 80,
            ],
        );
        clearSettingsCache();
    }

    public function test_idempotent_task_create_and_queue(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$org, $tenant] = $this->orgTenant('idem-sbu');

        $orchestrator = app(AgentOrchestrator::class);
        $first = $orchestrator->createUserTask(
            $tenant,
            $admin,
            'Prepare daily report',
            ['execute_pipeline' => false],
            null,
            null,
            'idem-key-1',
        );
        $second = $orchestrator->createUserTask(
            $tenant,
            $admin,
            'Prepare daily report again',
            ['execute_pipeline' => false],
            null,
            null,
            'idem-key-1',
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, AgentTask::query()->count());

        $orchestrator->queue($first, $admin);
        Queue::assertPushedOn('agent-normal', ProcessAgentTaskJob::class);
    }

    public function test_retry_does_not_duplicate_completed_operation_link(): void
    {
        $admin = $this->makeAdmin();
        [$org, $tenant] = $this->orgTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Create a booking for Maria Santos from 2027-12-15 to 2027-12-17 for six guests. Email maria.santos@example.test mobile 09171234567.',
        ])->assertRedirect();

        $operation = $conversation->operations()->firstOrFail();
        $this->assertNotNull($operation->task_id);
        $task = AgentTask::query()->findOrFail($operation->task_id);

        $approval = $operation->approvals()->where('status', 'pending')->firstOrFail();
        $this->post('/admin/approvals/'.$approval->id.'/approve', ['reason' => 'ok'])->assertRedirect();
        $operation->refresh();
        $this->assertSame('completed', $operation->status);

        $task->status = AgentTask::STATUS_FAILED;
        $task->attempt_count = 1;
        $task->completed_at = null;
        $task->save();

        $retried = app(AgentOrchestrator::class)->retry($task->fresh(), $admin);
        $this->assertSame(AgentTask::STATUS_COMPLETED, $retried->status);
        $this->assertSame(1, $conversation->operations()->where('status', 'completed')->count());
    }

    public function test_delegation_does_not_transfer_permissions_and_blocks_cycles(): void
    {
        $admin = $this->makeAdmin();
        [$org, $tenant] = $this->orgTenant('deleg-sbu');
        $agents = app(AgentService::class);

        $manager = $agents->create($admin, $org, [
            'tenant_id' => $tenant->id,
            'name' => 'Manager Agent',
            'autonomy_level' => 4,
        ]);
        $childAgent = $agents->create($admin, $org, [
            'tenant_id' => $tenant->id,
            'name' => 'Worker Agent',
            'autonomy_level' => 3,
        ]);
        $agents->setStatus($admin, $manager, Agent::STATUS_ACTIVE);
        $agents->setStatus($admin, $childAgent, Agent::STATUS_ACTIVE);

        $parent = app(AgentOrchestrator::class)->createUserTask(
            $tenant,
            $admin,
            'Parent coordination',
            [],
            null,
            $manager->fresh(),
        );
        $parent->assigned_agent_id = $manager->id;
        $parent->save();

        $delegated = app(AgentDelegationService::class)->delegate($parent, [
            'assigned_agent_id' => $childAgent->id,
            'objective' => 'Check stock levels',
            'required_output_schema' => 'inventory_result_v1',
            'idempotency_key' => 'deleg-1',
        ], $admin);

        $this->assertSame(AgentTask::TYPE_AGENT_DELEGATED_TASK, $delegated->task_type);
        $this->assertSame($parent->id, $delegated->parent_task_id);
        $this->assertSame([], $delegated->structured_input['inherited_permissions']);
        $this->assertSame(1, (int) $delegated->delegation_depth);

        $same = app(AgentDelegationService::class)->delegate($parent, [
            'assigned_agent_id' => $childAgent->id,
            'objective' => 'Check stock levels again',
            'idempotency_key' => 'deleg-1',
        ], $admin);
        $this->assertSame($delegated->id, $same->id);

        $this->expectException(\RuntimeException::class);
        app(AgentDelegationService::class)->delegate($delegated, [
            'assigned_agent_id' => $manager->id,
            'objective' => 'Cycle back',
        ], $admin);
    }

    public function test_admin_task_index_and_api(): void
    {
        $admin = $this->makeAdmin();
        [$org, $tenant] = $this->orgTenant('api-task-sbu');
        $task = app(AgentOrchestrator::class)->createUserTask($tenant, $admin, 'API visible task');

        $this->actingAs($admin, 'admin')
            ->get('/admin/tasks')
            ->assertOk()
            ->assertSee('API visible task');

        $token = $this->tokenFor($admin);
        $this->withToken($token)
            ->getJson('/api/v1/tasks')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['id' => $task->id]);

        $this->withToken($token)
            ->postJson('/api/v1/tasks', [
                'tenant_id' => $tenant->id,
                'objective' => 'Created via API',
                'idempotency_key' => 'api-task-1',
                'queue' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.task.objective', 'Created via API');
    }

    /**
     * @return array{0: Organization, 1: \App\Models\Tenant}
     */
    private function orgTenant(string $slug, bool $withOperations = false): array
    {
        $org = Organization::query()->create([
            'name' => 'Org '.$slug,
            'slug' => 'org-'.$slug,
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant($slug, $withOperations);
        $tenant->organization_id = $org->id;
        $tenant->save();

        return [$org, $tenant];
    }

    private function tokenFor(\App\Models\Admin $admin): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'secret1',
        ])->assertOk()->json('data.access_token');
    }
}
