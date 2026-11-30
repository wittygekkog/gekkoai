<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentTemplateVersion extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'default_objectives' => 'array',
            'default_tools' => 'array',
            'default_permissions' => 'array',
            'default_knowledge_requirements' => 'array',
            'default_escalation_rules' => 'array',
            'default_kpis' => 'array',
            'default_schedules' => 'array',
            'default_approval_requirements' => 'array',
            'ai_defaults' => 'array',
            'operational_defaults' => 'array',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(AgentTemplate::class, 'agent_template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by');
    }
}
