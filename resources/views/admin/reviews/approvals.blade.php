@extends('admin.layouts.app')
@section('title', 'Approvals')
@section('crumb', 'Approvals')
@section('content')
<div class="page-head">
    <h1>Approval Center</h1>
    <p>Multi-step approvals stay pending until every required step is complete. Expired or changed snapshots cannot execute.</p>
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item">
        <a class="nav-link @if($tab === 'pending') active @endif" href="{{ route('admin.approvals.index', ['tab' => 'pending']) }}">Pending</a>
    </li>
    <li class="nav-item">
        <a class="nav-link @if($tab === 'history') active @endif" href="{{ route('admin.approvals.index', ['tab' => 'history']) }}">History</a>
    </li>
</ul>
<script>
(() => {
    const key = 'gk-approvals-tab';
    const params = new URLSearchParams(window.location.search);
    if (!params.has('tab')) {
        const saved = localStorage.getItem(key);
        if (saved === 'pending' || saved === 'history') {
            window.location.replace(`{{ route('admin.approvals.index') }}?tab=${saved}`);
            return;
        }
    } else {
        localStorage.setItem(key, params.get('tab'));
    }
})();
</script>

<div class="gk-card border shadow-sm">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead>
                <tr>
                    <th>Operation</th>
                    <th>SBU</th>
                    <th class="fit">Risk</th>
                    <th class="fit">Steps</th>
                    <th class="fit">Status</th>
                    <th class="fit">Expires</th>
                    <th class="fit"></th>
                </tr>
            </thead>
            <tbody>
            @forelse ($approvals as $approval)
                <tr>
                    <td class="text-truncate" style="max-width: 280px;" title="{{ $approval->operation->intent ?? '—' }}">
                        {{ $approval->operation->intent ?? '—' }}
                    </td>
                    <td>{{ $approval->operation->tenant->name ?? '—' }}</td>
                    <td class="fit">{{ $approval->risk_level ?: ($approval->approval_snapshot['risk_level'] ?? '—') }}</td>
                    <td class="fit text-end">{{ (int) $approval->completed_steps }}/{{ (int) $approval->required_steps }}</td>
                    <td class="fit">{{ $approval->status }}</td>
                    <td class="fit">{{ optional($approval->expires_at)->diffForHumans() ?? '—' }}</td>
                    <td class="fit text-end">
                        <a href="{{ route('admin.approvals.show', $approval) }}">Open</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">No approvals in this tab.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $approvals->links('pagination::bootstrap-5') }}</div>
@endsection
