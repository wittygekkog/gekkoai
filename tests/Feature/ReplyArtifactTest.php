<?php

namespace Tests\Feature;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiOperationRequest;
use App\Services\Ai\DiscoveredOperationResolver;
use Tests\PlatformTestCase;
use Tests\Support\FakeSbuMcp;

class ReplyArtifactTest extends PlatformTestCase
{
    private AiConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->makeAdmin(), 'admin');
        $tenant = $this->makeTenant('campaigniq', false, true);
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id])->assertRedirect();
        $this->conversation = $tenant->conversations()->firstOrFail();
    }

    public function test_list_becomes_a_table_whose_rows_open_details(): void
    {
        $table = $this->ask('What are the active campaigns?');

        $this->assertSame('table', $table['type']);
        $this->assertSame('Campaigns', $table['title']);
        $this->assertSame(['Status: active'], $table['filters']);
        $this->assertSame('Inner Cove Spring', $table['rows'][0]['label']);
        $this->assertSame('ok', $table['rows'][0]['status']['tone']);
        $this->assertTrue(collect($table['columns'])->firstWhere('key', 'daily_budget')['numeric']);
        $this->assertStringNotContainsString('hidden-value', json_encode($table));

        $record = $this->ask($table['rows'][0]['prompt']);

        $this->assertSame('get_campaign', $this->operation()->intent);
        $this->assertSame('record', $record['type']);
        $this->assertSame('Inner Cove Spring', $record['title']);
        $this->assertContains('4,079', array_column($record['metrics'], 'value'));
        $this->assertContains(['label' => 'Channel', 'value' => 'Facebook'], $record['fields']);
        $this->assertStringNotContainsString('hidden-value', json_encode($record));

        $related = $this->ask($record['suggestions'][0]['prompt']);
        $this->assertSame('list_activities', $this->operation()->intent);
        $this->assertSame(11, $this->operation()->parameters['campaign_id']);
        $this->assertNull($related['rows'][0]['prompt']);
    }

    public function test_parent_id_does_not_open_a_child_record(): void
    {
        $id = ['type' => 'integer'];
        $tool = static fn (array $properties, array $required = []): array => ['required' => $required, 'read_only' => true, 'description' => '', 'input_schema' => ['properties' => $properties]];
        $operations = [
            'list_campaigns' => $tool([]),
            'get_campaign' => $tool(['campaign_id' => $id], ['campaign_id']),
            'list_activities' => $tool(['campaign_id' => $id], ['campaign_id']),
            'get_activity' => $tool(['campaign_id' => $id, 'activity_id' => $id], ['campaign_id', 'activity_id']),
        ];
        $resolver = app(DiscoveredOperationResolver::class);

        $list = $resolver->resolve(['instruction' => 'List activities of campaign #36', 'operations' => $operations]);
        $this->assertSame('list_activities', $list['intent']);
        $this->assertSame(['campaign_id' => 36], $list['parameters']);

        $detail = $resolver->resolve(['instruction' => 'Show campaign details #36', 'operations' => $operations]);
        $this->assertSame('get_campaign', $detail['intent']);
        $this->assertSame(['campaign_id' => 36], $detail['parameters']);
    }

    public function test_server_rendered_page_embeds_cards_safely(): void
    {
        FakeSbuMcp::$campaigns[0]['name'] = '</script><script>alert(1)</script>Launch';
        $this->ask('List campaigns');

        $this->get('/admin/workspace/'.$this->conversation->id)
            ->assertOk()
            ->assertSee('js/reply-artifacts.js', false)
            ->assertSee('css/reply-artifacts.css', false)
            ->assertDontSee('</script><script>alert(1)', false);
    }

    public function test_choices_can_be_answered_by_clicking(): void
    {
        FakeSbuMcp::$campaigns[] = ['id' => 12, 'name' => 'Harbor Winter', 'status' => 'active'];
        $this->ask('List campaigns');

        $choices = $this->ask('Show details of this campaign');
        $this->assertSame('choices', $choices['type']);
        $this->assertTrue($choices['open']);
        $this->assertSame('Harbor Winter', $choices['options'][1]['label']);

        $record = $this->ask('#'.$choices['options'][1]['id']);
        $this->assertSame('Harbor Winter', $record['title']);
    }

    public function test_dashboard_sections(): void
    {
        $this->assertSame('dashboard', $this->ask('Show the dashboard')['type']);

        $dashboard = $this->store('get_dashboard', [
            'currency' => 'PHP',
            'revenue' => 12500,
            'roi' => -4.5,
            'orders_by_status' => ['paid' => 8, 'pending' => 2],
            'trend' => [['date' => '2026-12-01', 'clicks' => 3], ['date' => '2026-12-02', 'clicks' => 9], ['date' => '2026-12-03', 'clicks' => 5]],
            'recent' => [['id' => 1, 'name' => 'Spring']],
        ]);

        $this->assertSame('₱12,500', $dashboard['metrics'][0]['value']);
        $this->assertSame('bad', $dashboard['metrics'][1]['tone']);
        $this->assertSame(['breakdown', 'chart', 'table'], array_column($dashboard['sections'], 'type'));
    }

    public function test_unsafe_links_are_dropped_and_unknown_shapes_stay_plain(): void
    {
        $record = $this->store('get_campaign', ['id' => 5, 'name' => 'X', 'website' => 'javascript:alert(1)', 'url' => 'https://example.test/x', 'image_url' => 'http://example.test/a.png']);
        $this->assertSame([['label' => 'Open link', 'url' => 'https://example.test/x']], $record['links']);
        $this->assertNull($record['image']);

        $this->assertNull($this->store('get_dashboard', ['message' => 'Nothing to report.']));
    }

    public function test_older_replies_get_cards_too(): void
    {
        $this->ask('List campaigns');
        $message = $this->conversation->messages()->where('role', 'assistant')->firstOrFail();
        $message->structured_content = ['kind' => 'read', 'result' => $message->structured_content['result']];
        $message->save();

        $this->assertSame('table', $this->latest()['type']);
    }

    public function test_unsupported_requests_offer_working_suggestions(): void
    {
        $notice = $this->ask('Sing me a lullaby');
        $this->assertSame('notice', $notice['type']);
        $this->assertNotEmpty($notice['suggestions']);

        foreach ($notice['suggestions'] as $suggestion) {
            $this->ask($suggestion['prompt']);
            $this->assertSame('completed', $this->operation()->status);
        }
    }

    public function test_approval_and_result_cards(): void
    {
        $approval = $this->ask('Delete campaign 11');
        $this->assertSame('approval', $approval['type']);
        $this->assertSame('Awaiting approval', $approval['state']['label']);

        $this->travel(2)->seconds();
        $this->post('/admin/approvals/'.$this->operation()->approvals()->firstOrFail()->id.'/approve', ['reason' => 'ok'])->assertRedirect();

        $done = $this->latest();
        $this->assertSame('ok', $done['tone']);
        $this->assertSame('Campaign deleted.', $done['text']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ask(string $body): ?array
    {
        $this->travel(2)->seconds();
        $messages = $this->postJson('/admin/workspace/'.$this->conversation->id.'/messages', ['body' => $body])->assertOk()->json('data.messages');

        return end($messages)['artifact'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latest(): ?array
    {
        $messages = $this->getJson('/admin/workspace/'.$this->conversation->id)->assertOk()->json('data.messages');

        return end($messages)['artifact'];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function store(string $operation, array $result): ?array
    {
        $this->travel(2)->seconds();
        $message = new AiMessage;
        $message->conversation_id = $this->conversation->id;
        $message->tenant_id = $this->conversation->tenant_id;
        $message->role = 'assistant';
        $message->message_type = 'execution_result';
        $message->content = 'Plain reply';
        $message->structured_content = ['kind' => 'read', 'operation' => $operation, 'result' => $result];
        $message->save();

        return $this->latest();
    }

    private function operation(): AiOperationRequest
    {
        return $this->conversation->operations()->firstOrFail();
    }
}
