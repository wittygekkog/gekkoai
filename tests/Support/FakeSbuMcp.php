<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * In-memory MCP server used by feature tests.
 * It speaks JSON-RPC initialize / tools/list / tools/call for Inner Cove booking tools.
 */
final class FakeSbuMcp
{
    /** @var array<string, array<string, mixed>> */
    public static array $bookings = [];

    public static int $nextId = 1;

    /** @var list<array<string, mixed>> */
    public static array $campaigns = [];

    public static function reset(): void
    {
        self::$bookings = [];
        self::$nextId = 1;
        self::$campaigns = [[
            'id' => 11,
            'name' => 'Inner Cove Spring',
            'status' => 'active',
            'channel' => ['id' => 1, 'name' => 'Facebook'],
            'daily_budget' => 160,
            'access_token' => 'hidden-value',
            'performance' => ['clicks' => 82, 'impressions' => 4079],
        ]];
    }

    public static function fake(): void
    {
        Http::fake([
            'mcp.example.test/*' => fn (Request $request) => self::respond($request),
        ]);
    }

    public static function bookingCount(): int
    {
        return count(self::$bookings);
    }

    public static function respond(Request $request): PromiseInterface
    {
        $payload = $request->data();
        if ($payload === [] && is_string($request->body()) && $request->body() !== '') {
            $decoded = json_decode($request->body(), true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        $method = (string) ($payload['method'] ?? '');
        $id = $payload['id'] ?? null;

        if ($method === 'initialize') {
            return Http::response([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2025-03-26',
                    'capabilities' => ['tools' => new \stdClass],
                    'serverInfo' => ['name' => 'fake-sbu', 'version' => '1.0'],
                ],
            ], 200, ['MCP-Session-Id' => 'test-session']);
        }

        if ($method === 'notifications/initialized') {
            return Http::response('', 202);
        }

        if ($method === 'tools/list') {
            return Http::response([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'tools' => self::toolsForUrl($request->url()),
                ],
            ]);
        }

        if ($method === 'tools/call') {
            return self::call($id, $payload['params'] ?? []);
        }

        return Http::response([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32601, 'message' => 'Method not found'],
        ], 200);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function call(mixed $id, array $params): PromiseInterface
    {
        $tool = (string) ($params['name'] ?? '');
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $structured = match ($tool) {
                'quote-booking' => self::quote($arguments),
                'create-booking' => self::create($arguments),
                'get-booking' => self::get($arguments),
                'list-bookings' => self::list($arguments),
                'cancel-booking' => self::cancel($arguments),
                'list_campaigns' => ['success' => true, 'message' => 'Campaigns loaded.', 'data' => ['items' => array_values(array_filter(
                    self::$campaigns,
                    static fn (array $campaign): bool => ! isset($arguments['status']) || $campaign['status'] === $arguments['status'],
                ))]],
                'get_campaign' => ['success' => true, 'message' => 'Campaign loaded.', 'data' => ['campaign' => collect(self::$campaigns)->firstWhere('id', $arguments['campaign_id'] ?? null) ?? throw new \RuntimeException('Campaign not found.')]],
                'delete_campaign' => ['success' => true, 'message' => 'Campaign deleted.', 'data' => ['id' => (string) ($arguments['campaign_id'] ?? '')]],
                'list_activities' => ['success' => true, 'message' => 'Ads loaded.', 'data' => ['items' => [['id' => 21, 'name' => 'Spring reel', 'status' => 'active']]]],
                'get_dashboard' => ['success' => true, 'message' => 'Dashboard loaded.', 'data' => ['campaigns' => 1, 'ads' => 1]],
                'search_products' => ['success' => true, 'message' => 'Products loaded.', 'data' => ['items' => [['id' => 31, 'title' => 'Harbor Festival', 'status' => 'active']]]],
                'search_orders' => ['success' => true, 'message' => 'Orders loaded.', 'data' => ['items' => []]],
                'get_order' => ['success' => true, 'message' => 'Order loaded.', 'data' => ['id' => 41, 'reference' => 'TB-41']],
                'whoami' => ['success' => true, 'message' => 'Signed in.', 'data' => ['role' => 'admin']],
                'list_merchants' => ['success' => true, 'message' => 'Merchants loaded.', 'data' => ['items' => [['id' => 1, 'name' => 'Masterchefs']]]],
                'list_products' => ['success' => true, 'message' => 'Products loaded.', 'data' => ['items' => []]],
                default => throw new \RuntimeException('Unknown tool'),
            };
        } catch (\RuntimeException $exception) {
            return Http::response([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'isError' => true,
                    'content' => [['type' => 'text', 'text' => $exception->getMessage()]],
                ],
            ]);
        }

        return Http::response([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'isError' => false,
                'structuredContent' => $structured,
                'content' => [['type' => 'text', 'text' => json_encode($structured)]],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function quote(array $arguments): array
    {
        $arrival = (string) ($arguments['arrival'] ?? '');
        $departure = (string) ($arguments['departure'] ?? '');
        $available = ! self::taken($arrival, $departure);

        return [
            'success' => true,
            'message' => 'Quote ready.',
            'data' => [
                'available' => $available,
                'availability' => $available ? 'These dates are free.' : 'These dates are already reserved.',
                'calculated' => 'PHP 25,000.00',
                'rate_note' => 'Quote from the SBU MCP channel.',
                'nights' => 2,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function create(array $arguments): array
    {
        if (($arguments['confirm'] ?? false) !== true) {
            throw new \RuntimeException('Set confirm to true after you have reviewed this change.');
        }
        $key = (string) ($arguments['request_key'] ?? '');
        foreach (self::$bookings as $booking) {
            if (($booking['request_key'] ?? '') === $key) {
                return ['success' => true, 'message' => 'Booking created.', 'data' => ['booking' => $booking, 'duplicate' => true]];
            }
        }
        $arrival = (string) ($arguments['arrival'] ?? '');
        $departure = (string) ($arguments['departure'] ?? '');
        if (self::taken($arrival, $departure)) {
            throw new \RuntimeException('These dates are no longer available.');
        }

        $id = self::$nextId++;
        $reference = (string) Str::uuid();
        $booking = [
            'id' => $id,
            'booking_id' => $id,
            'reference' => $reference,
            'short_reference' => strtoupper(substr(str_replace('-', '', $reference), 0, 8)),
            'status' => 'pending',
            'guest_name' => (string) ($arguments['name'] ?? ''),
            'email' => (string) ($arguments['email'] ?? ''),
            'mobile' => (string) ($arguments['mobile'] ?? ''),
            'guest' => [
                'name' => (string) ($arguments['name'] ?? ''),
                'email' => (string) ($arguments['email'] ?? ''),
                'mobile' => (string) ($arguments['mobile'] ?? ''),
            ],
            'arrival' => $arrival,
            'departure' => $departure,
            'guests' => (int) ($arguments['guests'] ?? 0),
            'total' => 'PHP 25,000.00',
            'request_key' => $key,
        ];
        self::$bookings[$reference] = $booking;

        return ['success' => true, 'message' => 'Booking created.', 'data' => ['booking' => $booking, 'duplicate' => false]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function get(array $arguments): array
    {
        $booking = self::findById((int) ($arguments['id'] ?? 0));
        if ($booking === null) {
            throw new \RuntimeException('That record was not found.');
        }

        return ['success' => true, 'message' => 'Booking loaded.', 'data' => $booking];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function list(array $arguments): array
    {
        $q = strtolower((string) ($arguments['q'] ?? ''));
        $items = array_values(self::$bookings);
        if ($q !== '') {
            $items = array_values(array_filter($items, static function (array $booking) use ($q): bool {
                return str_contains(strtolower((string) $booking['reference']), $q)
                    || str_contains(strtolower((string) $booking['short_reference']), $q)
                    || str_contains(strtolower((string) $booking['guest_name']), $q);
            }));
        }

        return ['success' => true, 'message' => 'Bookings loaded.', 'data' => ['items' => $items, 'page' => 1, 'total' => count($items)]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function cancel(array $arguments): array
    {
        if (($arguments['confirm'] ?? false) !== true) {
            throw new \RuntimeException('Set confirm to true after you have reviewed this change.');
        }
        $booking = self::findById((int) ($arguments['id'] ?? 0));
        if ($booking === null) {
            throw new \RuntimeException('That record was not found.');
        }
        $booking['status'] = 'cancelled';
        self::$bookings[$booking['reference']] = $booking;

        return ['success' => true, 'message' => 'Booking cancelled.', 'data' => $booking];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function findById(int $id): ?array
    {
        foreach (self::$bookings as $booking) {
            if ((int) $booking['id'] === $id) {
                return $booking;
            }
        }

        return null;
    }

    /**
     * Each fake SBU lists only its own tools so health checks cannot pass by borrowing another channel.
     *
     * @return list<array{name: string}>
     */
    private static function toolsForUrl(string $url): array
    {
        if (str_contains($url, '/masterchefs/')) {
            return [
                self::tool('whoami', 'Return the signed-in administrator.', [], [], true),
                self::tool('list_merchants', 'List merchants available to administration.', ['q' => ['type' => 'string']], [], true),
                self::tool('list_products', 'List products for the selected merchant.', ['q' => ['type' => 'string']], [], true),
            ];
        }
        if (str_contains($url, '/ticketbooth/')) {
            return [
                self::tool('search_products', 'Search the product catalog by title or status.', ['q' => ['type' => 'string'], 'status' => ['type' => 'string']], [], true),
                self::tool('search_orders', 'Search orders by reference, buyer, or status.', ['q' => ['type' => 'string'], 'status' => ['type' => 'string']], [], true),
                self::tool('get_order', 'Return one order by id or reference.', ['order_id' => ['type' => 'integer'], 'reference' => ['type' => 'string']], [], true),
            ];
        }
        if (str_contains($url, '/campaigniq/')) {
            return [
                self::tool('get_dashboard', 'Load the selected SBU dashboard.', ['sbu_id' => ['type' => 'integer']], [], true),
                self::tool('list_campaigns', 'List campaigns for the selected SBU.', ['search' => ['type' => 'string'], 'status' => ['type' => 'string']], [], true),
                self::tool('get_campaign', 'Get one campaign in the selected SBU.', ['campaign_id' => ['type' => 'integer']], ['campaign_id'], true),
                self::tool('list_activities', 'List advertisements for a campaign.', ['campaign_id' => ['type' => 'integer'], 'status' => ['type' => 'string']], ['campaign_id'], true),
                self::tool('create_campaign', 'Create a campaign in the selected SBU.', ['name' => ['type' => 'string'], 'marketing_channel_id' => ['type' => 'integer']], ['name', 'marketing_channel_id'], false),
                self::tool('delete_campaign', 'Delete a campaign from CampaignIQ only.', ['campaign_id' => ['type' => 'integer']], ['campaign_id'], false, true),
            ];
        }
        if (str_contains($url, '/the-inner-cove/')) {
            return [
                self::tool('quote-booking', 'Price a stay and check availability.', ['arrival' => ['type' => 'string'], 'departure' => ['type' => 'string'], 'guests' => ['type' => 'integer']], ['arrival', 'departure'], true),
                self::tool('create-booking', 'Create a confirmed guest stay.', ['arrival' => ['type' => 'string'], 'departure' => ['type' => 'string'], 'name' => ['type' => 'string'], 'confirm' => ['type' => 'boolean']], ['arrival', 'departure', 'confirm'], false),
                self::tool('get-booking', 'Show one booking.', ['id' => ['type' => 'integer']], ['id'], true),
                self::tool('list-bookings', 'List retreat bookings.', ['q' => ['type' => 'string'], 'status' => ['type' => 'string']], [], true),
                self::tool('cancel-booking', 'Cancel a booking and free its nights.', ['id' => ['type' => 'integer'], 'confirm' => ['type' => 'boolean']], ['id', 'confirm'], false, true),
            ];
        }

        return [
            self::tool('whoami', 'Return the signed-in administrator.', [], [], true),
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function tool(string $name, string $description, array $properties, array $required, bool $readOnly, bool $destructive = false): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
            ],
            'annotations' => [
                'readOnlyHint' => $readOnly,
                'destructiveHint' => $destructive,
            ],
        ];
    }

    private static function taken(string $arrival, string $departure): bool
    {
        foreach (self::$bookings as $booking) {
            if (($booking['status'] ?? '') === 'cancelled') {
                continue;
            }
            if ($arrival < (string) $booking['departure'] && $departure > (string) $booking['arrival']) {
                return true;
            }
        }

        return false;
    }
}
