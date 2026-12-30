<?php

declare(strict_types=1);

namespace App\Services\Mobile;

use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\AiOperationRequest;
use App\Models\Tenant;
use App\Models\TenantOperation;
use App\Services\AccessService;
use App\Services\Ai\McpVocabulary;
use App\Services\Connectors\Mcp\McpOperationDiscovery;
use App\Services\Operations\ReplyArtifactBuilder;
use App\Services\WorkspaceChatService;

/**
 * The workspace thread for the Android app.
 * It carries the same reply cards as the web workspace, plus what the app needs to draw
 * its header, starter shortcuts, follow-up form, and approval actions.
 */
final class MobileChatService
{
    /** Older replies beyond this many cards keep their plain text so long threads stay light on mobile data. */
    private const MAX_CARDS = 60;

    public function __construct(
        private readonly WorkspaceChatService $chat,
        private readonly ReplyArtifactBuilder $artifacts,
        private readonly AccessService $access,
        private readonly McpVocabulary $vocabulary,
        private readonly McpOperationDiscovery $discovery,
    ) {}

    /**
     * Read-only view of one conversation. It never calls the SBU or the pipeline.
     *
     * @return array<string, mixed>
     */
    public function snapshot(AiConversation $conversation, Admin $admin): array
    {
        $workspace = $this->chat->snapshot($conversation);
        $conversation->loadMissing('tenant.operations');

        $cards = 0;
        foreach (array_reverse(array_keys($workspace['messages'])) as $index) {
            if ($workspace['messages'][$index]['artifact'] !== null && ++$cards > self::MAX_CARDS) {
                $workspace['messages'][$index]['artifact'] = null;
            }
        }

        $tenant = $conversation->tenant;
        $canChat = $this->access->allows($admin, $tenant, 'ai.chat.use');
        $workspace['channel'] = [
            'mode' => (string) ($tenant->connector->mode ?? 'mcp'),
            'status' => (string) ($tenant->connector->status ?? 'not_configured'),
            'operations' => $tenant->operations->where('enabled', true)->count(),
            'starters' => $canChat ? $this->artifacts->startersFor($conversation) : [],
            // Hints for the interface only. Every action is authorized again on the server.
            'can_chat' => $canChat,
            'can_approve' => $this->access->allows($admin, $tenant, 'ai.operations.approve'),
            'can_reject' => $this->access->allows($admin, $tenant, 'ai.operations.reject'),
        ];

        $latest = $conversation->operations->first();
        if ($latest instanceof AiOperationRequest && is_array($workspace['latest_operation'])) {
            $workspace['latest_operation']['field_inputs'] = $this->fieldInputs($tenant, $latest);
        }

        return $workspace;
    }

    /**
     * Learn the SBU's MCP operations when a conversation is started, so shortcuts are ready before the first message.
     */
    public function prepare(Tenant $tenant): void
    {
        try {
            $this->discovery->ensure($tenant);
        } catch (\Throwable) {
            // The pipeline tries again with the first message and fails closed if nothing matches.
        }
    }

    /**
     * Input hints for the fields a clarification asks for.
     *
     * @return list<array{name: string, type: string, options: list<string>}>
     */
    private function fieldInputs(Tenant $tenant, AiOperationRequest $operation): array
    {
        $missing = is_array($operation->missing_fields) ? $operation->missing_fields : [];
        if ($missing === [] || $operation->status !== 'awaiting_clarification') {
            return [];
        }
        $tool = $tenant->operations->firstWhere('operation_name', $operation->intent);
        $properties = $tool instanceof TenantOperation ? $this->vocabulary->properties(['input_schema' => $tool->input_schema ?? []]) : [];

        $inputs = [];
        foreach ($missing as $field) {
            if (! is_string($field) || $field === '') {
                continue;
            }
            $schema = $properties[$field] ?? [];
            $type = $this->vocabulary->type($schema);
            $options = array_values(array_map('strval', array_filter(is_array($schema['enum'] ?? null) ? $schema['enum'] : [], 'is_scalar')));
            if ($type === 'boolean') {
                $options = ['true', 'false'];
            }
            $inputs[] = [
                'name' => $field,
                'type' => match (true) {
                    in_array($field, ['arrival', 'departure'], true), ($schema['format'] ?? null) === 'date' => 'date',
                    $field === 'email', ($schema['format'] ?? null) === 'email' => 'email',
                    $field === 'guests' => 'integer',
                    in_array($type, ['integer', 'number', 'boolean', 'array'], true) => $type,
                    default => 'string',
                },
                'options' => array_slice($options, 0, 30),
            ];
        }

        return $inputs;
    }
}
