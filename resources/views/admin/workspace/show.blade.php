@extends('admin.layouts.app')
@section('title', $conversation->title)
@section('crumb', 'AI Workspace')
@section('content')
@php
    $params = $operation?->parameters ?? [];
    $missing = $operation?->missing_fields ?? [];
    $score = $operation?->confidence_score;
    $meta = $operation?->confidence_metadata ?? [];
    $fields = [
        'name' => 'Guest name',
        'email' => 'Email',
        'mobile' => 'Contact number',
        'arrival' => 'Arrival',
        'departure' => 'Departure',
        'guests' => 'Guests',
        'reference' => 'Reference',
    ];
@endphp
<div class="workspace" id="workspaceRoot"
     data-conversation="{{ $conversation->id }}"
     data-show-url="{{ route('admin.workspace.show', $conversation) }}"
     data-message-url="{{ route('admin.workspace.message', $conversation) }}"
     data-audio-url="{{ route('admin.workspace.audio', $conversation) }}"
     data-transcript-url="{{ route('admin.workspace.transcript', $conversation) }}"
     data-max-seconds="{{ (int) config('gekko.audio_max_seconds') }}"
     data-max-bytes="{{ (int) config('gekko.audio_max_kilobytes') * 1024 }}">
    <aside class="gk-card conv-list">
        <form method="post" action="{{ route('admin.workspace.start') }}">
            @csrf
            <select name="tenant_id" class="form-select mb-2" aria-label="Select SBU" onchange="this.form.submit()">
                @foreach ($tenants as $tenant)
                    <option value="{{ $tenant->id }}" @selected($tenant->id === $conversation->tenant_id)>{{ $tenant->name }}</option>
                @endforeach
            </select>
        </form>
        <form method="post" action="{{ route('admin.workspace.start') }}">
            @csrf
            <input type="hidden" name="tenant_id" value="{{ $conversation->tenant_id }}">
            <button class="btn btn-gk w-100" type="submit">New conversation</button>
        </form>
        @foreach ($conversations as $item)
            <a class="conv-item {{ $item->id === $conversation->id ? 'active' : '' }}" href="{{ route('admin.workspace.show', $item) }}">
                <strong>{{ $item->title }}</strong>
                <div class="muted">{{ $item->updated_at->diffForHumans() }}</div>
            </a>
        @endforeach
    </aside>
    <section class="gk-card workspace-chat">
        <div class="d-flex justify-content-between gap-2 flex-wrap">
            <div>
                <h1 class="h4 mb-1" id="workspaceTitle">{{ $conversation->title }}</h1>
                <div class="muted">{{ $conversation->tenant->name }} · {{ $conversation->model_name }}</div>
            </div>
            <span class="badge-soft badge-info">{{ $conversation->tenant->connector->mode ?? 'mcp' }}</span>
        </div>
        <div class="thread mt-3" id="workspaceThread" aria-live="polite">
            @forelse ($conversation->messages as $message)
                <article class="bubble {{ $message->role === 'user' ? 'user' : 'assistant' }}">
                    <div class="who">{{ $message->role === 'user' ? 'You' : 'AI' }}</div>
                    <div class="text w-100">
                        <div>{{ $message->content }}</div>
                        @if ($message->message_type === 'clarification' && $missing !== [])
                            <form class="draft-card" method="post" action="{{ route('admin.workspace.message', $conversation) }}" data-workspace-form="fields">
                                @csrf
                                @foreach ($missing as $field)
                                    <label class="form-label mt-2" for="field-{{ $field }}">{{ $fields[$field] ?? $field }}</label>
                                    <input class="form-control" id="field-{{ $field }}" name="fields[{{ $field }}]" @if($field === 'guests') type="number" min="1" max="18" @endif>
                                @endforeach
                                <button class="btn btn-gk mt-3" type="submit">Send details</button>
                            </form>
                        @endif
                        @if ($message->message_type === 'approval_request')
                            @php
                                $approvalId = $message->structured_content['approval_id'] ?? null;
                                $approval = $approvalId
                                    ? $conversation->operations->flatMap(fn ($item) => $item->approvals)->firstWhere('id', $approvalId)
                                    : null;
                            @endphp
                            <div class="draft-card">
                                @foreach (($message->structured_content['parameters'] ?? []) as $key => $value)
                                    <div class="field-row"><span>{{ $fields[$key] ?? $key }}</span><strong>{{ is_scalar($value) ? $value : json_encode($value) }}</strong></div>
                                @endforeach
                                @if ($approval && $approval->status === 'pending')
                                    <form class="d-flex gap-2 mt-3 flex-wrap" method="post" action="{{ route('admin.approvals.approve', $approvalId) }}" data-workspace-form="approve">
                                        @csrf
                                        <input class="form-control" name="reason" placeholder="Approval note">
                                        <button class="btn btn-gk" type="submit">Approve and run</button>
                                    </form>
                                    <form class="d-flex gap-2 mt-2 flex-wrap" method="post" action="{{ route('admin.approvals.reject', $approvalId) }}" data-workspace-form="reject">
                                        @csrf
                                        <input class="form-control" name="reason" placeholder="Reason for rejection" required>
                                        <button class="btn btn-outline-danger" type="submit">Reject</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    </div>
                </article>
            @empty
                <p class="muted" id="workspaceEmpty">Ask GekkoAi to check availability or prepare a booking. Writes wait for approval.</p>
            @endforelse
        </div>
        @if (session('transcript_id'))
            <form class="draft-card" method="post" action="{{ route('admin.workspace.transcript', $conversation) }}" id="transcriptFallback">
                @csrf
                <input type="hidden" name="transcription_id" value="{{ session('transcript_id') }}">
                <label class="form-label" for="corrected_transcript">Confirmed transcript</label>
                <textarea id="corrected_transcript" name="corrected_transcript" class="form-control" required>{{ old('corrected_transcript', $pendingTranscript?->transcript) }}</textarea>
                <button class="btn btn-gk mt-2" type="submit">Use this transcript</button>
            </form>
        @endif
        <div class="voice-draft d-none" id="voiceDraft" role="status" aria-live="polite">
            <div class="voice-draft-copy">
                <strong>Sending voice instruction</strong>
                <p class="mb-0" id="voiceDraftText"></p>
            </div>
            <button class="btn btn-outline-secondary" id="voiceUndo" type="button">Undo</button>
        </div>
        <form class="composer" id="messageForm" method="post" action="{{ route('admin.workspace.message', $conversation) }}">
            @csrf
            <button class="mic-btn" id="micBtn" type="button" aria-pressed="false" aria-label="Start voice instruction">
                <i class="bi bi-mic" aria-hidden="true"></i>
            </button>
            <textarea name="body" id="messageBody" class="form-control" rows="1" placeholder="Ask GekkoAi, or tap the mic and speak" aria-label="Instruction"></textarea>
            <button class="btn btn-gk composer-send" type="submit" aria-label="Send"><i class="bi bi-send"></i></button>
            <button class="mic-btn" id="audioUploadBtn" type="button" aria-label="Upload an audio file"><i class="bi bi-paperclip" aria-hidden="true"></i></button>
        </form>
        <div class="mic-bar d-none" id="micBar" role="status" aria-live="polite">
            <span class="mic-dot" aria-hidden="true"></span>
            <span class="mic-timer" id="micTimer">00:00</span>
            <span class="mic-note" id="micNote">Listening. Pause when you finish, or tap the microphone to send.</span>
            <button class="btn btn-outline-secondary btn-sm ms-auto" id="micCancel" type="button">Cancel</button>
        </div>
        <p class="composer-hint muted mb-0">Enter sends. Shift+Enter adds a line. Voice is transcribed, then sent.</p>
        <div class="workspace-alert d-none" id="workspaceAlert" role="alert"></div>
        <form id="audioForm" method="post" action="{{ route('admin.workspace.audio', $conversation) }}" enctype="multipart/form-data">
            @csrf
            <input id="audioInput" class="visually-hidden" type="file" name="audio" accept="audio/webm,audio/wav,audio/x-wav,audio/mpeg,audio/ogg,audio/mp4,video/webm" tabindex="-1">
        </form>
    </section>
    <aside class="gk-card inspector" id="workspaceInspector">
        <h2 class="h6">Operation inspector</h2>
        <div class="gate-card">
            <div class="muted">Understanding score</div>
            <strong id="inspectorScore">{{ $score !== null ? number_format($score * 100, 0).'%' : '—' }}</strong>
            <div class="muted" id="inspectorCalibrated">{{ ($meta['calibrated'] ?? false) ? 'Calibrated' : 'Uncalibrated cap — not a probability' }}</div>
        </div>
        <div class="gate-card">
            <div class="muted">Intent</div>
            <strong id="inspectorIntent">{{ $operation?->intent ?: 'Waiting' }}</strong>
        </div>
        <div class="gate-card">
            <div class="muted">Required fields</div>
            <div id="inspectorFields">
                @foreach ($fields as $key => $label)
                    @if (array_key_exists($key, $params) || in_array($key, $missing, true))
                        <div class="field-row">
                            <span>{{ $label }}</span>
                            @if (in_array($key, $missing, true) || ! isset($params[$key]) || $params[$key] === '')
                                <span class="missing">Missing</span>
                            @else
                                <span class="ok">{{ $params[$key] }}</span>
                            @endif
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
        <div class="gate-card">
            <div class="muted">Execution gate</div>
            <strong id="inspectorStatus">{{ $operation ? str_replace('_', ' ', $operation->status) : 'No request yet' }}</strong>
            <div class="muted" id="inspectorRisk">Risk {{ $operation?->risk_level ?: '—' }}. High-risk and uncalibrated writes stay behind approval.</div>
        </div>
        <form method="post" action="{{ $operation ? route('admin.operations.reconcile', $operation) : '#' }}" id="reconcileForm" class="{{ $operation ? '' : 'd-none' }}" data-workspace-form="reconcile">
            @csrf
            <button class="btn btn-outline-secondary" type="submit">Reconcile</button>
        </form>
    </aside>
</div>
@endsection
@push('scripts')
@include('admin.workspace.chat-script')
@endpush
