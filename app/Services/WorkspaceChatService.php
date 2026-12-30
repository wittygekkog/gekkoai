<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\AiTranscription;
use App\Services\Mobile\PlatformPayload;
use App\Services\Operations\InstructionPipeline;
use App\Services\Operations\ReplyArtifactBuilder;
use Illuminate\Http\UploadedFile;

/**
 * Workspace chat actions: send an instruction, store a recording, confirm leftover words.
 * Audio upload stores and transcribes. The pipeline runs only when words are sent.
 */
final class WorkspaceChatService
{
    public function __construct(
        private readonly InstructionPipeline $pipeline,
        private readonly AudioIntakeService $audio,
        private readonly PlatformPayload $payload,
        private readonly ReplyArtifactBuilder $artifacts,
    ) {}

    /**
     * Cards for the server-rendered thread.
     *
     * @return array<string, array<string, mixed>>
     */
    public function artifacts(AiConversation $conversation): array
    {
        return $this->artifacts->forConversation($conversation);
    }

    /**
     * Current thread, messages, and latest operation for the live workspace.
     *
     * @return array<string, mixed>
     */
    public function snapshot(AiConversation $conversation): array
    {
        $conversation->load([
            'messages',
            'tenant.connector',
            'operations.approvals',
            'operations.clarifications',
            'operations.executions',
            'operations.steps',
        ]);

        $workspace = $this->payload->workspace($conversation);
        $artifacts = $this->artifacts->forConversation($conversation);
        $workspace['messages'] = collect($workspace['messages'])
            ->map(static fn (array $message): array => $message + ['artifact' => $artifacts[$message['id']] ?? null])
            ->values()
            ->all();

        return $workspace;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function send(AiConversation $conversation, Admin $admin, string $body, array $fields = []): array
    {
        $this->pipeline->handle($conversation, $admin, $body, $fields);
        $conversation->refresh();

        return $this->snapshot($conversation);
    }

    /**
     * Store the clip and ask the speech model for words. Nothing is executed here.
     */
    public function transcribe(AiConversation $conversation, UploadedFile $file, ?string $language): AiTranscription
    {
        return $this->audio->store($conversation, $file, $this->normalizeLanguage($language, $conversation));
    }

    /**
     * Persist the confirmed words, then send them as a normal instruction.
     *
     * @return array<string, mixed>
     */
    public function confirmAndSend(
        AiConversation $conversation,
        Admin $admin,
        AiTranscription $transcription,
        string $corrected,
    ): array {
        $transcription->corrected_transcript = $corrected;
        $transcription->save();

        return $this->send($conversation, $admin, $corrected);
    }

    public function spokenText(AiTranscription $transcription): string
    {
        $corrected = trim((string) $transcription->corrected_transcript);
        if ($corrected !== '') {
            return $corrected;
        }

        return trim((string) $transcription->transcript);
    }

    /**
     * @return array<string, mixed>
     */
    public function transcriptionPayload(AiTranscription $transcription): array
    {
        return $this->payload->transcription($transcription);
    }

    private function normalizeLanguage(?string $language, AiConversation $conversation): ?string
    {
        if ($language === 'fil') {
            $language = 'tl';
        }
        if (in_array($language, ['en', 'tl'], true)) {
            return $language;
        }

        $conversation->loadMissing('tenant');
        $locale = strtolower((string) ($conversation->tenant?->locale ?? ''));

        return in_array($locale, ['en', 'tl'], true) ? $locale : null;
    }
}
