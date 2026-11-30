<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates child tasks with independent authorization.
 * Parent agents never transfer their permissions to children.
 */
final class AgentDelegationService
{
    public function maxDepth(): int
    {
        return max(1, (int) config('gekko.task_max_delegation_depth', 4));
    }

    public function maxSubtasks(): int
    {
        return max(1, (int) config('gekko.task_max_subtasks', 20));
    }

    public function __construct(
        private readonly TaskStateMachine $states,
        private readonly AgentRouter $router,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function delegate(AgentTask $parent, array $payload, ?Admin $admin = null): AgentTask
    {
        return DB::transaction(function () use ($parent, $payload, $admin): AgentTask {
            $parent = AgentTask::query()->lockForUpdate()->findOrFail($parent->id);
            if ($parent->isTerminal()) {
                throw new RuntimeException('Cannot delegate from a terminal task.');
            }

            $depth = (int) $parent->delegation_depth + 1;
            if ($depth > $this->maxDepth()) {
                throw new RuntimeException('Maximum delegation depth exceeded.');
            }

            $childCount = AgentTask::query()->where('parent_task_id', $parent->id)->count();
            if ($childCount >= $this->maxSubtasks()) {
                throw new RuntimeException('Maximum subtasks for this parent exceeded.');
            }

            $assignedId = is_string($payload['assigned_agent_id'] ?? null) ? $payload['assigned_agent_id'] : null;
            $assigned = $assignedId
                ? Agent::query()->find($assignedId)
                : $this->router->resolve($parent->tenant, [
                    'role_key' => $payload['role_key'] ?? null,
                    'intent' => $payload['intent'] ?? null,
                ]);

            if (! $assigned instanceof Agent || ! $assigned->canAcceptNewExecutions()) {
                throw new RuntimeException('No active agent available for delegation.');
            }

            // Cross-SBU guard: child must belong to the same SBU (or org-wide).
            if ($assigned->tenant_id !== null && $assigned->tenant_id !== $parent->tenant_id) {
                throw new RuntimeException('Cross-SBU delegation is not authorized.');
            }

            // Circular delegation: assigned agent must not already appear in the ancestor chain as assignee.
            if ($this->wouldCycle($parent, $assigned->id)) {
                throw new RuntimeException('Circular delegation detected.');
            }

            $objective = trim((string) ($payload['objective'] ?? ''));
            if ($objective === '') {
                throw new RuntimeException('Delegated task objective is required.');
            }

            $idempotency = is_string($payload['idempotency_key'] ?? null) && $payload['idempotency_key'] !== ''
                ? $payload['idempotency_key']
                : null;
            if ($idempotency !== null) {
                $existing = AgentTask::query()->where('idempotency_key', $idempotency)->first();
                if ($existing instanceof AgentTask) {
                    return $existing;
                }
            }

            $child = new AgentTask();
            $child->organization_id = $parent->organization_id;
            $child->tenant_id = $parent->tenant_id;
            $child->parent_task_id = $parent->id;
            $child->root_task_id = $parent->root_task_id ?: $parent->id;
            $child->assigned_agent_id = $assigned->id;
            // Requesting agent is recorded for audit; permissions are NOT inherited.
            $child->requesting_agent_id = $parent->assigned_agent_id;
            $child->requested_by_admin_id = $admin?->id ?? $parent->requested_by_admin_id;
            $child->conversation_id = $parent->conversation_id;
            $child->task_type = AgentTask::TYPE_AGENT_DELEGATED_TASK;
            $child->objective = $objective;
            $child->structured_input = [
                'parent_task_id' => $parent->id,
                'required_output_schema' => $payload['required_output_schema'] ?? null,
                'parameters' => $payload['parameters'] ?? [],
                // Explicit: child starts with empty effective permission grant from parent.
                'inherited_permissions' => [],
            ];
            $child->status = AgentTask::STATUS_PENDING;
            $child->priority = is_string($payload['priority'] ?? null) ? $payload['priority'] : $parent->priority;
            $child->deadline_at = $payload['deadline'] ?? $parent->deadline_at;
            $child->delegation_depth = $depth;
            $child->correlation_id = is_string($payload['correlation_id'] ?? null)
                ? $payload['correlation_id']
                : $parent->correlation_id;
            $child->idempotency_key = $idempotency;
            $child->required_output_schema = $payload['required_output_schema'] ?? null;
            $child->max_attempts = (int) ($payload['max_attempts'] ?? 3);
            $child->save();

            $this->states->record(
                $child,
                null,
                AgentTask::STATUS_PENDING,
                'Delegated from parent task '.$parent->id,
                $admin,
                $parent->assignedAgent,
                ['parent_task_id' => $parent->id, 'assigned_agent_id' => $assigned->id],
            );

            return $child->fresh();
        });
    }

    private function wouldCycle(AgentTask $parent, string $assignedAgentId): bool
    {
        $current = $parent;
        $guard = 0;
        while ($current instanceof AgentTask && $guard < $this->maxDepth() + 2) {
            if ($current->assigned_agent_id === $assignedAgentId && $current->requesting_agent_id === $assignedAgentId) {
                return true;
            }
            // Same agent appearing as both requester and assignee up the chain twice is a loop.
            if ($current->assigned_agent_id === $assignedAgentId && $parent->assigned_agent_id === $assignedAgentId) {
                return true;
            }
            if ($current->parent_task_id === null) {
                break;
            }
            $current = $current->parent;
            $guard++;
        }

        // Simpler cycle: refuse assigning back to the immediate parent's requesting agent when that
        // would reverse the last hop onto the same assignee.
        return $parent->requesting_agent_id === $assignedAgentId
            && $parent->assigned_agent_id !== null
            && $parent->task_type === AgentTask::TYPE_AGENT_DELEGATED_TASK;
    }
}
