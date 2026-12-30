<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AudioRequest;
use App\Http\Requests\Admin\MessageRequest;
use App\Http\Requests\Admin\TranscriptConfirmRequest;
use App\Models\AiConversation;
use App\Models\AiTranscription;
use App\Models\Tenant;
use App\Services\AccessService;
use App\Services\WorkspaceChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly WorkspaceChatService $chat,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $tenant = $this->selectedTenant($request);
        if ($tenant === null) {
            return view('admin.workspace.empty', ['tenants' => $this->access->selectableTenantsFor($request->user('admin'))]);
        }
        $conversation = AiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->latest('updated_at')
            ->first();
        if ($conversation === null) {
            $conversation = $this->makeConversation($request, $tenant);
        }

        return redirect()->route('admin.workspace.show', $conversation);
    }

    public function start(Request $request): RedirectResponse
    {
        $data = $request->validate(['tenant_id' => ['required', 'uuid']]);
        $tenant = Tenant::query()->with('connector')->findOrFail($data['tenant_id']);
        $this->access->assert($request->user('admin'), $tenant, 'ai.chat.use');
        $this->access->assertSelectable($request->user('admin'), $tenant);
        $request->session()->put('selected_tenant_id', $tenant->id);

        return redirect()->route('admin.workspace.show', $this->makeConversation($request, $tenant));
    }

    public function show(Request $request, AiConversation $conversation): View|JsonResponse
    {
        $this->guard($request, $conversation);
        $request->session()->put('selected_tenant_id', $conversation->tenant_id);

        // Live chat refreshes the thread without a full page reload.
        if ($request->expectsJson()) {
            return $this->jsonOk('Conversation loaded.', $this->chat->snapshot($conversation));
        }

        $conversation->load(['messages', 'tenant.connector', 'tenant.operations', 'operations.approvals', 'operations.steps']);
        $tenants = $this->access->selectableTenantsFor($request->user('admin'));
        $conversations = AiConversation::query()
            ->where('tenant_id', $conversation->tenant_id)
            ->latest('updated_at')
            ->limit(30)
            ->get();
        $operation = $conversation->operations->first();
        $pendingTranscript = null;
        $transcriptId = $request->session()->get('transcript_id');
        if (is_string($transcriptId) && $transcriptId !== '') {
            $pendingTranscript = AiTranscription::query()
                ->where('tenant_id', $conversation->tenant_id)
                ->find($transcriptId);
        }

        $artifacts = $this->chat->artifacts($conversation);

        return view('admin.workspace.show', compact('conversation', 'tenants', 'conversations', 'operation', 'pendingTranscript', 'artifacts'));
    }

    public function message(MessageRequest $request, AiConversation $conversation): RedirectResponse|JsonResponse
    {
        $this->guard($request, $conversation, 'ai.chat.use');
        $body = trim($request->string('body')->toString());
        $fields = array_filter($request->input('fields', []), static fn ($value): bool => $value !== null && $value !== '');
        if ($body === '' && $fields === []) {
            if ($request->expectsJson()) {
                return $this->jsonFail('Enter an instruction.', 422);
            }

            return back()->with('error', 'Enter an instruction.');
        }

        $workspace = $this->chat->send($conversation, $request->user('admin'), $body, $fields);
        if ($request->expectsJson()) {
            return $this->jsonOk('Instruction processed.', $workspace);
        }

        return redirect()->route('admin.workspace.show', $conversation);
    }

    public function audio(AudioRequest $request, AiConversation $conversation): RedirectResponse|JsonResponse
    {
        $this->guard($request, $conversation, 'ai.chat.use');
        $data = $request->validated();
        $transcription = $this->chat->transcribe($conversation, $data['audio'], $data['language'] ?? null);
        $spoken = $this->chat->spokenText($transcription);
        $meta = is_array($transcription->transcription_metadata) ? $transcription->transcription_metadata : [];

        // Live chat receives the transcript and decides when to send, so Undo can cancel it.
        if ($request->expectsJson()) {
            return $this->jsonOk(
                $spoken !== '' ? 'The recording was transcribed.' : $this->audioNotice($meta),
                [
                    'transcription' => $this->chat->transcriptionPayload($transcription),
                    'auto_send' => $spoken !== '',
                ],
            );
        }

        // Without JavaScript, send the words as soon as the speech model returns them.
        if ($spoken !== '') {
            $this->chat->confirmAndSend($conversation, $request->user('admin'), $transcription, $spoken);

            return redirect()->route('admin.workspace.show', $conversation)
                ->with('success', 'Voice instruction sent.');
        }

        return redirect()->route('admin.workspace.show', $conversation)
            ->with('transcript_id', $transcription->id)
            ->with('success', $this->audioNotice($meta));
    }

    public function confirmTranscript(TranscriptConfirmRequest $request, AiConversation $conversation): RedirectResponse|JsonResponse
    {
        $this->guard($request, $conversation, 'ai.chat.use');
        $data = $request->validated();
        $transcription = AiTranscription::query()
            ->where('tenant_id', $conversation->tenant_id)
            ->findOrFail($data['transcription_id']);
        $workspace = $this->chat->confirmAndSend(
            $conversation,
            $request->user('admin'),
            $transcription,
            trim($data['corrected_transcript']),
        );
        if ($request->expectsJson()) {
            return $this->jsonOk('Instruction processed.', $workspace);
        }

        return redirect()->route('admin.workspace.show', $conversation);
    }

    public function conversations(Request $request): View
    {
        $ids = $this->access->scopedTenantIds($request->user('admin'), $request->session()->get('selected_tenant_id'));
        $status = (string) $request->query('status', '');
        $conversations = AiConversation::query()
            ->with('tenant')
            ->whereIn('tenant_id', $ids)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->latest('updated_at')
            ->paginate(150)
            ->withQueryString();

        return view('admin.conversations.index', compact('conversations', 'status'));
    }

    private function selectedTenant(Request $request): ?Tenant
    {
        $tenants = $this->access->selectableTenantsFor($request->user('admin'));
        $selected = $request->session()->get('selected_tenant_id');
        if (is_string($selected) && $selected !== 'all') {
            $tenant = $tenants->firstWhere('id', $selected);
            if ($tenant instanceof Tenant) {
                return $tenant;
            }
        }

        return $tenants->firstWhere('slug', 'the-inner-cove') ?? $tenants->first();
    }

    private function makeConversation(Request $request, Tenant $tenant): AiConversation
    {
        $this->access->assert($request->user('admin'), $tenant, 'ai.chat.use');
        $this->access->assertSelectable($request->user('admin'), $tenant);
        $conversation = new AiConversation;
        $conversation->tenant_id = $tenant->id;
        $conversation->user_id = $request->user('admin')->id;
        $conversation->title = 'New conversation';
        $conversation->status = 'open';
        $conversation->model_provider = 'deterministic';
        $conversation->model_name = 'Gekko baseline parser';
        $conversation->save();

        return $conversation;
    }

    private function guard(Request $request, AiConversation $conversation, string $permission = 'tenants.view'): void
    {
        $conversation->loadMissing('tenant.connector');
        $this->access->assert($request->user('admin'), $conversation->tenant, $permission);
        $this->access->assertSelectable($request->user('admin'), $conversation->tenant);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function audioNotice(array $meta): string
    {
        if (($meta['status'] ?? '') === 'provider_error') {
            return (string) ($meta['detail'] ?? 'The speech service did not return words. Type them below.');
        }

        return 'Recording stored. No transcription model is configured, so confirm the words below before they are sent.';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonOk(string $message, array $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    private function jsonFail(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => [],
        ], $status);
    }
}
