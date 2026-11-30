@extends('admin.layouts.app')
@section('title', 'Agent templates')
@section('crumb', 'Agent templates')
@section('content')
<div class="page-head d-flex justify-content-between align-items-end gap-3 flex-wrap">
    <div>
        <h1>Agent templates</h1>
        <p>Reusable defaults. Publishing a new version does not silently change production agents.</p>
    </div>
    <a class="btn btn-gk" href="{{ route('admin.agent-templates.create') }}">Create template</a>
</div>
<form class="search-form mb-3" method="get">
    <input class="form-control" style="max-width: 320px;" name="q" value="{{ $q }}" placeholder="Search templates" aria-label="Search templates">
</form>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead><tr><th>Name</th><th>Role</th><th class="fit text-end">Version</th><th class="fit">Autonomy</th><th class="fit">Status</th><th class="fit"></th></tr></thead>
            <tbody>
            @forelse ($items as $template)
                <tr>
                    <td>{{ $template->name }}<div class="muted">{{ $template->slug }}</div></td>
                    <td>{{ $template->role_key }}</td>
                    <td class="fit text-end">{{ $template->current_version }}</td>
                    <td class="fit">{{ $template->default_autonomy_level }}</td>
                    <td class="fit">{{ $template->status }}</td>
                    <td class="fit"><a href="{{ route('admin.agent-templates.edit', $template) }}">Edit</a></td>
                </tr>
            @empty
                <tr><td colspan="6">No templates yet. Run the agent template seeder or create one.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
