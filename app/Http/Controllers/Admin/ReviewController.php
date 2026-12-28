<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\IllegalTransitionException;
use App\Http\Controllers\Controller;
use App\Models\AiApproval;
use App\Models\AiEscalation;
use App\Models\AiOperationRequest;
use App\Services\AccessService;
use App\Services\Agents\ApprovalWorkflowService;
use App\Services\Operations\InstructionPipeline;
use App\Services\Operations\OperationStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReviewController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly InstructionPipeline $pipeline,
        private readonly OperationStateMachine $states,
        private readonly ApprovalWorkflowService $approvalWorkflow,
    ) {}

    public function operations(Request $request): View
    {
        $ids = $this->access->scopedTenantIds($request->user('admin'), $request->session()->get('selected_tenant_id'));
        $status = (string) $request->query('status', '');
        $operations = AiOperationRequest::query()
            ->with('tenant')
            ->whereIn('tenant_id', $ids)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(150)
            ->withQueryString();

        return view('admin.operations.index', compact('operations', 'status'));
    }

    public function showOperation(Request $request, AiOperationRequest $operation): View
    {
        $this->access->assert($request->user('admin'), $operation->tenant, 'tenants.view');
        $operation->load(['steps', 'executions', 'history', 'approvals', 'clarifications', 'escalations', 'tenant']);

        return view('admin.operations.show', compact('operation'));
    }

    public function reconcile(Request $request, AiOperationRequest $operation): RedirectResponse|JsonResponse
    {
        $this->access->assert($request->user('admin'), $operation->tenant, 'ai.operations.retry');
        $this->pipeline->reconcile($operation, $request->user('admin'));

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Reconciliation finished.',
                'data' => [],
            ]);
        }

        return back()->with('success', 'Reconciliation finished.');
    }

    public function cancel(Request $request, AiOperationRequest $operation): RedirectResponse
    {
        $this->access->assert($request->user('admin'), $operation->tenant, 'ai.chat.use');
        try {
            $this->states->transition($operation, 'cancelled', 'Cancelled by '.$request->user('admin')->username.'.', $request->user('admin'));
        } catch (IllegalTransitionException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Operation cancelled.');
    }

    public function approvals(Request $request): View
    {
        $ids = $this->access->scopedTenantIds($request->user('admin'), $request->session()->get('selected_tenant_id'));
        $tab = (string) $request->query('tab', 'pending');
        if (! in_array($tab, ['pending', 'history'], true)) {
            $tab = 'pending';
        }

        $query = AiApproval::query()
            ->with(['operation.tenant', 'steps'])
            ->whereIn('tenant_id', $ids);

        if ($tab === 'pending') {
            $query->where('status', 'pending');
        } else {
            $query->where('status', '!=', 'pending');
        }

        $approvals = $query->latest()->paginate(150)->withQueryString();

        return view('admin.reviews.approvals', compact('approvals', 'tab'));
    }

    public function showApproval(Request $request, AiApproval $approval): View
    {
        $this->access->assert($request->user('admin'), $approval->tenant, 'ai.operations.approve');
        $this->approvalWorkflow->ensureSteps($approval);
        $approval->load(['operation.tenant', 'steps', 'task']);

        return view('admin.reviews.approval-show', compact('approval'));
    }

    public function approve(Request $request, AiApproval $approval): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        try {
            $this->pipeline->approve($approval, $request->user('admin'), $data['reason'] ?? null);
        } catch (HttpException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'data' => [],
                ], $exception->getStatusCode());
            }

            return back()->with('error', $exception->getMessage());
        }

        $fresh = $approval->fresh();
        $message = ($fresh && $fresh->status === 'pending')
            ? 'Step approved. Additional approval steps are still required.'
            : 'Approved. The connector has run the operation.';
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => [],
            ]);
        }

        return back()->with('success', $message);
    }

    public function reject(Request $request, AiApproval $approval): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        try {
            $this->pipeline->reject($approval, $request->user('admin'), $data['reason']);
        } catch (HttpException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'data' => [],
                ], $exception->getStatusCode());
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Approval rejected.',
                'data' => [],
            ]);
        }

        return back()->with('success', 'Approval rejected.');
    }

    public function escalations(Request $request): View
    {
        $ids = $this->access->scopedTenantIds($request->user('admin'), $request->session()->get('selected_tenant_id'));
        $escalations = AiEscalation::query()
            ->with(['tenant', 'assignee', 'backupAssignee'])
            ->whereIn('tenant_id', $ids)
            ->latest()
            ->paginate(150);

        return view('admin.reviews.escalations', compact('escalations'));
    }

    public function resolveEscalation(Request $request, AiEscalation $escalation): RedirectResponse
    {
        $this->access->assert($request->user('admin'), $escalation->tenant, 'ai.escalations.resolve');
        $data = $request->validate([
            'resolution' => ['required', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'uuid'],
            'backup_assignee_id' => ['nullable', 'uuid'],
            'sla_due_at' => ['nullable', 'date'],
            'department' => ['nullable', 'string', 'max:80'],
        ]);
        $escalation->status = 'resolved';
        $escalation->resolution = $data['resolution'];
        $escalation->resolved_by = $request->user('admin')->id;
        if (array_key_exists('assigned_to', $data) && $data['assigned_to']) {
            $escalation->assigned_to = $data['assigned_to'];
        }
        if (array_key_exists('backup_assignee_id', $data)) {
            $escalation->backup_assignee_id = $data['backup_assignee_id'];
        }
        if (! empty($data['sla_due_at'])) {
            $escalation->sla_due_at = $data['sla_due_at'];
        }
        if (array_key_exists('department', $data)) {
            $escalation->department = $data['department'];
        }
        $escalation->save();

        return back()->with('success', 'Escalation resolved.');
    }
}
