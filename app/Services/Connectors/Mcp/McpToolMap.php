<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

/**
 * Allowlisted MCP tools per SBU slug.
 * The model never chooses a tool name; GekkoAI maps a registered operation to one tool.
 */
final class McpToolMap
{
    /**
     * @return array<string, array{tool: string, write: bool}>
     */
    public function operationsFor(string $slug): array
    {
        if ($slug === 'ticketbooth') {
            return [
                'order.search' => ['tool' => 'search_orders', 'write' => false],
                'order.get' => ['tool' => 'get_order', 'write' => false],
            ];
        }

        // Booking operations use the Inner Cove MCP tool names. Test SBUs reuse that map.
        return [
            'booking.check_availability' => ['tool' => 'quote-booking', 'write' => false],
            'booking.create' => ['tool' => 'create-booking', 'write' => true],
            'booking.get' => ['tool' => 'get-booking', 'write' => false],
            'booking.cancel' => ['tool' => 'cancel-booking', 'write' => true],
        ];
    }

    /**
     * Tools that must be present before the channel is marked ready.
     *
     * @return list<string>
     */
    public function requiredTools(string $slug): array
    {
        $tools = [];
        foreach ($this->operationsFor($slug) as $map) {
            $tools[] = $map['tool'];
        }
        if ($slug !== 'ticketbooth') {
            $tools[] = 'list-bookings';
        }

        return array_values(array_unique($tools));
    }

    public function toolFor(string $slug, string $operation): ?string
    {
        return $this->operationsFor($slug)[$operation]['tool'] ?? null;
    }
}
