<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

use App\Models\TenantConnector;
use App\Models\TenantOperation;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

/**
 * Translates a registered GekkoAI operation into one allowlisted MCP tool call.
 */
final class McpOperationAdapter
{
    public function __construct(
        private readonly McpHttpClient $client,
        private readonly McpToolMap $map,
        private readonly McpChannel $channel,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function execute(TenantConnector $connector, string $operation, array $parameters, OperationContext $context, bool $write): OperationResult
    {
        $connector->loadMissing('tenant');
        if (! $this->channel->isValid($connector)) {
            throw new BusinessRuleException('connector', 'This SBU does not have a valid MCP channel.');
        }
        $slug = (string) $connector->tenant?->slug;
        if ($operation === 'booking.update') {
            throw new BusinessRuleException('operation', 'This SBU MCP does not expose a booking update tool.');
        }

        $discovered = $this->discoveredOperation($connector, $operation);
        $tool = $this->map->toolFor($slug, $operation) ?? $discovered?->mcp_tool;
        if (! is_string($tool) || $tool === '') {
            throw new BusinessRuleException('operation', 'That operation is not mapped to an MCP tool for this SBU.');
        }

        // The allowlist decides whether the tool is a write. A read stays a read even if a caller passes write=true.
        $mappedWrite = $this->map->operationsFor($slug)[$operation]['write'] ?? null;
        $operationIsWrite = $mappedWrite ?? ! (bool) ($discovered?->read_only ?? true);
        $write = $write && $operationIsWrite;
        if ($write && ! config('gekko.allow_live_connectors')) {
            throw new BusinessRuleException('connector', 'MCP writes are turned off.');
        }

        $arguments = $this->arguments($connector, $slug, $operation, $parameters, $context, $write, $discovered);
        $payload = $this->client->callTool($connector, $tool, $arguments, $context->operationId);

        return $this->result($operation, $payload);
    }

    /**
     * Probe initialize + tools/list and confirm the allowlisted tools exist.
     *
     * @return list<string>
     */
    public function probe(TenantConnector $connector): array
    {
        $connector->loadMissing('tenant');
        if (! $this->channel->isConfigured($connector)) {
            throw new BusinessRuleException('connector', implode(' ', $this->channel->selectionBlockers($connector)));
        }

        $available = $this->client->listTools($connector);
        $required = $this->map->requiredTools((string) $connector->tenant?->slug);
        $missing = array_values(array_diff($required, $available));
        if ($required !== [] && $missing !== []) {
            throw new BusinessRuleException('connector', 'The MCP channel is missing required tools: '.implode(', ', $missing).'.');
        }
        if ($available === []) {
            throw new BusinessRuleException('connector', 'The MCP channel did not list any tools.');
        }

        return $available;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function arguments(TenantConnector $connector, string $slug, string $operation, array $parameters, OperationContext $context, bool $write, ?TenantOperation $discovered): array
    {
        if ($this->map->toolFor($slug, $operation) !== null) {
            return match ($this->map->profile($slug)) {
                McpToolMap::PROFILE_ORDERS => $this->ticketboothArguments($operation, $parameters),
                McpToolMap::PROFILE_BOOKING => $this->innerCoveArguments($connector, $operation, $parameters, $context, $write),
                default => throw new BusinessRuleException('operation', 'That operation is not mapped to an MCP tool for this SBU.'),
            };
        }

        return $this->discoveredArguments($discovered, $parameters, $write);
    }

    private function discoveredOperation(TenantConnector $connector, string $operation): ?TenantOperation
    {
        return TenantOperation::query()
            ->where('tenant_id', $connector->tenant_id)
            ->where('operation_name', $operation)
            ->where('enabled', true)
            ->whereNotNull('mcp_tool')
            ->first();
    }

    /**
     * Pass only schema properties. confirm is set by GekkoAI after approval, never by chat.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function discoveredArguments(?TenantOperation $operation, array $parameters, bool $write): array
    {
        if (! $operation instanceof TenantOperation) {
            throw new BusinessRuleException('operation', 'That operation is not mapped to an MCP tool for this SBU.');
        }

        $schema = is_array($operation->input_schema) ? $operation->input_schema : [];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $arguments = [];
        foreach (array_keys($properties) as $field) {
            if ($field === 'confirm') {
                continue;
            }
            if (array_key_exists($field, $parameters) && $parameters[$field] !== null && $parameters[$field] !== '') {
                $arguments[$field] = $this->typed($parameters[$field], is_array($properties[$field]) ? $properties[$field] : []);
            }
        }
        if (isset($properties['q']) && ! isset($arguments['q']) && isset($parameters['reference'])) {
            $arguments['q'] = $parameters['reference'];
        }
        if (isset($properties['search']) && ! isset($arguments['search']) && isset($parameters['q'])) {
            $arguments['search'] = $parameters['q'];
        }
        if (isset($properties['id']) && ! isset($arguments['id']) && isset($parameters['reference']) && is_numeric($parameters['reference'])) {
            $arguments['id'] = (int) $parameters['reference'];
        }
        if (array_key_exists('confirm', $properties)) {
            $arguments['confirm'] = $write;
        }

        return $arguments;
    }

    /**
     * Send numbers and booleans in the type the tool schema declares.
     *
     * @param  array<string, mixed>  $schema
     */
    private function typed(mixed $value, array $schema): mixed
    {
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $type = array_values(array_diff($type, ['null']))[0] ?? null;
        }
        if (! is_string($value)) {
            return $value;
        }

        return match (true) {
            $type === 'integer' && preg_match('/^-?\d{1,18}$/', $value) === 1 => (int) $value,
            $type === 'number' && is_numeric($value) => $value + 0,
            $type === 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function innerCoveArguments(TenantConnector $connector, string $operation, array $parameters, OperationContext $context, bool $write): array
    {
        return match ($operation) {
            'booking.check_availability' => [
                'arrival' => $parameters['arrival'] ?? null,
                'departure' => $parameters['departure'] ?? null,
                'guests' => $parameters['guests'] ?? null,
            ],
            'booking.create' => [
                'personal' => false,
                'arrival' => $parameters['arrival'] ?? null,
                'departure' => $parameters['departure'] ?? null,
                'name' => $parameters['name'] ?? null,
                'email' => $parameters['email'] ?? null,
                'mobile' => $parameters['mobile'] ?? null,
                'guests' => $parameters['guests'] ?? null,
                'request_key' => $this->requestKey($context),
                'confirm' => $write,
            ],
            'booking.get' => [
                'id' => $this->bookingId($connector, $parameters, $context),
            ],
            'booking.cancel' => [
                'id' => $this->bookingId($connector, $parameters, $context),
                'confirm' => $write,
            ],
            default => throw new BusinessRuleException('operation', 'That operation is not mapped to an MCP tool for this SBU.'),
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function ticketboothArguments(string $operation, array $parameters): array
    {
        return match ($operation) {
            'order.search' => array_filter([
                'q' => $parameters['q'] ?? $parameters['reference'] ?? null,
                'status' => $parameters['status'] ?? null,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'order.get' => array_filter([
                'order_id' => $parameters['order_id'] ?? null,
                'reference' => $parameters['reference'] ?? null,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            default => throw new BusinessRuleException('operation', 'That operation is not mapped to an MCP tool for this SBU.'),
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function bookingId(TenantConnector $connector, array $parameters, OperationContext $context): int
    {
        if (isset($parameters['id']) && is_numeric($parameters['id'])) {
            return (int) $parameters['id'];
        }
        if (isset($parameters['booking_id']) && is_numeric($parameters['booking_id'])) {
            return (int) $parameters['booking_id'];
        }

        $reference = trim((string) ($parameters['reference'] ?? ''));
        if ($reference === '') {
            throw new BusinessRuleException('reference', 'A booking reference is required.');
        }
        if (ctype_digit($reference)) {
            return (int) $reference;
        }

        $listed = $this->client->callTool($connector, 'list-bookings', ['q' => $reference], $context->operationId);
        $items = $listed['data']['items'] ?? $listed['items'] ?? [];
        if (! is_array($items)) {
            throw new BusinessRuleException('reference', 'No booking uses that reference.', 'not_found');
        }
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $candidate = (string) ($item['reference'] ?? '');
            $short = (string) ($item['short_reference'] ?? '');
            if ($candidate === $reference || $short === $reference || (string) ($item['id'] ?? '') === $reference) {
                return (int) $item['id'];
            }
        }

        throw new BusinessRuleException('reference', 'No booking uses that reference.', 'not_found');
    }

    /**
     * Inner Cove requires a UUID request_key. Derive a stable UUID from the GekkoAI idempotency key.
     */
    private function requestKey(OperationContext $context): string
    {
        $hex = hash('sha256', $context->tenantId.'|'.$context->idempotencyKey);

        return sprintf(
            '%s-%s-5%s-%s%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            dechex((hexdec($hex[16]) & 0x3) | 0x8),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function result(string $operation, array $payload): OperationResult
    {
        if (($payload['success'] ?? true) === false) {
            throw new BusinessRuleException('mcp', (string) ($payload['message'] ?? 'The MCP tool refused the request.'));
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (isset($data['booking']) && is_array($data['booking'])) {
            $data = array_merge($data['booking'], ['duplicate' => (bool) ($data['duplicate'] ?? false)]);
        }
        if (is_string($payload['message'] ?? null) && $payload['message'] !== '' && ! isset($data['message'])) {
            $data['message'] = $payload['message'];
        }

        $data = $this->normalize($operation, $data);

        return new OperationResult(
            success: true,
            status: 'completed',
            data: $data,
            duplicate: (bool) ($data['duplicate'] ?? false),
            executedAt: now()->toIso8601String(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(string $operation, array $data): array
    {
        if (isset($data['guest']) && is_array($data['guest'])) {
            $data['guest_name'] = $data['guest_name'] ?? ($data['guest']['name'] ?? null);
            $data['email'] = $data['email'] ?? ($data['guest']['email'] ?? null);
            $data['mobile'] = $data['mobile'] ?? ($data['guest']['mobile'] ?? null);
        }
        if (str_starts_with($operation, 'booking.') && isset($data['id']) && ! isset($data['booking_id'])) {
            $data['booking_id'] = $data['id'];
        }
        if ($operation === 'booking.check_availability') {
            $available = (bool) ($data['available'] ?? false);
            $data['available'] = $available;
            $data['availability'] = (string) ($data['availability'] ?? ($available ? 'These dates are free.' : 'These dates are already reserved.'));
            $data['calculated'] = (string) ($data['calculated'] ?? $data['agreed'] ?? '');
            $data['rate_note'] = (string) ($data['rate_note'] ?? $data['season_label'] ?? 'Quote from the SBU MCP channel.');
        }

        return $data;
    }
}
