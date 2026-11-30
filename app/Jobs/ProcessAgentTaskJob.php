<?php

namespace App\Jobs;

use App\Models\AgentTask;
use App\Services\Agents\AgentOrchestrator;
use App\Services\Agents\AgentTaskExecutionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one queued agent task.
 * Uses the database queue by default; workers should listen on agent-* queues.
 */
class ProcessAgentTaskJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly string $taskId) {}

    public function handle(AgentOrchestrator $orchestrator, AgentTaskExecutionService $execution): void
    {
        $task = AgentTask::query()->with(['tenant', 'assignedAgent', 'conversation'])->find($this->taskId);
        if (! $task instanceof AgentTask) {
            return;
        }
        if ($task->isTerminal()) {
            return;
        }
        if ($task->status !== AgentTask::STATUS_QUEUED && $task->status !== AgentTask::STATUS_RETRYING) {
            return;
        }

        try {
            $orchestrator->markRunning($task);
            $execution->process($task->fresh());
        } catch (Throwable $exception) {
            Log::warning('agent_task.failed', [
                'task_id' => $this->taskId,
                'message' => $exception->getMessage(),
            ]);
            $orchestrator->markFailed($task->fresh(), $exception->getMessage());
            throw $exception;
        }
    }
}
