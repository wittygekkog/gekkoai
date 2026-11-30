<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AgentTemplate extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AgentTemplateVersion::class)->orderByDesc('version');
    }

    public function currentVersionRecord(): HasOne
    {
        return $this->hasOne(AgentTemplateVersion::class)->where('version', $this->current_version);
    }

    public function latestVersion(): ?AgentTemplateVersion
    {
        return $this->versions()->first();
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
