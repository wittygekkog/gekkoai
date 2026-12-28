<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentPermission;
use App\Models\AgentToolAssignment;
use App\Models\AgentVersion;
use App\Models\EmergencyControlEvent;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\AccessService;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Agent lifecycle: create, configure, version, activate/pause/disable, duplicate.
 * Template upgrades never silently mutate production agents.
 */
final class AgentService
{
    public function __construct(
        private readonly AccessService $access,
        private readonly AuditLogger $audit,
        private readonly AgentTemplateService $templates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Admin $admin, Organization $organization, array $data): Agent
    {
        return DB::transaction(function () use ($admin, $organization, $data): Agent {
            $tenant = null;
            if (! empty($data['tenant_id'])) {
                $tenant = Tenant::query()->with('connector')->findOrFail($data['tenant_id']);
                $this->access->assert($admin, $tenant, 'ai.agents.manage');
                $this->access->assertSelectable($admin, $tenant);
                abort_unless($tenant->organization_id === null || $tenant->organization_id === $organization->id, 422);
            } else {
                abort_unless($admin->isSuperAdmin() || $admin->access_scope === 'platform', 403);
            }

            $agent = new Agent;
            $agent->organization_id = $organization->id;
            $agent->tenant_id = $tenant?->id;
            $agent->department_id = $data['department_id'] ?? null;
            $agent->name = $data['name'];
            $agent->slug = $this->uniqueSlug($organization->id, (string) ($data['slug'] ?? $data['name']));
            $agent->description = $data['description'] ?? null;
            $agent->autonomy_level = (int) ($data['autonomy_level'] ?? Agent::AUTONOMY_OBSERVER);
            $agent->status = Agent::STATUS_DRAFT;
            $agent->operational_status = 'idle';
            $agent->primary_language = $data['primary_language'] ?? 'en';
            $agent->timezone = $data['timezone'] ?? ($tenant?->timezone ?: 'Asia/Manila');
            $agent->priority = (int) ($data['priority'] ?? 100);
            $agent->human_supervisor_id = $data['human_supervisor_id'] ?? null;
            $agent->manager_agent_id = $data['manager_agent_id'] ?? null;
            $agent->created_by = $admin->id;
            $agent->min_confidence_threshold = 0.90;
            $agent->clarification_threshold = 0.70;
            $agent->max_clarification_attempts = 3;
            $agent->max_execution_steps = 20;
            $agent->max_task_duration_seconds = 900;
            $agent->max_concurrent_tasks = 3;
            $agent->config_version = 1;
            $agent->budget_warning_threshold = 0.70;
            $agent->budget_suspend_threshold = 1.0;

            if (! empty($data['template_id'])) {
                $this->templates->applyTemplateToNewAgent($agent, (string) $data['template_id']);
            }

            foreach ([
                'system_instructions', 'ai_provider', 'ai_model', 'fallback_model',
                'max_output_tokens', 'max_execution_steps', 'max_task_duration_seconds',
                'min_confidence_threshold', 'clarification_threshold', 'max_clarification_attempts',
                'daily_ai_budget', 'monthly_ai_budget', 'max_cost_per_task',
            ] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                    $agent->{$field} = $data[$field];
                }
            }

            $agent->save();
            if ($agent->template_id) {
                $this->templates->seedAssignmentsFromTemplate($agent);
            }
            $this->snapshot($agent, $admin, 'Initial configuration');
            $this->audit->log($tenant?->id, $admin->id, 'agent.created', 'agent', $agent->id, null, [
                'slug' => $agent->slug,
                'template_id' => $agent->template_id,
            ]);

            return $agent->fresh(['template', 'tenant', 'organization']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Admin $admin, Agent $agent, array $data): Agent
    {
        $this->assertManage($admin, $agent);

        return DB::transaction(function () use ($admin, $agent, $data): Agent {
            $fillable = [
                'name', 'description', 'department_id', 'human_supervisor_id', 'manager_agent_id',
                'autonomy_level', 'primary_language', 'timezone', 'priority',
                'ai_provider', 'ai_model', 'fallback_model', 'system_instructions',
                'max_output_tokens', 'max_execution_steps', 'max_task_duration_seconds',
                'min_confidence_threshold', 'clarification_threshold', 'max_clarification_attempts',
                'max_transaction_amount', 'max_discount_percentage', 'max_daily_spending',
                'daily_task_limit', 'max_concurrent_tasks', 'scheduled_execution_enabled',
                'daily_ai_budget', 'monthly_ai_budget', 'max_cost_per_task',
                'budget_warning_threshold', 'budget_suspend_threshold',
            ];
            foreach ($fillable as $field) {
                if (array_key_exists($field, $data)) {
                    $agent->{$field} = $data[$field];
                }
            }
            if (! empty($data['supported_languages']) && is_array($data['supported_languages'])) {
                $agent->supported_languages = $data['supported_languages'];
            }
            if (array_key_exists('business_objectives', $data)) {
                $agent->business_objectives = $data['business_objectives'];
            }
            $agent->config_version = (int) $agent->config_version + 1;
            $agent->save();
            $this->snapshot($agent, $admin, $data['change_notes'] ?? 'Configuration updated');
            $this->audit->log($agent->tenant_id, $admin->id, 'agent.updated', 'agent', $agent->id, null, [
                'config_version' => $agent->config_version,
            ]);

            return $agent->fresh();
        });
    }

    public function setStatus(Admin $admin, Agent $agent, string $status, ?string $reason = null): Agent
    {
        $this->assertManage($admin, $agent);
        abort_unless(in_array($status, [
            Agent::STATUS_ACTIVE,
            Agent::STATUS_PAUSED,
            Agent::STATUS_DISABLED,
            Agent::STATUS_DRAFT,
        ], true), 422);

        $agent->status = $status;
        if ($status === Agent::STATUS_ACTIVE) {
            $agent->emergency_stopped_at = null;
            $agent->emergency_stopped_by = null;
            $agent->emergency_stop_reason = null;
            $agent->operational_status = 'idle';
        }
        if ($status === Agent::STATUS_DISABLED && $reason) {
            $agent->emergency_stop_reason = $reason;
        }
        $agent->save();
        $this->audit->log($agent->tenant_id, $admin->id, 'agent.status_changed', 'agent', $agent->id, null, [
            'status' => $status,
            'reason' => $reason,
        ]);

        return $agent;
    }

    public function emergencyStop(Admin $admin, Agent $agent, string $reason): Agent
    {
        $this->assertManage($admin, $agent);
        $agent->emergency_stopped_at = now();
        $agent->emergency_stopped_by = $admin->id;
        $agent->emergency_stop_reason = $reason;
        $agent->status = Agent::STATUS_PAUSED;
        $agent->operational_status = 'emergency_stop';
        $agent->save();

        // Mirror into structured emergency controls so ExecutionPolicyService/executeWrite see it.
        app(EmergencyControlService::class)->activate(
            $admin,
            EmergencyControlEvent::TYPE_PAUSE_AGENT,
            $reason,
            'agent',
            $agent->organization_id,
            $agent->tenant_id,
            $agent->id,
        );

        $this->audit->log($agent->tenant_id, $admin->id, 'agent.emergency_stop', 'agent', $agent->id, null, [
            'reason' => $reason,
        ]);

        return $agent;
    }

    public function duplicate(Admin $admin, Agent $agent): Agent
    {
        $this->assertManage($admin, $agent);

        return DB::transaction(function () use ($admin, $agent): Agent {
            $copy = $agent->replicate([
                'slug', 'status', 'operational_status', 'config_version',
                'emergency_stopped_at', 'emergency_stopped_by', 'emergency_stop_reason',
            ]);
            $copy->name = $agent->name.' (copy)';
            $copy->slug = $this->uniqueSlug($agent->organization_id, $agent->slug.'-copy');
            $copy->status = Agent::STATUS_DRAFT;
            $copy->operational_status = 'idle';
            $copy->config_version = 1;
            $copy->created_by = $admin->id;
            $copy->save();

            foreach ($agent->permissions as $permission) {
                $row = new AgentPermission;
                $row->agent_id = $copy->id;
                $row->permission_key = $permission->permission_key;
                $row->granted = $permission->granted;
                $row->save();
            }
            foreach ($agent->toolAssignments as $tool) {
                $row = new AgentToolAssignment;
                $row->agent_id = $copy->id;
                $row->tool_slug = $tool->tool_slug;
                $row->tool_version = $tool->tool_version;
                $row->enabled = $tool->enabled;
                $row->approval_required_override = $tool->approval_required_override;
                $row->save();
            }
            $copy->knowledgeDocuments()->sync($agent->knowledgeDocuments()->pluck('ai_knowledge_documents.id'));
            $this->snapshot($copy, $admin, 'Duplicated from '.$agent->id);

            return $copy->fresh();
        });
    }

    /**
     * @param  list<string>  $permissionKeys
     */
    public function syncPermissions(Admin $admin, Agent $agent, array $permissionKeys): void
    {
        $this->assertManage($admin, $agent);
        DB::transaction(function () use ($agent, $permissionKeys): void {
            $agent->permissions()->delete();
            foreach (array_unique($permissionKeys) as $key) {
                if (! is_string($key) || $key === '') {
                    continue;
                }
                $row = new AgentPermission;
                $row->agent_id = $agent->id;
                $row->permission_key = $key;
                $row->granted = true;
                $row->save();
            }
            $agent->config_version = (int) $agent->config_version + 1;
            $agent->save();
        });
    }

    /**
     * @param  list<string>  $toolSlugs
     */
    public function syncTools(Admin $admin, Agent $agent, array $toolSlugs): void
    {
        $this->assertManage($admin, $agent);
        DB::transaction(function () use ($agent, $toolSlugs): void {
            $agent->toolAssignments()->delete();
            foreach (array_unique($toolSlugs) as $slug) {
                if (! is_string($slug) || $slug === '') {
                    continue;
                }
                $row = new AgentToolAssignment;
                $row->agent_id = $agent->id;
                $row->tool_slug = $slug;
                $row->enabled = true;
                $row->save();
            }
            $agent->config_version = (int) $agent->config_version + 1;
            $agent->save();
        });
    }

    /**
     * @param  list<string>  $documentIds
     */
    public function syncKnowledge(Admin $admin, Agent $agent, array $documentIds): void
    {
        $this->assertManage($admin, $agent);
        $agent->knowledgeDocuments()->sync($documentIds);
        $agent->config_version = (int) $agent->config_version + 1;
        $agent->save();
    }

    public function restoreVersion(Admin $admin, Agent $agent, AgentVersion $version): Agent
    {
        $this->assertManage($admin, $agent);
        abort_unless($version->agent_id === $agent->id, 404);
        $snapshot = $version->snapshot;
        abort_unless(is_array($snapshot), 422);

        return DB::transaction(function () use ($admin, $agent, $snapshot, $version): Agent {
            foreach ($snapshot as $key => $value) {
                if (in_array($key, ['id', 'created_at', 'updated_at', 'slug', 'organization_id'], true)) {
                    continue;
                }
                $agent->{$key} = $value;
            }
            $agent->config_version = (int) $agent->config_version + 1;
            $agent->save();
            $this->snapshot($agent, $admin, 'Restored version '.$version->version);

            return $agent->fresh();
        });
    }

    public function assertManage(Admin $admin, Agent $agent): void
    {
        if ($agent->tenant instanceof Tenant) {
            $this->access->assert($admin, $agent->tenant, 'ai.agents.manage');

            return;
        }
        abort_unless($admin->isSuperAdmin() || $admin->access_scope === 'platform', 403);
    }

    public function snapshot(Agent $agent, Admin $admin, string $notes): AgentVersion
    {
        $version = new AgentVersion;
        $version->agent_id = $agent->id;
        $version->version = (int) $agent->config_version;
        $version->snapshot = $agent->attributesToArray();
        $version->change_notes = $notes;
        $version->created_by = $admin->id;
        $version->save();

        return $version;
    }

    private function uniqueSlug(string $organizationId, string $base): string
    {
        $slug = Str::slug($base) ?: 'agent';
        $candidate = $slug;
        $i = 2;
        while (Agent::query()->where('organization_id', $organizationId)->where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.$i;
            $i++;
        }

        return $candidate;
    }
}
