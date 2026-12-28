@extends('admin.layouts.app')
@section('title', 'Emergency controls')
@section('crumb', 'Emergency')
@section('content')
<div class="page-head">
    <h1 class="block-title">Emergency controls</h1>
    <p>Active controls block side-effecting execution before connector writes.</p>
</div>

<div class="row g-3">
    <div class="col-12 col-xl-7">
        <div class="gk-card border shadow-sm p-3 mb-3">
            <h2 class="h6 block-title">Active</h2>
            @forelse ($active as $control)
                <article class="border rounded p-3 mb-2">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <strong>{{ $control->control_type }}</strong>
                            <div class="small text-body-secondary">
                                Scope {{ $control->scope }}
                                @if($control->tenant) · {{ $control->tenant->name }}@endif
                                @if($control->agent) · {{ $control->agent->name }}@endif
                            </div>
                            <div class="mt-1">{{ $control->reason }}</div>
                            <div class="small text-body-secondary mt-1">
                                Activated {{ optional($control->activated_at)->diffForHumans() }}
                                @if($control->activatedBy) by {{ $control->activatedBy->username }}@endif
                            </div>
                        </div>
                        <form method="post" action="{{ route('admin.emergency.clear', $control) }}">
                            @csrf
                            <button class="btn btn-sm btn-outline-danger" type="submit">Clear</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="mb-0">No active emergency controls.</p>
            @endforelse
        </div>

        <div class="gk-card border shadow-sm p-3">
            <h2 class="h6 block-title">Recently cleared</h2>
            @forelse ($history as $control)
                <div class="small border-bottom py-2">
                    <strong>{{ $control->control_type }}</strong> · {{ $control->scope }}
                    <div>{{ $control->reason }}</div>
                    <div class="text-body-secondary">Cleared {{ optional($control->cleared_at)->diffForHumans() }}</div>
                </div>
            @empty
                <p class="mb-0">No history yet.</p>
            @endforelse
        </div>
    </div>

    <div class="col-12 col-xl-5">
        <div class="gk-card border shadow-sm p-3">
            <h2 class="h6 block-title">Activate control</h2>
            <form method="post" action="{{ route('admin.emergency.store') }}">
                @csrf
                <div class="mb-2">
                    <select class="form-select" name="control_type" required aria-label="Control type">
                        <option value="pause_all_agents">Pause all agents</option>
                        <option value="pause_sbu">Pause SBU</option>
                        <option value="pause_agent">Pause agent</option>
                        <option value="read_only">Read only</option>
                        <option value="disable_production_mutations">Disable production mutations</option>
                        <option value="disable_financial_actions">Disable financial actions</option>
                        <option value="disable_external_comms">Disable external communications</option>
                    </select>
                </div>
                <div class="mb-2">
                    <select class="form-select" name="scope" required aria-label="Scope">
                        <option value="organization">Organization</option>
                        <option value="sbu">SBU</option>
                        <option value="agent">Agent</option>
                        <option value="platform">Platform</option>
                    </select>
                </div>
                <div class="mb-2">
                    <select class="form-select" name="organization_id" aria-label="Organization">
                        <option value="">Organization (optional)</option>
                        @foreach ($organizations as $organization)
                            <option value="{{ $organization->id }}">{{ $organization->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-2">
                    <select class="form-select" name="tenant_id" aria-label="SBU">
                        <option value="">SBU (optional)</option>
                        @foreach ($tenants as $tenant)
                            <option value="{{ $tenant->id }}">{{ $tenant->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-2">
                    <select class="form-select" name="agent_id" aria-label="Agent">
                        <option value="">Agent (optional)</option>
                        @foreach ($agents as $agent)
                            <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <textarea class="form-control" name="reason" required maxlength="2000" rows="3" placeholder="Reason"></textarea>
                </div>
                <button class="btn btn-outline-danger" type="submit">Activate</button>
            </form>
        </div>
    </div>
</div>
@endsection
