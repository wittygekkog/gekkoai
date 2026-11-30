@extends('admin.layouts.app')
@section('title', $template->exists ? 'Edit template' : 'Create template')
@section('crumb', 'Agent templates')
@section('content')
<div class="page-head">
    <h1 class="mb-1">{{ $template->exists ? 'Edit template' : 'Create template' }}</h1>
    <p class="mb-0">@if($template->exists) Saving publishes version {{ (int) $template->current_version + 1 }}. Agents keep their pinned version until upgraded. @else Initial version will be 1. @endif</p>
</div>
<div class="gk-card">
    <form method="post" action="{{ $template->exists ? route('admin.agent-templates.update', $template) : route('admin.agent-templates.store') }}">
        @csrf
        @if ($template->exists) @method('PATCH') @endif
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="name">Name</label>
                <input class="form-control" id="name" name="name" value="{{ old('name', $template->name) }}" required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="role_key">Role key</label>
                <input class="form-control" id="role_key" name="role_key" value="{{ old('role_key', $template->role_key) }}" required @disabled($template->exists && $template->is_system)>
                @if ($template->exists && $template->is_system)
                    <input type="hidden" name="role_key" value="{{ $template->role_key }}">
                @endif
            </div>
            @unless ($template->exists)
                <div class="col-md-6">
                    <label class="form-label" for="slug">Slug</label>
                    <input class="form-control" id="slug" name="slug" value="{{ old('slug') }}">
                </div>
            @endunless
            <div class="col-md-6">
                <label class="form-label" for="default_autonomy_level">Default autonomy</label>
                <select class="form-select" id="default_autonomy_level" name="default_autonomy_level">
                    @foreach ([1,2,3,4] as $level)
                        <option value="{{ $level }}" @selected((int) old('default_autonomy_level', $template->default_autonomy_level) === $level)>{{ $level }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="active" @selected(old('status', $template->status) === 'active')>active</option>
                    <option value="inactive" @selected(old('status', $template->status) === 'inactive')>inactive</option>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="description">Description</label>
                <textarea class="form-control" id="description" name="description" rows="2">{{ old('description', $template->description) }}</textarea>
            </div>
            <div class="col-12">
                <label class="form-label" for="system_instructions">System instructions</label>
                <textarea class="form-control" id="system_instructions" name="system_instructions" rows="8">{{ old('system_instructions', $version?->system_instructions) }}</textarea>
            </div>
            <div class="col-12">
                <label class="form-label">Default tools</label>
                <div class="row g-2">
                    @php $selectedTools = old('default_tools', $version?->default_tools ?? []); @endphp
                    @foreach ($catalog as $definition)
                        <div class="col-md-6">
                            <div class="form-check border rounded px-3 py-2">
                                <input class="form-check-input" type="checkbox" name="default_tools[]" value="{{ $definition->name }}" id="tool_{{ md5($definition->name) }}" @checked(in_array($definition->name, $selectedTools, true))>
                                <label class="form-check-label" for="tool_{{ md5($definition->name) }}">{{ $definition->name }}</label>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="col-12">
                <label class="form-label" for="change_notes">Change notes</label>
                <input class="form-control" id="change_notes" name="change_notes" value="{{ old('change_notes') }}">
            </div>
        </div>
        <div class="mt-4 d-flex gap-2">
            <button class="btn btn-gk" type="submit">{{ $template->exists ? 'Publish new version' : 'Create template' }}</button>
            <a class="btn btn-outline-secondary" href="{{ route('admin.agent-templates.index') }}">Cancel</a>
        </div>
    </form>
</div>
@if ($template->exists)
    <div class="gk-card mt-3">
        <h2 class="h6 block-title">Version history</h2>
        <ul class="mb-0 small">
            @foreach ($template->versions as $history)
                <li>v{{ $history->version }} — {{ $history->change_notes ?: 'No notes' }} <span class="muted">({{ $history->created_at }})</span></li>
            @endforeach
        </ul>
    </div>
@endif
@endsection
