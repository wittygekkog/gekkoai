<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\EmergencyControlEvent;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\AccessService;
use App\Services\Agents\EmergencyControlService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmergencyControlController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly EmergencyControlService $emergency,
    ) {}

    public function index(Request $request): View
    {
        $admin = $request->user('admin');
        $tenantIds = $this->access->scopedTenantIds($admin, $request->session()->get('selected_tenant_id'));
        $active = EmergencyControlEvent::query()
            ->with(['tenant', 'agent', 'organization', 'activatedBy'])
            ->where('active', true)
            ->where(function ($query) use ($tenantIds, $admin): void {
                $query->whereIn('tenant_id', $tenantIds)
                    ->orWhereNull('tenant_id');
                if (! $admin->isSuperAdmin()) {
                    $query->where(function ($inner) use ($tenantIds): void {
                        $inner->whereIn('tenant_id', $tenantIds)->orWhereNull('organization_id');
                    });
                }
            })
            ->orderByDesc('activated_at')
            ->get();

        $history = EmergencyControlEvent::query()
            ->with(['tenant', 'agent', 'activatedBy'])
            ->where('active', false)
            ->orderByDesc('cleared_at')
            ->limit(50)
            ->get();

        $tenants = $this->access->tenantsFor($admin);
        $agents = Agent::query()->whereIn('tenant_id', $tenants->pluck('id'))->orderBy('name')->get();
        $organizations = Organization::query()->orderBy('name')->get();

        return view('admin.emergency.index', compact('active', 'history', 'tenants', 'agents', 'organizations'));
    }

    public function store(Request $request): RedirectResponse
    {
        $admin = $request->user('admin');
        $data = $request->validate([
            'control_type' => ['required', 'string', 'max:60'],
            'scope' => ['required', 'in:organization,sbu,agent,platform'],
            'reason' => ['required', 'string', 'max:2000'],
            'organization_id' => ['nullable', 'uuid'],
            'tenant_id' => ['nullable', 'uuid'],
            'agent_id' => ['nullable', 'uuid'],
        ]);

        if (! empty($data['tenant_id'])) {
            $tenant = Tenant::query()->findOrFail($data['tenant_id']);
            $this->access->assert($admin, $tenant, 'ai.operations.execute');
        } elseif (! $admin->isSuperAdmin()) {
            abort(403, 'Only superadmins may activate organization-wide emergency controls.');
        }

        $this->emergency->activate(
            $admin,
            $data['control_type'],
            $data['reason'],
            $data['scope'],
            $data['organization_id'] ?? null,
            $data['tenant_id'] ?? null,
            $data['agent_id'] ?? null,
        );

        return back()->with('success', 'Emergency control activated.');
    }

    public function clear(Request $request, EmergencyControlEvent $control): RedirectResponse
    {
        $admin = $request->user('admin');
        if ($control->tenant_id) {
            $tenant = Tenant::query()->findOrFail($control->tenant_id);
            $this->access->assert($admin, $tenant, 'ai.operations.execute');
        } elseif (! $admin->isSuperAdmin()) {
            abort(403, 'Only superadmins may clear organization-wide emergency controls.');
        }

        $this->emergency->clear($admin, $control);

        return back()->with('success', 'Emergency control cleared.');
    }
}
