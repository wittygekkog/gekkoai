<?php

namespace Tests\Feature;

use Tests\PlatformTestCase;

class TenantSwitchRedirectTest extends PlatformTestCase
{
    public function test_workspace_select_redirects_general_to_dashboard_and_a_tenant_to_overview(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);

        $this->actingAs($admin, 'admin')
            ->from('/admin/knowledge')
            ->post('/admin/tenant', ['tenant_id' => $tenant->id])
            ->assertRedirect(route('admin.tenants.show', $tenant));
        $this->assertSame($tenant->id, session('selected_tenant_id'));

        $this->actingAs($admin, 'admin')
            ->from('/admin/tenants/'.$tenant->id)
            ->post('/admin/tenant', ['tenant_id' => 'general'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertSame('general', session('selected_tenant_id'));
    }
}
