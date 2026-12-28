<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventDelivery extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public function businessEvent(): BelongsTo
    {
        return $this->belongsTo(BusinessEvent::class, 'business_event_id');
    }

    public function automationRule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }
}
