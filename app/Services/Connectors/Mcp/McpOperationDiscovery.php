<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

use App\Models\Tenant;
use App\Models\TenantConnector;
use App\Models\TenantOperation;
use Illuminate\Support\Facades\DB;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

/**
 * Auto-adds tenant operations from the SBU MCP tools/list.
 * The model never registers a tool. Discovery only copies what the channel already exposes.
 */
final class McpOperationDiscovery
{
    public function __construct(
        private readonly McpHttpClient $client,
        private readonly McpChannel $channel,
        private readonly McpToolClassifier $classifier,
        private readonly McpToolMap $map,
    ) {}

    /**
     * Discover when the channel is ready and this SBU has no MCP-sourced operations yet.
     */
    public function ensure(Tenant $tenant): int
    {
        $tenant->loadMissing(['connector', 'operations']);
        if (! $this->channel->isValid($tenant->connector)) {
            return 0;
        }

        $hasDiscovered = $tenant->operations->contains(
            static fn (TenantOperation $operation): bool => $operation->source === 'mcp' && $operation->enabled,
        );
        if ($hasDiscovered) {
            return 0;
        }

        return $this->sync($tenant->connector);
    }

    /**
     * Replace the MCP-sourced operation set with the tools currently listed by the channel.
     */
    public function sync(TenantConnector $connector): int
    {
        $connector->loadMissing('tenant');
        if (! $this->channel->isConfigured($connector)) {
            throw new BusinessRuleException('connector', implode(' ', $this->channel->selectionBlockers($connector)));
        }

        $classified = [];
        foreach ($this->client->listToolDefinitions($connector) as $tool) {
            $row = $this->classifier->classify($tool);
            if ($row !== null) {
                $classified[$row['name']] = $row;
            }
        }
        if ($classified === []) {
            throw new BusinessRuleException('connector', 'The MCP channel did not list any usable tools.');
        }

        $tenantId = (string) $connector->tenant_id;
        $slug = (string) $connector->tenant?->slug;

        DB::transaction(function () use ($tenantId, $slug, $classified): void {
            $seen = [];
            foreach ($classified as $tool) {
                $seen[] = $tool['name'];
                $operation = TenantOperation::query()->firstOrNew([
                    'tenant_id' => $tenantId,
                    'operation_name' => $tool['name'],
                ]);
                // Keep a catalog alias if one already uses this operation name.
                if ($operation->exists && $operation->source !== 'mcp' && $operation->mcp_tool === null) {
                    continue;
                }

                $operation->mcp_tool = $tool['name'];
                $operation->source = 'mcp';
                $operation->version = '1.0';
                $operation->description = $tool['description'];
                $operation->input_schema = $tool['input_schema'];
                $operation->output_schema = ['type' => 'object'];
                $operation->risk_level = $tool['risk'];
                $operation->enabled = ! $tool['chat_blocked'];
                $operation->approval_required = $tool['approval_required'];
                $operation->read_only = $tool['read_only'];
                $operation->required_fields = $tool['required_fields'];
                $operation->save();
            }

            TenantOperation::query()
                ->where('tenant_id', $tenantId)
                ->where('source', 'mcp')
                ->whereNotIn('operation_name', $seen)
                ->update(['enabled' => false]);

            $this->syncCatalogAliases($tenantId, $slug, array_keys($classified));
        });

        return TenantOperation::query()
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->count();
    }

    /**
     * Keep Inner Cove booking aliases aligned with the tools the channel still exposes.
     *
     * @param  list<string>  $availableTools
     */
    private function syncCatalogAliases(string $tenantId, string $slug, array $availableTools): void
    {
        foreach ($this->map->operationsFor($slug) as $operation => $mapped) {
            $row = TenantOperation::query()
                ->where('tenant_id', $tenantId)
                ->where('operation_name', $operation)
                ->first();
            if (! $row instanceof TenantOperation) {
                continue;
            }
            $row->enabled = in_array($mapped['tool'], $availableTools, true);
            $row->save();
        }
    }
}
