<?php

namespace Tests\Unit;

use App\Exceptions\IllegalTransitionException;
use App\Models\AgentTask;
use App\Models\Organization;
use App\Services\Agents\TaskStateMachine;
use Tests\PlatformTestCase;

class TaskStateMachineTest extends PlatformTestCase
{
    public function test_valid_and_invalid_transitions(): void
    {
        $machine = app(TaskStateMachine::class);
        $this->assertTrue($machine->canTransition(AgentTask::STATUS_PENDING, AgentTask::STATUS_QUEUED));
        $this->assertFalse($machine->canTransition(AgentTask::STATUS_COMPLETED, AgentTask::STATUS_RUNNING));

        $org = Organization::query()->create([
            'name' => 'Org',
            'slug' => 'task-sm-org',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('task-sm-sbu');
        $tenant->organization_id = $org->id;
        $tenant->save();

        $task = new AgentTask();
        $task->organization_id = $org->id;
        $task->tenant_id = $tenant->id;
        $task->task_type = AgentTask::TYPE_SYSTEM_TASK;
        $task->objective = 'Test transitions';
        $task->status = AgentTask::STATUS_PENDING;
        $task->correlation_id = (string) \Illuminate\Support\Str::uuid();
        $task->save();
        $task->root_task_id = $task->id;
        $task->save();

        $machine->transition($task, AgentTask::STATUS_QUEUED, 'queued');
        $this->assertSame(AgentTask::STATUS_QUEUED, $task->fresh()->status);
        $this->assertSame(1, $task->events()->count());

        $this->expectException(IllegalTransitionException::class);
        $machine->transition($task->fresh(), AgentTask::STATUS_COMPLETED, 'illegal');
    }
}
