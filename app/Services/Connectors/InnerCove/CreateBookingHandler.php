<?php

declare(strict_types=1);

namespace App\Services\Connectors\InnerCove;

use App\Services\Connectors\InnerCoveCalendar;
use App\Services\Connectors\Mcp\McpHandlerExecutor;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Contracts\SbuOperationHandler;

final class CreateBookingHandler implements SbuOperationHandler
{
    public function __construct(private readonly McpHandlerExecutor $mcp) {}

    public function validate(array $parameters): array
    {
        return validator($parameters, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'mobile' => ['required', 'string', 'max:40'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'guests' => ['required', 'integer', 'min:1', 'max:'.InnerCoveCalendar::MAX_GUESTS],
            'notes' => ['nullable', 'string', 'max:500'],
        ])->validate();
    }

    public function execute(array $parameters, OperationContext $context): OperationResult
    {
        // Writes go only to the SBU MCP. GekkoAI approval already happened before confirm=true.
        return $this->mcp->run('booking.create', $parameters, $context, true);
    }
}
