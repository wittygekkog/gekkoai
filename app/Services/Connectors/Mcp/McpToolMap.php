<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

/**
 * Allowlisted MCP tools per SBU slug.
 * The model never chooses a tool name; GekkoAI maps a registered operation to one tool.
 * An unknown SBU does not inherit another SBU's tools.
 */
final class McpToolMap
{
    public const PROFILE_BOOKING = 'booking';

    public const PROFILE_ORDERS = 'orders';

    public const PROFILE_RECIPES = 'recipes';

    public const PROFILE_UNMAPPED = 'unmapped';

    /**
     * @return array<string, array{tool: string, write: bool}>
     */
    public function operationsFor(string $slug): array
    {
        return match ($this->profile($slug)) {
            self::PROFILE_ORDERS => [
                'order.search' => ['tool' => 'search_orders', 'write' => false],
                'order.get' => ['tool' => 'get_order', 'write' => false],
            ],
            self::PROFILE_BOOKING => [
                'booking.check_availability' => ['tool' => 'quote-booking', 'write' => false],
                'booking.create' => ['tool' => 'create-booking', 'write' => true],
                'booking.get' => ['tool' => 'get-booking', 'write' => false],
                'booking.cancel' => ['tool' => 'cancel-booking', 'write' => true],
            ],
            default => [],
        };
    }

    /**
     * Tools that must be present before the channel is marked ready.
     * Unmapped SBUs only need a successful tools/list with at least one tool.
     *
     * @return list<string>
     */
    public function requiredTools(string $slug): array
    {
        return match ($this->profile($slug)) {
            self::PROFILE_BOOKING => ['quote-booking', 'create-booking', 'get-booking', 'cancel-booking', 'list-bookings'],
            self::PROFILE_ORDERS => ['search_orders', 'get_order'],
            self::PROFILE_RECIPES => ['whoami', 'list_merchants'],
            default => [],
        };
    }

    public function toolFor(string $slug, string $operation): ?string
    {
        return $this->operationsFor($slug)[$operation]['tool'] ?? null;
    }

    public function profile(string $slug): string
    {
        return match ($slug) {
            'the-inner-cove' => self::PROFILE_BOOKING,
            'ticketbooth' => self::PROFILE_ORDERS,
            'masterchefs' => self::PROFILE_RECIPES,
            default => self::PROFILE_UNMAPPED,
        };
    }
}
