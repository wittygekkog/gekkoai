<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\AutomationRule;
use App\Models\BusinessEvent;
use App\Models\DeadLetterEvent;
use App\Models\EventDelivery;
use App\Models\Tenant;
use App\Models\TenantConnector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Ingest signed business events, dedupe by external id, match automation rules, create tasks.
 */
final class BusinessEventService
{
    public function __construct(private readonly AgentOrchestrator $orchestrator) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function ingest(
        Tenant $tenant,
        string $eventType,
        string $externalEventId,
        array $payload,
        string $source = 'webhook',
        ?string $correlationId = null,
        ?\DateTimeInterface $occurredAt = null,
    ): BusinessEvent {
        return DB::transaction(function () use ($tenant, $eventType, $externalEventId, $payload, $source, $correlationId, $occurredAt): BusinessEvent {
            $existing = BusinessEvent::query()
                ->where('tenant_id', $tenant->id)
                ->where('external_event_id', $externalEventId)
                ->first();
            if ($existing instanceof BusinessEvent) {
                return $existing;
            }

            $event = new BusinessEvent;
            $event->organization_id = $tenant->organization_id;
            $event->tenant_id = $tenant->id;
            $event->event_type = $eventType;
            $event->external_event_id = $externalEventId;
            $event->source = $source;
            $event->payload = $payload;
            $event->status = 'received';
            $event->correlation_id = $correlationId ?: (string) Str::uuid();
            $event->occurred_at = $occurredAt;
            $event->save();

            $this->dispatchRules($event);

            return $event->fresh('deliveries');
        });
    }

    public function verifySignature(Tenant $tenant, string $timestamp, string $nonce, string $signature, string $rawBody): void
    {
        $connector = $tenant->connector;
        if (! $connector instanceof TenantConnector) {
            throw new RuntimeException('Connector is not configured for this SBU.');
        }

        $leeway = 300;
        if (abs(time() - (int) $timestamp) > $leeway) {
            throw new RuntimeException('Webhook timestamp is outside the allowed window.');
        }

        $cacheKey = 'gekko:webhook-nonce:'.$tenant->id.':'.$nonce;
        if (cache()->has($cacheKey)) {
            throw new RuntimeException('Webhook nonce replay detected.');
        }
        cache()->put($cacheKey, 1, $leeway);

        $secret = $this->connectorSecret($connector);
        $canonical = $timestamp."\n".$nonce."\n".hash('sha256', $rawBody);
        $expected = hash_hmac('sha256', $canonical, $secret);
        if (! hash_equals($expected, $signature)) {
            throw new RuntimeException('Invalid webhook signature.');
        }
    }

    private function dispatchRules(BusinessEvent $event): void
    {
        $rules = AutomationRule::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('event_type', $event->event_type)
            ->where('is_active', true)
            ->orderBy('priority')
            ->get();

        if ($rules->isEmpty()) {
            $event->status = 'ignored';
            $event->save();

            return;
        }

        foreach ($rules as $rule) {
            $delivery = new EventDelivery;
            $delivery->business_event_id = $event->id;
            $delivery->automation_rule_id = $rule->id;
            $delivery->status = 'pending';
            $delivery->attempt_count = 1;
            $delivery->save();

            try {
                $actions = $rule->actions ?? [];
                $objective = (string) ($actions['objective'] ?? ('Handle event '.$event->event_type));
                $admin = Admin::query()->where('admin_type', 0)->where('status', 1)->first();
                if (! $admin) {
                    throw new RuntimeException('No administrator available for event task ownership.');
                }

                $task = $this->orchestrator->createUserTask(
                    $event->tenant,
                    $admin,
                    $objective,
                    [
                        'event_id' => $event->id,
                        'event_type' => $event->event_type,
                        'payload' => $event->payload,
                        'execute_pipeline' => false,
                        'correlation_id' => $event->correlation_id,
                    ],
                    null,
                    $rule->assignedAgent,
                    'event:'.$event->id.':'.$rule->id,
                );
                $this->orchestrator->queue($task, $admin);

                $delivery->task_id = $task->id;
                $delivery->status = 'queued';
                $delivery->save();
            } catch (\Throwable $exception) {
                $delivery->status = 'failed';
                $delivery->error_details = $exception->getMessage();
                $delivery->save();

                $dead = new DeadLetterEvent;
                $dead->business_event_id = $event->id;
                $dead->tenant_id = $event->tenant_id;
                $dead->event_type = $event->event_type;
                $dead->payload = $event->payload;
                $dead->error_details = $exception->getMessage();
                $dead->save();
            }
        }

        $event->status = 'processed';
        $event->save();
    }

    private function connectorSecret(TenantConnector $connector): string
    {
        $credentials = $connector->encrypted_credentials;
        if (is_array($credentials)) {
            foreach (['webhook_secret', 'secret', 'hmac_secret'] as $key) {
                if (! empty($credentials[$key]) && is_string($credentials[$key])) {
                    return $credentials[$key];
                }
            }
        }

        $env = (string) env('GEKKO_WEBHOOK_FALLBACK_SECRET', '');
        if ($env === '') {
            throw new RuntimeException('Webhook secret is not configured.');
        }

        return $env;
    }
}
