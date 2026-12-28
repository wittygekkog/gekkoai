<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TenantConnector;
use App\Services\Agents\BusinessEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Signed business-event ingress. Not part of the Android mobile contract.
 */
class BusinessEventWebhookController extends Controller
{
    public function __construct(private readonly BusinessEventService $events) {}

    public function store(Request $request, TenantConnector $connector): JsonResponse
    {
        if (getSetting('business-events-enabled', '0') !== '1') {
            return response()->json([
                'success' => false,
                'message' => 'Business event ingestion is disabled.',
                'data' => ['code' => 'disabled'],
            ], 403);
        }

        $tenant = $connector->tenant;
        if ($tenant === null) {
            return response()->json([
                'success' => false,
                'message' => 'Connector tenant was not found.',
                'data' => [],
            ], 404);
        }

        $timestamp = (string) $request->header('X-Gekko-Timestamp', '');
        $nonce = (string) $request->header('X-Gekko-Nonce', '');
        $signature = (string) $request->header('X-Gekko-Signature', '');
        $raw = $request->getContent();

        try {
            $this->events->verifySignature($tenant, $timestamp, $nonce, $signature, $raw);
        } catch (RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'data' => ['code' => 'signature'],
            ], 401);
        }

        $data = $request->validate([
            'event_type' => ['required', 'string', 'max:120'],
            'external_event_id' => ['required', 'string', 'max:191'],
            'payload' => ['required', 'array'],
            'correlation_id' => ['nullable', 'uuid'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $event = $this->events->ingest(
            $tenant,
            $data['event_type'],
            $data['external_event_id'],
            $data['payload'],
            'webhook',
            $data['correlation_id'] ?? null,
            isset($data['occurred_at']) ? new \DateTimeImmutable($data['occurred_at']) : null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Event accepted.',
            'data' => [
                'id' => $event->id,
                'status' => $event->status,
                'correlation_id' => $event->correlation_id,
            ],
        ], 202);
    }
}
