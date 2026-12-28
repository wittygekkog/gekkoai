<?php

declare(strict_types=1);

namespace App\Services\Connectors;

use App\Models\TenantConnector;
use App\Services\Connectors\Mcp\McpChannel;
use App\Services\Connectors\Mcp\McpOperationAdapter;
use Illuminate\Support\Facades\DB;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;
use WittyGekko\SbuConnector\Registry\OperationRegistry;
use WittyGekko\SbuConnector\Security\RequestFingerprint;
use WittyGekko\SbuConnector\Services\IdempotencyStore;

/**
 * Sends an operation through the SBU MCP channel only.
 * The URL and token are taken from the connector row. The model cannot supply them.
 */
final class ConnectorGateway
{
    public function __construct(
        private readonly McpChannel $channel,
        private readonly McpOperationAdapter $adapter,
        private readonly IdempotencyStore $idempotency,
        private readonly OperationRegistry $registry,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function execute(TenantConnector $connector, string $operation, array $parameters, OperationContext $context, bool $write): OperationResult
    {
        if (! $this->channel->isValid($connector)) {
            throw new BusinessRuleException('connector', 'This SBU does not have a valid MCP channel.');
        }
        if ($connector->mode !== McpChannel::MODE) {
            throw new BusinessRuleException('connector', 'Operations run only through the MCP channel.');
        }

        if (! $write) {
            return $this->adapter->execute($connector, $operation, $parameters, $context, false);
        }

        $fingerprint = RequestFingerprint::make($operation, $parameters);

        return DB::transaction(function () use ($connector, $operation, $parameters, $context, $fingerprint): OperationResult {
            $claim = $this->idempotency->begin(
                $context->tenantId,
                $context->idempotencyKey,
                $operation,
                $fingerprint,
                $context->operationId,
            );
            if ($claim->replay) {
                return OperationResult::fromArray($claim->record->result ?? []);
            }

            $result = $this->adapter->execute($connector, $operation, $parameters, $context, true);
            $this->idempotency->complete($claim->record, $result);

            return $result;
        }, 3);
    }

    public function idempotency(): IdempotencyStore
    {
        return $this->idempotency;
    }

    public function registry(): OperationRegistry
    {
        return $this->registry;
    }
}
