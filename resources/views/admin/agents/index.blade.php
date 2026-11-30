@extends('admin.layouts.app')
@section('title', 'Agents')
@section('crumb', 'Agents')
@section('content')
<div class="page-head d-flex justify-content-between align-items-end gap-3 flex-wrap">
    <div>
        <h1>Agents</h1>
        <p>Configurable AI actors bound to organizations and business units.</p>
    </div>
    @can('create', App\Models\Agent::class)
        <a class="btn btn-gk" href="{{ route('admin.agents.create') }}">Create agent</a>
    @endcan
</div>
<form class="search-form mb-3 d-flex flex-wrap gap-2" method="get">
    <input class="form-control" style="max-width: 280px;" name="q" value="{{ $q }}" placeholder="Search name or slug" aria-label="Search agents">
    <select class="form-select" style="max-width: 180px;" name="status" aria-label="Status" onchange="this.form.submit()">
        <option value="">All statuses</option>
        @foreach (['draft','active','paused','disabled'] as $option)
            <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
        @endforeach
    </select>
</form>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead>
            <tr>
                <th>Name</th>
                <th>SBU</th>
                <th class="fit">Autonomy</th>
                <th class="fit">Status</th>
                <th class="fit text-end">Priority</th>
                <th class="fit"></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($items as $agent)
                <tr>
                    <td>
                        <a href="{{ route('admin.agents.show', $agent) }}">{{ $agent->name }}</a>
                        <div class="muted">{{ $agent->slug }}@if($agent->template) · {{ $agent->template->name }}@endif</div>
                    </td>
                    <td>{{ $agent->tenant?->name ?? 'Organization-wide' }}</td>
                    <td class="fit">{{ $agent->autonomyLabel() }}</td>
                    <td class="fit"><span class="badge text-bg-secondary">{{ $agent->status }}</span></td>
                    <td class="fit text-end">{{ $agent->priority }}</td>
                    <td class="fit"><a href="{{ route('admin.agents.edit', $agent) }}">Edit</a></td>
                </tr>
            @empty
                <tr><td colspan="6">No agents match this filter. Create one from a template when ready.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
