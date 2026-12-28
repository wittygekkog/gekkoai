@extends('admin.layouts.app')
@section('title', 'Approval detail')
@section('crumb', 'Approval detail')
@section('content')
<div class="page-head">
    <h1>Approval detail</h1>
    <p>{{ $approval->operation->intent ?? 'Operation' }} · {{ $approval->operation->tenant->name ?? '—' }}</p>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="gk-card border shadow-sm p-3">
            <h2 class="h6 block-title">Snapshot</h2>
            <dl class="row mb-0 small">
                <dt class="col-sm-4">Status</dt><dd class="col-sm-8">{{ $approval->status }}</dd>
                <dt class="col-sm-4">Risk</dt><dd class="col-sm-8">{{ $approval->risk_level ?: '—' }}</dd>
                <dt class="col-sm-4">Steps</dt><dd class="col-sm-8 text-end text-sm-start">{{ (int) $approval->completed_steps }}/{{ (int) $approval->required_steps }}</dd>
                <dt class="col-sm-4">Expires</dt><dd class="col-sm-8">{{ optional($approval->expires_at)->toDateTimeString() ?? '—' }}</dd>
                <dt class="col-sm-4">Parameters</dt>
                <dd class="col-sm-8"><pre class="mb-0 small bg-body-tertiary border rounded p-2 overflow-auto">{{ json_encode($approval->approval_snapshot['parameters'] ?? $approval->operation->parameters ?? [], JSON_PRETTY_PRINT) }}</pre></dd>
            </dl>
        </div>
    </div>
    <div class="col-12 col-lg-5">
        <div class="gk-card border shadow-sm p-3 mb-3">
            <h2 class="h6 block-title">Approval steps</h2>
            <ol class="list-group list-group-numbered mb-0">
                @foreach ($approval->steps as $step)
                    <li class="list-group-item d-flex justify-content-between align-items-start @if($step->status === 'pending') border-warning @endif">
                        <div class="ms-2 me-auto">
                            <div class="fw-semibold">{{ $step->required_role ?: 'Any authorized approver' }}</div>
                            <small class="text-body-secondary">{{ $step->status }}@if($step->decided_at) · {{ $step->decided_at->diffForHumans() }}@endif</small>
                        </div>
                        <span class="badge text-bg-secondary">#{{ $step->step_number }}</span>
                    </li>
                @endforeach
            </ol>
        </div>

        @if ($approval->status === 'pending')
            <div class="gk-card border shadow-sm p-3">
                <h2 class="h6 block-title">Decide</h2>
                <form method="post" action="{{ route('admin.approvals.approve', $approval) }}" class="mb-3">
                    @csrf
                    <input class="form-control mb-2" name="reason" placeholder="Optional note" maxlength="500">
                    <button class="btn btn-gk w-100" type="submit">Approve current step</button>
                </form>
                <form method="post" action="{{ route('admin.approvals.reject', $approval) }}">
                    @csrf
                    <input class="form-control mb-2" name="reason" required placeholder="Rejection reason" maxlength="500">
                    <button class="btn btn-outline-danger w-100" type="submit">Reject</button>
                </form>
            </div>
        @endif
    </div>
</div>
<p class="mt-3 mb-0"><a href="{{ route('admin.approvals.index') }}">Back to Approval Center</a></p>
@endsection
