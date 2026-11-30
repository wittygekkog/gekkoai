<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\IllegalTransitionException;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AgentTask;
use App\Models\Tenant;
use App\Services\AccessService;
use App\Services\Agents\AgentOrchestrator;
use App\Services\Mobile\PlatformPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Additive mobile/API task endpoints. Does not replace /operations.
 */
class TaskApiController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly AgentOrchestrator $orchestrator,
        private readonly PlatformPayload $payload,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! agentsEnabled()) {
            return $this->ok('Agent tasks are disabled.', ['tasks' => []]);
        }

        $ids = $this->access->tenantsFor($this->admin($request))->pluck('id');
        $status = trim((string) $request->query('status', ''));
        $rows = AgentTask::query()
            ->with(['tenant', 'assignedAgent'])
            ->whereIn('tenant_id', $ids)
            ->when($status !== '', fn ($q) => $q->where('status', strtoupper($status)))
            ->orderByDesc('created_at')
            ->paginate(50)
            ->through(fn (AgentTask $task): array => $this->payload->task($task));

        return $this->ok('Tasks loaded.', ['tasks' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! agentsEnabled()) {
            abort(403, 'Agent management is disabled.');
        }

        $data = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'objective' => ['required', 'string', 'max:5000'],
            'agent_id' => ['nullable', 'uuid', 'exists:agents,id'],
            'priority' => ['nullable', 'in:low,normal,high,critical'],
            'idempotency_key' => ['nullable', 'string', 'max:191'],
            'queue' => ['nullable', 'boolean'],
            'input' => ['nullable', 'array'],
        ]);

        $tenant = $this->tenant($request, $data['tenant_id']);
        $admin = $this->admin($request);
        $agent = null;
        if (! empty($data['agent_id'])) {
            $agent = \App\Models\Agent::query()->findOrFail($data['agent_id']);
        }

        try {
            $task = $this->orchestrator->createUserTask(
                $tenant,
                $admin,
                $data['objective'],
                array_merge($data['input'] ?? [], ['execute_pipeline' => false]),
                null,
                $agent,
                $data['idempotency_key'] ?? null,
                $data['priority'] ?? 'normal',
            );
            if (($data['queue'] ?? true) === true) {
                $task = $this->orchestrator->queue($task, $admin);
            }
        } catch (RuntimeException $exception) {
            abort(422, $exception->getMessage());
        }

        return $this->ok('Task created.', ['task' => $this->payload->task($task->fresh(['tenant', 'assignedAgent']))], 201);
    }

    public function show(Request $request, AgentTask $task): JsonResponse
    {
        $this->guard($request, $task);

        return $this->ok('Task loaded.', [
            'task' => $this->payload->task($task->load(['tenant', 'assignedAgent', 'events', 'attempts', 'children'])),
        ]);
    }

    public function cancel(Request $request, AgentTask $task): JsonResponse
    {
        $this->guard($request, $task, 'ai.operations.execute');
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:2000']])['reason'] ?? 'Cancelled from API.';
        try {
            $task = $this->orchestrator->cancel($task, $this->admin($request), $reason);
        } catch (RuntimeException|IllegalTransitionException $exception) {
            abort(422, $exception->getMessage());
        }

        return $this->ok('Task cancelled.', ['task' => $this->payload->task($task)]);
    }

    public function retry(Request $request, AgentTask $task): JsonResponse
    {
        $this->guard($request, $task, 'ai.operations.retry');
        try {
            $task = $this->orchestrator->retry($task, $this->admin($request));
        } catch (RuntimeException|IllegalTransitionException $exception) {
            abort(422, $exception->getMessage());
        }

        return $this->ok('Task retry queued.', ['task' => $this->payload->task($task)]);
    }

    private function guard(Request $request, AgentTask $task, string $permission = 'ai.audit.view'): void
    {
        $this->access->assert($this->admin($request), $task->tenant, $permission);
    }

    private function tenant(Request $request, string $id): Tenant
    {
        $tenant = $this->access->tenantsFor($this->admin($request))->firstWhere('id', $id);
        if (! $tenant instanceof Tenant) {
            abort(403, 'You do not have access to this business unit.');
        }

        return $tenant;
    }

    private function admin(Request $request): Admin
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ok(string $message, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
