<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Persistent orchestrated work unit. May spawn connector operations via operation_request_id.
 */
class AgentTask extends Model
{
    use HasUuids;

    public const TYPE_USER_REQUEST = 'USER_REQUEST';

    public const TYPE_SCHEDULED_TASK = 'SCHEDULED_TASK';

    public const TYPE_EVENT_TRIGGERED_TASK = 'EVENT_TRIGGERED_TASK';

    public const TYPE_AGENT_DELEGATED_TASK = 'AGENT_DELEGATED_TASK';

    public const TYPE_MONITORING_TASK = 'MONITORING_TASK';

    public const TYPE_APPROVAL_TASK = 'APPROVAL_TASK';

    public const TYPE_FOLLOW_UP_TASK = 'FOLLOW_UP_TASK';

    public const TYPE_SYSTEM_TASK = 'SYSTEM_TASK';

    public const STATUS_DRAFT = 'DRAFT';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_RUNNING = 'RUNNING';

    public const STATUS_WAITING_FOR_DEPENDENCY = 'WAITING_FOR_DEPENDENCY';

    public const STATUS_WAITING_FOR_CLARIFICATION = 'WAITING_FOR_CLARIFICATION';

    public const STATUS_WAITING_FOR_APPROVAL = 'WAITING_FOR_APPROVAL';

    public const STATUS_RETRYING = 'RETRYING';

    public const STATUS_ESCALATED = 'ESCALATED';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_PARTIALLY_COMPLETED = 'PARTIALLY_COMPLETED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const OPEN_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_WAITING_FOR_DEPENDENCY,
        self::STATUS_WAITING_FOR_CLARIFICATION,
        self::STATUS_WAITING_FOR_APPROVAL,
        self::STATUS_RETRYING,
        self::STATUS_ESCALATED,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_PARTIALLY_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'structured_input' => 'array',
            'structured_output' => 'array',
            'ai_usage' => 'array',
            'approval_references' => 'array',
            'confidence' => 'float',
            'execution_cost' => 'float',
            'scheduled_for' => 'datetime',
            'deadline_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }

    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_task_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id');
    }

    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'assigned_agent_id');
    }

    public function requestingAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'requesting_agent_id');
    }

    public function requestedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'requested_by_admin_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function operationRequest(): BelongsTo
    {
        return $this->belongsTo(AiOperationRequest::class, 'operation_request_id');
    }

    public function dependencies(): HasMany
    {
        return $this->hasMany(AgentTaskDependency::class, 'task_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(AgentTaskAttempt::class, 'task_id')->orderBy('attempt_number');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AgentTaskEvent::class, 'task_id')->orderBy('created_at');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
