@extends('admin.layouts.app')
@section('title', 'Knowledge — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Knowledge</h1>
    <p class="mb-0">Assigned documents provide policy context. Live business data still comes from SBU APIs.</p>
</div>
<div class="gk-card">
    <form method="post" action="{{ route('admin.agents.knowledge.update', $agent) }}">
        @csrf
        <div class="table-responsive">
            <table class="table table-striped table-bordered align-middle gk-table mb-0">
                <thead><tr><th class="fit"></th><th>Document</th><th class="fit">Status</th></tr></thead>
                <tbody>
                @forelse ($documents as $document)
                    <tr>
                        <td class="fit">
                            <input type="checkbox" name="documents[]" value="{{ $document->id }}" @checked(in_array($document->id, $assigned, true)) aria-label="{{ $document->title }}">
                        </td>
                        <td>{{ $document->title }}</td>
                        <td class="fit">{{ $document->approval_status }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">No knowledge documents available for this SBU.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @can('update', $agent)
            <button class="btn btn-gk mt-3" type="submit">Save knowledge</button>
        @endcan
    </form>
</div>
@endsection
