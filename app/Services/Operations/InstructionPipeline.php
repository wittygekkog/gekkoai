<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AiApproval;
use App\Models\AiClarification;
use App\Models\AiConversation;
use App\Models\AiEscalation;
use App\Models\AiMessage;
use App\Models\AiOperationExecution;
use App\Models\AiOperationRequest;
use App\Models\AiOperationStep;
use App\Models\Tenant;
use App\Models\TenantOperation;
use App\Services\AccessService;
use App\Services\Agents\AgentOrchestrator;
use App\Services\Agents\ApprovalWorkflowService;
use App\Services\Agents\EmergencyControlService;
use App\Services\Agents\ExecutionPolicyService;
use App\Services\Ai\AnalysisResult;
use App\Services\Ai\ConfidenceEvaluator;
use App\Services\Ai\InstructionAnalyzer;
use App\Services\AuditLogger;
use App\Services\Connectors\ConnectorGateway;
use App\Services\Connectors\Mcp\McpOperationDiscovery;
use App\Services\KnowledgeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use WittyGekko\SbuConnector\Contracts\OperationContext;
use WittyGekko\SbuConnector\Contracts\OperationResult;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;
use WittyGekko\SbuConnector\Exceptions\ConnectorTimeoutException;
use WittyGekko\SbuConnector\Registry\OperationRegistry;
use WittyGekko\SbuConnector\Security\RequestFingerprint;

/**
 * Turns an admin instruction into a validated, approved, or clarified operation.
 * The model proposes. This class authorizes and the connector performs the write.
 */
final class InstructionPipeline
{
    public function __construct(
        private readonly InstructionAnalyzer $analyzer,
        private readonly ConfidenceEvaluator $confidence,
        private readonly ExecutionPolicyService $policy,
        private readonly OperationStateMachine $states,
        private readonly ConnectorGateway $gateway,
        private readonly AccessService $access,
        private readonly AuditLogger $audit,
        private readonly KnowledgeService $knowledge,
        private readonly OperationRegistry $registry,
        private readonly AgentOrchestrator $orchestrator,
        private readonly ApprovalWorkflowService $approvals,
        private readonly EmergencyControlService $emergency,
        private readonly McpOperationDiscovery $discovery,
        private readonly ReadResultFormatter $formatter,
    ) {}

    /**
     * @param  array<string, mixed>  $structured
     */
    public function handle(AiConversation $conversation, Admin $admin, string $instruction, array $structured = []): AiOperationRequest
    {
        $conversation->loadMissing('tenant.connector');
        $this->access->assert($admin, $conversation->tenant, 'ai.chat.use');
        $this->access->assertSelectable($admin, $conversation->tenant);
        try {
            $this->discovery->ensure($conversation->tenant);
        } catch (\Throwable) {
            // Chat still fails closed later if no enabled operation matches.
        }
        $instruction = trim($instruction);
        if ($instruction === '' && $structured === []) {
            abort(422, 'Enter an instruction.');
        }

        // Bound agents must be active before any new execution starts.
        $boundAgent = null;
        if (is_string($conversation->agent_id) && $conversation->agent_id !== '') {
            $boundAgent = Agent::query()->with(['organization', 'tenant'])->find($conversation->agent_id);
            if (! $boundAgent instanceof Agent || ! $boundAgent->canAcceptNewExecutions()) {
                abort(403, 'The selected agent is disabled, paused, or under emergency stop.');
            }
            if ($boundAgent->tenant_id !== null && $boundAgent->tenant_id !== $conversation->tenant_id) {
                abort(403, 'The selected agent is not authorized for this business unit.');
            }
        }

        $readyId = DB::transaction(function () use ($conversation, $admin, $instruction, $structured): ?string {
            $this->say($conversation, 'user', 'user', $instruction !== '' ? $instruction : 'Submitted the requested details.');
            if ($conversation->title === 'New conversation' && $instruction !== '') {
                $conversation->title = Str::limit($instruction, 80, '');
                $conversation->save();
            }

            $draft = $this->openDraft($conversation);
            $operations = $this->operationMap($conversation->tenant);
            // A failed discovered operation is finished; the next message starts a new request.
            if ($draft !== null && $draft->status === 'failed' && $this->isDiscovered((string) $draft->intent, $operations)) {
                $this->states->transition($draft, 'cancelled', 'A new instruction replaced this failed request.', $admin);
                $draft = null;
            }
            $created = $draft === null;
            if ($draft === null) {
                $draft = $this->newRequest($conversation, $admin, $instruction);
            } else {
                $draft->clarifications()->where('status', 'open')->update([
                    'status' => 'answered',
                    'response' => $instruction,
                    'updated_at' => now(),
                ]);
                $this->states->transition($draft, 'analyzing', 'A follow-up instruction was received.', $admin);
            }

            $analysis = $this->analyzer->analyze([
                'tenant_name' => (string) $conversation->tenant->name,
                'history' => $this->readHistory($conversation, $draft, $operations),
                'lookup' => fn (string $operation, array $parameters): ?array => $this->lookup($draft, $conversation, $admin, $operation, $parameters, $operations),
                'instruction' => $instruction,
                'draft_parameters' => $draft->parameters ?? [],
                'draft_intent' => $created ? null : $draft->intent,
                'reference_at' => now()->toIso8601String(),
                'timezone' => $conversation->tenant->timezone ?: 'Asia/Manila',
                'operations' => $operations,
                'has_open_draft' => ! $created,
                'knowledge' => $this->knowledge->snippets($conversation->tenant_id, $instruction),
            ]);
            if ($structured !== []) {
                $analysis = $this->analyzer->applyOverrides($analysis, $structured, $operations);
            }

            if ($analysis->cancelDraft) {
                $this->states->transition($draft, 'cancelled', 'The admin cancelled the draft.', $admin);
                $this->say($conversation, 'assistant', 'assistant', 'I cancelled this draft. Nothing was sent to the business unit.');
                $this->audit->log($conversation->tenant_id, $admin->id, 'operation.cancelled', 'ai_operation_request', $draft->id, $draft->correlation_id, []);

                return null;
            }

            $duplicate = $this->completedDuplicate($conversation, $analysis, $operations);
            if ($duplicate !== null) {
                $this->states->transition($draft, 'cancelled', 'The same instruction was already completed.', $admin);
                $reference = $duplicate->executions()->latest('created_at')->first()?->response_data['data']['short_reference'] ?? null;
                $outcome = $analysis->intent === 'booking.create' ? 'I did not create another booking.' : 'I did not run it again.';
                $this->say($conversation, 'assistant', 'assistant', 'That request was already completed'.($reference ? ' with reference '.$reference : '').'. '.$outcome);

                return null;
            }

            $this->remember($draft, $analysis, $instruction, $created);
            $score = $this->confidence->evaluate($analysis, $this->confidenceContext($analysis, $operations));
            $draft->confidence_score = $score['understanding_confidence'];
            $draft->confidence_metadata = $score;
            $draft->calibration_version = $score['calibration_version'];
            $draft->analyzer = $analysis->analyzer;
            $draft->save();

            if (! $analysis->supported) {
                $this->escalate($draft, $conversation, $admin, 'unsupported', 'I cannot perform that request with the operations enabled for this business unit.');

                return null;
            }

            $meta = $this->meta($conversation->tenant, $analysis->intent);
            $conversation->tenant->loadMissing('connector');
            if ($meta === null || ! $conversation->tenant->hasValidMcpChannel()) {
                $this->escalate($draft, $conversation, $admin, 'unsupported', 'That operation is not enabled for this business unit, or the MCP channel is not valid.');

                return null;
            }

            $draft->risk_level = $meta['risk'];
            $draft->save();

            $availability = null;
            if ($analysis->intent === 'booking.create' && $this->hasDates($analysis->parameters)) {
                $availability = $this->runRead($draft, $admin, 'booking.check_availability', [
                    'arrival' => $analysis->parameters['arrival'],
                    'departure' => $analysis->parameters['departure'],
                    'guests' => $analysis->parameters['guests'],
                ]);
            }

            if ($analysis->missingFields !== [] || $analysis->ambiguities !== []) {
                $this->clarify($draft, $conversation, $admin, $analysis, $availability);

                return null;
            }

            if (is_array($availability) && ($availability['available'] ?? true) === false) {
                $this->states->transition($draft, 'failed', 'The dates are not available.', $admin);
                $this->say($conversation, 'assistant', 'execution_result', 'Those dates are already reserved. Tell me different dates and I will check again. No booking was created.', [
                    'kind' => 'unavailable',
                    'availability' => $availability,
                    'operation_request_id' => $draft->id,
                ]);

                return null;
            }

            $agent = $draft->agent_id
                ? Agent::query()->with(['organization', 'tenant', 'toolAssignments'])->find($draft->agent_id)
                : null;
            $decision = $this->policy->decide($admin, $conversation->tenant, $analysis, $meta, $score, $agent);
            if (! $decision['authorized'] || ($decision['decision'] ?? null) === 'DENY') {
                $this->escalate(
                    $draft,
                    $conversation,
                    $admin,
                    'unauthorized',
                    (string) ($decision['deny_reason'] ?? 'You are not allowed to run this operation.'),
                );

                return null;
            }

            $this->states->transition($draft, 'planning', 'The operation plan is ready.', $admin);
            $this->states->transition($draft, 'validating', 'Required details are present.', $admin);

            if ($meta['read_only'] && $decision['auto_execute_read']) {
                $this->finishRead($draft, $conversation, $admin, $analysis);

                return null;
            }

            if ($decision['auto_execute_write']) {
                $draft->execution_mode = 'automatic';
                $this->ensureKey($draft);
                $this->states->transition($draft, 'ready', 'Automatic execution is allowed for this read-safe policy.', $admin);

                return $draft->id;
            }

            $this->requestApproval($draft, $conversation, $admin, $analysis, $availability);

            return null;
        });

        if ($readyId === null) {
            $operation = $conversation->operations()->first() ?? new AiOperationRequest;
            $this->linkTask($conversation, $admin, $operation, $instruction);

            return $operation;
        }

        $executed = $this->executeWrite(AiOperationRequest::query()->findOrFail($readyId), $admin, 'automatic');
        $this->linkTask($conversation, $admin, $executed, $instruction);

        return $executed;
    }

    private function linkTask(AiConversation $conversation, Admin $admin, AiOperationRequest $operation, string $instruction): void
    {
        if (! $operation->exists || ! agentsEnabled()) {
            return;
        }

        try {
            $this->orchestrator->recordFromOperation(
                $conversation->loadMissing('tenant'),
                $admin,
                $operation,
                $instruction !== '' ? $instruction : (string) ($operation->original_instruction ?? 'Operation'),
            );
        } catch (\Throwable) {
            // Task linkage must not break the existing instruction pipeline.
        }
    }

    public function approve(AiApproval $approval, Admin $admin, ?string $reason): AiOperationRequest
    {
        $request = AiOperationRequest::query()->findOrFail($approval->operation_request_id);
        $request->load('tenant.connector', 'tenant.organization', 'conversation', 'agent');
        $this->access->assert($admin, $request->tenant, 'ai.operations.approve');

        $complete = false;
        DB::transaction(function () use ($approval, $admin, $request, $reason, &$complete): void {
            $locked = AiApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                abort(409, 'This approval is no longer pending.');
            }
            if ($locked->expires_at !== null && $locked->expires_at->isPast()) {
                $locked->status = 'expired';
                $locked->save();
                abort(409, 'This approval has expired.');
            }
            $current = $this->hash($request->fresh()->parameters ?? []);
            if (! hash_equals((string) $locked->parameter_hash, $current)) {
                $locked->status = 'invalidated';
                $locked->decision_reason = 'The request changed after this approval was created.';
                $locked->save();
                abort(409, 'The request changed, so this approval is no longer valid.');
            }

            $this->approvals->ensureSteps($locked);
            $complete = $this->approvals->recordStepDecision($locked->fresh(), $admin, 'approved', $reason);
            if (! $complete) {
                $locked = $locked->fresh();
                $locked->decision_reason = $reason;
                $locked->save();

                return;
            }

            $locked = $locked->fresh();
            $locked->status = 'approved';
            $locked->approved_by = $admin->id;
            $locked->decision = 'approved';
            $locked->decision_reason = $reason;
            $locked->save();
            $fresh = $request->fresh();
            $this->ensureKey($fresh);
            $this->states->transition($fresh, 'ready', 'Approved by '.$admin->username.'.', $admin);
        });

        if (! $complete) {
            $this->say($request->conversation, 'assistant', 'assistant', 'Partial approval recorded. Additional approval steps are still required.');

            return $request->fresh();
        }

        return $this->executeWrite($request->fresh(), $admin, 'approved');
    }

    public function reject(AiApproval $approval, Admin $admin, string $reason): void
    {
        $request = AiOperationRequest::query()->findOrFail($approval->operation_request_id);
        $this->access->assert($admin, $request->tenant, 'ai.operations.reject');
        if ($approval->status !== 'pending') {
            abort(409, 'This approval is no longer pending.');
        }
        $this->approvals->ensureSteps($approval);
        $this->approvals->recordStepDecision($approval, $admin, 'rejected', $reason);
        $approval->status = 'rejected';
        $approval->approved_by = $admin->id;
        $approval->decision = 'rejected';
        $approval->decision_reason = $reason;
        $approval->save();
        $this->states->transition($request, 'cancelled', 'An approver rejected the operation.', $admin);
        $this->say($request->conversation, 'assistant', 'assistant', 'The operation was rejected. '.$reason);
        $this->audit->log($request->tenant_id, $admin->id, 'operation.rejected', 'ai_operation_request', $request->id, $request->correlation_id, []);
    }

    public function reconcile(AiOperationRequest $request, Admin $admin): AiOperationRequest
    {
        $record = $this->gateway->idempotency()->findByKey($request->tenant_id, (string) $request->idempotency_key);
        if ($record !== null && $record->status === 'completed' && is_array($record->result)) {
            $result = OperationResult::fromArray($record->result);
            if ($request->status === 'unknown_outcome') {
                $this->states->transition($request, 'verifying', 'The connector had already saved the operation.', $admin);
            }
            $this->storeExecution($request, $result, true);
            if ($request->fresh()->status !== 'completed') {
                $this->states->transition($request->fresh(), 'completed', 'Reconciled with the saved result.', $admin);
            }
            $this->describeResult($request->conversation, $result, true, (string) $request->intent);

            return $request->fresh();
        }

        if ($request->status !== 'escalated') {
            $this->escalate($request, $request->conversation, $admin, 'unknown_outcome', 'The connector did not confirm the result. It was not run again.');
        }

        return $request->fresh();
    }

    private function executeWrite(AiOperationRequest $request, Admin $admin, string $mode): AiOperationRequest
    {
        $request->load('tenant.connector', 'tenant.organization', 'conversation', 'initiator', 'agent');
        if (! $request->tenant->hasValidMcpChannel()) {
            $this->states->transition($request, 'failed', 'This SBU does not have a valid MCP channel.', $admin);
            $this->say($request->conversation, 'assistant', 'execution_result', 'Execution stopped because this SBU does not have a valid MCP channel. Nothing was written.');

            return $request->fresh();
        }
        $initiator = $request->initiator;
        if (! $initiator instanceof Admin || ! $this->access->allows($initiator, $request->tenant, 'ai.operations.execute')) {
            $this->states->transition($request, 'failed', 'The person who started this request can no longer run it.', $admin);
            $this->say($request->conversation, 'assistant', 'execution_result', 'Execution stopped because permission was removed. Nothing new was written.');

            return $request->fresh();
        }

        $risk = strtolower((string) ($request->risk_level ?? 'medium'));
        $isFinancial = in_array($risk, ['high', 'critical'], true)
            || str_contains((string) $request->intent, 'finance.')
            || str_contains((string) $request->intent, 'payment');
        $isComms = str_starts_with((string) $request->intent, 'communication.');
        $gate = $this->emergency->evaluate(
            $request->tenant->organization,
            $request->tenant,
            $request->agent,
            true,
            $isFinancial,
            $isComms,
        );
        if ($gate['blocked']) {
            $message = implode(' ', $gate['reasons']);
            $this->states->transition($request, 'failed', $message, $admin);
            $this->say($request->conversation, 'assistant', 'execution_result', $message.' Nothing was written.');

            return $request->fresh();
        }

        $this->ensureKey($request->fresh());
        $request = $request->fresh();
        $request->execution_mode = $mode;
        $request->save();
        $this->states->transition($request, 'executing', 'The connector is performing the operation.', $admin);

        $meta = $this->meta($request->tenant, (string) $request->intent);
        $isRead = (bool) ($meta['read_only'] ?? false);

        try {
            $result = $this->gateway->execute(
                $request->tenant->connector,
                (string) $request->intent,
                $request->parameters ?? [],
                $this->context($request, (string) $request->idempotency_key),
                ! $isRead,
            );
        } catch (ConnectorTimeoutException) {
            $this->states->transition($request->fresh(), 'unknown_outcome', 'The connector timed out after the request was sent.', $admin);

            return $this->reconcile($request->fresh(), $admin);
        } catch (BusinessRuleException $exception) {
            $this->states->transition($request->fresh(), 'failed', $exception->getMessage(), $admin);
            $outcome = $request->intent === 'booking.create' ? ' No booking was created.' : ($isRead ? '' : ' Nothing was changed.');
            $this->say($request->conversation, 'assistant', 'execution_result', $exception->getMessage().$outcome);

            return $request->fresh();
        } catch (ValidationException $exception) {
            $message = (string) collect($exception->errors())->flatten()->first();
            $this->states->transition($request->fresh(), 'failed', $message, $admin);
            $this->say($request->conversation, 'assistant', 'execution_result', $message);

            return $request->fresh();
        }

        $this->states->transition($request->fresh(), 'verifying', $isRead ? 'Read completed.' : 'Checking the saved record.', $admin);
        $verified = $isRead ? $result->success : $this->verify($request->fresh(), $result);
        $this->storeExecution($request->fresh(), $result, $verified);
        if (! $verified) {
            $this->states->transition($request->fresh(), 'unknown_outcome', 'The saved record could not be confirmed.', $admin);

            return $this->reconcile($request->fresh(), $admin);
        }

        $this->states->transition($request->fresh(), 'completed', $isRead ? 'The read finished.' : 'The business unit confirmed the result.', $admin);
        if ($isRead) {
            $this->describeRead($request->conversation, (string) $request->intent, $result->data, $request->id);
        } else {
            $this->describeResult($request->conversation, $result, false, (string) $request->intent);
        }
        $this->audit->log($request->tenant_id, $admin->id, 'operation.completed', 'ai_operation_request', $request->id, $request->correlation_id, [
            'intent' => $request->intent,
            'reference' => $result->data['short_reference'] ?? null,
        ]);

        return $request->fresh();
    }

    private function verify(AiOperationRequest $request, OperationResult $result): bool
    {
        if (! str_starts_with((string) $request->intent, 'booking.')) {
            return $result->success;
        }
        $reference = $result->data['reference'] ?? null;
        if (! is_string($reference) || $reference === '') {
            return $result->success;
        }
        try {
            $check = $this->gateway->execute(
                $request->tenant->connector,
                'booking.get',
                ['reference' => $reference],
                $this->context($request, $request->id.'-verify'),
                false,
            );
        } catch (BusinessRuleException) {
            return false;
        }

        return ($check->data['reference'] ?? null) === $reference && ($check->data['status'] ?? null) !== null;
    }

    /**
     * @param  array<string, mixed>|null  $availability
     */
    private function clarify(AiOperationRequest $request, AiConversation $conversation, Admin $admin, AnalysisResult $analysis, ?array $availability): void
    {
        $last = $request->clarifications()->orderByDesc('round_number')->first();
        $round = ($last->round_number ?? 0) + 1;
        $max = max(1, (int) (getSetting('ai-max-clarification-rounds', '3') ?? 3));
        $same = $last instanceof AiClarification && $last->expected_fields === $analysis->missingFields;
        if ($round > $max || ($same && $last->round_number >= 2)) {
            $this->escalate($request, $conversation, $admin, 'clarification_exhausted', 'I still do not have a clear answer, so I escalated this to a reviewer.');

            return;
        }

        [$question, $fields] = $this->question($analysis);
        if (is_array($availability) && ($availability['available'] ?? true) === false) {
            $question = 'Those dates are already reserved. '.$question;
        } elseif (is_array($availability) && ($availability['available'] ?? false) === true) {
            $question = 'The retreat is free for those dates ('.$availability['calculated'].' before any seasonal adjustment). '.$question;
        }

        $clarification = new AiClarification;
        $clarification->tenant_id = $request->tenant_id;
        $clarification->conversation_id = $conversation->id;
        $clarification->operation_request_id = $request->id;
        $clarification->question = $question;
        $clarification->expected_fields = $fields;
        $clarification->round_number = $round;
        $clarification->status = 'open';
        $clarification->save();

        $this->states->transition($request, 'awaiting_clarification', 'More information is required.', $admin);
        $this->say($conversation, 'assistant', 'clarification', $question, [
            'kind' => 'clarification',
            'parameters' => $analysis->parameters,
            'missing_fields' => $analysis->missingFields,
            'availability' => $availability,
            'operation_request_id' => $request->id,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $availability
     */
    private function requestApproval(AiOperationRequest $request, AiConversation $conversation, Admin $admin, AnalysisResult $analysis, ?array $availability): void
    {
        $this->ensureKey($request);
        $request->approvals()->where('status', 'pending')->update([
            'status' => 'invalidated',
            'decision_reason' => 'A new approval snapshot replaced this one.',
            'updated_at' => now(),
        ]);

        $snapshot = [
            'operation' => $request->intent,
            'parameters' => $request->parameters,
            'parameter_hash' => $request->parameter_hash,
            'idempotency_key' => $request->idempotency_key,
            'risk_level' => $request->risk_level,
            'quote' => $availability,
        ];
        $approval = new AiApproval;
        $approval->tenant_id = $request->tenant_id;
        $approval->operation_request_id = $request->id;
        $approval->task_id = $request->task_id;
        $approval->requested_by = $admin->id;
        $approval->status = 'pending';
        $approval->risk_level = (string) ($request->risk_level ?? 'medium');
        $approval->approval_snapshot = $snapshot;
        $approval->parameter_hash = (string) $request->parameter_hash;
        $approval->expires_at = now()->addDay();
        $approval->save();
        $this->approvals->ensureSteps($approval);

        $this->states->transition($request, 'awaiting_approval', 'A person must approve this before it runs.', $admin);
        $total = is_array($availability) ? (string) ($availability['calculated'] ?? '') : '';
        $text = 'I have the details for '.$analysis->intent.'. This is a '.$request->risk_level.'-risk operation, so it is waiting for approval.';
        if ($total !== '') {
            $text .= ' Quoted total '.$total.'. '.$availability['rate_note'];
        }
        $this->say($conversation, 'assistant', 'approval_request', $text, [
            'kind' => 'approval',
            'approval_id' => $approval->id,
            'parameters' => $request->parameters,
            'quote' => $availability,
            'risk_level' => $request->risk_level,
            'operation_request_id' => $request->id,
        ]);
    }

    private function finishRead(AiOperationRequest $request, AiConversation $conversation, Admin $admin, AnalysisResult $analysis): void
    {
        $result = $this->runRead($request, $admin, $analysis->intent, $analysis->parameters);
        $ok = ($result['success'] ?? false) === true;
        if (! $ok) {
            $this->states->transition($request, 'failed', (string) ($result['message'] ?? 'The read failed.'), $admin);
            $this->say($conversation, 'assistant', 'execution_result', (string) ($result['message'] ?? 'The lookup did not succeed.'));

            return;
        }
        $this->states->transition($request->fresh(), 'ready', 'Read is ready.', $admin);
        $this->states->transition($request->fresh(), 'executing', 'Reading from the connector.', $admin);
        $this->states->transition($request->fresh(), 'verifying', 'Read completed.', $admin);
        $this->states->transition($request->fresh(), 'completed', 'The read finished.', $admin);
        $request->execution_mode = 'automatic';
        $request->save();
        $summary = $this->readSummary($analysis->intent, $result);
        $this->say($conversation, 'assistant', 'execution_result', $summary, ['kind' => 'read', 'operation' => $analysis->intent, 'result' => $result, 'operation_request_id' => $request->id]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function runRead(AiOperationRequest $request, Admin $admin, string $operation, array $parameters): array
    {
        try {
            $result = $this->gateway->execute(
                $request->tenant->connector,
                $operation,
                $parameters,
                $this->context($request, $request->id.'-'.$operation),
                false,
            );
            $data = $result->data;
            $data['success'] = $result->success;
        } catch (BusinessRuleException $exception) {
            $data = ['success' => false, 'message' => $exception->getMessage()];
        } catch (ValidationException $exception) {
            $data = ['success' => false, 'message' => (string) collect($exception->errors())->flatten()->first()];
        } catch (ConnectorTimeoutException) {
            // A read changes nothing, so a timeout is safe to report and retry.
            $data = ['success' => false, 'message' => 'The business unit took too long to answer. Please try again.'];
        }

        $step = new AiOperationStep;
        $step->operation_request_id = $request->id;
        $step->step_number = (int) $request->steps()->count() + 1;
        $step->operation_name = $operation;
        $step->parameters = $parameters;
        $step->status = ($data['success'] ?? false) ? 'completed' : 'failed';
        $step->result = $data;
        $step->started_at = now();
        $step->completed_at = now();
        $step->save();

        return $data;
    }

    private function escalate(AiOperationRequest $request, AiConversation $conversation, Admin $admin, string $reason, string $message): void
    {
        if (! in_array($request->status, ['escalated', 'cancelled', 'completed'], true)) {
            $this->states->transition($request, 'escalated', $message, $admin);
        }
        $escalation = new AiEscalation;
        $escalation->tenant_id = $request->tenant_id;
        $escalation->conversation_id = $conversation->id;
        $escalation->operation_request_id = $request->id;
        $escalation->reason = $reason;
        $escalation->priority = $reason === 'unauthorized' ? 'high' : 'normal';
        $escalation->status = 'open';
        $escalation->context = [
            'intent' => $request->intent,
            'parameters' => $request->parameters,
            'missing_fields' => $request->missing_fields,
            'confidence' => $request->confidence_metadata,
        ];
        $escalation->save();
        $this->say($conversation, 'assistant', 'escalation', $message, [
            'kind' => 'escalation',
            'escalation_id' => $escalation->id,
            'reason' => $reason,
        ]);
        $this->audit->log($request->tenant_id, $admin->id, 'operation.escalated', 'ai_operation_request', $request->id, $request->correlation_id, ['reason' => $reason]);
    }

    private function newRequest(AiConversation $conversation, Admin $admin, string $instruction): AiOperationRequest
    {
        $request = new AiOperationRequest;
        $request->tenant_id = $conversation->tenant_id;
        $request->conversation_id = $conversation->id;
        $request->initiated_by = $admin->id;
        $request->agent_id = $conversation->agent_id;
        if (is_string($conversation->agent_id) && $conversation->agent_id !== '') {
            $agent = Agent::query()->find($conversation->agent_id);
            $request->autonomy_level_snapshot = $agent?->autonomy_level;
        }
        $request->original_instruction = $instruction;
        $request->status = 'received';
        $request->correlation_id = (string) Str::uuid();
        $request->parameters = [];
        $request->save();
        $this->states->record($request, null, 'received', 'Instruction received.', $admin);
        $this->states->transition($request, 'analyzing', 'The instruction is being read.', $admin);

        return $request->fresh();
    }

    private function remember(AiOperationRequest $request, AnalysisResult $analysis, string $instruction, bool $created): void
    {
        $previous = $request->parameter_hash;
        $request->intent = $analysis->intent;
        $request->parameters = $analysis->parameters;
        $request->missing_fields = $analysis->missingFields;
        $request->ambiguities = $analysis->ambiguities;
        $hash = $this->hash($analysis->parameters);
        if (is_string($previous) && ! hash_equals($previous, $hash)) {
            $request->approvals()->where('status', 'pending')->update([
                'status' => 'invalidated',
                'decision_reason' => 'Parameters changed after approval was requested.',
                'updated_at' => now(),
            ]);
        }
        $request->parameter_hash = $hash;
        if ($created) {
            $request->original_instruction = $instruction;
        }
        $request->save();
    }

    private function ensureKey(AiOperationRequest $request): void
    {
        $hash = $this->hash($request->parameters ?? []);
        $request->parameter_hash = $hash;
        $request->idempotency_key = 'op-'.$request->id.'-'.substr($hash, 0, 24);
        $request->save();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function hash(array $parameters): string
    {
        return hash('sha256', json_encode(RequestFingerprint::canonicalize($parameters), JSON_THROW_ON_ERROR));
    }

    private function context(AiOperationRequest $request, string $idempotencyKey): OperationContext
    {
        return new OperationContext(
            requestId: $request->id,
            operationId: $request->id,
            tenantId: $request->tenant_id,
            idempotencyKey: $idempotencyKey,
            actorId: (string) $request->initiated_by,
            approvalReference: $request->approvals()->where('status', 'approved')->value('id'),
            correlationId: $request->correlation_id,
        );
    }

    private function openDraft(AiConversation $conversation): ?AiOperationRequest
    {
        return $conversation->operations()->whereIn('status', AiOperationRequest::OPEN_STATUSES)->latest('created_at')->first();
    }

    /**
     * @param  array<string, mixed>  $operations
     */
    private function completedDuplicate(AiConversation $conversation, AnalysisResult $analysis, array $operations): ?AiOperationRequest
    {
        if (! $analysis->supported || $analysis->missingFields !== []) {
            return null;
        }
        // Only writes are deduplicated. Asking the same question again fetches fresh data.
        if (($operations[$analysis->intent]['read_only'] ?? false) === true) {
            return null;
        }

        return $conversation->operations()
            ->where('status', 'completed')
            ->where('intent', $analysis->intent)
            ->where('parameter_hash', $this->hash($analysis->parameters))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function hasDates(array $parameters): bool
    {
        return ! empty($parameters['arrival']) && ! empty($parameters['departure']) && ! empty($parameters['guests']);
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function question(AnalysisResult $analysis): array
    {
        $fields = $analysis->missingFields;
        $lines = $analysis->ambiguities;
        if (! str_starts_with($analysis->intent, 'booking.')) {
            $explained = $lines !== [];
            foreach ($fields as $field) {
                $isId = $field === 'id' || str_ends_with($field, '_id');
                if ($isId && $explained) {
                    $explained = false;

                    continue;
                }
                $label = str_replace('_', ' ', (string) preg_replace('/_?id$/', '', $field));
                $lines[] = $isId
                    ? 'Which '.($label !== '' ? $label : 'record').' should I use? Reply with its ID or name.'
                    : 'What should the '.$label.' be?';
            }

            return [implode("\n", $lines), $analysis->missingFields];
        }
        if (in_array('email', $fields, true) && in_array('mobile', $fields, true)) {
            $name = (string) ($analysis->parameters['name'] ?? 'the guest');
            $lines[] = 'What email address and mobile number should we use for '.$name.'?';
            $fields = array_values(array_diff($fields, ['email', 'mobile']));
        }
        $labels = [
            'name' => 'What is the guest\'s full name?',
            'email' => 'What email address should we use?',
            'mobile' => 'What mobile number should we use?',
            'arrival' => 'What is the arrival date? Check-in is 14:00.',
            'departure' => 'What is the departure date? Check-out is 12:00.',
            'guests' => 'How many guests?',
            'reference' => 'Which booking reference should I use?',
        ];
        foreach ($fields as $field) {
            $lines[] = $labels[$field] ?? 'Please provide '.$field.'.';
        }

        return [implode(' ', $lines), $analysis->missingFields];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function operationMap(Tenant $tenant): array
    {
        $map = [];
        $rows = TenantOperation::query()->where('tenant_id', $tenant->id)->where('enabled', true)->get();
        foreach ($rows as $row) {
            $inRegistry = $this->registry->has($row->operation_name);
            $discovered = is_string($row->mcp_tool) && $row->mcp_tool !== '';
            if (! $inRegistry && ! $discovered) {
                continue;
            }
            $definition = $inRegistry ? $this->registry->get($row->operation_name) : null;
            $risk = $this->higherRisk($definition->risk ?? (string) $row->risk_level, (string) $row->risk_level);
            $readOnly = $definition->readOnly ?? (bool) $row->read_only;
            $map[$row->operation_name] = [
                'required' => $definition->requiredFields ?? ($row->required_fields ?? []),
                'risk' => $risk,
                'read_only' => $readOnly,
                'approval_required' => ($definition->approvalRequired ?? false) || (bool) $row->approval_required || in_array($risk, ['high', 'critical'], true),
                'description' => (string) ($row->description ?: ($definition->description ?? '')),
                'input_schema' => $row->input_schema ?? ($definition->inputSchema ?? ['type' => 'object']),
                'mcp_tool' => $row->mcp_tool,
            ];
        }

        return $map;
    }

    /**
     * Deterministic discovered reads can auto-run. Booking aliases keep the existing confidence path.
     *
     * @param  array<string, mixed>  $operations
     * @return array<string, mixed>
     */
    private function confidenceContext(AnalysisResult $analysis, array $operations): array
    {
        $readOnly = (bool) ($operations[$analysis->intent]['read_only'] ?? false);
        if ($analysis->supported && $readOnly && ! str_starts_with($analysis->intent, 'booking.')) {
            return [
                'knowledge_quality' => 0.95,
                'entity_match' => 0.95,
                'data_freshness' => 0.95,
            ];
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function meta(Tenant $tenant, string $intent): ?array
    {
        $map = $this->operationMap($tenant);

        return $map[$intent] ?? null;
    }

    private function higherRisk(string $left, string $right): string
    {
        $rank = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

        return ($rank[$left] ?? 4) >= ($rank[$right] ?? 4) ? $left : $right;
    }

    private function storeExecution(AiOperationRequest $request, OperationResult $result, bool $verified): void
    {
        $execution = new AiOperationExecution;
        $execution->operation_request_id = $request->id;
        $execution->tenant_id = $request->tenant_id;
        $execution->connector_id = $request->tenant->connector?->id;
        $execution->external_operation_id = is_string($result->data['booking_id'] ?? null) ? $result->data['booking_id'] : $request->id;
        $execution->request_fingerprint = $request->parameter_hash;
        $execution->status = $result->success ? 'completed' : 'failed';
        $execution->response_data = $result->toArray();
        $execution->error_code = $result->errorCode;
        $execution->executed_at = now();
        $execution->verified_at = $verified ? now() : null;
        $execution->save();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function readSummary(string $intent, array $result): string
    {
        if ($intent === 'booking.check_availability') {
            return ($result['available'] ?? false)
                ? 'The retreat is available. '.$result['availability'].' Quote '.$result['calculated'].'.'
                : 'The retreat is not available. '.$result['availability'];
        }
        if ($intent === 'booking.get') {
            return 'Booking '.($result['short_reference'] ?? $result['reference'] ?? '').' is '.($result['status'] ?? 'loaded').'.';
        }
        return $this->formatter->format($intent, $result);
    }

    /**
     * @param  array<string, mixed>  $operations
     */
    private function isDiscovered(string $intent, array $operations): bool
    {
        return isset($operations[$intent]) && ! str_starts_with($intent, 'booking.');
    }

    /**
     * Recent successful reads in this conversation, newest first, so follow-ups can refer to them.
     *
     * @param  array<string, mixed>  $operations
     * @return list<array{operation: string, parameters: array<string, mixed>, result: array<array-key, mixed>}>
     */
    private function readHistory(AiConversation $conversation, AiOperationRequest $draft, array $operations): array
    {
        $readable = array_keys(array_filter(
            $operations,
            fn (array $meta, $name): bool => ($meta['read_only'] ?? false) === true && $this->isDiscovered((string) $name, $operations),
            ARRAY_FILTER_USE_BOTH,
        ));
        if ($readable === []) {
            return [];
        }

        $requests = $conversation->operations()
            ->where('tenant_id', $conversation->tenant_id)
            ->where(fn ($query) => $query->where('status', 'completed')->orWhere('id', $draft->id))
            ->with(['steps', 'executions'])
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        $history = [];
        foreach ($requests as $request) {
            foreach ($request->executions as $execution) {
                $data = $execution->response_data['data'] ?? null;
                if (in_array($request->intent, $readable, true) && is_array($data)) {
                    $history[] = ['operation' => (string) $request->intent, 'parameters' => $request->parameters ?? [], 'result' => $data];
                }
            }
            // Later steps (the answer) come before earlier lookup steps.
            foreach ($request->steps->reverse() as $step) {
                if ($step->status === 'completed' && in_array($step->operation_name, $readable, true) && is_array($step->result)) {
                    $history[] = ['operation' => (string) $step->operation_name, 'parameters' => $step->parameters ?? [], 'result' => $step->result];
                }
            }
        }

        return $history;
    }

    /**
     * Helper read that finds the record an instruction refers to. It passes the same policy gate as any read.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $operations
     * @return array<array-key, mixed>|null
     */
    private function lookup(AiOperationRequest $draft, AiConversation $conversation, Admin $admin, string $operation, array $parameters, array $operations): ?array
    {
        $meta = $operations[$operation] ?? null;
        if ($meta === null || ($meta['read_only'] ?? false) !== true || ! $conversation->tenant->hasValidMcpChannel()) {
            return null;
        }
        $probe = new AnalysisResult($operation, $parameters, [], [], [$operation], false, true, true, false, false, true);
        $score = $this->confidence->evaluate($probe, $this->confidenceContext($probe, $operations));
        $agent = $draft->agent_id ? Agent::query()->with(['organization', 'tenant', 'toolAssignments'])->find($draft->agent_id) : null;
        $decision = $this->policy->decide($admin, $conversation->tenant, $probe, $meta, $score, $agent);
        if (! ($decision['authorized'] ?? false) || ! ($decision['auto_execute_read'] ?? false)) {
            return null;
        }

        $result = $this->runRead($draft, $admin, $operation, $parameters);

        return ($result['success'] ?? false) === true ? $result : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function describeRead(AiConversation $conversation, string $intent, array $result, string $requestId): void
    {
        $summary = $this->readSummary($intent, $result);
        $this->say($conversation, 'assistant', 'execution_result', $summary, ['kind' => 'read', 'operation' => $intent, 'result' => $result, 'operation_request_id' => $requestId]);
    }

    private function describeResult(AiConversation $conversation, OperationResult $result, bool $reconciled, string $intent): void
    {
        $short = (string) ($result->data['short_reference'] ?? '');
        if (! str_starts_with($intent, 'booking.') || ($short === '' && ! isset($result->data['booking_id']))) {
            $message = is_string($result->data['message'] ?? null) ? trim($result->data['message']) : '';
            $text = $reconciled
                ? 'The earlier request had already been saved. I did not run it again.'
                : ($message !== '' ? $message : 'The business unit confirmed the operation.');
        } else {
            $text = $reconciled
                ? 'The earlier request had already been saved. Reference '.$short.'. I did not create a second booking.'
                : 'The business unit confirmed the booking. Reference '.$short.'. Status: '.($result->data['status'] ?? 'pending').'. Total '.($result->data['total'] ?? '').'.';
        }
        $this->say($conversation, 'assistant', 'execution_result', trim($text), [
            'kind' => 'executed',
            'operation' => $intent,
            'result' => $result->data,
            'reconciled' => $reconciled,
        ]);
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function say(AiConversation $conversation, string $role, string $type, string $content, array $structured = []): void
    {
        $message = new AiMessage;
        $message->conversation_id = $conversation->id;
        $message->tenant_id = $conversation->tenant_id;
        $message->role = $role;
        $message->message_type = $type;
        $message->content = $content;
        $message->structured_content = $structured === [] ? null : $structured;
        $message->save();
        $conversation->touch();
    }
}
