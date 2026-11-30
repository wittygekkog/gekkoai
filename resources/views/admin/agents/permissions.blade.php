@extends('admin.layouts.app')
@section('title', 'Permissions — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Permissions</h1>
    <p class="mb-0">Effective execution still requires SBU access, tool registry membership, and ExecutionPolicy.</p>
</div>
<div class="gk-card">
    <form method="post" action="{{ route('admin.agents.permissions.update', $agent) }}">
        @csrf
        <div class="row g-2">
            @foreach ($catalog as $key)
                <div class="col-md-6">
                    <div class="form-check border rounded px-3 py-2">
                        <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $key }}" id="perm_{{ md5($key) }}" @checked(in_array($key, $assigned, true))>
                        <label class="form-check-label" for="perm_{{ md5($key) }}">{{ $key }}</label>
                    </div>
                </div>
            @endforeach
        </div>
        @can('update', $agent)
            <button class="btn btn-gk mt-3" type="submit">Save permissions</button>
        @endcan
    </form>
</div>
@endsection
