@extends('admin.layouts.app')
@section('title', $title.' — '.$agent->name)
@section('crumb', 'Agents')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])
<div class="page-head">
    <h1 class="mb-1">{{ $title }}</h1>
</div>
<div class="gk-card">
    <p class="mb-0">{{ $message }}</p>
</div>
@endsection
