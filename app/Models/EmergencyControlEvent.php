<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyControlEvent extends Model
{
    use HasUuids;

    public const TYPE_PAUSE_ALL_AGENTS = 'pause_all_agents';

    public const TYPE_PAUSE_SBU = 'pause_sbu';

    public const TYPE_PAUSE_AGENT = 'pause_agent';

    public const TYPE_DISABLE_EXTERNAL_COMMS = 'disable_external_comms';

    public const TYPE_DISABLE_FINANCIAL_ACTIONS = 'disable_financial_actions';

    public const TYPE_DISABLE_PRODUCTION_MUTATIONS = 'disable_production_mutations';

    public const TYPE_READ_ONLY = 'read_only';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'activated_at' => 'datetime',
            'cleared_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'activated_by');
    }
}
