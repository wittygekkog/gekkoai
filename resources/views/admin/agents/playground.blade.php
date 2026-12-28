@extends('admin.layouts.app')
@section('title', 'Playground')
@section('crumb', 'Agent playground')
@section('content')
@include('admin.agents._nav', ['agent' => $agent])

<div class="page-head">
    <h1 class="block-title">Playground</h1>
    <p>MOCK / DRY_RUN / SANDBOX never write. LIVE stays gated and still does not auto-execute connector writes from this screen.</p>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-5">
        <div class="gk-card border shadow-sm p-3">
            <form method="post" action="{{ route('admin.agents.test.run', $agent) }}">
                @csrf
                <div class="mb-2">
                    <textarea class="form-control" name="instruction" rows="6" required maxlength="4000" placeholder="Instruction">{{ old('instruction') }}</textarea>
                </div>
                <div class="mb-3">
                    <select class="form-select" name="mode" aria-label="Playground mode">
                        @foreach (['MOCK', 'DRY_RUN', 'SANDBOX', 'LIVE'] as $mode)
                            <option value="{{ $mode }}" @selected(old('mode', 'MOCK') === $mode)>{{ $mode }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-gk" type="submit">Run</button>
            </form>
        </div>
    </div>
    <div class="col-12 col-lg-7">
        <div class="gk-card border shadow-sm p-3">
            <h2 class="h6 block-title">Result</h2>
            @if ($result)
                <p class="small mb-2"><strong>{{ $result['mode'] }}</strong> — {{ $result['note'] }}</p>
                <pre class="small bg-body-tertiary border rounded p-2 overflow-auto mb-0">{{ json_encode($result, JSON_PRETTY_PRINT) }}</pre>
            @else
                <p class="mb-0 text-body-secondary">Submit an instruction to see analysis and policy output.</p>
            @endif
        </div>
    </div>
</div>
@endsection
