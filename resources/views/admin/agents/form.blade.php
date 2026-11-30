@extends('admin.layouts.app')
@section('title', $agent->exists ? 'Edit agent' : 'Create agent')
@section('crumb', 'Agents')
@section('content')
@if ($agent->exists)
    @include('admin.agents._nav', ['agent' => $agent])
@endif
<div class="page-head">
    <h1 class="mb-1">{{ $agent->exists ? 'Edit agent' : 'Create agent' }}</h1>
    <p class="mb-0">Avatar recommended size: 512 × 512 px (1:1). Formats: WebP, JPG, PNG. Maximum 2 MB.</p>
</div>
<div class="gk-card">
    <form method="post" enctype="multipart/form-data" action="{{ $agent->exists ? route('admin.agents.update', $agent) : route('admin.agents.store') }}">
        @csrf
        @if ($agent->exists) @method('PATCH') @endif
        <div class="row g-3">
            @unless ($agent->exists)
                <div class="col-md-6">
                    <label class="form-label" for="organization_id">Organization</label>
                    @php($defaultOrgId = old('organization_id', $organizations->firstWhere('slug', 'wittygekko')?->id ?? $organizations->first()?->id))
                    <select class="form-select" id="organization_id" name="organization_id">
                        @foreach ($organizations as $org)
                            <option value="{{ $org->id }}" @selected($defaultOrgId === $org->id)>{{ $org->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tenant_id">SBU</label>
                    <select class="form-select" id="tenant_id" name="tenant_id">
                        <option value="">Organization-wide (Executive)</option>
                        @foreach ($tenants as $tenant)
                            <option value="{{ $tenant->id }}" @selected(old('tenant_id', $agent->tenant_id) === $tenant->id)>{{ $tenant->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="template_id">Template</label>
                    <select class="form-select" id="template_id" name="template_id">
                        <option value="">None</option>
                        @foreach ($templates as $template)
                            <option value="{{ $template->id }}" @selected(old('template_id') === $template->id)>{{ $template->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endunless
            <div class="col-md-6">
                <label class="form-label" for="name">Name</label>
                <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $agent->name) }}" required>
                @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            @unless ($agent->exists)
                <div class="col-md-6">
                    <label class="form-label" for="slug">Slug</label>
                    <input class="form-control" id="slug" name="slug" value="{{ old('slug') }}" placeholder="auto from name">
                </div>
            @endunless
            <div class="col-12">
                <label class="form-label" for="description">Description</label>
                <textarea class="form-control" id="description" name="description" rows="2">{{ old('description', $agent->description) }}</textarea>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="autonomy_level">Autonomy level</label>
                <select class="form-select" id="autonomy_level" name="autonomy_level" required>
                    @foreach ([1=>'Observer',2=>'Assistant',3=>'Operator',4=>'Manager'] as $value => $label)
                        <option value="{{ $value }}" @selected((int) old('autonomy_level', $agent->autonomy_level) === $value)>{{ $value }} — {{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="timezone">Timezone</label>
                <input class="form-control" id="timezone" name="timezone" value="{{ old('timezone', $agent->timezone) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="priority">Priority</label>
                <input class="form-control text-end" id="priority" name="priority" type="number" value="{{ old('priority', $agent->priority) }}">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="human_supervisor_id">Human supervisor</label>
                <select class="form-select" id="human_supervisor_id" name="human_supervisor_id">
                    <option value="">None</option>
                    @foreach ($supervisors as $supervisor)
                        <option value="{{ $supervisor->id }}" @selected(old('human_supervisor_id', $agent->human_supervisor_id) === $supervisor->id)>{{ $supervisor->name }} ({{ $supervisor->username }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="avatar">Avatar (recommended size: 512 × 512 px, 1:1)</label>
                <input class="form-control" id="avatar" name="avatar" type="file" accept="image/webp,image/jpeg,image/png">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ai_provider">AI provider</label>
                <input class="form-control" id="ai_provider" name="ai_provider" value="{{ old('ai_provider', $agent->ai_provider) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ai_model">AI model</label>
                <input class="form-control" id="ai_model" name="ai_model" value="{{ old('ai_model', $agent->ai_model) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="fallback_model">Fallback model</label>
                <input class="form-control" id="fallback_model" name="fallback_model" value="{{ old('fallback_model', $agent->fallback_model) }}">
            </div>
            <div class="col-12">
                <label class="form-label" for="system_instructions">System instructions</label>
                <textarea class="form-control" id="system_instructions" name="system_instructions" rows="8">{{ old('system_instructions', $agent->system_instructions) }}</textarea>
            </div>
            @if ($agent->exists)
                <div class="col-md-4">
                    <label class="form-label" for="min_confidence_threshold">Min confidence</label>
                    <input class="form-control text-end" id="min_confidence_threshold" name="min_confidence_threshold" value="{{ old('min_confidence_threshold', $agent->min_confidence_threshold) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="clarification_threshold">Clarification threshold</label>
                    <input class="form-control text-end" id="clarification_threshold" name="clarification_threshold" value="{{ old('clarification_threshold', $agent->clarification_threshold) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="max_clarification_attempts">Max clarifications</label>
                    <input class="form-control text-end" id="max_clarification_attempts" name="max_clarification_attempts" type="number" value="{{ old('max_clarification_attempts', $agent->max_clarification_attempts) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="daily_ai_budget">Daily AI budget</label>
                    <input class="form-control text-end" id="daily_ai_budget" name="daily_ai_budget" value="{{ old('daily_ai_budget', $agent->daily_ai_budget) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="monthly_ai_budget">Monthly AI budget</label>
                    <input class="form-control text-end" id="monthly_ai_budget" name="monthly_ai_budget" value="{{ old('monthly_ai_budget', $agent->monthly_ai_budget) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="max_cost_per_task">Max cost per task</label>
                    <input class="form-control text-end" id="max_cost_per_task" name="max_cost_per_task" value="{{ old('max_cost_per_task', $agent->max_cost_per_task) }}">
                </div>
                <div class="col-12">
                    <label class="form-label" for="change_notes">Change notes</label>
                    <input class="form-control" id="change_notes" name="change_notes" value="{{ old('change_notes') }}" placeholder="Why this change">
                </div>
            @endif
        </div>
        <div class="mt-4 d-flex gap-2 flex-wrap">
            <button class="btn btn-gk" type="submit">{{ $agent->exists ? 'Save configuration' : 'Create draft' }}</button>
            <a class="btn btn-outline-secondary" href="{{ $agent->exists ? route('admin.agents.show', $agent) : route('admin.agents.index') }}">Cancel</a>
        </div>
    </form>
</div>
@endsection
