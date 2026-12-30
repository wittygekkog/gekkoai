<?php

namespace Tests\Feature;

use App\Models\TenantOperation;
use Tests\PlatformTestCase;

class McpDiscoveryTest extends PlatformTestCase
{
    public function test_health_check_auto_adds_campaigniq_operations(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('campaigniq', false, false);
        $connector = $tenant->connector;

        $this->actingAs($admin, 'admin')
            ->patch('/admin/connectors/'.$connector->id, [
                'base_url' => 'https://mcp.example.test/campaigniq/mcp/admin',
                'token' => 'fresh-token',
            ])
            ->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post('/admin/connectors/'.$connector->id.'/health')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue(
            TenantOperation::query()->where('tenant_id', $tenant->id)->where('operation_name', 'list_campaigns')->where('enabled', true)->exists()
        );
        $this->assertTrue(
            TenantOperation::query()->where('tenant_id', $tenant->id)->where('operation_name', 'get_dashboard')->where('enabled', true)->exists()
        );
        $delete = TenantOperation::query()->where('tenant_id', $tenant->id)->where('operation_name', 'delete_campaign')->firstOrFail();
        $this->assertSame('high', $delete->risk_level);
        $this->assertFalse((bool) $delete->read_only);
        $this->assertTrue((bool) $delete->approval_required);
    }

    public function test_campaigniq_chat_lists_active_campaigns_from_discovered_tools(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('campaigniq', false, true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'What are the active campaigns?',
        ])->assertRedirect();

        $operation = $conversation->operations()->firstOrFail();
        $this->assertSame('list_campaigns', $operation->intent);
        $this->assertSame('active', $operation->parameters['status'] ?? null);
        $this->finishReadIfWaiting($admin, $operation);

        $this->get('/admin/workspace/'.$conversation->id)
            ->assertOk()
            ->assertSee('list_campaigns')
            ->assertDontSee('I cannot perform that request with the operations enabled for this business unit.');
    }

    public function test_campaigniq_chat_loads_the_dashboard(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('campaigniq', false, true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Provide me the dashboard of the campaign IQ.',
        ])->assertRedirect();

        $this->assertSame('get_dashboard', $conversation->operations()->firstOrFail()->intent);
    }

    public function test_ticketbooth_chat_lists_active_events_as_products(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('ticketbooth', false, true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'List the active events.',
        ])->assertRedirect();

        $operation = $conversation->operations()->firstOrFail();
        $this->assertSame('search_products', $operation->intent);
        $this->finishReadIfWaiting($admin, $operation);
        $this->get('/admin/workspace/'.$conversation->id)
            ->assertOk()
            ->assertSee('search_products')
            ->assertDontSee('I cannot perform that request with the operations enabled for this business unit.');
    }

    private function finishReadIfWaiting(\App\Models\Admin $admin, \App\Models\AiOperationRequest $operation): void
    {
        $operation->refresh();
        if ($operation->status === 'completed') {
            return;
        }
        $this->assertSame('awaiting_approval', $operation->status);
        $approval = $operation->approvals()->where('status', 'pending')->firstOrFail();
        $this->actingAs($admin, 'admin')
            ->post('/admin/approvals/'.$approval->id.'/approve', ['reason' => 'Read the discovered MCP operation.'])
            ->assertRedirect();
        $this->assertSame('completed', $operation->fresh()->status);
    }

    public function test_discovered_writes_wait_for_approval(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('campaigniq', false, true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Create a campaign named Spring Launch.',
        ])->assertRedirect();

        $operation = $conversation->operations()->firstOrFail();
        $this->assertSame('create_campaign', $operation->intent);
        $this->assertContains($operation->status, ['awaiting_clarification', 'awaiting_approval']);
    }

    public function test_booking_chat_still_uses_catalog_aliases(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true, true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Create a booking for Maria Santos from 2027-12-15 to 2027-12-17 for six guests.',
        ])->assertRedirect();

        $this->assertSame('booking.create', $conversation->operations()->firstOrFail()->intent);
    }
}
