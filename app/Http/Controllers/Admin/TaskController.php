<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\IllegalTransitionException;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentTask;
use App\Services\AccessService;
use App\Services\Agents\AgentOrchestrator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class TaskController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly AgentOrchestrator $orchestrator,
    ) {}

    public function index(Request $request): View
    {
        return $this->listing($request, null, 'All tasks');
    }

    public function running(Request $request): View
    {
        return $this->listing($request, [AgentTask::STATUS_RUNNING, AgentTask::STATUS_QUEUED], 'Running tasks');
    }

    public function pending(Request $request): View
    {
        return $this->listing($request, [
            AgentTask::STATUS_PENDING,
            AgentTask::STATUS_WAITING_FOR_DEPENDENCY,
            AgentTask::STATUS_WAITING_FOR_CLARIFICATION,
            AgentTask::STATUS_WAITING_FOR_APPROVAL,
            AgentTask::STATUS_RETRYING,
        ], 'Pending tasks');
    }

    public function failed(Request $request): View
    {
        return $this->listing($request, [AgentTask::STATUS_FAILED], 'Failed tasks');
    }

    public function escalated(Request $request): View
    {
        return $this->listing($request, [AgentTask::STATUS_ESCALATED], 'Escalated tasks');
    }

    public function show(Request $request, AgentTask $task): View
    {
        $this->access->assert($request->user('admin'), $task->tenant, 'ai.audit.view');
        $task->load([
            'tenant', 'assignedAgent', 'requestingAgent', 'requestedByAdmin',
            'operationRequest', 'events', 'attempts', 'children.assignedAgent', 'dependencies.dependsOn',
        ]);

        return view('admin.tasks.show', compact('task'));
    }

    public function cancel(Request $request, AgentTask $task): RedirectResponse
    {
        try {
            $this->orchestrator->cancel(
                $task,
                $request->user('admin'),
                $request->validate(['reason' => ['nullable', 'string', 'max:2000']])['reason'] ?? 'Cancelled by administrator.',
            );
        } catch (RuntimeException|IllegalTransitionException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Task cancelled.');
    }

    public function retry(Request $request, AgentTask $task): RedirectResponse
    {
        try {
            $this->orchestrator->retry($task, $request->user('admin'));
        } catch (RuntimeException|IllegalTransitionException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Task queued for retry. Completed connector writes are not duplicated.');
    }

    public function escalate(Request $request, AgentTask $task): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:2000']])['reason'];
        try {
            $this->orchestrator->escalate($task, $request->user('admin'), $reason);
        } catch (RuntimeException|IllegalTransitionException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Task escalated.');
    }

    public function reassign(Request $request, AgentTask $task): RedirectResponse
    {
        $data = $request->validate(['agent_id' => ['required', 'uuid', 'exists:agents,id']]);
        $agent = Agent::query()->findOrFail($data['agent_id']);
        try {
            $this->orchestrator->reassign($task, $request->user('admin'), $agent);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Task reassigned.');
    }

    /**
     * @param  list<string>|null  $statuses
     */
    private function listing(Request $request, ?array $statuses, string $heading): View
    {
        $admin = $request->user('admin');
        $q = trim((string) $request->query('q', ''));
        $tenantIds = $this->access->scopedTenantIds($admin, session('selected_tenant_id'));

        $items = AgentTask::query()
            ->with(['tenant', 'assignedAgent'])
            ->whereIn('tenant_id', $tenantIds)
            ->when($statuses !== null, fn ($query) => $query->whereIn('status', $statuses))
            ->when($q !== '', function ($query) use ($q): void {
                $query->where(function ($inner) use ($q): void {
                    $inner->where('objective', 'like', '%'.$q.'%')
                        ->orWhere('correlation_id', 'like', '%'.$q.'%')
                        ->orWhere('idempotency_key', 'like', '%'.$q.'%');
                });
            })
            ->orderByDesc('created_at')
            ->paginate(150)
            ->withQueryString();

        return view('admin.tasks.index', [
            'items' => $items,
            'q' => $q,
            'heading' => $heading,
            'filter' => $statuses,
        ]);
    }
}
