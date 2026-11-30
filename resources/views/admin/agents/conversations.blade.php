@extends('admin.layouts.app')
@section('title', 'Conversations — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">Conversations</h1>
    <p class="mb-0">Conversations explicitly routed to this agent.</p>
</div>
<div class="gk-card">
    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle gk-table mb-0">
            <thead><tr><th>Title</th><th class="fit">Status</th><th class="fit">Updated</th></tr></thead>
            <tbody>
            @forelse ($items as $conversation)
                <tr>
                    <td><a href="{{ route('admin.workspace.show', $conversation) }}">{{ $conversation->title }}</a></td>
                    <td class="fit">{{ $conversation->status }}</td>
                    <td class="fit">{{ $conversation->updated_at }}</td>
                </tr>
            @empty
                <tr><td colspan="3">No conversations are bound to this agent yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $items->links('pagination::bootstrap-5') }}</div>
@endsection
