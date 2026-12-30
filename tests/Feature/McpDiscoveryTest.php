<?php

namespace Tests\Feature;

use App\Models\AiConversation;
use App\Models\AiOperationRequest;
use App\Models\TenantOperation;
use Tests\PlatformTestCase;
use Tests\Support\FakeSbuMcp;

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

    public function test_follow_up_shows_details_of_the_listed_campaign(): void
    {
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'What are the active campaigns?');

        $operation = $this->ask($conversation, 'Provide me the details of this active campaign.');

        $this->assertSame('get_campaign', $operation->intent);
        $this->assertSame(['campaign_id' => 11], $operation->parameters);
        $this->assertSame('completed', $operation->status);
        $reply = $this->lastReply($conversation);
        $this->assertStringContainsString('Inner Cove Spring (#11)', $reply);
        $this->assertStringContainsString('Channel: Facebook', $reply);
        $this->assertStringContainsString('Daily budget: 160', $reply);
        $this->assertStringContainsString('Impressions: 4,079', $reply);
        $this->assertStringNotContainsString('hidden-value', $reply);
        $this->assertStringNotContainsString('booking', $reply);

        $this->get('/admin/workspace/'.$conversation->id)->assertOk()->assertSee('Campaign ID');
    }

    public function test_repeating_a_read_fetches_fresh_data(): void
    {
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'What are the active campaigns?');
        FakeSbuMcp::$campaigns[0]['name'] = 'Inner Cove Summer';

        $operation = $this->ask($conversation, 'What are the active campaigns?');

        $this->assertSame('completed', $operation->status);
        $this->assertStringContainsString('Inner Cove Summer', $this->lastReply($conversation));
    }

    public function test_details_without_history_look_up_the_matching_campaign(): void
    {
        $conversation = $this->campaignConversation();

        $operation = $this->ask($conversation, 'Show the details of the active campaign.');

        $this->assertSame('get_campaign', $operation->intent);
        $this->assertSame(11, $operation->parameters['campaign_id'] ?? null);
        $this->assertSame('completed', $operation->status);
    }

    public function test_ambiguous_follow_up_asks_which_record(): void
    {
        FakeSbuMcp::$campaigns[] = ['id' => 12, 'name' => 'Harbor Winter', 'status' => 'active'];
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'List campaigns');

        $operation = $this->ask($conversation, 'Show details of this campaign');
        $this->assertSame('awaiting_clarification', $operation->status);
        $this->assertStringContainsString('#12 Harbor Winter', $this->lastReply($conversation));

        $operation = $this->ask($conversation, 'Harbor');
        $this->assertSame('completed', $operation->status);
        $this->assertSame(12, $operation->parameters['campaign_id'] ?? null);
    }

    public function test_clarification_form_answer_runs_the_read_directly(): void
    {
        FakeSbuMcp::$campaigns[] = ['id' => 12, 'name' => 'Harbor Winter', 'status' => 'active'];
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'List campaigns');
        $operation = $this->ask($conversation, 'Show details of this campaign');
        $this->assertSame('awaiting_clarification', $operation->status);

        $this->post('/admin/workspace/'.$conversation->id.'/messages', ['fields' => ['campaign_id' => '12']])->assertRedirect();

        $operation->refresh();
        $this->assertSame('completed', $operation->status);
        $this->assertSame(12, $operation->parameters['campaign_id'] ?? null);
    }

    public function test_related_list_reuses_the_campaign_in_context(): void
    {
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'What are the active campaigns?');

        $operation = $this->ask($conversation, 'Show the ads of this campaign');

        $this->assertSame('list_activities', $operation->intent);
        $this->assertSame(11, $operation->parameters['campaign_id'] ?? null);
    }

    public function test_repeated_write_is_still_blocked_without_booking_wording(): void
    {
        $conversation = $this->campaignConversation();
        $this->ask($conversation, 'What are the active campaigns?');

        $operation = $this->ask($conversation, 'Delete this campaign');
        $this->assertSame('delete_campaign', $operation->intent);
        $this->assertSame('awaiting_approval', $operation->status);
        $approval = $operation->approvals()->where('status', 'pending')->firstOrFail();
        $this->post('/admin/approvals/'.$approval->id.'/approve', ['reason' => 'Approved in test.'])->assertRedirect();
        $this->assertSame('Campaign deleted.', $this->lastReply($conversation));

        $this->ask($conversation, 'Delete campaign 11');
        $this->assertSame('That request was already completed. I did not run it again.', $this->lastReply($conversation));
    }

    private function campaignConversation(): AiConversation
    {
        $this->actingAs($this->makeAdmin(), 'admin');
        $tenant = $this->makeTenant('campaigniq', false, true);
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();

        return $tenant->conversations()->firstOrFail();
    }

    private function ask(AiConversation $conversation, string $body): AiOperationRequest
    {
        $this->travel(2)->seconds();
        $this->post('/admin/workspace/'.$conversation->id.'/messages', ['body' => $body])->assertRedirect();

        return $conversation->operations()->firstOrFail();
    }

    private function lastReply(AiConversation $conversation): string
    {
        return (string) $conversation->messages()->reorder()->where('role', 'assistant')->orderByDesc('created_at')->orderByDesc('id')->value('content');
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
