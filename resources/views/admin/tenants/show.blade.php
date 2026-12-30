@extends('admin.layouts.app')
@section('title', $tenant->name)
@section('crumb', 'SBUs')
@section('content')
<div class="page-head d-flex justify-content-between gap-3 flex-wrap">
    <div>
        <h1>{{ $tenant->name }}</h1>
        <p>{{ $tenant->description }}</p>
    </div>
    <a class="btn btn-outline-secondary" href="{{ route('admin.tenants.edit', $tenant) }}">Edit</a>
</div>
<div class="gk-grid" style="grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));">
    <section class="gk-card">
        <h2 class="block-title">MCP channel</h2>
        <div class="field-row"><span>Mode</span><strong>{{ $tenant->connector->mode ?? 'missing' }}</strong></div>
        <div class="field-row"><span>MCP URL</span><strong>{{ $tenant->connector->base_url ?? '—' }}</strong></div>
        <div class="field-row"><span>Status</span><strong>{{ $tenant->connector->status ?? '—' }}</strong></div>
        <p class="muted mb-0 mt-2">This SBU can be selected only when the MCP channel is valid.</p>
        @if ($tenant->connector)
            <a class="btn btn-sm btn-outline-secondary mt-2" href="{{ route('admin.connectors.edit', $tenant->connector) }}">Configure MCP</a>
        @endif
    </section>
    <section class="gk-card">
        <h2 class="block-title">Registered operations</h2>
        <p class="muted">Health checks auto-add operations from this SBU's MCP tools. Writes still wait for approval.</p>
        @forelse ($tenant->operations->sortBy('operation_name') as $operation)
            <div class="field-row">
                <span>{{ $operation->operation_name }}@if ($operation->mcp_tool && $operation->mcp_tool !== $operation->operation_name) <span class="muted">{{ $operation->mcp_tool }}</span>@endif</span>
                <span class="badge-soft {{ $operation->enabled ? 'badge-ok' : 'badge-bad' }}">{{ $operation->enabled ? $operation->risk_level : 'off' }}</span>
            </div>
        @empty
            <p class="mb-0">No operations are enabled for this SBU yet. Run a successful MCP health check to discover them.</p>
        @endforelse
    </section>
</div>
<section class="gk-card mt-3">
    <h2 class="block-title">Platform catalog</h2>
    <p class="muted">Catalog aliases live in code. Discovered MCP operations are added from the channel. A model cannot register a tool.</p>
    <table class="table table-striped table-bordered align-middle gk-table mb-0">
        <thead><tr><th>Operation</th><th>Risk</th><th class="fit">Approval</th><th class="fit">Read only</th></tr></thead>
        <tbody>
        @foreach ($catalog as $definition)
            <tr>
                <td>{{ $definition->name }}<div class="muted">{{ $definition->description }}</div></td>
                <td>{{ $definition->risk }}</td>
                <td class="fit">{{ $definition->approvalRequired ? 'Required' : 'No' }}</td>
                <td class="fit">{{ $definition->readOnly ? 'Yes' : 'No' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@endsection
