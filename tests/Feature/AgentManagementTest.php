<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentTemplate;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Agents\AgentService;
use App\Services\Agents\AgentTemplateService;
use Tests\PlatformTestCase;

class AgentManagementTest extends PlatformTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Setting::query()->updateOrCreate(
            ['setting_slug' => 'agents-enabled'],
            [
                'setting_name' => 'Agent management module',
                'setting_value' => '1',
                'setting_group' => 'ai',
                'input_type' => 'boolean',
                'sort_order' => 80,
            ],
        );
        clearSettingsCache();
    }

    public function test_agents_routes_are_blocked_when_feature_flag_is_off(): void
    {
        Setting::query()->where('setting_slug', 'agents-enabled')->update(['setting_value' => '0']);
        clearSettingsCache();
        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'admin')
            ->get('/admin/agents')
            ->assertForbidden();
    }

    public function test_platform_admin_can_create_and_activate_agent(): void
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'WittyGekko',
            'slug' => 'wittygekko',
            'timezone' => 'Asia/Manila',
            'status' => 'active',
        ]);
        $tenant = $this->makeTenant('the-inner-cove', true);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $this->actingAs($admin, 'admin')
            ->post('/admin/agents', [
                'organization_id' => $org->id,
                'tenant_id' => $tenant->id,
                'name' => 'Inner Cove Reservation',
                'autonomy_level' => 3,
                'timezone' => 'Asia/Manila',
            ])
            ->assertRedirect();

        $agent = Agent::query()->where('slug', 'inner-cove-reservation')->firstOrFail();
        $this->assertSame(Agent::STATUS_DRAFT, $agent->status);

        $this->post('/admin/agents/'.$agent->id.'/activate')->assertRedirect();
        $this->assertSame(Agent::STATUS_ACTIVE, $agent->fresh()->status);

        $this->get('/admin/agents/'.$agent->id)->assertOk()->assertSee('Inner Cove Reservation');
    }

    public function test_disabled_agent_cannot_accept_new_executions(): void
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'WittyGekko',
            'slug' => 'wittygekko-2',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('cove-b', true);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $agent = app(AgentService::class)->create($admin, $org, [
            'tenant_id' => $tenant->id,
            'name' => 'Paused Bot',
            'autonomy_level' => 3,
        ]);
        app(AgentService::class)->setStatus($admin, $agent, Agent::STATUS_DISABLED);
        $this->assertFalse($agent->fresh()->canAcceptNewExecutions());

        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();
        $conversation->agent_id = $agent->id;
        $conversation->save();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Create a booking for Maria Santos from 2027-12-15 to 2027-12-17 for six guests.',
        ])->assertForbidden();
    }

    public function test_template_publish_does_not_silently_change_production_agent(): void
    {
        $admin = $this->makeAdmin();
        $templates = app(AgentTemplateService::class);
        $template = $templates->create($admin, null, [
            'name' => 'Reservation Template',
            'slug' => 'reservation-template-test',
            'role_key' => 'reservation_agent',
            'default_autonomy_level' => 3,
            'system_instructions' => 'Version one instructions',
            'default_tools' => ['booking.check_availability'],
            'status' => 'active',
        ]);

        $org = Organization::query()->create([
            'name' => 'Org',
            'slug' => 'org-template-test',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('template-sbu', true);
        $tenant->organization_id = $org->id;
        $tenant->save();

        $agent = app(AgentService::class)->create($admin, $org, [
            'tenant_id' => $tenant->id,
            'name' => 'Pinned Agent',
            'template_id' => $template->id,
            'autonomy_level' => 3,
        ]);
        $pinnedVersionId = $agent->template_version_id;
        $this->assertSame('Version one instructions', $agent->system_instructions);

        $templates->publishVersion($admin, $template->fresh(), [
            'name' => 'Reservation Template',
            'role_key' => 'reservation_agent',
            'default_autonomy_level' => 3,
            'system_instructions' => 'Version two instructions',
            'default_tools' => ['booking.create'],
            'status' => 'active',
            'change_notes' => 'Silent change must not apply',
        ]);

        $agent->refresh();
        $this->assertSame($pinnedVersionId, $agent->template_version_id);
        $this->assertSame('Version one instructions', $agent->system_instructions);
        $this->assertSame(2, (int) $template->fresh()->current_version);

        $templates->upgradeAgent($admin, $agent);
        $agent->refresh();
        $this->assertSame('Version two instructions', $agent->system_instructions);
        $this->assertNotSame($pinnedVersionId, $agent->template_version_id);
    }

    public function test_assigned_viewer_cannot_manage_agents(): void
    {
        $admin = $this->makeAdmin();
        $org = Organization::query()->create([
            'name' => 'Org',
            'slug' => 'org-viewer-agents',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
        ]);
        $tenant = $this->makeTenant('viewer-sbu', true);
        $tenant->organization_id = $org->id;
        $tenant->save();
        $agent = app(AgentService::class)->create($admin, $org, [
            'tenant_id' => $tenant->id,
            'name' => 'Locked Agent',
            'autonomy_level' => 1,
        ]);

        $viewer = $this->makeAdmin(['username' => 'agentviewer', 'admin_type' => 1, 'access_scope' => 'assigned']);
        $this->assign($viewer, $tenant, 'sbu_viewer');

        $this->actingAs($viewer, 'admin')
            ->post('/admin/agents/'.$agent->id.'/activate')
            ->assertForbidden();
    }
}
