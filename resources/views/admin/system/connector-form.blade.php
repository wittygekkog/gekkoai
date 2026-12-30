@extends('admin.layouts.app')
@section('title', 'MCP channel')
@section('crumb', 'SBU Connectors')
@section('content')
<div class="page-head">
    <h1>{{ $connector->tenant->name }} MCP channel</h1>
    <p>GekkoAI calls only this saved HTTPS URL. The bearer token is stored encrypted and is never returned to the browser.</p>
</div>
<div class="gk-card mb-3">
    <h2 class="block-title">Channel status</h2>
    <div class="field-row"><span>Mode</span><strong>{{ $connector->mode }}</strong></div>
    <div class="field-row"><span>Status</span><strong>{{ $connector->status }}</strong></div>
    <div class="field-row"><span>Last check</span><strong>{{ $connector->last_health_check_at?->timezone(config('gekko.timezone'))->format('Y-m-d H:i') ?? '—' }}</strong></div>
    <p class="muted mb-0">{{ $connector->last_health_message }}</p>
    @if ($blockers !== [])
        <ul class="mt-2 mb-0">
            @foreach ($blockers as $blocker)
                <li>{{ $blocker }}</li>
            @endforeach
        </ul>
    @endif
</div>
<div class="gk-card col-12 col-lg-8">
    <h2 class="block-title">MCP settings</h2>
    <form method="post" action="{{ route('admin.connectors.update', $connector) }}">
        @csrf
        @method('PATCH')
        <label class="form-label" for="base_url">MCP URL</label>
        <input id="base_url" name="base_url" type="url" class="form-control mb-3" value="{{ old('base_url', $connector->base_url) }}" required placeholder="https://example.com/mcp/admin">
        <label class="form-label" for="token">Bearer token</label>
        <input id="token" name="token" type="password" class="form-control mb-2" value="" autocomplete="new-password" placeholder="{{ $hasToken ? 'Leave blank to keep the saved token' : 'Paste the SBU MCP token' }}">
        <p class="muted">Use a dedicated SBU administrator token. Do not paste this token into chat or the Android app.</p>
        @if ($errors->any())
            <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif
        <button class="btn btn-gk" type="submit">Save MCP channel</button>
        <a class="btn btn-outline-secondary" href="{{ route('admin.connectors.index') }}">Back</a>
    </form>
    <form method="post" action="{{ route('admin.connectors.health', $connector) }}" class="mt-3">
        @csrf
        <button class="btn btn-outline-secondary" type="submit">Run health check</button>
        <p class="muted mt-2 mb-0">A successful check lists this SBU's MCP tools and auto-adds the matching operations.</p>
    </form>
</div>
@endsection
