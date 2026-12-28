@extends('admin.layouts.app')
@section('title', 'Connectors')
@section('crumb', 'SBU Connectors')
@section('content')
<div class="page-head"><h1>SBU connectors</h1><p>Each SBU is selected only after its MCP channel is configured and a health check succeeds. Tokens are never shown.</p></div>

{{-- Mobile: stacked cards so MCP URLs stay readable. --}}
<div class="d-md-none d-flex flex-column gap-2">
    @forelse ($connectors as $connector)
        <div class="gk-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <strong>{{ $connector->tenant->name }}</strong>
                <span class="badge-soft {{ $connector->isReady() ? 'badge-ok' : 'badge-wait' }}">{{ $connector->status }}</span>
            </div>
            <p class="muted mb-2 text-break">{{ $connector->base_url ?: 'No MCP URL saved' }}</p>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-outline-secondary" href="{{ route('admin.connectors.edit', $connector) }}">Configure</a>
                <form method="post" action="{{ route('admin.connectors.health', $connector) }}">@csrf<button class="btn btn-outline-secondary" type="submit">Check</button></form>
            </div>
        </div>
    @empty
        <div class="gk-card">No connectors.</div>
    @endforelse
</div>

{{-- Desktop: full connector table. --}}
<div class="gk-card d-none d-md-block">
    <table class="table table-striped table-bordered align-middle gk-table mb-0">
        <thead><tr><th>SBU</th><th class="gk-col-grow">MCP URL</th><th class="fit">Channel</th><th class="fit">Status</th><th class="fit"></th></tr></thead>
        <tbody>
        @forelse ($connectors as $connector)
            <tr>
                <td>{{ $connector->tenant->name }}</td>
                <td class="gk-col-grow text-break">{{ $connector->base_url ?: '—' }}</td>
                <td class="fit">{{ $connector->mode }}</td>
                <td class="fit">{{ $connector->status }}</td>
                <td class="fit text-end">
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.connectors.edit', $connector) }}">Configure</a>
                    <form method="post" action="{{ route('admin.connectors.health', $connector) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary" type="submit">Check</button></form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5">No connectors.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
