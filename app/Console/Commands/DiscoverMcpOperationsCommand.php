<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TenantConnector;
use App\Services\Connectors\Mcp\McpChannel;
use App\Services\Connectors\Mcp\McpOperationDiscovery;
use Illuminate\Console\Command;

/**
 * Re-reads tools/list for every ready MCP channel and auto-adds tenant operations.
 */
class DiscoverMcpOperationsCommand extends Command
{
    protected $signature = 'mcp:discover {--tenant= : Limit discovery to one tenant slug}';

    protected $description = 'Auto-add GekkoAI operations from each ready SBU MCP channel';

    public function handle(McpChannel $channel, McpOperationDiscovery $discovery): int
    {
        $query = TenantConnector::query()->with('tenant')->where('mode', McpChannel::MODE);
        $slug = trim((string) $this->option('tenant'));
        if ($slug !== '') {
            $query->whereHas('tenant', fn ($tenant) => $tenant->where('slug', $slug));
        }

        $failed = 0;
        foreach ($query->get() as $connector) {
            $name = (string) ($connector->tenant?->slug ?? $connector->id);
            if (! $channel->isConfigured($connector)) {
                $this->line($name.': skipped, MCP is not configured.');
                continue;
            }
            try {
                $count = $discovery->sync($connector);
                $this->info($name.': '.$count.' operations enabled.');
            } catch (\Throwable $exception) {
                $failed++;
                $this->error($name.': '.$exception->getMessage());
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
