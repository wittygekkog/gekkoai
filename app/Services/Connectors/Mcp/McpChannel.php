<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

use App\Models\Tenant;
use App\Models\TenantConnector;

/**
 * Decides whether an SBU has a usable MCP channel.
 * Selection and execution both fail closed when the channel is missing or incomplete.
 */
final class McpChannel
{
    public const MODE = 'mcp';

    public const AUTH = 'bearer';

    public const STATUS_READY = 'ready';

    public const STATUS_NOT_CONFIGURED = 'not_configured';

    public const STATUS_UNHEALTHY = 'unhealthy';

    /**
     * An SBU may be selected only when its MCP channel is fully configured and healthy.
     */
    public function isValid(?TenantConnector $connector): bool
    {
        if (! $connector instanceof TenantConnector) {
            return false;
        }

        return $this->isConfigured($connector) && $connector->status === self::STATUS_READY;
    }

    public function tenantIsValid(?Tenant $tenant): bool
    {
        if (! $tenant instanceof Tenant) {
            return false;
        }

        $tenant->loadMissing('connector');

        return $this->isValid($tenant->connector);
    }

    /**
     * Configuration can be probed even before the last health check succeeded.
     */
    public function isConfigured(?TenantConnector $connector): bool
    {
        if (! $connector instanceof TenantConnector) {
            return false;
        }
        if ($connector->mode !== self::MODE || $connector->authentication_type !== self::AUTH) {
            return false;
        }
        if ($this->token($connector) === '') {
            return false;
        }

        return $this->httpsUrl($connector) !== null;
    }

    public function httpsUrl(TenantConnector $connector): ?string
    {
        $url = trim((string) $connector->base_url);
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            return null;
        }
        if ($this->isBlockedHost((string) $parts['host'])) {
            return null;
        }

        return $url;
    }

    public function token(TenantConnector $connector): string
    {
        $credentials = $connector->encrypted_credentials ?? [];

        return trim((string) ($credentials['token'] ?? ''));
    }

    /**
     * @return list<string>
     */
    public function selectionBlockers(?TenantConnector $connector): array
    {
        if (! $connector instanceof TenantConnector) {
            return ['This SBU has no MCP connector.'];
        }

        $reasons = [];
        if ($connector->mode !== self::MODE) {
            $reasons[] = 'The connector channel must be MCP.';
        }
        if ($this->httpsUrl($connector) === null) {
            $reasons[] = 'Save an HTTPS MCP URL for this SBU.';
        }
        if ($this->token($connector) === '') {
            $reasons[] = 'Save an MCP bearer token for this SBU.';
        }
        if ($connector->status !== self::STATUS_READY) {
            $reasons[] = 'Run a successful MCP health check before selecting this SBU.';
        }

        return $reasons;
    }

    private function isBlockedHost(string $host): bool
    {
        $host = strtolower($host);
        if (app()->environment('testing')) {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return str_ends_with($host, '.local') || str_ends_with($host, '.internal');
    }
}
