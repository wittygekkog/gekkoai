<?php

namespace Tests\Feature;

use App\Models\AiOperationRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\PlatformTestCase;
use Tests\Support\FakeSbuMcp;

class WorkspaceChatTest extends PlatformTestCase
{
    public function test_json_message_returns_the_workspace_without_a_redirect(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->postJson('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Check availability for two guests.',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.conversation.id', $conversation->id)
            ->assertJsonPath('data.messages.0.role', 'user');

        $this->assertNotNull($conversation->operations()->first());
        $this->assertSame(0, FakeSbuMcp::bookingCount());
    }

    public function test_json_audio_transcribes_without_sending_an_instruction(): void
    {
        config([
            'gekko.speech_provider' => 'openai',
            'services.openai.key' => 'test-key',
            'services.openai.speech_model' => 'whisper-1',
            'services.openai.base_url' => 'https://api.openai.com/v1',
        ]);
        Http::fake([
            'api.openai.com/*' => Http::response(['text' => 'Check availability for two guests.'], 200),
        ]);

        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/audio', [
            'audio' => UploadedFile::fake()->createWithContent('note.wav', $this->wav()),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.auto_send', true)
            ->assertJsonPath('data.transcription.transcript', 'Check availability for two guests.');

        $this->assertSame(0, AiOperationRequest::query()->count());
        $this->assertSame(0, FakeSbuMcp::bookingCount());
    }

    public function test_form_audio_sends_the_transcript_when_speech_returns_words(): void
    {
        config([
            'gekko.speech_provider' => 'openai',
            'services.openai.key' => 'test-key',
            'services.openai.speech_model' => 'whisper-1',
            'services.openai.base_url' => 'https://api.openai.com/v1',
        ]);
        Http::fake([
            'api.openai.com/*' => Http::response(['text' => 'Check availability for two guests.'], 200),
        ]);

        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/audio', [
            'audio' => UploadedFile::fake()->createWithContent('note.wav', $this->wav()),
        ])->assertRedirect(route('admin.workspace.show', $conversation));

        $this->assertSame(1, $conversation->messages()->where('role', 'user')->count());
        $this->assertSame('Check availability for two guests.', $conversation->messages()->where('role', 'user')->first()?->content);
        $this->assertSame(0, FakeSbuMcp::bookingCount());
    }

    public function test_empty_transcript_does_not_send_an_instruction(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->post('/admin/workspace/'.$conversation->id.'/audio', [
            'audio' => UploadedFile::fake()->createWithContent('note.wav', $this->wav()),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.auto_send', false)
            ->assertJsonPath('data.transcription.transcript', null);

        $this->assertSame(0, $conversation->messages()->count());
        $this->assertSame(0, AiOperationRequest::query()->count());
    }

    public function test_workspace_page_includes_the_live_composer(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->get('/admin/workspace/'.$conversation->id)
            ->assertOk()
            ->assertSee('Ask GekkoAi, or tap the mic and speak', false)
            ->assertSee('id="messageForm"', false)
            ->assertSee('composer-dock', false)
            ->assertSee('id="voiceUndo"', false)
            ->assertSee('workspaceRoot', false)
            ->assertSee('css/gekko.css?v=', false);
    }

    public function test_json_workspace_refresh_returns_messages(): void
    {
        $admin = $this->makeAdmin();
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->actingAs($admin, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();
        $this->post('/admin/workspace/'.$conversation->id.'/messages', [
            'body' => 'Check availability for two guests.',
        ]);

        $this->getJson('/admin/workspace/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.conversation.id', $conversation->id);
    }

    public function test_a_viewer_cannot_upload_workspace_audio(): void
    {
        $viewer = $this->makeAdmin(['username' => 'viewer', 'admin_type' => 1, 'access_scope' => 'assigned']);
        $tenant = $this->makeTenant('the-inner-cove', true);
        $this->assign($viewer, $tenant, 'sbu_viewer');
        $operator = $this->makeAdmin(['username' => 'owner']);
        $this->actingAs($operator, 'admin');
        $this->post('/admin/workspace', ['tenant_id' => $tenant->id]);
        $conversation = $tenant->conversations()->firstOrFail();

        $this->actingAs($viewer->fresh(), 'admin')
            ->post('/admin/workspace/'.$conversation->id.'/audio', [
                'audio' => UploadedFile::fake()->createWithContent('note.wav', $this->wav()),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    private function wav(): string
    {
        $pcm = str_repeat("\0", 32);
        $size = 36 + strlen($pcm);

        return 'RIFF'.pack('V', $size).'WAVEfmt '.pack('V', 16)
            .pack('v', 1).pack('v', 1).pack('V', 8000).pack('V', 8000)
            .pack('v', 1).pack('v', 8).'data'.pack('V', strlen($pcm)).$pcm;
    }
}
