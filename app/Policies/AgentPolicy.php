<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Agent;
use App\Services\AccessService;

class AgentPolicy
{
    public function __construct(private readonly AccessService $access) {}

    public function viewAny(Admin $admin): bool
    {
        return $admin->isActive();
    }

    public function view(Admin $admin, Agent $agent): bool
    {
        if (! $admin->isActive()) {
            return false;
        }
        if ($agent->tenant_id === null) {
            return $admin->isSuperAdmin() || $admin->access_scope === 'platform';
        }

        return $this->access->allows($admin, $agent->tenant, 'ai.agents.view')
            || $this->access->allows($admin, $agent->tenant, 'ai.agents.manage');
    }

    public function create(Admin $admin): bool
    {
        return $admin->isSuperAdmin() || $admin->access_scope === 'platform';
    }

    public function update(Admin $admin, Agent $agent): bool
    {
        if (! $admin->isActive()) {
            return false;
        }
        if ($agent->tenant_id === null) {
            return $admin->isSuperAdmin() || $admin->access_scope === 'platform';
        }

        return $this->access->allows($admin, $agent->tenant, 'ai.agents.manage');
    }

    public function manage(Admin $admin, Agent $agent): bool
    {
        return $this->update($admin, $agent);
    }
}
