<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentRelationship extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function relatedAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'related_agent_id');
    }
}
