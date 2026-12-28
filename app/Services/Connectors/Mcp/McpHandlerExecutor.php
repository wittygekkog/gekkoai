<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

use App\Models\TenantConnector;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

/**
 * Sends a registered handler call through the tenant MCP channel.
 * Local simulation is not used for reads or writes.
 */
final class McpHandlerExecutor
{
    public function __construct(private readonly McpOperationAdapter $adapter) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function run(string $operation, array $parameters, OperationContext $context, bool $write): OperationResult
    {
        $connector = TenantConnector::query()
            ->with('tenant')
            ->where('tenant_id', $context->tenantId)
            ->first();

        if (! $connector instanceof TenantConnector) {
            throw new BusinessRuleException('connector', 'This SBU does not have a valid MCP channel.');
        }

        return $this->adapter->execute($connector, $operation, $parameters, $context, $write);
    }
}
