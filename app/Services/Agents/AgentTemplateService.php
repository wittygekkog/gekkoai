<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentPermission;
use App\Models\AgentTemplate;
use App\Models\AgentTemplateVersion;
use App\Models\AgentToolAssignment;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Template catalog with versioning.
 * Updating a template creates a new version; production agents keep their pinned version
 * until an administrator explicitly upgrades them.
 */
final class AgentTemplateService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Admin $admin, ?Organization $organization, array $data): AgentTemplate
    {
        return DB::transaction(function () use ($admin, $organization, $data): AgentTemplate {
            $template = new AgentTemplate();
            $template->organization_id = $organization?->id;
            $template->name = $data['name'];
            $template->slug = Str::slug((string) ($data['slug'] ?? $data['name']));
            $template->role_key = $data['role_key'];
            $template->description = $data['description'] ?? null;
            $template->default_autonomy_level = (int) ($data['default_autonomy_level'] ?? Agent::AUTONOMY_OBSERVER);
            $template->is_system = (bool) ($data['is_system'] ?? false);
            $template->status = $data['status'] ?? 'active';
            $template->current_version = 1;
            $template->save();

            $this->writeVersion($template, $admin, $data, 1, $data['change_notes'] ?? 'Initial template version');

            return $template->fresh('versions');
        });
    }

    /**
     * Creates a new version; does not mutate agents already created from prior versions.
     *
     * @param  array<string, mixed>  $data
     */
    public function publishVersion(Admin $admin, AgentTemplate $template, array $data): AgentTemplateVersion
    {
        return DB::transaction(function () use ($admin, $template, $data): AgentTemplateVersion {
            $next = (int) $template->current_version + 1;
            $version = $this->writeVersion($template, $admin, $data, $next, $data['change_notes'] ?? 'Template update');
            $template->name = $data['name'] ?? $template->name;
            $template->description = $data['description'] ?? $template->description;
            $template->default_autonomy_level = (int) ($data['default_autonomy_level'] ?? $template->default_autonomy_level);
            $template->status = $data['status'] ?? $template->status;
            $template->current_version = $next;
            $template->save();

            return $version;
        });
    }

    /**
     * Apply the template's current version defaults onto a new (unsaved or just-created) agent.
     * Does not change other agents.
     */
    public function applyTemplateToNewAgent(Agent $agent, string $templateId): void
    {
        $template = AgentTemplate::query()->findOrFail($templateId);
        $version = $template->versions()->where('version', $template->current_version)->first()
            ?? $template->latestVersion();
        abort_unless($version instanceof AgentTemplateVersion, 422, 'Template has no versions.');

        $agent->template_id = $template->id;
        $agent->template_version_id = $version->id;
        $agent->autonomy_level = (int) $version->default_autonomy_level;
        $agent->system_instructions = $version->system_instructions;
        $agent->business_objectives = $version->default_objectives ?? [];
        $ai = $version->ai_defaults ?? [];
        if (is_array($ai)) {
            $agent->ai_provider = $ai['provider'] ?? $agent->ai_provider;
            $agent->ai_model = $ai['model'] ?? $agent->ai_model;
            $agent->fallback_model = $ai['fallback_model'] ?? $agent->fallback_model;
            $agent->min_confidence_threshold = $ai['min_confidence_threshold'] ?? $agent->min_confidence_threshold ?? 0.90;
            $agent->clarification_threshold = $ai['clarification_threshold'] ?? $agent->clarification_threshold ?? 0.70;
            $agent->max_clarification_attempts = $ai['max_clarification_attempts'] ?? $agent->max_clarification_attempts ?? 3;
        }
        $ops = $version->operational_defaults ?? [];
        if (is_array($ops)) {
            $agent->max_concurrent_tasks = $ops['max_concurrent_tasks'] ?? $agent->max_concurrent_tasks ?? 3;
            $agent->daily_task_limit = $ops['daily_task_limit'] ?? $agent->daily_task_limit;
        }
    }

    /**
     * Explicit upgrade: pin agent to the template's latest version defaults without silent drift.
     */
    public function upgradeAgent(Admin $admin, Agent $agent): Agent
    {
        abort_unless($agent->template_id, 422, 'Agent was not created from a template.');
        $template = AgentTemplate::query()->findOrFail($agent->template_id);
        $latest = $template->versions()->where('version', $template->current_version)->first();
        abort_unless($latest instanceof AgentTemplateVersion, 422);
        abort_if($agent->template_version_id === $latest->id, 422, 'Agent already uses the latest template version.');

        return DB::transaction(function () use ($admin, $agent, $template, $latest): Agent {
            $this->applyTemplateToNewAgent($agent, $template->id);
            $agent->config_version = (int) $agent->config_version + 1;
            $agent->save();

            $tools = is_array($latest->default_tools) ? $latest->default_tools : [];
            $agent->toolAssignments()->delete();
            foreach ($tools as $slug) {
                if (! is_string($slug) || $slug === '') {
                    continue;
                }
                $row = new AgentToolAssignment();
                $row->agent_id = $agent->id;
                $row->tool_slug = $slug;
                $row->enabled = true;
                $row->save();
            }

            $permissions = is_array($latest->default_permissions) ? $latest->default_permissions : [];
            $agent->permissions()->delete();
            foreach ($permissions as $key) {
                if (! is_string($key) || $key === '') {
                    continue;
                }
                $row = new AgentPermission();
                $row->agent_id = $agent->id;
                $row->permission_key = $key;
                $row->granted = true;
                $row->save();
            }

            $version = new \App\Models\AgentVersion();
            $version->agent_id = $agent->id;
            $version->version = (int) $agent->config_version;
            $version->snapshot = $agent->attributesToArray();
            $version->change_notes = 'Upgraded to template version '.$latest->version;
            $version->created_by = $admin->id;
            $version->save();

            return $agent->fresh();
        });
    }

    /**
     * After create, seed tools/permissions from the pinned template version.
     */
    public function seedAssignmentsFromTemplate(Agent $agent): void
    {
        $version = $agent->templateVersion;
        if (! $version instanceof AgentTemplateVersion) {
            return;
        }
        foreach ((array) ($version->default_tools ?? []) as $slug) {
            if (! is_string($slug) || $slug === '') {
                continue;
            }
            AgentToolAssignment::query()->firstOrCreate(
                ['agent_id' => $agent->id, 'tool_slug' => $slug],
                ['enabled' => true, 'tool_version' => '1.0.0'],
            );
        }
        foreach ((array) ($version->default_permissions ?? []) as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            AgentPermission::query()->firstOrCreate(
                ['agent_id' => $agent->id, 'permission_key' => $key],
                ['granted' => true],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeVersion(
        AgentTemplate $template,
        Admin $admin,
        array $data,
        int $versionNumber,
        string $notes,
    ): AgentTemplateVersion {
        $version = new AgentTemplateVersion();
        $version->agent_template_id = $template->id;
        $version->version = $versionNumber;
        $version->system_instructions = $data['system_instructions'] ?? null;
        $version->default_objectives = $data['default_objectives'] ?? [];
        $version->default_tools = $data['default_tools'] ?? [];
        $version->default_permissions = $data['default_permissions'] ?? [];
        $version->default_knowledge_requirements = $data['default_knowledge_requirements'] ?? [];
        $version->default_autonomy_level = (int) ($data['default_autonomy_level'] ?? $template->default_autonomy_level);
        $version->default_escalation_rules = $data['default_escalation_rules'] ?? [];
        $version->default_kpis = $data['default_kpis'] ?? [];
        $version->default_schedules = $data['default_schedules'] ?? [];
        $version->default_approval_requirements = $data['default_approval_requirements'] ?? [];
        $version->ai_defaults = $data['ai_defaults'] ?? [];
        $version->operational_defaults = $data['operational_defaults'] ?? [];
        $version->change_notes = $notes;
        $version->created_by = $admin->id;
        $version->save();

        return $version;
    }
}
