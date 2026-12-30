<script>
(function () {
    var root = document.getElementById('workspaceRoot');
    if (!root) { return; }

    var token = @json(csrf_token());
    var fieldLabels = {
        name: 'Guest name',
        email: 'Email',
        mobile: 'Contact number',
        arrival: 'Arrival',
        departure: 'Departure',
        guests: 'Guests',
        reference: 'Reference'
    };
    var showUrl = root.dataset.showUrl;
    var messageUrl = root.dataset.messageUrl;
    var audioUrl = root.dataset.audioUrl;
    var maxSeconds = parseInt(root.dataset.maxSeconds, 10) || 60;
    var maxBytes = parseInt(root.dataset.maxBytes, 10) || 8388608;
    var draftKey = 'gk-workspace-draft-' + root.dataset.conversation;

    var thread = document.getElementById('workspaceThread');
    var inspectorFields = document.getElementById('inspectorFields');
    var messageForm = document.getElementById('messageForm');
    var messageBody = document.getElementById('messageBody');
    var micBtn = document.getElementById('micBtn');
    var uploadBtn = document.getElementById('audioUploadBtn');
    var cancelBtn = document.getElementById('micCancel');
    var bar = document.getElementById('micBar');
    var timerEl = document.getElementById('micTimer');
    var noteEl = document.getElementById('micNote');
    var fileInput = document.getElementById('audioInput');
    var audioForm = document.getElementById('audioForm');
    var alertBox = document.getElementById('workspaceAlert');
    var voiceDraft = document.getElementById('voiceDraft');
    var voiceDraftText = document.getElementById('voiceDraftText');
    var voiceUndo = document.getElementById('voiceUndo');
    var reconcileForm = document.getElementById('reconcileForm');
    var titleEl = document.getElementById('workspaceTitle');

    var busy = false;
    var recorder = null;
    var stream = null;
    var chunks = [];
    var startedAt = 0;
    var ticker = null;
    var state = 'idle';
    var mimeType = '';
    var audioContext = null;
    var analyser = null;
    var silenceStarted = 0;
    var heardSpeech = false;
    var previewText = '';
    var recognition = null;
    var Speech = window.SpeechRecognition || window.webkitSpeechRecognition;
    var pendingSend = null;
    var pendingTimer = null;
    var pendingTick = null;

    function csrfHeaders(extra) {
        var headers = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': token,
            'X-Requested-With': 'XMLHttpRequest'
        };
        if (extra) {
            Object.keys(extra).forEach(function (key) { headers[key] = extra[key]; });
        }
        return headers;
    }

    function showAlert(message, kind) {
        if (!alertBox) { return; }
        alertBox.textContent = message || '';
        alertBox.classList.toggle('d-none', !message);
        alertBox.classList.toggle('alert-danger', kind !== 'success');
        alertBox.classList.toggle('alert-success', kind === 'success');
        alertBox.classList.add('alert', 'border', 'mt-2');
    }

    function setBusy(next) {
        busy = next;
        if (messageForm) {
            messageForm.querySelectorAll('button, textarea').forEach(function (el) {
                if (el.id === 'micBtn' && state === 'recording') { return; }
                el.disabled = next;
            });
        }
        if (micBtn && state !== 'recording') { micBtn.disabled = next; }
        if (uploadBtn) { uploadBtn.disabled = next; }
    }

    function scrollThread() {
        if (thread) { thread.scrollTop = thread.scrollHeight; }
    }

    // Tall reply cards are read from their top, so keep the question and the card header in view.
    function revealLatest() {
        scrollThread();
        var last = thread.lastElementChild;
        if (!last || !last.classList.contains('with-art')) { return; }
        var anchor = last.previousElementSibling && last.previousElementSibling.classList.contains('user') ? last.previousElementSibling : last;
        var offset = anchor.getBoundingClientRect().top - thread.getBoundingClientRect().top - 12;
        if (offset < 0) { thread.scrollTop += offset; }
    }

    // Swap a plain reply for its card. Returns where follow-up forms go, or false to skip them.
    function mountArtifact(container, artifact, id, text, latest, fresh) {
        if (!window.ReplyArtifacts || !artifact) { return container; }
        var host = window.ReplyArtifacts.mount(container, artifact, { id: id, text: text || '', latest: latest, fresh: fresh });
        return host === null ? container : host;
    }

    function showPending(text) {
        if (!window.ReplyArtifacts) { return; }
        var empty = document.getElementById('workspaceEmpty');
        if (empty) { empty.hidden = true; }
        thread.appendChild(window.ReplyArtifacts.typing(text));
        scrollThread();
    }

    function clearPendingReply() {
        thread.querySelectorAll('.is-pending').forEach(function (node) { node.remove(); });
        var empty = document.getElementById('workspaceEmpty');
        if (empty) { empty.hidden = false; }
    }

    function resizeComposer() {
        if (!messageBody) { return; }
        messageBody.style.height = 'auto';
        messageBody.style.height = Math.min(messageBody.scrollHeight, 160) + 'px';
    }

    function saveDraft() {
        try { sessionStorage.setItem(draftKey, messageBody.value); } catch (error) { /* private mode */ }
    }

    function restoreDraft() {
        try {
            var saved = sessionStorage.getItem(draftKey);
            if (saved) { messageBody.value = saved; }
        } catch (error) { /* private mode */ }
        resizeComposer();
    }

    function payloadMessage(payload, fallback) {
        if (payload && typeof payload.message === 'string' && payload.message !== '') {
            return payload.message;
        }
        if (payload && payload.errors) {
            var first = Object.keys(payload.errors)[0];
            if (first && payload.errors[first] && payload.errors[first][0]) {
                return payload.errors[first][0];
            }
        }
        return fallback;
    }

    function request(url, options) {
        return fetch(url, options).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (payload) {
                return { ok: response.ok, status: response.status, payload: payload };
            });
        });
    }

    function latestOperation(data) {
        return data && data.latest_operation ? data.latest_operation : null;
    }

    function approvalById(operation, id) {
        var approvals = (operation && operation.approvals) || [];
        for (var i = 0; i < approvals.length; i++) {
            if (approvals[i].id === id) { return approvals[i]; }
        }
        return null;
    }

    var bookingIntent = false;

    // Discovered MCP operations use their own field names.
    function fieldLabel(key) {
        if (bookingIntent && fieldLabels[key]) { return fieldLabels[key]; }
        var label = String(key).replace(/_/g, ' ').replace(/\bid\b/, 'ID');
        return label.charAt(0).toUpperCase() + label.slice(1);
    }

    function fieldValue(raw) {
        if (typeof raw === 'boolean') { return raw ? 'Yes' : 'No'; }
        return (raw !== null && typeof raw === 'object') ? JSON.stringify(raw) : String(raw == null ? '' : raw);
    }

    function appendText(parent, text) {
        var node = document.createElement('div');
        node.className = 'message-body';
        node.textContent = text || '';
        parent.appendChild(node);
    }

    function renderClarification(container, missing) {
        if (!missing || missing.length === 0) { return; }
        var form = document.createElement('form');
        form.className = 'draft-card';
        form.method = 'post';
        form.action = messageUrl;
        form.dataset.workspaceForm = 'fields';
        missing.forEach(function (field) {
            var label = document.createElement('label');
            label.className = 'form-label mt-2';
            label.setAttribute('for', 'field-' + field);
            label.textContent = fieldLabel(field);
            var input = document.createElement('input');
            input.className = 'form-control';
            input.id = 'field-' + field;
            input.name = 'fields[' + field + ']';
            if (field === 'guests') {
                input.type = 'number';
                input.min = '1';
                input.max = '18';
            }
            form.appendChild(label);
            form.appendChild(input);
        });
        var button = document.createElement('button');
        button.className = 'btn btn-gk mt-3';
        button.type = 'submit';
        button.textContent = 'Send details';
        form.appendChild(button);
        container.appendChild(form);
    }

    function renderApproval(container, message, operation) {
        var structured = message.structured_content || {};
        var card = document.createElement('div');
        card.className = 'draft-card';
        var parameters = structured.parameters || {};
        Object.keys(parameters).forEach(function (key) {
            var row = document.createElement('div');
            row.className = 'field-row';
            var label = document.createElement('span');
            label.textContent = fieldLabel(key);
            var value = document.createElement('strong');
            value.textContent = fieldValue(parameters[key]);
            row.appendChild(label);
            row.appendChild(value);
            card.appendChild(row);
        });
        var approval = approvalById(operation, structured.approval_id);
        if (approval && approval.status === 'pending') {
            var approve = document.createElement('form');
            approve.className = 'd-flex gap-2 mt-3 flex-wrap';
            approve.method = 'post';
            approve.action = '/admin/approvals/' + approval.id + '/approve';
            approve.dataset.workspaceForm = 'approve';
            var note = document.createElement('input');
            note.className = 'form-control';
            note.name = 'reason';
            note.placeholder = 'Approval note';
            var approveBtn = document.createElement('button');
            approveBtn.className = 'btn btn-gk';
            approveBtn.type = 'submit';
            approveBtn.textContent = 'Approve and run';
            approve.appendChild(note);
            approve.appendChild(approveBtn);

            var reject = document.createElement('form');
            reject.className = 'd-flex gap-2 mt-2 flex-wrap';
            reject.method = 'post';
            reject.action = '/admin/approvals/' + approval.id + '/reject';
            reject.dataset.workspaceForm = 'reject';
            var reason = document.createElement('input');
            reason.className = 'form-control';
            reason.name = 'reason';
            reason.placeholder = 'Reason for rejection';
            reason.required = true;
            var rejectBtn = document.createElement('button');
            rejectBtn.className = 'btn btn-outline-danger';
            rejectBtn.type = 'submit';
            rejectBtn.textContent = 'Reject';
            reject.appendChild(reason);
            reject.appendChild(rejectBtn);
            card.appendChild(approve);
            card.appendChild(reject);
        }
        container.appendChild(card);
    }

    function renderThread(data) {
        var messages = (data && data.messages) || [];
        var operation = latestOperation(data);
        var missing = (operation && operation.missing_fields) || [];
        thread.replaceChildren();
        if (messages.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'thread-empty';
            empty.id = 'workspaceEmpty';
            var icon = document.createElement('i');
            icon.className = 'bi bi-stars';
            icon.setAttribute('aria-hidden', 'true');
            var copy = document.createElement('p');
            copy.textContent = 'Ask GekkoAi to use this SBU\'s MCP operations. Writes wait for approval.';
            empty.appendChild(icon);
            empty.appendChild(copy);
            thread.appendChild(empty);
            return;
        }
        messages.forEach(function (message, index) {
            var article = document.createElement('article');
            article.className = 'bubble ' + (message.role === 'user' ? 'user' : 'assistant');
            var who = document.createElement('div');
            who.className = 'who';
            who.textContent = message.role === 'user' ? 'You' : 'AI';
            var text = document.createElement('div');
            text.className = 'text';
            appendText(text, message.content);
            article.appendChild(who);
            article.appendChild(text);
            var latest = index === messages.length - 1;
            var host = mountArtifact(text, message.artifact, message.id, message.content, latest, latest);
            if (host && message.message_type === 'clarification' && (bookingIntent || latest)) {
                renderClarification(host, missing);
            }
            if (host && message.message_type === 'approval_request') {
                renderApproval(host, message, operation);
            }
            thread.appendChild(article);
        });
        revealLatest();
    }

    function renderInspector(data) {
        var operation = latestOperation(data);
        var scoreEl = document.getElementById('inspectorScore');
        var calibratedEl = document.getElementById('inspectorCalibrated');
        var intentEl = document.getElementById('inspectorIntent');
        var statusEl = document.getElementById('inspectorStatus');
        var riskEl = document.getElementById('inspectorRisk');
        if (!operation) {
            scoreEl.textContent = '—';
            calibratedEl.textContent = 'Uncalibrated cap — not a probability';
            intentEl.textContent = 'Waiting';
            inspectorFields.replaceChildren();
            statusEl.textContent = 'No request yet';
            riskEl.textContent = 'Risk —. High-risk and uncalibrated writes stay behind approval.';
            if (reconcileForm) { reconcileForm.classList.add('d-none'); }
            return;
        }
        var score = operation.confidence_score;
        scoreEl.textContent = score == null ? '—' : Math.round(Number(score) * 100) + '%';
        var calibrated = operation.confidence && operation.confidence.calibrated;
        calibratedEl.textContent = calibrated ? 'Calibrated' : 'Uncalibrated cap — not a probability';
        intentEl.textContent = operation.intent || 'Waiting';
        statusEl.textContent = String(operation.status || '').replace(/_/g, ' ');
        riskEl.textContent = 'Risk ' + (operation.risk_level || '—') + '. High-risk and uncalibrated writes stay behind approval.';
        inspectorFields.replaceChildren();
        var params = operation.parameters || {};
        var missing = operation.missing_fields || [];
        var keys = bookingIntent ? Object.keys(fieldLabels) : Object.keys(params).concat(missing.filter(function (key) {
            return !Object.prototype.hasOwnProperty.call(params, key);
        }));
        keys.forEach(function (key) {
            if (!Object.prototype.hasOwnProperty.call(params, key) && missing.indexOf(key) === -1) { return; }
            var row = document.createElement('div');
            row.className = 'field-row';
            var label = document.createElement('span');
            label.textContent = fieldLabel(key);
            var value = document.createElement('span');
            if (missing.indexOf(key) !== -1 || params[key] == null || params[key] === '') {
                value.className = 'missing';
                value.textContent = 'Missing';
            } else {
                value.className = 'ok';
                value.textContent = fieldValue(params[key]);
            }
            row.appendChild(label);
            row.appendChild(value);
            inspectorFields.appendChild(row);
        });
        if (reconcileForm && operation.id) {
            reconcileForm.action = '/admin/operations/' + operation.id + '/reconcile';
            reconcileForm.classList.remove('d-none');
        }
        if (titleEl && data.conversation && data.conversation.title) {
            titleEl.textContent = data.conversation.title;
        }
    }

    function applyWorkspace(data) {
        var current = latestOperation(data);
        bookingIntent = !!current && String(current.intent || '').indexOf('booking.') === 0;
        renderThread(data);
        renderInspector(data);
    }

    function refreshWorkspace() {
        return request(showUrl, { method: 'GET', headers: csrfHeaders(), credentials: 'same-origin' })
            .then(function (result) {
                if (result.ok && result.payload && result.payload.data) {
                    applyWorkspace(result.payload.data);
                }
            });
    }

    function sendInstruction(body, fields) {
        if (busy) { return Promise.resolve(); }
        var text = (body || '').trim();
        var extras = fields || {};
        if (text === '' && Object.keys(extras).length === 0) {
            showAlert('Enter an instruction.');
            return Promise.resolve();
        }
        setBusy(true);
        showAlert('');
        if (window.ReplyArtifacts) {
            showPending(text);
            if (text !== '') { messageBody.value = ''; resizeComposer(); }
        } else {
            showBar(false);
            setNote('GekkoAi is working…');
        }
        return request(messageUrl, {
            method: 'POST',
            headers: csrfHeaders({ 'Content-Type': 'application/json' }),
            credentials: 'same-origin',
            body: JSON.stringify({ body: text, fields: extras })
        }).then(function (result) {
            if (!result.ok) {
                showAlert(payloadMessage(result.payload, 'The instruction could not be sent.'));
                if (text !== '') { messageBody.value = text; resizeComposer(); }
                return;
            }
            messageBody.value = '';
            saveDraft();
            resizeComposer();
            applyWorkspace(result.payload.data || {});
        }).catch(function () {
            showAlert('The instruction could not be sent. Try again.');
            if (text !== '') { messageBody.value = text; resizeComposer(); }
        }).finally(function () {
            clearPendingReply();
            setBusy(false);
            if (state === 'idle') { bar.classList.add('d-none'); }
            messageBody.focus();
        });
    }

    function supported() {
        return !!(navigator.mediaDevices && window.MediaRecorder && window.isSecureContext);
    }

    function pickMime() {
        var types = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
        for (var i = 0; i < types.length; i++) {
            if (MediaRecorder.isTypeSupported(types[i])) { return types[i]; }
        }
        return '';
    }

    function extension(type) {
        if (type.indexOf('ogg') !== -1) { return 'ogg'; }
        if (type.indexOf('mp4') !== -1) { return 'm4a'; }
        if (type.indexOf('wav') !== -1) { return 'wav'; }
        return 'webm';
    }

    function formatTime(seconds) {
        var whole = Math.max(0, Math.floor(seconds));
        var minutes = String(Math.floor(whole / 60)).padStart(2, '0');
        var remain = String(whole % 60).padStart(2, '0');
        return minutes + ':' + remain;
    }

    function showBar(recording) {
        bar.classList.remove('d-none');
        bar.classList.toggle('is-recording', recording);
    }

    function setNote(text) {
        noteEl.textContent = text;
    }

    function releaseStream() {
        if (stream) {
            stream.getTracks().forEach(function (track) { track.stop(); });
            stream = null;
        }
        if (audioContext) {
            try { audioContext.close(); } catch (error) { /* already closed */ }
            audioContext = null;
            analyser = null;
        }
    }

    function stopPreview() {
        if (!recognition) { return; }
        recognition.onend = null;
        recognition.onresult = null;
        try { recognition.stop(); } catch (error) { /* already stopped */ }
        recognition = null;
    }

    function startPreview() {
        previewText = '';
        if (!Speech) { return; }
        recognition = new Speech();
        recognition.lang = 'en-PH';
        recognition.interimResults = true;
        recognition.continuous = true;
        recognition.onresult = function (event) {
            var said = '';
            for (var i = 0; i < event.results.length; i++) {
                said += event.results[i][0].transcript;
            }
            previewText = said.trim();
            if (previewText !== '') {
                setNote(previewText);
            }
        };
        recognition.onerror = function () { /* preview is optional */ };
        try { recognition.start(); } catch (error) { recognition = null; }
    }

    function resetIdle() {
        if (ticker) { clearInterval(ticker); ticker = null; }
        recorder = null;
        chunks = [];
        state = 'idle';
        heardSpeech = false;
        silenceStarted = 0;
        micBtn.setAttribute('aria-pressed', 'false');
        micBtn.setAttribute('aria-label', 'Start voice instruction');
        micBtn.disabled = busy;
        timerEl.textContent = '00:00';
        bar.classList.add('d-none');
        bar.classList.remove('is-recording');
        stopPreview();
        releaseStream();
    }

    function fail(message) {
        resetIdle();
        showBar(false);
        setNote(message);
        cancelBtn.textContent = 'Dismiss';
        showAlert(message);
    }

    function clearPending() {
        if (pendingTimer) { clearTimeout(pendingTimer); pendingTimer = null; }
        if (pendingTick) { clearInterval(pendingTick); pendingTick = null; }
        pendingSend = null;
        voiceDraft.classList.add('d-none');
        voiceDraftText.textContent = '';
    }

    function queueAutoSend(text) {
        clearPending();
        pendingSend = text;
        var remain = 2;
        voiceDraft.classList.remove('d-none');
        voiceDraftText.textContent = text + ' · sending in ' + remain + 's';
        pendingTick = setInterval(function () {
            remain -= 1;
            if (remain > 0) {
                voiceDraftText.textContent = text + ' · sending in ' + remain + 's';
            }
        }, 1000);
        pendingTimer = setTimeout(function () {
            var toSend = pendingSend;
            clearPending();
            if (toSend) { sendInstruction(toSend); }
        }, 2000);
    }

    function uploadBlob(blob) {
        if (!blob || blob.size < 100) {
            fail('That recording was too short. Tap the microphone and speak.');
            return;
        }
        if (blob.size > maxBytes) {
            fail('The recording is larger than the allowed ' + Math.round(maxBytes / 1024) + ' KB. Record a shorter instruction.');
            return;
        }
        var type = blob.type || mimeType || 'audio/webm';
        var file = new File([blob], 'instruction.' + extension(type), { type: type });
        var data = new FormData();
        data.append('audio', file);
        data.append('_token', token);
        state = 'uploading';
        setBusy(true);
        showBar(false);
        setNote('Transcribing…');
        bar.classList.remove('d-none');
        request(audioUrl, {
            method: 'POST',
            headers: csrfHeaders(),
            credentials: 'same-origin',
            body: data
        }).then(function (result) {
            resetIdle();
            if (!result.ok) {
                fail(payloadMessage(result.payload, 'The recording could not be transcribed.'));
                return;
            }
            var transcription = result.payload.data && result.payload.data.transcription
                ? result.payload.data.transcription
                : {};
            var spoken = (transcription.corrected_transcript || transcription.transcript || '').trim();
            if (spoken !== '') {
                showAlert('');
                queueAutoSend(spoken);
                return;
            }
            var fallback = previewText || '';
            messageBody.value = fallback;
            resizeComposer();
            saveDraft();
            messageBody.focus();
            fail(payloadMessage(result.payload, 'No transcript was returned. Type the instruction, then send.'));
            if (fallback !== '') {
                setNote('Check the words, then send.');
            }
        }).catch(function () {
            fail('The recording could not be transcribed. Try again.');
        }).finally(function () {
            setBusy(false);
        });
    }

    function currentLevel() {
        if (!analyser) { return 0; }
        var buffer = new Uint8Array(analyser.fftSize);
        analyser.getByteTimeDomainData(buffer);
        var sum = 0;
        for (var i = 0; i < buffer.length; i++) {
            var value = (buffer[i] - 128) / 128;
            sum += value * value;
        }
        return Math.sqrt(sum / buffer.length);
    }

    function watchSilence() {
        var elapsed = (Date.now() - startedAt) / 1000;
        timerEl.textContent = formatTime(elapsed);
        if (elapsed >= maxSeconds) {
            stopAndSend();
            return;
        }
        var level = currentLevel();
        if (level > 0.035) {
            heardSpeech = true;
            silenceStarted = 0;
            return;
        }
        if (!heardSpeech || elapsed < 0.8) { return; }
        if (silenceStarted === 0) { silenceStarted = Date.now(); }
        if (Date.now() - silenceStarted >= 1400) { stopAndSend(); }
    }

    function stopAndSend() {
        if (!recorder || recorder.state === 'inactive') { return; }
        state = 'stopping';
        micBtn.disabled = true;
        stopPreview();
        recorder.onstop = function () {
            var blob = new Blob(chunks, { type: mimeType || recorder.mimeType || 'audio/webm' });
            releaseStream();
            uploadBlob(blob);
        };
        recorder.stop();
    }

    function startRecording() {
        if (busy || pendingSend) { return; }
        if (!supported()) {
            fileInput.click();
            return;
        }
        mimeType = pickMime();
        navigator.mediaDevices.getUserMedia({
            audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 }
        }).then(function (userStream) {
            stream = userStream;
            chunks = [];
            try {
                recorder = mimeType
                    ? new MediaRecorder(stream, { mimeType: mimeType, audioBitsPerSecond: 32000 })
                    : new MediaRecorder(stream);
            } catch (error) {
                recorder = new MediaRecorder(stream);
            }
            recorder.ondataavailable = function (event) {
                if (event.data && event.data.size > 0) { chunks.push(event.data); }
            };
            try {
                audioContext = new (window.AudioContext || window.webkitAudioContext)();
                var source = audioContext.createMediaStreamSource(stream);
                analyser = audioContext.createAnalyser();
                analyser.fftSize = 2048;
                source.connect(analyser);
            } catch (error) {
                analyser = null;
            }
            recorder.start(250);
            startedAt = Date.now();
            heardSpeech = false;
            silenceStarted = 0;
            state = 'recording';
            micBtn.setAttribute('aria-pressed', 'true');
            micBtn.setAttribute('aria-label', 'Stop and send voice instruction');
            showBar(true);
            setNote('Listening. Pause when you finish, or tap the microphone to send.');
            cancelBtn.textContent = 'Cancel';
            startPreview();
            ticker = setInterval(watchSilence, 200);
        }).catch(function (error) {
            var message = 'The microphone could not be started. Upload an audio file instead.';
            if (error && error.name === 'NotAllowedError') {
                message = 'Microphone access was blocked. Allow it for this site, or upload an audio file.';
            } else if (error && error.name === 'NotFoundError') {
                message = 'No microphone was found. Upload an audio file instead.';
            } else if (error && error.name === 'NotReadableError') {
                message = 'The microphone is in use by another application.';
            } else if (error && error.name === 'SecurityError') {
                message = 'Voice recording needs localhost or HTTPS.';
            }
            fail(message);
        });
    }

    function formFields(form) {
        var fields = {};
        Array.prototype.forEach.call(form.querySelectorAll('[name^="fields["]'), function (input) {
            var match = input.name.match(/^fields\[([^\]]+)\]$/);
            if (match && input.value !== '') { fields[match[1]] = input.value; }
        });
        return fields;
    }

    messageForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (state === 'recording') { return; }
        sendInstruction(messageBody.value);
    });
    messageBody.addEventListener('input', function () {
        resizeComposer();
        saveDraft();
    });
    messageBody.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (state !== 'recording') { sendInstruction(messageBody.value); }
        }
    });
    micBtn.addEventListener('click', function () {
        if (state === 'recording') { stopAndSend(); return; }
        if (state === 'idle') { startRecording(); }
    });
    cancelBtn.addEventListener('click', function () {
        if (recorder && recorder.state === 'recording') {
            recorder.onstop = function () { resetIdle(); };
            recorder.stop();
            return;
        }
        resetIdle();
        showAlert('');
    });
    uploadBtn.addEventListener('click', function () {
        if (state === 'recording' || busy) { return; }
        fileInput.click();
    });
    fileInput.addEventListener('change', function () {
        var file = fileInput.files && fileInput.files[0];
        if (!file) { return; }
        if (file.size > maxBytes) {
            fileInput.value = '';
            fail('That file is larger than ' + Math.round(maxBytes / 1024) + ' KB.');
            return;
        }
        uploadBlob(file);
        fileInput.value = '';
    });
    voiceUndo.addEventListener('click', function () {
        var text = pendingSend || '';
        clearPending();
        if (text !== '') {
            messageBody.value = text;
            resizeComposer();
            saveDraft();
            messageBody.focus();
        }
        showAlert('Voice instruction cancelled. Edit the words, then send.', 'success');
    });
    thread.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.workspaceForm) { return; }
        event.preventDefault();
        if (form.dataset.workspaceForm === 'fields') {
            sendInstruction('', formFields(form));
            return;
        }
        if (busy) { return; }
        setBusy(true);
        showPending('');
        var data = new FormData(form);
        request(form.action, {
            method: 'POST',
            headers: csrfHeaders(),
            credentials: 'same-origin',
            body: data
        }).then(function (result) {
            if (!result.ok) {
                showAlert(payloadMessage(result.payload, 'That action could not be completed.'));
                return;
            }
            showAlert(payloadMessage(result.payload, 'Done.'), 'success');
            return refreshWorkspace();
        }).catch(function () {
            showAlert('That action could not be completed.');
        }).finally(function () {
            clearPendingReply();
            setBusy(false);
        });
    });
    if (reconcileForm) {
        reconcileForm.addEventListener('submit', function (event) {
            event.preventDefault();
            setBusy(true);
            request(reconcileForm.action, {
                method: 'POST',
                headers: csrfHeaders(),
                credentials: 'same-origin',
                body: new FormData(reconcileForm)
            }).then(function (result) {
                if (!result.ok) {
                    showAlert(payloadMessage(result.payload, 'Reconciliation could not finish.'));
                    return;
                }
                showAlert(payloadMessage(result.payload, 'Reconciliation finished.'), 'success');
                return refreshWorkspace();
            }).catch(function () {
                showAlert('Reconciliation could not finish.');
            }).finally(function () {
                setBusy(false);
            });
        });
    }
    window.addEventListener('pagehide', function () {
        clearPending();
        releaseStream();
    });
    window.addEventListener('beforeunload', function (event) {
        if (state === 'recording' || pendingSend) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    if (!supported()) {
        micBtn.setAttribute('aria-label', 'Upload a voice recording');
        micBtn.querySelector('i').className = 'bi bi-mic-mute';
    }
    function closePanels() {
        root.classList.remove('panel-conversations', 'panel-inspector');
        if (backdrop) { backdrop.hidden = true; }
    }

    function openPanel(name) {
        closePanels();
        root.classList.add(name === 'inspector' ? 'panel-inspector' : 'panel-conversations');
        if (backdrop) { backdrop.hidden = false; }
    }

    var backdrop = document.getElementById('workspaceBackdrop');
    root.querySelectorAll('[data-workspace-panel]').forEach(function (button) {
        button.addEventListener('click', function () {
            openPanel(button.getAttribute('data-workspace-panel'));
        });
    });
    root.querySelectorAll('[data-workspace-panel-close]').forEach(function (button) {
        button.addEventListener('click', closePanels);
    });
    if (backdrop) { backdrop.addEventListener('click', closePanels); }
    window.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { closePanels(); }
    });

    if (window.ReplyArtifacts) {
        window.ReplyArtifacts.onSend(function (prompt) {
            if (state === 'recording' || pendingSend) { return; }
            sendInstruction(prompt);
        });
        var initialArtifacts = @json((object) ($artifacts ?? []));
        var replies = thread.querySelectorAll('[data-message-id]');
        replies.forEach(function (container, index) {
            var id = container.dataset.messageId;
            if (!initialArtifacts[id]) { return; }
            var plain = container.querySelector('.message-body');
            var forms = Array.prototype.slice.call(container.querySelectorAll('.draft-card'));
            var host = mountArtifact(container, initialArtifacts[id], id, plain ? plain.textContent : '', index === replies.length - 1, false);
            forms.forEach(function (form) {
                if (host === false) { form.remove(); } else if (host !== container) { host.appendChild(form); }
            });
        });
    }

    restoreDraft();
    revealLatest();
    messageBody.focus();
})();
</script>
