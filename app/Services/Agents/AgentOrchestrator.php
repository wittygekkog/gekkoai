<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Jobs\ProcessAgentTaskJob;
use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentTask;
use App\Models\AgentTaskAttempt;
use App\Models\AiConversation;
use App\Models\AiOperationRequest;
use App\Models\Tenant;
use App\Services\AccessService;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates and advances agent tasks. Laravel remains the execution authority.
 */
final class AgentOrchestrator
{
    public function __construct(
        private readonly TaskStateMachine $states,
        private readonly AgentRouter $router,
        private readonly AgentDelegationService $delegation,
        private readonly AccessService $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function createUserTask(
        Tenant $tenant,
        Admin $admin,
        string $objective,
        array $input = [],
        ?AiConversation $conversation = null,
        ?Agent $agent = null,
        ?string $idempotencyKey = null,
        string $priority = 'normal',
    ): AgentTask {
        $this->access->assert($admin, $tenant, 'ai.chat.use');

        if ($idempotencyKey) {
            $existing = AgentTask::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing instanceof AgentTask) {
                return $existing;
            }
        }

        $assigned = $agent;
        if (! $assigned instanceof Agent && $conversation?->agent_id) {
            $assigned = Agent::query()->find($conversation->agent_id);
        }
        if (! $assigned instanceof Agent) {
            $assigned = $this->router->resolve($tenant, [
                'intent' => $input['intent'] ?? null,
                'role_key' => $input['role_key'] ?? null,
            ]);
        }

        if ($assigned instanceof Agent && ! $assigned->canAcceptNewExecutions()) {
            throw new RuntimeException('The selected agent cannot accept new tasks.');
        }

        return DB::transaction(function () use ($tenant, $admin, $objective, $input, $conversation, $assigned, $idempotencyKey, $priority): AgentTask {
            $task = new AgentTask();
            $task->organization_id = $tenant->organization_id;
            $task->tenant_id = $tenant->id;
            $task->assigned_agent_id = $assigned?->id;
            $task->requested_by_admin_id = $admin->id;
            $task->conversation_id = $conversation?->id;
            $task->task_type = AgentTask::TYPE_USER_REQUEST;
            $task->objective = $objective;
            $task->structured_input = $input;
            $task->status = AgentTask::STATUS_PENDING;
            $task->priority = $priority;
            $task->correlation_id = (string) ($input['correlation_id'] ?? Str::uuid());
            $task->idempotency_key = $idempotencyKey;
            $task->max_attempts = 3;
            $task->delegation_depth = 0;
            $task->save();
            $task->root_task_id = $task->id;
            $task->save();

            $this->states->record($task, null, AgentTask::STATUS_PENDING, 'User task created.', $admin, $assigned);
            $this->audit->log($tenant->id, $admin->id, 'agent_task.created', 'agent_task', $task->id, $task->correlation_id, [
                'task_type' => $task->task_type,
                'agent_id' => $assigned?->id,
            ]);

            return $task->fresh();
        });
    }

    public function queue(AgentTask $task, ?Admin $admin = null): AgentTask
    {
        if ($task->isTerminal()) {
            throw new RuntimeException('Terminal tasks cannot be queued.');
        }

        DB::transaction(function () use ($task, $admin): void {
            $locked = AgentTask::query()->lockForUpdate()->findOrFail($task->id);
            if ($locked->status === AgentTask::STATUS_QUEUED || $locked->status === AgentTask::STATUS_RUNNING) {
                return;
            }
            $this->states->transition($locked, AgentTask::STATUS_QUEUED, 'Task queued for processing.', $admin);
        });

        $fresh = $task->fresh();
        ProcessAgentTaskJob::dispatch($fresh->id)->onQueue($this->queueName($fresh));

        return $fresh;
    }

    /**
     * Record a task for an operation that already ran through InstructionPipeline (no re-queue).
     */
    public function recordFromOperation(
        AiConversation $conversation,
        Admin $admin,
        AiOperationRequest $operation,
        string $objective,
    ): AgentTask {
        if (is_string($operation->task_id) && $operation->task_id !== '') {
            $existing = AgentTask::query()->find($operation->task_id);
            if ($existing instanceof AgentTask) {
                return $this->syncFromOperation($existing, $operation);
            }
        }

        $open = AgentTask::query()
            ->where('conversation_id', $conversation->id)
            ->where('operation_request_id', $operation->id)
            ->first();
        if ($open instanceof AgentTask) {
            return $this->syncFromOperation($open, $operation);
        }

        $agent = $operation->agent_id
            ? Agent::query()->find($operation->agent_id)
            : ($conversation->agent_id ? Agent::query()->find($conversation->agent_id) : null);

        $task = new AgentTask();
        $task->organization_id = $conversation->tenant->organization_id;
        $task->tenant_id = $conversation->tenant_id;
        $task->assigned_agent_id = $agent?->id;
        $task->requested_by_admin_id = $admin->id;
        $task->conversation_id = $conversation->id;
        $task->operation_request_id = $operation->id;
        $task->task_type = AgentTask::TYPE_USER_REQUEST;
        $task->objective = $objective !== '' ? $objective : (string) ($operation->original_instruction ?: 'Operation '.$operation->id);
        $task->structured_input = [
            'instruction' => $operation->original_instruction,
            'intent' => $operation->intent,
            'execute_pipeline' => false,
        ];
        $task->status = AgentTask::STATUS_RUNNING;
        $task->priority = 'normal';
        $task->confidence = $operation->confidence_score;
        $task->risk_level = $operation->risk_level;
        $task->correlation_id = $operation->correlation_id;
        $task->attempt_count = 1;
        $task->max_attempts = 3;
        $task->delegation_depth = 0;
        $task->started_at = now();
        $task->save();
        $task->root_task_id = $task->id;
        $task->save();

        $operation->task_id = $task->id;
        $operation->save();

        $this->states->record($task, null, AgentTask::STATUS_RUNNING, 'Task linked to operation '.$operation->id, $admin, $agent);

        return $this->syncFromOperation($task->fresh(), $operation);
    }

    /**
     * Attach a connector operation to the task without claiming the operation succeeded.
     */
    public function attachOperation(AgentTask $task, AiOperationRequest $operation): AgentTask
    {
        $task->operation_request_id = $operation->id;
        $task->save();
        $operation->task_id = $task->id;
        $operation->save();
        $this->states->record($task, $task->status, $task->status, 'Linked operation '.$operation->id, null, null, [
            'operation_request_id' => $operation->id,
            'operation_status' => $operation->status,
        ]);

        return $task->fresh();
    }

    public function syncFromOperation(AgentTask $task, AiOperationRequest $operation): AgentTask
    {
        $map = [
            'awaiting_clarification' => AgentTask::STATUS_WAITING_FOR_CLARIFICATION,
            'awaiting_approval' => AgentTask::STATUS_WAITING_FOR_APPROVAL,
            'completed' => AgentTask::STATUS_COMPLETED,
            'failed' => AgentTask::STATUS_FAILED,
            'escalated' => AgentTask::STATUS_ESCALATED,
            'cancelled' => AgentTask::STATUS_CANCELLED,
            'ready' => AgentTask::STATUS_RUNNING,
            'executing' => AgentTask::STATUS_RUNNING,
            'analyzing' => AgentTask::STATUS_RUNNING,
            'planning' => AgentTask::STATUS_RUNNING,
            'validating' => AgentTask::STATUS_RUNNING,
        ];

        $target = $map[$operation->status] ?? null;
        if ($target === null || $task->status === $target) {
            $task->operation_request_id = $operation->id;
            $task->confidence = $operation->confidence_score;
            $task->risk_level = $operation->risk_level;
            $task->save();

            return $task;
        }

        if ($this->states->canTransition($task->status, $target)) {
            $this->states->transition($task, $target, 'Synced from operation status '.$operation->status);
        }

        $task->operation_request_id = $operation->id;
        $task->confidence = $operation->confidence_score;
        $task->risk_level = $operation->risk_level;
        if ($operation->status === 'completed') {
            $task->structured_output = [
                'operation_id' => $operation->id,
                'intent' => $operation->intent,
                'parameters' => $operation->parameters,
                'status' => $operation->status,
            ];
        }
        $task->save();

        return $task->fresh();
    }

    public function cancel(AgentTask $task, Admin $admin, string $reason = 'Cancelled by administrator.'): AgentTask
    {
        $this->access->assert($admin, $task->tenant, 'ai.operations.execute');
        if ($task->isTerminal()) {
            throw new RuntimeException('Task is already terminal.');
        }
        if (! $this->states->canTransition($task->status, AgentTask::STATUS_CANCELLED)) {
            throw new RuntimeException('Task cannot be cancelled from '.$task->status.'.');
        }
        $this->states->transition($task, AgentTask::STATUS_CANCELLED, $reason, $admin);
        $this->cancelChildren($task, $admin, $reason);

        return $task->fresh();
    }

    /**
     * Retry a failed task. Does not re-run completed connector operations.
     */
    public function retry(AgentTask $task, Admin $admin): AgentTask
    {
        $this->access->assert($admin, $task->tenant, 'ai.operations.retry');
        if ($task->status !== AgentTask::STATUS_FAILED && $task->status !== AgentTask::STATUS_PARTIALLY_COMPLETED) {
            throw new RuntimeException('Only failed or partially completed tasks can be retried.');
        }
        if ($task->attempt_count >= $task->max_attempts) {
            throw new RuntimeException('Maximum attempts reached.');
        }

        // Guard: if a linked operation already completed successfully, do not duplicate the write.
        if ($task->operation_request_id) {
            $operation = AiOperationRequest::query()->find($task->operation_request_id);
            if ($operation instanceof AiOperationRequest && $operation->status === 'completed') {
                $this->states->transition($task, AgentTask::STATUS_COMPLETED, 'Retry skipped: linked operation already completed.', $admin);

                return $task->fresh();
            }
        }

        $this->states->transition($task, AgentTask::STATUS_RETRYING, 'Retry requested.', $admin);
        $task->attempt_count = (int) $task->attempt_count + 1;
        $task->error_details = null;
        $task->completed_at = null;
        $task->save();

        $attempt = new AgentTaskAttempt();
        $attempt->task_id = $task->id;
        $attempt->attempt_number = (int) $task->attempt_count;
        $attempt->status = 'retry_requested';
        $attempt->input_snapshot = $task->structured_input;
        $attempt->started_at = now();
        $attempt->save();

        return $this->queue($task->fresh(), $admin);
    }

    public function reassign(AgentTask $task, Admin $admin, Agent $agent): AgentTask
    {
        $this->access->assert($admin, $task->tenant, 'ai.agents.manage');
        if ($agent->tenant_id !== null && $agent->tenant_id !== $task->tenant_id) {
            throw new RuntimeException('Agent is not authorized for this SBU.');
        }
        if (! $agent->canAcceptNewExecutions()) {
            throw new RuntimeException('Agent cannot accept tasks.');
        }
        if ($task->isTerminal()) {
            throw new RuntimeException('Terminal tasks cannot be reassigned.');
        }

        $task->assigned_agent_id = $agent->id;
        $task->save();
        $this->states->record($task, $task->status, $task->status, 'Reassigned to '.$agent->name, $admin, $agent);

        return $task->fresh();
    }

    public function escalate(AgentTask $task, Admin $admin, string $reason): AgentTask
    {
        $this->access->assert($admin, $task->tenant, 'ai.escalations.resolve');
        if (! $this->states->canTransition($task->status, AgentTask::STATUS_ESCALATED)) {
            throw new RuntimeException('Task cannot be escalated from '.$task->status.'.');
        }
        $this->states->transition($task, AgentTask::STATUS_ESCALATED, $reason, $admin);

        return $task->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function delegate(AgentTask $parent, array $payload, ?Admin $admin = null): AgentTask
    {
        $child = $this->delegation->delegate($parent, $payload, $admin);
        if (($payload['queue'] ?? true) === true) {
            $this->queue($child, $admin);
        }

        return $child;
    }

    public function markRunning(AgentTask $task): AgentTask
    {
        $this->states->transition($task, AgentTask::STATUS_RUNNING, 'Worker started processing.');
        $task->attempt_count = max(1, (int) $task->attempt_count);
        $task->save();

        return $task->fresh();
    }

    public function markFailed(AgentTask $task, string $error): AgentTask
    {
        $task->error_details = $error;
        $task->save();
        if ($this->states->canTransition($task->status, AgentTask::STATUS_FAILED)) {
            $this->states->transition($task, AgentTask::STATUS_FAILED, $error);
        }

        return $task->fresh();
    }

    private function cancelChildren(AgentTask $parent, Admin $admin, string $reason): void
    {
        $children = AgentTask::query()
            ->where('parent_task_id', $parent->id)
            ->whereNotIn('status', AgentTask::TERMINAL_STATUSES)
            ->get();
        foreach ($children as $child) {
            if ($this->states->canTransition($child->status, AgentTask::STATUS_CANCELLED)) {
                $this->states->transition($child, AgentTask::STATUS_CANCELLED, 'Cancelled with parent: '.$reason, $admin);
                $this->cancelChildren($child, $admin, $reason);
            }
        }
    }

    private function queueName(AgentTask $task): string
    {
        return match ($task->priority) {
            'high', 'critical' => 'agent-high-priority',
            'low' => 'agent-low-priority',
            default => 'agent-normal',
        };
    }
}
