<?php

namespace App\Models;

use App\Services\Connectors\Mcp\McpChannel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantConnector extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'encrypted_credentials' => 'encrypted:array',
            'last_health_check_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isMcp(): bool
    {
        return $this->mode === 'mcp';
    }

    public function isReady(): bool
    {
        return app(McpChannel::class)->isValid($this);
    }
}
