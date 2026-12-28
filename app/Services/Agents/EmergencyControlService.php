<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\EmergencyControlEvent;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Organization / SBU / agent emergency stops checked before side-effecting tool execution.
 */
final class EmergencyControlService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{blocked: bool, reasons: list<string>}
     */
    public function evaluate(?Organization $organization, ?Tenant $tenant, ?Agent $agent, bool $isWrite = true, bool $isFinancial = false, bool $isExternalComms = false): array
    {
        $reasons = [];
        $active = $this->activeControls($organization?->id, $tenant?->id, $agent?->id);

        foreach ($active as $control) {
            $type = (string) $control->control_type;
            if ($type === EmergencyControlEvent::TYPE_PAUSE_ALL_AGENTS) {
                $reasons[] = 'Organization emergency: all agents paused.';
            }
            if ($type === EmergencyControlEvent::TYPE_PAUSE_SBU && $tenant && $control->tenant_id === $tenant->id) {
                $reasons[] = 'SBU emergency stop is active.';
            }
            if ($type === EmergencyControlEvent::TYPE_PAUSE_AGENT && $agent && $control->agent_id === $agent->id) {
                $reasons[] = 'Agent emergency stop is active.';
            }
            if ($type === EmergencyControlEvent::TYPE_READ_ONLY && $isWrite) {
                $reasons[] = 'Platform is in read-only emergency mode.';
            }
            if ($type === EmergencyControlEvent::TYPE_DISABLE_PRODUCTION_MUTATIONS && $isWrite) {
                $reasons[] = 'Production mutations are disabled by emergency control.';
            }
            if ($type === EmergencyControlEvent::TYPE_DISABLE_FINANCIAL_ACTIONS && $isFinancial) {
                $reasons[] = 'Financial actions are disabled by emergency control.';
            }
            if ($type === EmergencyControlEvent::TYPE_DISABLE_EXTERNAL_COMMS && $isExternalComms) {
                $reasons[] = 'External communications are disabled by emergency control.';
            }
        }

        if ($agent instanceof Agent && $agent->emergency_stopped_at !== null) {
            $reasons[] = 'Agent has an active emergency_stopped_at timestamp.';
        }

        return [
            'blocked' => $reasons !== [],
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    public function activate(
        Admin $admin,
        string $controlType,
        string $reason,
        string $scope = 'organization',
        ?string $organizationId = null,
        ?string $tenantId = null,
        ?string $agentId = null,
    ): EmergencyControlEvent {
        return DB::transaction(function () use ($admin, $controlType, $reason, $scope, $organizationId, $tenantId, $agentId): EmergencyControlEvent {
            $event = new EmergencyControlEvent;
            $event->organization_id = $organizationId;
            $event->tenant_id = $tenantId;
            $event->agent_id = $agentId;
            $event->scope = $scope;
            $event->control_type = $controlType;
            $event->active = true;
            $event->reason = $reason;
            $event->activated_by = $admin->id;
            $event->activated_at = now();
            $event->save();

            if ($agentId && in_array($controlType, [EmergencyControlEvent::TYPE_PAUSE_AGENT, EmergencyControlEvent::TYPE_PAUSE_ALL_AGENTS], true)) {
                $agent = Agent::query()->find($agentId);
                if ($agent instanceof Agent) {
                    $agent->emergency_stopped_at = now();
                    $agent->emergency_stopped_by = $admin->id;
                    $agent->emergency_stop_reason = $reason;
                    $agent->status = Agent::STATUS_PAUSED;
                    $agent->operational_status = 'emergency_stop';
                    $agent->save();
                }
            }

            $this->audit->log($tenantId, $admin->id, 'emergency.activated', 'emergency_control', $event->id, null, [
                'control_type' => $controlType,
                'scope' => $scope,
            ]);

            return $event;
        });
    }

    public function clear(Admin $admin, EmergencyControlEvent $event): EmergencyControlEvent
    {
        $event->active = false;
        $event->cleared_by = $admin->id;
        $event->cleared_at = now();
        $event->save();

        if ($event->agent_id && $event->control_type === EmergencyControlEvent::TYPE_PAUSE_AGENT) {
            $agent = Agent::query()->find($event->agent_id);
            if ($agent instanceof Agent && $agent->emergency_stopped_at !== null) {
                $agent->emergency_stopped_at = null;
                $agent->emergency_stopped_by = null;
                $agent->emergency_stop_reason = null;
                if ($agent->status === Agent::STATUS_PAUSED) {
                    $agent->status = Agent::STATUS_ACTIVE;
                }
                $agent->operational_status = 'idle';
                $agent->save();
            }
        }

        $this->audit->log($event->tenant_id, $admin->id, 'emergency.cleared', 'emergency_control', $event->id, null, [
            'control_type' => $event->control_type,
        ]);

        return $event->fresh();
    }

    /**
     * @return Collection<int, EmergencyControlEvent>
     */
    public function activeControls(?string $organizationId, ?string $tenantId, ?string $agentId): Collection
    {
        return EmergencyControlEvent::query()
            ->where('active', true)
            ->where(function ($query) use ($organizationId, $tenantId, $agentId): void {
                $query->where(function ($inner) use ($organizationId): void {
                    $inner->where('scope', 'organization');
                    if ($organizationId) {
                        $inner->where(function ($org) use ($organizationId): void {
                            $org->whereNull('organization_id')->orWhere('organization_id', $organizationId);
                        });
                    }
                })->orWhere(function ($inner) use ($tenantId): void {
                    if ($tenantId) {
                        $inner->where('tenant_id', $tenantId);
                    } else {
                        $inner->whereRaw('1=0');
                    }
                })->orWhere(function ($inner) use ($agentId): void {
                    if ($agentId) {
                        $inner->where('agent_id', $agentId);
                    } else {
                        $inner->whereRaw('1=0');
                    }
                });
            })
            ->orderByDesc('activated_at')
            ->get();
    }
}
