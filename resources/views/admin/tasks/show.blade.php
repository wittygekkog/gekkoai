@extends('admin.layouts.app')
@section('title', 'Task')
@section('crumb', 'Tasks')
@section('content')
<div class="page-head d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
        <h1 class="mb-1">Task detail</h1>
        <p class="mb-0">{{ $task->objective }}</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if (! $task->isTerminal())
            <form method="post" action="{{ route('admin.tasks.cancel', $task) }}">@csrf<button class="btn btn-outline-danger btn-sm" type="submit">Cancel</button></form>
            <form method="post" action="{{ route('admin.tasks.escalate', $task) }}" class="d-flex gap-1">
                @csrf
                <input class="form-control form-control-sm" name="reason" placeholder="Escalate reason" required style="min-width:180px">
                <button class="btn btn-outline-secondary btn-sm" type="submit">Escalate</button>
            </form>
        @endif
        @if (in_array($task->status, ['FAILED', 'PARTIALLY_COMPLETED'], true))
            <form method="post" action="{{ route('admin.tasks.retry', $task) }}">@csrf<button class="btn btn-gk btn-sm" type="submit">Retry</button></form>
        @endif
    </div>
</div>
<div class="row g-3">
    <div class="col-lg-7">
        <div class="gk-card">
            <h2 class="h6 block-title">Summary</h2>
            <dl class="row mb-0 small">
                <dt class="col-sm-4">Status</dt><dd class="col-sm-8">{{ $task->status }}</dd>
                <dt class="col-sm-4">Type</dt><dd class="col-sm-8">{{ $task->task_type }}</dd>
                <dt class="col-sm-4">SBU</dt><dd class="col-sm-8">{{ $task->tenant?->name }}</dd>
                <dt class="col-sm-4">Assigned agent</dt><dd class="col-sm-8">{{ $task->assignedAgent?->name ?? '—' }}</dd>
                <dt class="col-sm-4">Requesting agent</dt><dd class="col-sm-8">{{ $task->requestingAgent?->name ?? '—' }}</dd>
                <dt class="col-sm-4">Requested by</dt><dd class="col-sm-8">{{ $task->requestedByAdmin?->username ?? '—' }}</dd>
                <dt class="col-sm-4">Priority</dt><dd class="col-sm-8">{{ $task->priority }}</dd>
                <dt class="col-sm-4">Attempts</dt><dd class="col-sm-8 text-end" style="text-align:left !important;">{{ $task->attempt_count }} / {{ $task->max_attempts }}</dd>
                <dt class="col-sm-4">Delegation depth</dt><dd class="col-sm-8 text-end" style="text-align:left !important;">{{ $task->delegation_depth }}</dd>
                <dt class="col-sm-4">Correlation</dt><dd class="col-sm-8"><code>{{ $task->correlation_id }}</code></dd>
                <dt class="col-sm-4">Idempotency</dt><dd class="col-sm-8"><code>{{ $task->idempotency_key ?: '—' }}</code></dd>
                <dt class="col-sm-4">Operation</dt>
                <dd class="col-sm-8">
                    @if ($task->operationRequest)
                        <a href="{{ route('admin.operations.show', $task->operationRequest) }}">{{ $task->operationRequest->intent ?: $task->operationRequest->id }}</a>
                        ({{ $task->operationRequest->status }})
                    @else
                        —
                    @endif
                </dd>
                <dt class="col-sm-4">Confidence</dt><dd class="col-sm-8 text-end" style="text-align:left !important;">{{ $task->confidence !== null ? number_format((float) $task->confidence, 4) : '—' }}</dd>
                <dt class="col-sm-4">Risk</dt><dd class="col-sm-8">{{ $task->risk_level ?: '—' }}</dd>
                <dt class="col-sm-4">Error</dt><dd class="col-sm-8">{{ $task->error_details ?: '—' }}</dd>
            </dl>
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">Timeline</h2>
            <ul class="list-unstyled mb-0 small">
                @forelse ($task->events as $event)
                    <li class="border-bottom py-2">
                        <strong>{{ $event->from_status ?: '—' }} → {{ $event->to_status }}</strong>
                        <div>{{ $event->message }}</div>
                        <div class="muted">{{ $event->created_at }}</div>
                    </li>
                @empty
                    <li>No events recorded.</li>
                @endforelse
            </ul>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="gk-card">
            <h2 class="h6 block-title">Subtasks</h2>
            <ul class="mb-0 small">
                @forelse ($task->children as $child)
                    <li><a href="{{ route('admin.tasks.show', $child) }}">{{ \Illuminate\Support\Str::limit($child->objective, 60) }}</a> — {{ $child->status }}</li>
                @empty
                    <li>No subtasks.</li>
                @endforelse
            </ul>
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">Attempts</h2>
            <ul class="mb-0 small">
                @forelse ($task->attempts as $attempt)
                    <li>#{{ $attempt->attempt_number }} — {{ $attempt->status }} @if($attempt->completed_at)({{ $attempt->completed_at }})@endif</li>
                @empty
                    <li>No attempts recorded.</li>
                @endforelse
            </ul>
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">Reassign</h2>
            <form method="post" action="{{ route('admin.tasks.reassign', $task) }}">
                @csrf
                <label class="form-label" for="agent_id">Agent</label>
                <select class="form-select mb-2" id="agent_id" name="agent_id" required>
                    <option value="">Select agent</option>
                    @foreach (\App\Models\Agent::query()->where('tenant_id', $task->tenant_id)->where('status', 'active')->orderBy('name')->get() as $agent)
                        <option value="{{ $agent->id }}" @selected($task->assigned_agent_id === $agent->id)>{{ $agent->name }}</option>
                    @endforeach
                </select>
                <button class="btn btn-outline-secondary btn-sm" type="submit">Reassign</button>
            </form>
        </div>
        <div class="gk-card mt-3">
            <h2 class="h6 block-title">Structured output</h2>
            <pre class="small mb-0" style="white-space: pre-wrap;">{{ $task->structured_output ? json_encode($task->structured_output, JSON_PRETTY_PRINT) : '—' }}</pre>
        </div>
    </div>
</div>
@endsection
