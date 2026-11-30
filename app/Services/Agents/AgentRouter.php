<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\Tenant;
use Illuminate\Support\Collection;

/**
 * Selects an appropriate agent for a tenant and optional role/intent hint.
 * Does not grant permissions — callers must still authorize each action.
 */
final class AgentRouter
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(Tenant $tenant, array $context = []): ?Agent
    {
        if (! empty($context['agent_id']) && is_string($context['agent_id'])) {
            $agent = Agent::query()
                ->whereKey($context['agent_id'])
                ->where(function ($query) use ($tenant): void {
                    $query->where('tenant_id', $tenant->id)->orWhereNull('tenant_id');
                })
                ->first();

            return $agent instanceof Agent && $agent->canAcceptNewExecutions() ? $agent : null;
        }

        $roleKey = is_string($context['role_key'] ?? null) ? $context['role_key'] : null;
        $intent = is_string($context['intent'] ?? null) ? $context['intent'] : null;

        $candidates = Agent::query()
            ->with('template')
            ->where('tenant_id', $tenant->id)
            ->where('status', Agent::STATUS_ACTIVE)
            ->whereNull('emergency_stopped_at')
            ->orderBy('priority')
            ->orderBy('name')
            ->get()
            ->filter(fn (Agent $agent): bool => $agent->canAcceptNewExecutions());

        if ($roleKey) {
            $byRole = $candidates->first(fn (Agent $agent): bool => $agent->template?->role_key === $roleKey);
            if ($byRole instanceof Agent) {
                return $byRole;
            }
        }

        if ($intent && str_starts_with($intent, 'booking.')) {
            $reservation = $candidates->first(
                fn (Agent $agent): bool => $agent->template?->role_key === 'reservation_agent'
                    || str_contains(strtolower($agent->slug), 'reservation')
            );
            if ($reservation instanceof Agent) {
                return $reservation;
            }
        }

        if ($intent && $candidates->isNotEmpty()) {
            $withTool = $candidates->first(function (Agent $agent) use ($intent): bool {
                $tools = $agent->toolAssignments()->where('enabled', true)->pluck('tool_slug');

                return $tools->isEmpty() || $tools->contains($intent);
            });
            if ($withTool instanceof Agent) {
                return $withTool;
            }
        }

        return $candidates->first();
    }

    /**
     * @return Collection<int, Agent>
     */
    public function activeForTenant(Tenant $tenant): Collection
    {
        return Agent::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', Agent::STATUS_ACTIVE)
            ->whereNull('emergency_stopped_at')
            ->orderBy('priority')
            ->orderBy('name')
            ->get();
    }
}
