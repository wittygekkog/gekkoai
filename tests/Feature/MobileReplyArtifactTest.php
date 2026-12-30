<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\AiOperationRequest;
use App\Models\Tenant;
use App\Services\WorkspaceChatService;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\PlatformTestCase;
use Tests\Support\FakeSbuMcp;

class MobileReplyArtifactTest extends PlatformTestCase
{
    private Tenant $tenant;

    private string $token;

    private string $conversationId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('campaigniq', false, true);
        $this->token = $this->tokenFor($this->makeAdmin());
        $this->conversationId = $this->withToken($this->token)
            ->postJson('/api/v1/conversations', ['tenant_id' => $this->tenant->id])
            ->assertCreated()
            ->json('data.conversation.id');
    }

    public function test_mobile_replies_carry_the_same_cards_as_the_web(): void
    {
        $sent = $this->ask(['body' => 'List campaigns']);
        $table = $this->latest($sent);
        $this->assertSame('table', $table['type']);
        $this->assertSame('Inner Cove Spring', $table['rows'][0]['label']);
        $sent->assertJsonPath('data.operation.intent', 'list_campaigns');
        $this->assertStringNotContainsString('hidden-value', $sent->getContent());

        $record = $this->latest($this->ask(['body' => $table['rows'][0]['prompt']]));
        $this->assertSame('record', $record['type']);

        $web = app(WorkspaceChatService::class)->snapshot(AiConversation::query()->findOrFail($this->conversationId));
        $this->assertEquals(
            json_decode(json_encode(array_column($web['messages'], 'artifact')), true),
            array_column($this->show()->json('data.messages'), 'artifact'),
        );
    }

    public function test_new_conversation_offers_read_only_shortcuts_and_refresh_stays_offline(): void
    {
        $calls = Http::recorded()->count();
        $channel = $this->show()->json('data.channel');

        $this->assertSame($calls, Http::recorded()->count());
        $this->assertSame('mcp', $channel['mode']);
        $this->assertSame('ready', $channel['status']);
        $this->assertTrue($channel['can_chat']);
        $this->assertTrue($channel['can_approve']);
        $this->assertNotEmpty($channel['starters']);
        $this->assertStringNotContainsString('Delete', json_encode($channel['starters']));
        $this->assertSame(0, AiOperationRequest::query()->count());

        $this->ask(['body' => $channel['starters'][0]['prompt']])->assertJsonPath('data.operation.status', 'completed');
    }

    public function test_choices_and_follow_up_fields_answer_a_clarification(): void
    {
        FakeSbuMcp::$campaigns[] = ['id' => 12, 'name' => 'Harbor Winter', 'status' => 'active'];
        $this->ask(['body' => 'List campaigns']);

        $asked = $this->ask(['body' => 'Show details of this campaign']);
        $this->assertSame('choices', $this->latest($asked)['type']);
        $asked->assertJsonPath('data.latest_operation.field_inputs.0', ['name' => 'campaign_id', 'type' => 'integer', 'options' => []]);

        $this->withToken($this->token)
            ->postJson('/api/v1/conversations/'.$this->conversationId.'/messages', ['fields' => ['campaign_id' => ['nested']]])
            ->assertUnprocessable();

        $answered = $this->ask(['body' => '', 'fields' => ['campaign_id' => '12']]);
        $this->assertSame('Harbor Winter', $this->latest($answered)['title']);
    }

    public function test_writes_wait_for_an_explicit_approval(): void
    {
        $asked = $this->ask(['body' => 'Delete campaign 11']);
        $this->assertSame('approval', $this->latest($asked)['type']);
        $asked->assertJsonPath('data.latest_operation.status', 'awaiting_approval');

        $this->travel(2)->seconds();
        $this->withToken($this->token)
            ->postJson('/api/v1/approvals/'.$asked->json('data.latest_operation.approvals.0.id').'/approve', ['reason' => 'ok'])
            ->assertOk();

        $shown = $this->show();
        $this->assertSame('ok', $this->latest($shown)['tone']);
        $approval = collect($shown->json('data.messages'))->pluck('artifact')->firstWhere('type', 'approval');
        $this->assertSame('Approved', $approval['state']['label']);
    }

    public function test_permissions_shape_the_available_actions(): void
    {
        $viewer = $this->makeAdmin(['username' => 'viewer']);
        $this->assign($viewer, $this->tenant, 'sbu_viewer');
        $this->withToken($this->tokenFor($viewer))->getJson('/api/v1/conversations/'.$this->conversationId)
            ->assertOk()
            ->assertJsonPath('data.channel.can_chat', false)
            ->assertJsonPath('data.channel.can_approve', false)
            ->assertJsonPath('data.channel.starters', []);

        $operator = $this->makeAdmin(['username' => 'op']);
        $this->assign($operator, $this->tenant, 'sbu_operator');
        $this->withToken($this->tokenFor($operator))->getJson('/api/v1/conversations/'.$this->conversationId)
            ->assertOk()
            ->assertJsonPath('data.channel.can_chat', true)
            ->assertJsonPath('data.channel.can_approve', false)
            ->assertJsonPath('data.channel.can_reject', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ask(array $payload): TestResponse
    {
        $this->travel(2)->seconds();

        return $this->withToken($this->token)->postJson('/api/v1/conversations/'.$this->conversationId.'/messages', $payload)->assertOk();
    }

    private function show(): TestResponse
    {
        return $this->withToken($this->token)->getJson('/api/v1/conversations/'.$this->conversationId)->assertOk();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latest(TestResponse $response): ?array
    {
        $messages = $response->json('data.messages');

        return end($messages)['artifact'];
    }

    private function tokenFor(Admin $admin): string
    {
        return (string) $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'secret1'])->assertOk()->json('data.access_token');
    }
}
