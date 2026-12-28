<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operations now run only through each SBU's MCP channel.
 * Existing simulation rows are converted in place; tokens stay empty until an admin saves them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $knownUrls = [
            'the-inner-cove' => 'https://theinnercove.com/mcp/admin',
            'ticketbooth' => 'https://ticketbooth.ph/mcp/admin',
        ];

        $connectors = DB::table('tenant_connectors')
            ->join('tenants', 'tenants.id', '=', 'tenant_connectors.tenant_id')
            ->select('tenant_connectors.id', 'tenants.slug', 'tenant_connectors.base_url')
            ->get();

        foreach ($connectors as $connector) {
            $url = $knownUrls[$connector->slug] ?? null;
            if ($url === null && is_string($connector->base_url) && str_starts_with($connector->base_url, 'https://')) {
                $url = $connector->base_url;
            }

            DB::table('tenant_connectors')->where('id', $connector->id)->update([
                'mode' => 'mcp',
                'authentication_type' => 'bearer',
                'connector_version' => 'mcp-1.0',
                'base_url' => $url,
                'status' => 'not_configured',
                'last_health_message' => 'Save an MCP bearer token, then run a health check before this SBU can be selected.',
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Channel history stays MCP. Rolling back does not restore simulation URLs.
    }
};
