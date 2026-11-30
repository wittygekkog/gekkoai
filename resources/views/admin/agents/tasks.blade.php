@extends('admin.layouts.app')
@section('title', 'Tasks — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Tasks</h1>
    <p class="mb-0">Tasks assigned to this agent.</p>
</div>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead><tr><th>Objective</th><th class="fit">Status</th><th class="fit">Type</th><th class="fit">Created</th></tr></thead>
            <tbody>
            @forelse ($items as $task)
                <tr>
                    <td><a href="{{ route('admin.tasks.show', $task) }}">{{ \Illuminate\Support\Str::limit($task->objective, 80) }}</a></td>
                    <td class="fit">{{ $task->status }}</td>
                    <td class="fit">{{ $task->task_type }}</td>
                    <td class="fit">{{ $task->created_at }}</td>
                </tr>
            @empty
                <tr><td colspan="4">No tasks assigned to this agent.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
