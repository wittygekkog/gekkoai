@extends('admin.layouts.app')
@section('title', 'Tools — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Tools</h1>
    <p class="mb-0">Only registered operations can be assigned. Risk levels come from the registry, not the model.</p>
</div>
<div class="gk-card">
    <form method="post" action="{{ route('admin.agents.tools.update', $agent) }}">
        @csrf
        <div class="table-responsive">
            <table class="table table-striped table-bordered align-middle gk-table mb-0">
                <thead><tr><th class="fit"></th><th>Tool</th><th class="fit">Risk</th><th>Description</th></tr></thead>
                <tbody>
                @foreach ($catalog as $tool)
                    <tr>
                        <td class="fit">
                            <input type="checkbox" name="tools[]" value="{{ $tool['name'] }}" @checked(in_array($tool['name'], $assigned, true)) aria-label="{{ $tool['name'] }}">
                        </td>
                        <td>{{ $tool['name'] }}</td>
                        <td class="fit">{{ $tool['risk'] }}</td>
                        <td>{{ $tool['description'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @can('update', $agent)
            <button class="btn btn-gk mt-3" type="submit">Save tools</button>
        @endcan
    </form>
</div>
@endsection
