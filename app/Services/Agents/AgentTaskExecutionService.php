<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\AgentTask;
use App\Models\AgentTaskAttempt;
use App\Models\AiConversation;
use App\Services\Operations\InstructionPipeline;
use RuntimeException;

/**
 * Executes a running task. For USER_REQUEST tasks with a conversation, reuses InstructionPipeline.
 * Does not invent connector success — syncs from real operation outcomes.
 */
final class AgentTaskExecutionService
{
    public function __construct(
        private readonly AgentOrchestrator $orchestrator,
        private readonly TaskStateMachine $states,
        private readonly InstructionPipeline $pipeline,
    ) {}

    public function process(AgentTask $task): AgentTask
    {
        $attempt = new AgentTaskAttempt();
        $attempt->task_id = $task->id;
        $attempt->attempt_number = max(1, (int) $task->attempt_count);
        $attempt->status = 'running';
        $attempt->input_snapshot = $task->structured_input;
        $attempt->started_at = now();
        $attempt->save();

        if ($task->assigned_agent_id) {
            $agent = $task->assignedAgent;
            if (! $agent || ! $agent->canAcceptNewExecutions()) {
                throw new RuntimeException('Assigned agent cannot execute tasks.');
            }
        }

        // Delegated / system tasks without a conversation stay planned until a later phase wires tools.
        if ($task->task_type === AgentTask::TYPE_AGENT_DELEGATED_TASK && ! $task->conversation_id) {
            $task->structured_output = [
                'result' => 'accepted',
                'note' => 'Delegated task recorded. Tool execution requires conversation or Phase 3+ scheduler wiring.',
            ];
            $attempt->status = 'completed';
            $attempt->output_snapshot = $task->structured_output;
            $attempt->completed_at = now();
            $attempt->save();
            $this->states->transition($task, AgentTask::STATUS_COMPLETED, 'Delegated task acknowledged without side effects.');

            return $task->fresh();
        }

        // Only invoke InstructionPipeline when explicitly requested. Workspace-created tasks
        // already ran the pipeline synchronously and set execute_pipeline=false.
        $shouldRunPipeline = ($task->structured_input['execute_pipeline'] ?? false) === true
            && $task->conversation_id
            && is_string($task->structured_input['instruction'] ?? null);
        if ($shouldRunPipeline) {
            return $this->runInstruction($task, $attempt);
        }

        if ($task->operation_request_id) {
            $operation = $task->operationRequest;
            if ($operation) {
                $synced = $this->orchestrator->syncFromOperation($task, $operation);
                $attempt->status = 'synced';
                $attempt->output_snapshot = ['operation_id' => $operation->id, 'operation_status' => $operation->status];
                $attempt->completed_at = now();
                $attempt->save();

                return $synced;
            }
        }

        // Default: mark completed as a tracked no-op plan when no executable instruction is present.
        $task->structured_output = [
            'result' => 'no_executable_instruction',
            'objective' => $task->objective,
        ];
        $attempt->status = 'completed';
        $attempt->output_snapshot = $task->structured_output;
        $attempt->completed_at = now();
        $attempt->save();
        $this->states->transition($task, AgentTask::STATUS_COMPLETED, 'No executable instruction; task closed without side effects.');

        return $task->fresh();
    }

    private function runInstruction(AgentTask $task, AgentTaskAttempt $attempt): AgentTask
    {
        $conversation = AiConversation::query()->with('tenant')->find($task->conversation_id);
        if (! $conversation instanceof AiConversation) {
            throw new RuntimeException('Conversation missing for task.');
        }

        $admin = Admin::query()->find($task->requested_by_admin_id);
        if (! $admin instanceof Admin) {
            throw new RuntimeException('Requesting administrator missing for task.');
        }

        // Avoid duplicate connector writes when a completed operation is already linked.
        if ($task->operationRequest && $task->operationRequest->status === 'completed') {
            $attempt->status = 'skipped_duplicate';
            $attempt->output_snapshot = ['operation_id' => $task->operation_request_id];
            $attempt->completed_at = now();
            $attempt->save();
            $this->states->transition($task, AgentTask::STATUS_COMPLETED, 'Skipped: linked operation already completed.');

            return $task->fresh();
        }

        $instruction = (string) $task->structured_input['instruction'];
        $operation = $this->pipeline->handle($conversation, $admin, $instruction, []);
        $this->orchestrator->attachOperation($task, $operation);
        $synced = $this->orchestrator->syncFromOperation($task->fresh(), $operation->fresh());

        $attempt->status = 'completed';
        $attempt->output_snapshot = [
            'operation_id' => $operation->id,
            'operation_status' => $operation->status,
        ];
        $attempt->completed_at = now();
        $attempt->save();

        return $synced;
    }
}
