<?php

declare(strict_types=1);

namespace App\Services\Connectors\InnerCove;

use App\Services\Connectors\InnerCoveCalendar;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Contracts\SbuOperationHandler;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

final class UpdateBookingHandler implements SbuOperationHandler
{
    public function validate(array $parameters): array
    {
        return validator($parameters, [
            'reference' => ['required', 'string', 'max:64'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:40'],
            'arrival' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'departure' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'guests' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.InnerCoveCalendar::MAX_GUESTS],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();
    }

    public function execute(array $parameters, OperationContext $context): OperationResult
    {
        // Inner Cove MCP has no update tool. Fail closed instead of writing locally.
        throw new BusinessRuleException('operation', 'This SBU MCP does not expose a booking update tool.');
    }
}
