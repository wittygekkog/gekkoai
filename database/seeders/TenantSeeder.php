<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\TenantConnector;
use App\Models\TenantOperation;
use App\Services\Connectors\OperationCatalog;
use Illuminate\Database\Seeder;

class TenantSeeder extends Seeder
{
    public function run(): void
    {
        $units = [
            ['name' => 'The Inner Cove', 'slug' => 'the-inner-cove', 'description' => 'Accommodation and booking management. Operations run through the Inner Cove MCP channel after a token and health check are saved.', 'mcp_url' => 'https://theinnercove.com/mcp/admin', 'operations' => true],
            ['name' => 'Pearl Vista De Coron', 'slug' => 'pearl-vista', 'description' => 'Resort operations. This SBU stays unselectable until its MCP channel is valid.', 'mcp_url' => null, 'operations' => false],
            ['name' => 'Ticketbooth.ph', 'slug' => 'ticketbooth', 'description' => 'Ticketing and event management. Operations stay off until the Ticketbooth MCP channel is reviewed.', 'mcp_url' => 'https://ticketbooth.ph/mcp/admin', 'operations' => false],
            ['name' => 'Prestige Pass', 'slug' => 'prestige-pass', 'description' => 'RSVP and guest management. This SBU stays unselectable until its MCP channel is valid.', 'mcp_url' => null, 'operations' => false],
            ['name' => 'Corondeli', 'slug' => 'corondeli', 'description' => 'Ordering and inventory management. This SBU stays unselectable until its MCP channel is valid.', 'mcp_url' => null, 'operations' => false],
            ['name' => 'WittyGekko', 'slug' => 'wittygekko', 'description' => 'Internal operations, billing, CRM, and administration. This SBU stays unselectable until its MCP channel is valid.', 'mcp_url' => null, 'operations' => false],
        ];

        foreach ($units as $unit) {
            $tenant = Tenant::query()->firstOrCreate(
                ['slug' => $unit['slug']],
                [
                    'name' => $unit['name'],
                    'description' => $unit['description'],
                    'timezone' => 'Asia/Manila',
                    'locale' => 'en',
                    'status' => 'active',
                ],
            );

            TenantConnector::query()->firstOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'base_url' => $unit['mcp_url'],
                    'mode' => 'mcp',
                    'connector_version' => 'mcp-1.0',
                    'authentication_type' => 'bearer',
                    'status' => 'not_configured',
                    'last_health_message' => 'Save an MCP bearer token, then run a health check before this SBU can be selected.',
                ],
            );

            if (! $unit['operations']) {
                continue;
            }

            foreach (OperationCatalog::definitions() as $definition) {
                TenantOperation::query()->firstOrCreate(
                    ['tenant_id' => $tenant->id, 'operation_name' => $definition->name],
                    [
                        'version' => $definition->version,
                        'description' => $definition->description,
                        'input_schema' => $definition->inputSchema,
                        'output_schema' => $definition->outputSchema,
                        'risk_level' => $definition->risk,
                        'enabled' => true,
                        'approval_required' => $definition->approvalRequired,
                        'read_only' => $definition->readOnly,
                        'required_fields' => $definition->requiredFields,
                    ],
                );
            }
        }
    }
}
