<?php

namespace Tests\Feature;

use App\Models\TenantConnector;
use Tests\PlatformTestCase;

class McpChannelTest extends PlatformTestCase
{
    public function test_an_sbu_without_a_valid_mcp_channel_cannot_be_selected(): void
    {
        $admin = $this->makeAdmin();
        $ready = $this->makeTenant('the-inner-cove', true, true);
        $blocked = $this->makeTenant('ticketbooth', false, false);

        $this->actingAs($admin, 'admin')
            ->get('/admin/workspace')
            ->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertSee('the-inner-cove')
            ->assertDontSee('value="'.$blocked->id.'"', false);

        $this->actingAs($admin, 'admin')
            ->post('/admin/tenant', ['tenant_id' => $blocked->id])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->post('/admin/workspace', ['tenant_id' => $blocked->id])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->post('/admin/tenant', ['tenant_id' => $ready->id])
            ->assertRedirect();
        $this->assertSame($ready->id, session('selected_tenant_id'));

        $conversation = $blocked->conversations()->create([
            'user_id' => $admin->id,
            'title' => 'Blocked conversation',
            'status' => 'open',
            'model_provider' => 'deterministic',
            'model_name' => 'Gekko baseline parser',
        ]);

        $this->actingAs($admin, 'admin')
            ->get('/admin/workspace/'.$conversation->id)
            ->assertForbidden();
    }

    public function test_saving_a_token_and_passing_health_makes_the_sbu_selectable(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true, false);
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->patch('/admin/connectors/'.$connector->id, [
                'base_url' => 'https://mcp.example.test/the-inner-cove/mcp/admin',
                'token' => 'fresh-token',
            ])
            ->assertRedirect();

        $this->assertSame('not_configured', $connector->fresh()->status);

        $this->actingAs($admin, 'admin')
            ->post('/admin/connectors/'.$connector->id.'/health')
            ->assertRedirect();

        $this->assertSame('ready', $connector->fresh()->status);

        $this->actingAs($admin, 'admin')
            ->post('/admin/tenant', ['tenant_id' => $tenant->id])
            ->assertRedirect();
    }

    public function test_a_read_tool_is_not_blocked_when_live_writes_are_off(): void
    {
        config(['gekko.allow_live_connectors' => false]);
        $tenant = $this->makeTenant('the-inner-cove', true, true);
        $admin = $this->makeAdmin();
        $context = new \WittyGekko\SbuConnector\Contracts\OperationContext(
            requestId: (string) \Illuminate\Support\Str::uuid(),
            operationId: (string) \Illuminate\Support\Str::uuid(),
            tenantId: $tenant->id,
            idempotencyKey: 'read-while-writes-off',
            actorId: $admin->id,
            approvalReference: null,
            correlationId: (string) \Illuminate\Support\Str::uuid(),
        );

        $result = app(\App\Services\Connectors\ConnectorGateway::class)->execute(
            $tenant->connector,
            'booking.check_availability',
            ['arrival' => '2027-03-10', 'departure' => '2027-03-12', 'guests' => 2],
            $context,
            true,
        );

        $this->assertTrue($result->success);
        $this->assertTrue((bool) ($result->data['available'] ?? false));
    }

    public function test_masterchefs_health_uses_recipe_tools(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('masterchefs', false, false);
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->patch('/admin/connectors/'.$connector->id, [
                'base_url' => 'https://mcp.example.test/masterchefs/mcp/admin',
                'token' => 'fresh-token',
            ])
            ->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post('/admin/connectors/'.$connector->id.'/health')
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $connector->fresh();
        $this->assertSame('ready', $fresh->status);
        $this->assertStringNotContainsString('quote-booking', (string) $fresh->last_health_message);
    }

    public function test_an_unmapped_sbu_health_check_does_not_require_booking_tools(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('pearl-vista', false, false);
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->patch('/admin/connectors/'.$connector->id, [
                'base_url' => 'https://mcp.example.test/pearl-vista/mcp/admin',
                'token' => 'fresh-token',
            ])
            ->assertRedirect();

        $this->actingAs($admin, 'admin')
            ->post('/admin/connectors/'.$connector->id.'/health')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('ready', $connector->fresh()->status);
        $this->assertNull(app(\App\Services\Connectors\Mcp\McpToolMap::class)->toolFor('pearl-vista', 'booking.create'));
        $this->assertTrue(
            \App\Models\TenantOperation::query()->where('tenant_id', $tenant->id)->where('operation_name', 'whoami')->where('enabled', true)->exists()
        );
    }

    public function test_http_mcp_urls_are_rejected(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true, false);
        $connector = TenantConnector::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actingAs($admin, 'admin')
            ->from('/admin/connectors/'.$connector->id.'/edit')
            ->patch('/admin/connectors/'.$connector->id, [
                'base_url' => 'http://mcp.example.test/mcp/admin',
                'token' => 'fresh-token',
            ])
            ->assertRedirect('/admin/connectors/'.$connector->id.'/edit')
            ->assertSessionHasErrors('base_url');
    }
}
