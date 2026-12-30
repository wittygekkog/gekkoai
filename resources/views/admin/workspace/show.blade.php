@extends('admin.layouts.app')
@section('title', $conversation->title)
@section('crumb', 'AI Workspace')
@section('body_class', 'page-workspace')
@push('styles')
<link rel="stylesheet" href="{{ versionedAsset('css/reply-artifacts.css') }}">
@endpush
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
    // Discovered MCP operations use their own field names.
    $isBooking = str_starts_with((string) $operation?->intent, 'booking.');
    $fieldLabel = fn (string $key): string => $isBooking && isset($fields[$key])
        ? $fields[$key]
        : ucfirst(preg_replace('/\bid\b/', 'ID', str_replace('_', ' ', $key)));
    $inspectorKeys = $isBooking ? array_keys($fields) : array_unique(array_merge(array_keys($params), $missing));
@endphp
<div class="workspace" id="workspaceRoot"
     data-conversation="{{ $conversation->id }}"
     data-show-url="{{ route('admin.workspace.show', $conversation) }}"
     data-message-url="{{ route('admin.workspace.message', $conversation) }}"
     data-audio-url="{{ route('admin.workspace.audio', $conversation) }}"
     data-transcript-url="{{ route('admin.workspace.transcript', $conversation) }}"
     data-max-seconds="{{ (int) config('gekko.audio_max_seconds') }}"
     data-max-bytes="{{ (int) config('gekko.audio_max_kilobytes') * 1024 }}">
    <aside class="gk-card conv-list" id="workspaceConvList">
        <div class="panel-head">
            <strong>Conversations</strong>
            <button class="gk-icon-btn d-xl-none" type="button" data-workspace-panel-close aria-label="Close conversations"><i class="bi bi-x-lg"></i></button>
        </div>
        <form method="post" action="{{ route('admin.workspace.start') }}">
            @csrf
            <select name="tenant_id" class="form-select" aria-label="Select SBU" onchange="this.form.submit()">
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
        <div class="conv-scroll">
            @foreach ($conversations as $item)
                <a class="conv-item {{ $item->id === $conversation->id ? 'active' : '' }}" href="{{ route('admin.workspace.show', $item) }}">
                    <strong>{{ $item->title }}</strong>
                    <div class="muted">{{ $item->updated_at->diffForHumans() }}</div>
                </a>
            @endforeach
        </div>
    </aside>
    <section class="gk-card workspace-chat">
        <header class="chat-head">
            <button class="gk-icon-btn d-xl-none" type="button" data-workspace-panel="conversations" aria-label="Open conversations"><i class="bi bi-chat-left-text"></i></button>
            <div class="chat-head-copy">
                <h1 class="chat-title" id="workspaceTitle">{{ $conversation->title }}</h1>
                <div class="muted">{{ $conversation->tenant->name }} · {{ $conversation->model_name }}</div>
            </div>
            <span class="badge-soft badge-info">{{ $conversation->tenant->connector->mode ?? 'mcp' }}</span>
            <button class="gk-icon-btn d-xl-none" type="button" data-workspace-panel="inspector" aria-label="Open operation inspector"><i class="bi bi-sliders"></i></button>
        </header>
        <div class="thread" id="workspaceThread" aria-live="polite">
            @forelse ($conversation->messages as $message)
                <article class="bubble {{ $message->role === 'user' ? 'user' : 'assistant' }}">
                    <div class="who">{{ $message->role === 'user' ? 'You' : 'AI' }}</div>
                    <div class="text" data-message-id="{{ $message->id }}">
                        <div class="message-body">{{ $message->content }}</div>
                        @if ($message->message_type === 'clarification' && $missing !== [] && ($isBooking || $loop->last))
                            <form class="draft-card" method="post" action="{{ route('admin.workspace.message', $conversation) }}" data-workspace-form="fields">
                                @csrf
                                @foreach ($missing as $field)
                                    <label class="form-label mt-2" for="field-{{ $field }}">{{ $fieldLabel($field) }}</label>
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
                                    <div class="field-row"><span>{{ $fieldLabel((string) $key) }}</span><strong>{{ is_bool($value) ? ($value ? 'Yes' : 'No') : (is_scalar($value) ? $value : json_encode($value)) }}</strong></div>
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
                <div class="thread-empty" id="workspaceEmpty">
                    <i class="bi bi-stars" aria-hidden="true"></i>
                    <p>Ask GekkoAi to use this SBU's MCP operations. Writes wait for approval.</p>
                </div>
            @endforelse
        </div>
        <div class="composer-dock">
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
            <div class="mic-bar d-none" id="micBar" role="status" aria-live="polite">
                <span class="mic-dot" aria-hidden="true"></span>
                <span class="mic-timer" id="micTimer">00:00</span>
                <span class="mic-note" id="micNote">Listening. Pause when you finish, or tap the microphone to send.</span>
                <button class="btn btn-outline-secondary btn-sm ms-auto" id="micCancel" type="button">Cancel</button>
            </div>
            <div class="workspace-alert d-none" id="workspaceAlert" role="alert"></div>
            <form class="composer" id="messageForm" method="post" action="{{ route('admin.workspace.message', $conversation) }}">
                @csrf
                <button class="mic-btn" id="micBtn" type="button" aria-pressed="false" aria-label="Start voice instruction">
                    <i class="bi bi-mic" aria-hidden="true"></i>
                </button>
                <textarea name="body" id="messageBody" class="form-control" rows="1" placeholder="Ask GekkoAi, or tap the mic and speak" aria-label="Instruction"></textarea>
                <button class="mic-btn" id="audioUploadBtn" type="button" aria-label="Upload an audio file"><i class="bi bi-paperclip" aria-hidden="true"></i></button>
                <button class="btn btn-gk composer-send" type="submit" aria-label="Send"><i class="bi bi-send"></i></button>
            </form>
            <form id="audioForm" method="post" action="{{ route('admin.workspace.audio', $conversation) }}" enctype="multipart/form-data">
                @csrf
                <input id="audioInput" class="visually-hidden" type="file" name="audio" accept="audio/webm,audio/wav,audio/x-wav,audio/mpeg,audio/ogg,audio/mp4,video/webm" tabindex="-1">
            </form>
        </div>
    </section>
    <aside class="gk-card inspector" id="workspaceInspector">
        <div class="panel-head">
            <h2 class="h6 mb-0">Operation inspector</h2>
            <button class="gk-icon-btn d-xl-none" type="button" data-workspace-panel-close aria-label="Close inspector"><i class="bi bi-x-lg"></i></button>
        </div>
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
                @foreach ($inspectorKeys as $key)
                    @if (array_key_exists($key, $params) || in_array($key, $missing, true))
                        <div class="field-row">
                            <span>{{ $fieldLabel((string) $key) }}</span>
                            @if (in_array($key, $missing, true) || ! isset($params[$key]) || $params[$key] === '')
                                <span class="missing">Missing</span>
                            @else
                                <span class="ok">{{ is_bool($params[$key]) ? ($params[$key] ? 'Yes' : 'No') : (is_scalar($params[$key]) ? $params[$key] : json_encode($params[$key])) }}</span>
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
    <button class="workspace-backdrop d-xl-none" type="button" id="workspaceBackdrop" hidden aria-label="Close panel"></button>
</div>
@endsection
@push('scripts')
<script src="{{ versionedAsset('js/reply-artifacts.js') }}"></script>
@include('admin.workspace.chat-script')
@endpush
