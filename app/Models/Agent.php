<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Configurable AI actor bound to an organization and optional SBU.
 * Disabled or emergency-stopped agents must not start new executions.
 */
class Agent extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_DISABLED = 'disabled';

    public const AUTONOMY_OBSERVER = 1;

    public const AUTONOMY_ASSISTANT = 2;

    public const AUTONOMY_OPERATOR = 3;

    public const AUTONOMY_MANAGER = 4;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'supported_languages' => 'array',
            'business_objectives' => 'array',
            'reasoning_config' => 'array',
            'memory_config' => 'array',
            'allowed_actions' => 'array',
            'restricted_actions' => 'array',
            'approval_required_actions' => 'array',
            'working_hours' => 'array',
            'escalation_contacts' => 'array',
            'communication_channels' => 'array',
            'retry_policy' => 'array',
            'notification_preferences' => 'array',
            'scheduled_execution_enabled' => 'boolean',
            'min_confidence_threshold' => 'float',
            'clarification_threshold' => 'float',
            'max_transaction_amount' => 'float',
            'max_discount_percentage' => 'float',
            'max_daily_spending' => 'float',
            'daily_ai_budget' => 'float',
            'monthly_ai_budget' => 'float',
            'max_cost_per_task' => 'float',
            'budget_warning_threshold' => 'float',
            'budget_suspend_threshold' => 'float',
            'emergency_stopped_at' => 'datetime',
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

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(AgentTemplate::class, 'template_id');
    }

    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(AgentTemplateVersion::class, 'template_version_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_agent_id');
    }

    public function humanSupervisor(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'human_supervisor_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AgentVersion::class)->orderByDesc('version');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AgentPermission::class);
    }

    public function toolAssignments(): HasMany
    {
        return $this->hasMany(AgentToolAssignment::class);
    }

    public function knowledgeDocuments(): BelongsToMany
    {
        return $this->belongsToMany(
            AiKnowledgeDocument::class,
            'agent_knowledge_assignments',
            'agent_id',
            'knowledge_document_id'
        )->withTimestamps();
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(AiConversation::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(AiOperationRequest::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(AgentTask::class, 'assigned_agent_id');
    }

    /** Whether the agent may start new executions (not resume mid-flight policy). */
    public function canAcceptNewExecutions(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->emergency_stopped_at === null
            && ($this->organization === null || $this->organization->isActive())
            && ($this->tenant === null || $this->tenant->status === 'active');
    }

    public function autonomyLabel(): string
    {
        return match ((int) $this->autonomy_level) {
            self::AUTONOMY_ASSISTANT => 'Assistant',
            self::AUTONOMY_OPERATOR => 'Operator',
            self::AUTONOMY_MANAGER => 'Manager',
            default => 'Observer',
        };
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
