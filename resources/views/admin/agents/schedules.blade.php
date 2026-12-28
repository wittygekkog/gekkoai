@extends('admin.layouts.app')
@section('title', 'Schedules')
@section('crumb', 'Agent schedules')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])

<div class="page-head">
    <h1 class="block-title">Schedules</h1>
    <p>New schedules are inactive by default. Activation requires <code>agent-schedules-enabled</code>.</p>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="gk-card border shadow-sm">
            <div class="table-responsive">
                <table class="table table-striped table-bordered align-middle gk-table mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th class="fit">Cron</th>
                            <th class="fit">Active</th>
                            <th class="fit">Next run</th>
                            <th class="fit text-end">Runs</th>
                            <th class="fit"></th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse ($schedules as $schedule)
                        <tr>
                            <td>{{ $schedule->name }}</td>
                            <td class="fit"><code>{{ $schedule->cron_expression }}</code></td>
                            <td class="fit">{{ $schedule->is_active ? 'yes' : 'no' }}</td>
                            <td class="fit">{{ optional($schedule->next_run_at)->toDateTimeString() ?? '—' }}</td>
                            <td class="fit text-end">{{ $schedule->runs_count }}</td>
                            <td class="fit text-end">
                                <form method="post" action="{{ route('admin.agents.schedules.toggle', [$agent, $schedule]) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-secondary" type="submit">{{ $schedule->is_active ? 'Deactivate' : 'Activate' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No schedules yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $schedules->links('pagination::bootstrap-5') }}</div>
    </div>
    <div class="col-12 col-lg-5">
        <div class="gk-card border shadow-sm p-3">
            <h2 class="h6 block-title">Create schedule</h2>
            <form method="post" action="{{ route('admin.agents.schedules.store', $agent) }}">
                @csrf
                <div class="mb-2">
                    <input class="form-control" name="name" required maxlength="160" placeholder="Name" value="{{ old('name') }}">
                </div>
                <div class="mb-2">
                    <input class="form-control" name="cron_expression" required maxlength="120" placeholder="Cron (m h * * *) e.g. 0 8 * * *" value="{{ old('cron_expression', '0 8 * * *') }}">
                </div>
                <div class="mb-2">
                    <input class="form-control" name="timezone" maxlength="64" placeholder="Timezone" value="{{ old('timezone', 'Asia/Manila') }}">
                </div>
                <div class="mb-2">
                    <textarea class="form-control" name="objective" rows="3" maxlength="2000" placeholder="Task objective">{{ old('objective') }}</textarea>
                </div>
                <button class="btn btn-gk" type="submit">Create inactive schedule</button>
            </form>
        </div>
    </div>
</div>
@endsection
