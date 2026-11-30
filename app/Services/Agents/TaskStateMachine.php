<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Exceptions\IllegalTransitionException;
use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentTask;
use App\Models\AgentTaskEvent;

/**
 * Explicit task status transitions. Invalid edges fail closed.
 */
final class TaskStateMachine
{
    /** @var array<string, list<string>> */
    private const EDGES = [
        AgentTask::STATUS_DRAFT => [
            AgentTask::STATUS_PENDING,
            AgentTask::STATUS_CANCELLED,
        ],
        AgentTask::STATUS_PENDING => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_WAITING_FOR_DEPENDENCY,
            AgentTask::STATUS_WAITING_FOR_CLARIFICATION,
            AgentTask::STATUS_WAITING_FOR_APPROVAL,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_EXPIRED,
        ],
        AgentTask::STATUS_QUEUED => [
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_EXPIRED,
        ],
        AgentTask::STATUS_RUNNING => [
            AgentTask::STATUS_WAITING_FOR_DEPENDENCY,
            AgentTask::STATUS_WAITING_FOR_CLARIFICATION,
            AgentTask::STATUS_WAITING_FOR_APPROVAL,
            AgentTask::STATUS_COMPLETED,
            AgentTask::STATUS_PARTIALLY_COMPLETED,
            AgentTask::STATUS_FAILED,
            AgentTask::STATUS_ESCALATED,
            AgentTask::STATUS_RETRYING,
            AgentTask::STATUS_CANCELLED,
        ],
        AgentTask::STATUS_WAITING_FOR_DEPENDENCY => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_EXPIRED,
            AgentTask::STATUS_FAILED,
        ],
        AgentTask::STATUS_WAITING_FOR_CLARIFICATION => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_ESCALATED,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_EXPIRED,
        ],
        AgentTask::STATUS_WAITING_FOR_APPROVAL => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_FAILED,
            AgentTask::STATUS_ESCALATED,
        ],
        AgentTask::STATUS_RETRYING => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_FAILED,
            AgentTask::STATUS_CANCELLED,
        ],
        AgentTask::STATUS_ESCALATED => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_RUNNING,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_COMPLETED,
            AgentTask::STATUS_FAILED,
        ],
        AgentTask::STATUS_COMPLETED => [],
        AgentTask::STATUS_PARTIALLY_COMPLETED => [
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_CANCELLED,
        ],
        AgentTask::STATUS_FAILED => [
            AgentTask::STATUS_RETRYING,
            AgentTask::STATUS_QUEUED,
            AgentTask::STATUS_CANCELLED,
            AgentTask::STATUS_ESCALATED,
            // Reconciliation when a linked connector write already completed successfully.
            AgentTask::STATUS_COMPLETED,
        ],
        AgentTask::STATUS_CANCELLED => [],
        AgentTask::STATUS_EXPIRED => [],
    ];

    public function assertCan(string $from, string $to): void
    {
        if (! in_array($to, self::EDGES[$from] ?? [], true)) {
            throw new IllegalTransitionException($from, $to);
        }
    }

    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::EDGES[$from] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function transition(
        AgentTask $task,
        string $to,
        string $message,
        ?Admin $admin = null,
        ?Agent $agent = null,
        array $metadata = [],
    ): void {
        $from = (string) $task->status;
        if ($from === $to) {
            return;
        }

        $this->assertCan($from, $to);
        $task->status = $to;
        if ($to === AgentTask::STATUS_RUNNING && $task->started_at === null) {
            $task->started_at = now();
        }
        if (in_array($to, AgentTask::TERMINAL_STATUSES, true)) {
            $task->completed_at = now();
        }
        $task->save();
        $this->record($task, $from, $to, $message, $admin, $agent, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        AgentTask $task,
        ?string $from,
        string $to,
        string $message,
        ?Admin $admin = null,
        ?Agent $agent = null,
        array $metadata = [],
    ): void {
        $event = new AgentTaskEvent();
        $event->task_id = $task->id;
        $event->event_type = 'status_changed';
        $event->from_status = $from;
        $event->to_status = $to;
        $event->message = $message;
        $event->metadata = $metadata;
        $event->actor_admin_id = $admin?->id;
        $event->actor_agent_id = $agent?->id;
        $event->created_at = now();
        $event->save();
    }
}
