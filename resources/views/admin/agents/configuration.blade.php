@extends('admin.layouts.app')
@section('title', 'Configuration — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Configuration history</h1>
    <p class="mb-0">Restoring a version creates a new snapshot. Template upgrades are explicit.</p>
</div>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead><tr><th class="fit text-end">Version</th><th>Notes</th><th>By</th><th class="fit">When</th><th class="fit"></th></tr></thead>
            <tbody>
            @forelse ($agent->versions as $version)
                <tr>
                    <td class="fit text-end">{{ $version->version }}</td>
                    <td>{{ $version->change_notes ?: '—' }}</td>
                    <td>{{ $version->creator?->username ?? '—' }}</td>
                    <td class="fit">{{ $version->created_at }}</td>
                    <td class="fit">
                        @can('update', $agent)
                            <form method="post" action="{{ route('admin.agents.restore-version', [$agent, $version]) }}" onsubmit="return confirm('Restore this configuration version?');">
                                @csrf
                                <button class="btn btn-sm btn-outline-secondary" type="submit">Restore</button>
                            </form>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">No configuration snapshots yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
