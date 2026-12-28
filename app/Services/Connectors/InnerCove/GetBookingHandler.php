<?php

declare(strict_types=1);

namespace App\Services\Connectors\InnerCove;

use App\Services\Connectors\Mcp\McpHandlerExecutor;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Contracts\SbuOperationHandler;

final class GetBookingHandler implements SbuOperationHandler
{
    public function __construct(private readonly McpHandlerExecutor $mcp) {}

    public function validate(array $parameters): array
    {
        return validator($parameters, [
            'reference' => ['required', 'string', 'max:64'],
        ])->validate();
    }

    public function execute(array $parameters, OperationContext $context): OperationResult
    {
        return $this->mcp->run('booking.get', $parameters, $context, false);
    }
}
