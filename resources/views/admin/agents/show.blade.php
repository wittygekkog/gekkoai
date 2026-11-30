@extends('admin.layouts.app')
@section('title', $agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
        <h1 class="mb-1">{{ $agent->name }}</h1>
        <p class="mb-0">{{ $agent->description ?: 'No description.' }}</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @can('update', $agent)
            @if ($agent->status !== 'active')
                <form method="post" action="{{ route('admin.agents.activate', $agent) }}">@csrf<button class="btn btn-gk btn-sm" type="submit">Activate</button></form>
            @endif
            @if ($agent->status === 'active')
                <form method="post" action="{{ route('admin.agents.pause', $agent) }}">@csrf<button class="btn btn-outline-secondary btn-sm" type="submit">Pause</button></form>
            @endif
            @if ($agent->status === 'paused')
                <form method="post" action="{{ route('admin.agents.resume', $agent) }}">@csrf<button class="btn btn-gk btn-sm" type="submit">Resume</button></form>
            @endif
            <form method="post" action="{{ route('admin.agents.disable', $agent) }}">@csrf<button class="btn btn-outline-danger btn-sm" type="submit">Disable</button></form>
            <form method="post" action="{{ route('admin.agents.duplicate', $agent) }}">@csrf<button class="btn btn-outline-secondary btn-sm" type="submit">Duplicate</button></form>
            @if ($agent->template_id)
                <form method="post" action="{{ route('admin.agents.upgrade-template', $agent) }}" onsubmit="return confirm('Upgrade this agent to the latest template version? Review tools afterward.');">@csrf<button class="btn btn-outline-secondary btn-sm" type="submit">Upgrade template</button></form>
            @endif
        @endcan
    </div>
</div>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="gk-card">
            <h2 class="h6 block-title">General</h2>
            <dl class="row mb-0 small">
                <dt class="col-sm-4">Slug</dt><dd class="col-sm-8">{{ $agent->slug }}</dd>
                <dt class="col-sm-4">SBU</dt><dd class="col-sm-8">{{ $agent->tenant?->name ?? 'Organization-wide' }}</dd>
                <dt class="col-sm-4">Template</dt><dd class="col-sm-8">{{ $agent->template?->name ?? '—' }} @if($agent->templateVersion)<span class="muted">v{{ $agent->templateVersion->version }}</span>@endif</dd>
                <dt class="col-sm-4">Autonomy</dt><dd class="col-sm-8">{{ $agent->autonomyLabel() }} ({{ $agent->autonomy_level }})</dd>
                <dt class="col-sm-4">Status</dt><dd class="col-sm-8">{{ $agent->status }} / {{ $agent->operational_status }}</dd>
                <dt class="col-sm-4">Config version</dt><dd class="col-sm-8 text-end col-sm-8" style="text-align:left !important;">{{ $agent->config_version }}</dd>
                <dt class="col-sm-4">Supervisor</dt><dd class="col-sm-8">{{ $agent->humanSupervisor?->name ?? '—' }}</dd>
                <dt class="col-sm-4">Manager agent</dt><dd class="col-sm-8">{{ $agent->manager?->name ?? '—' }}</dd>
            </dl>
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">System instructions</h2>
            <pre class="mb-0 small" style="white-space: pre-wrap;">{{ $agent->system_instructions ?: 'None configured.' }}</pre>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="gk-card">
            <h2 class="h6 block-title">Controls</h2>
            <p class="small muted">Disabling or pausing blocks new executions. Emergency stop also records an audit reason.</p>
            @can('update', $agent)
                <form method="post" action="{{ route('admin.agents.emergency-stop', $agent) }}" class="mt-2">
                    @csrf
                    <label class="form-label" for="emergency_reason">Emergency stop reason</label>
                    <textarea class="form-control mb-2" id="emergency_reason" name="reason" rows="2" required></textarea>
                    <button class="btn btn-danger w-100" type="submit">Emergency stop</button>
                </form>
            @endcan
            @if ($agent->emergency_stopped_at)
                <div class="alert alert-warning border mt-3 mb-0 small">
                    Emergency stop since {{ $agent->emergency_stopped_at }}. {{ $agent->emergency_stop_reason }}
                </div>
            @endif
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">Assignments</h2>
            <p class="small mb-1"><strong>Tools:</strong> {{ $agent->toolAssignments->count() }}</p>
            <p class="small mb-0"><strong>Permissions:</strong> {{ $agent->permissions->count() }}</p>
        </div>
    </div>
</div>
@endsection
