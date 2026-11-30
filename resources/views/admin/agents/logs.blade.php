@extends('admin.layouts.app')
@section('title', 'Logs — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Execution logs</h1>
    <p class="mb-0">Operation requests stamped with this agent.</p>
</div>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead><tr><th>Intent</th><th class="fit">Status</th><th class="fit text-end">Confidence</th><th class="fit">Created</th></tr></thead>
            <tbody>
            @forelse ($items as $operation)
                <tr>
                    <td><a href="{{ route('admin.operations.show', $operation) }}">{{ $operation->intent ?: '—' }}</a></td>
                    <td class="fit">{{ $operation->status }}</td>
                    <td class="fit text-end">{{ $operation->confidence_score !== null ? number_format((float) $operation->confidence_score, 2) : '—' }}</td>
                    <td class="fit">{{ $operation->created_at }}</td>
                </tr>
            @empty
                <tr><td colspan="4">No operations for this agent yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
