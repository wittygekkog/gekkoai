<?php

declare(strict_types=1);

namespace App\Services\Connectors\InnerCove;

use App\Services\Connectors\InnerCoveCalendar;
use App\Services\Connectors\Mcp\McpHandlerExecutor;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Contracts\SbuOperationHandler;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

final class CheckAvailabilityHandler implements SbuOperationHandler
{
    public function __construct(private readonly McpHandlerExecutor $mcp) {}

    public function validate(array $parameters): array
    {
        $data = validator($parameters, [
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'guests' => ['required', 'integer', 'min:1', 'max:'.InnerCoveCalendar::MAX_GUESTS],
            'unit_id' => ['nullable', 'string', 'max:64'],
            'exclude_reference' => ['nullable', 'uuid'],
        ])->validate();

        if (! empty($data['unit_id']) && $data['unit_id'] !== 'the-inner-cove') {
            throw new BusinessRuleException('unit_id', 'The Inner Cove is reserved as one retreat. Omit unit_id or use the whole property.');
        }

        return $data;
    }

    public function execute(array $parameters, OperationContext $context): OperationResult
    {
        return $this->mcp->run('booking.check_availability', $parameters, $context, false);
    }
}
