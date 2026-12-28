@extends('admin.layouts.app')
@section('title', 'Flags')
@section('crumb', 'Flags')
@section('content')
<div class="page-head"><h1 class="block-title">Flags</h1><p>Unresolved, unsupported, or sensitive requests. SLA and backup assignee are optional.</p></div>
<div class="gk-card border shadow-sm p-3">
    @forelse ($escalations as $escalation)
        <article class="border rounded p-3 mb-3">
            <strong>{{ $escalation->tenant->name }}</strong>
            <div>{{ $escalation->reason }} · {{ $escalation->status }}</div>
            <div class="small text-body-secondary mt-1">
                Assignee: {{ $escalation->assignee->username ?? '—' }}
                · Backup: {{ $escalation->backupAssignee->username ?? '—' }}
                · SLA: {{ optional($escalation->sla_due_at)->toDateTimeString() ?? '—' }}
                · Dept: {{ $escalation->department ?: '—' }}
            </div>
            @if ($escalation->status === 'open')
                <form method="post" action="{{ route('admin.escalations.resolve', $escalation) }}" class="mt-2">
                    @csrf
                    <textarea class="form-control" name="resolution" required placeholder="Resolution"></textarea>
                    <div class="row g-2 mt-1">
                        <div class="col-md-6">
                            <input class="form-control" name="department" maxlength="80" placeholder="Department" value="{{ old('department', $escalation->department) }}">
                        </div>
                        <div class="col-md-6">
                            <input class="form-control" type="datetime-local" name="sla_due_at" aria-label="SLA due" value="{{ old('sla_due_at') }}">
                        </div>
                    </div>
                    <button class="btn btn-gk mt-2" type="submit">Resolve</button>
                </form>
            @else
                <p class="mb-0 mt-2">{{ $escalation->resolution }}</p>
            @endif
        </article>
    @empty
        <p class="mb-0">No escalations.</p>
    @endforelse
</div>
<div class="mt-3">{{ $escalations->links('pagination::bootstrap-5') }}</div>
@endsection
