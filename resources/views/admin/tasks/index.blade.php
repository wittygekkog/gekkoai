@extends('admin.layouts.app')
@section('title', $heading)
@section('crumb', 'Tasks')
@section('content')
<div class="page-head">
    <h1 class="mb-1">{{ $heading }}</h1>
    <p class="mb-0">Persistent agent task engine. Operations remain the connector execution trail.</p>
</div>
@include('admin.tasks._tabs')
<form class="search-form mb-3" method="get">
    <input class="form-control" style="max-width: 320px;" name="q" value="{{ $q }}" placeholder="Search objective or correlation" aria-label="Search tasks">
</form>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead>
            <tr>
                <th>Objective</th>
                <th>SBU</th>
                <th>Agent</th>
                <th class="fit">Type</th>
                <th class="fit">Status</th>
                <th class="fit">Priority</th>
                <th class="fit text-end">Attempts</th>
                <th class="fit">Created</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($items as $task)
                <tr>
                    <td>
                        <a href="{{ route('admin.tasks.show', $task) }}">{{ \Illuminate\Support\Str::limit($task->objective, 80) }}</a>
                        <div class="muted">{{ $task->correlation_id }}</div>
                    </td>
                    <td>{{ $task->tenant?->name }}</td>
                    <td>{{ $task->assignedAgent?->name ?? '—' }}</td>
                    <td class="fit">{{ $task->task_type }}</td>
                    <td class="fit"><span class="badge text-bg-secondary">{{ $task->status }}</span></td>
                    <td class="fit">{{ $task->priority }}</td>
                    <td class="fit text-end">{{ $task->attempt_count }}/{{ $task->max_attempts }}</td>
                    <td class="fit">{{ $task->created_at }}</td>
                </tr>
            @empty
                <tr><td colspan="8">No tasks match this filter.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
