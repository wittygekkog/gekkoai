<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AgentStoreRequest;
use App\Http\Requests\Admin\AgentUpdateRequest;
use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentSchedule;
use App\Models\AgentTask;
use App\Models\AgentTemplate;
use App\Models\AgentVersion;
use App\Models\AiKnowledgeDocument;
use App\Models\Organization;
use App\Services\AccessService;
use App\Services\Agents\AgentPlaygroundService;
use App\Services\Agents\AgentScheduleRunner;
use App\Services\Agents\AgentService;
use App\Services\Agents\AgentTemplateService;
use App\Services\Connectors\OperationCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AgentController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly AgentService $agents,
        private readonly AgentTemplateService $templates,
        private readonly AgentPlaygroundService $playground,
        private readonly AgentScheduleRunner $scheduleRunner,
    ) {}

    public function index(Request $request): View
    {
        $admin = $request->user('admin');
        $q = trim((string) $request->query('q', ''));
        $status = trim((string) $request->query('status', ''));
        $tenantIds = $this->access->tenantsFor($admin)->pluck('id');

        $items = Agent::query()
            ->with(['tenant', 'template', 'organization'])
            ->where(function ($query) use ($admin, $tenantIds): void {
                $query->whereIn('tenant_id', $tenantIds);
                if ($admin->isSuperAdmin() || $admin->access_scope === 'platform') {
                    $query->orWhereNull('tenant_id');
                }
            })
            ->when($q !== '', fn ($query) => $query->where(function ($inner) use ($q): void {
                $inner->where('name', 'like', '%'.$q.'%')->orWhere('slug', 'like', '%'.$q.'%');
            }))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate(150)
            ->withQueryString();

        return view('admin.agents.index', compact('items', 'q', 'status'));
    }

    public function create(Request $request): View
    {
        $this->authorize('create', Agent::class);
        $admin = $request->user('admin');

        return view('admin.agents.form', [
            'agent' => new Agent([
                'autonomy_level' => Agent::AUTONOMY_OBSERVER,
                'timezone' => 'Asia/Manila',
                'primary_language' => 'en',
                'priority' => 100,
                'status' => Agent::STATUS_DRAFT,
            ]),
            'tenants' => $this->access->selectableTenantsFor($admin),
            'templates' => AgentTemplate::query()->where('status', 'active')->orderBy('name')->get(),
            'organizations' => Organization::query()->where('status', 'active')->orderBy('name')->get(),
            'supervisors' => Admin::query()->where('status', 1)->orderBy('name')->get(['id', 'name', 'username']),
        ]);
    }

    public function store(AgentStoreRequest $request): RedirectResponse
    {
        $this->authorize('create', Agent::class);
        $data = $request->validated();
        $organization = ! empty($data['organization_id'])
            ? Organization::query()->findOrFail($data['organization_id'])
            : Organization::query()->where('slug', 'wittygekko')->firstOrFail();

        $agent = $this->agents->create($request->user('admin'), $organization, $data);
        $this->storeAvatar($request, $agent);

        return redirect()->route('admin.agents.show', $agent)->with('success', 'Agent created as draft. Activate it when configuration is reviewed.');
    }

    public function show(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $agent->load(['tenant', 'template', 'templateVersion', 'organization', 'toolAssignments', 'permissions', 'humanSupervisor', 'manager']);

        return view('admin.agents.show', compact('agent'));
    }

    public function edit(Request $request, Agent $agent): View
    {
        $this->authorize('update', $agent);

        return view('admin.agents.form', [
            'agent' => $agent,
            'tenants' => $this->access->selectableTenantsFor($request->user('admin')),
            'templates' => AgentTemplate::query()->where('status', 'active')->orderBy('name')->get(),
            'organizations' => Organization::query()->where('status', 'active')->orderBy('name')->get(),
            'supervisors' => Admin::query()->where('status', 1)->orderBy('name')->get(['id', 'name', 'username']),
        ]);
    }

    public function update(AgentUpdateRequest $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->agents->update($request->user('admin'), $agent, $request->validated());
        $this->storeAvatar($request, $agent);

        return redirect()->route('admin.agents.show', $agent)->with('success', 'Agent configuration saved. A new version snapshot was recorded.');
    }

    public function configuration(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $agent->load('versions.creator');

        return view('admin.agents.configuration', compact('agent'));
    }

    public function permissions(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $assigned = $agent->permissions()->pluck('permission_key')->all();

        return view('admin.agents.permissions', [
            'agent' => $agent,
            'assigned' => $assigned,
            'catalog' => [
                'ai.chat.use', 'ai.operations.execute', 'ai.operations.approve',
                'ai.memory.review', 'ai.agents.view', 'booking.create', 'booking.update',
                'booking.cancel', 'booking.check_availability', 'report.generate',
            ],
        ]);
    }

    public function updatePermissions(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $keys = $request->validate([
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'max:120'],
        ])['permissions'] ?? [];
        $this->agents->syncPermissions($request->user('admin'), $agent, $keys);

        return back()->with('success', 'Agent permissions updated.');
    }

    public function tools(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $assigned = $agent->toolAssignments()->pluck('tool_slug')->all();
        $catalog = collect(OperationCatalog::definitions())->map(fn ($d) => [
            'name' => $d->name,
            'risk' => $d->risk,
            'description' => $d->description,
        ]);
        if (is_string($agent->tenant_id) && $agent->tenant_id !== '') {
            $discovered = \App\Models\TenantOperation::query()
                ->where('tenant_id', $agent->tenant_id)
                ->where('enabled', true)
                ->where('source', 'mcp')
                ->orderBy('operation_name')
                ->get()
                ->map(fn ($operation) => [
                    'name' => $operation->operation_name,
                    'risk' => $operation->risk_level,
                    'description' => $operation->description,
                ]);
            $catalog = $catalog->concat($discovered)->unique('name')->values();
        }

        return view('admin.agents.tools', compact('agent', 'assigned', 'catalog'));
    }

    public function updateTools(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $tools = $request->validate([
            'tools' => ['nullable', 'array'],
            'tools.*' => ['string', 'max:120'],
        ])['tools'] ?? [];
        $this->agents->syncTools($request->user('admin'), $agent, $tools);

        return back()->with('success', 'Agent tools updated.');
    }

    public function knowledge(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $documents = AiKnowledgeDocument::query()
            ->when($agent->tenant_id, fn ($q) => $q->where('tenant_id', $agent->tenant_id))
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get();
        $assigned = $agent->knowledgeDocuments()->pluck('ai_knowledge_documents.id')->all();

        return view('admin.agents.knowledge', compact('agent', 'documents', 'assigned'));
    }

    public function updateKnowledge(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $ids = $request->validate([
            'documents' => ['nullable', 'array'],
            'documents.*' => ['uuid', 'exists:ai_knowledge_documents,id'],
        ])['documents'] ?? [];
        $this->agents->syncKnowledge($request->user('admin'), $agent, $ids);

        return back()->with('success', 'Agent knowledge assignments updated.');
    }

    public function schedules(Agent $agent): View
    {
        $this->authorize('view', $agent);
        $schedules = AgentSchedule::query()
            ->where('agent_id', $agent->id)
            ->withCount('runs')
            ->orderByDesc('created_at')
            ->paginate(150);

        return view('admin.agents.schedules', compact('agent', 'schedules'));
    }

    public function storeSchedule(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        if ($agent->tenant_id === null) {
            return back()->with('error', 'Schedules require an agent bound to an SBU.');
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'cron_expression' => ['required', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'objective' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $schedule = new AgentSchedule;
        $schedule->organization_id = $agent->organization_id;
        $schedule->tenant_id = $agent->tenant_id;
        $schedule->agent_id = $agent->id;
        $schedule->name = $data['name'];
        $schedule->slug = Str::slug($data['name']).'-'.Str::lower(Str::random(4));
        $schedule->schedule_type = 'cron';
        $schedule->cron_expression = $data['cron_expression'];
        $schedule->timezone = $data['timezone'] ?: 'Asia/Manila';
        $schedule->task_template = ['objective' => $data['objective'] ?? $data['name']];
        $schedule->overlap_policy = 'skip';
        // New schedules stay inactive until explicitly enabled.
        $schedule->is_active = false;
        $schedule->created_by = $request->user('admin')->id;
        $schedule->next_run_at = $this->scheduleRunner->nextOccurrence($schedule, CarbonImmutable::now('UTC'));
        $schedule->save();

        return back()->with('success', 'Schedule created (inactive). Activate it when ready.');
    }

    public function toggleSchedule(Request $request, Agent $agent, AgentSchedule $schedule): RedirectResponse
    {
        $this->authorize('update', $agent);
        abort_unless($schedule->agent_id === $agent->id, 404);
        if (getSetting('agent-schedules-enabled', '0') !== '1' && ! $schedule->is_active) {
            return back()->with('error', 'Enable agent-schedules-enabled in Settings before activating schedules.');
        }
        $schedule->is_active = ! $schedule->is_active;
        if ($schedule->is_active && $schedule->next_run_at === null) {
            $schedule->next_run_at = $this->scheduleRunner->nextOccurrence($schedule, CarbonImmutable::now('UTC'));
        }
        $schedule->save();

        return back()->with('success', $schedule->is_active ? 'Schedule activated.' : 'Schedule deactivated.');
    }

    public function tasks(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);
        $items = AgentTask::query()
            ->where('assigned_agent_id', $agent->id)
            ->orderByDesc('created_at')
            ->paginate(150);

        return view('admin.agents.tasks', compact('agent', 'items'));
    }

    public function conversations(Agent $agent): View
    {
        $this->authorize('view', $agent);
        $items = $agent->conversations()->orderByDesc('updated_at')->paginate(150);

        return view('admin.agents.conversations', compact('agent', 'items'));
    }

    public function performance(Agent $agent): View
    {
        $this->authorize('view', $agent);

        return view('admin.agents.placeholder', [
            'agent' => $agent,
            'title' => 'Performance',
            'message' => 'Agent performance analytics ship in Phase 6.',
        ]);
    }

    public function logs(Agent $agent): View
    {
        $this->authorize('view', $agent);
        $items = $agent->operations()->orderByDesc('created_at')->paginate(150);

        return view('admin.agents.logs', compact('agent', 'items'));
    }

    public function test(Agent $agent): View
    {
        $this->authorize('view', $agent);

        return view('admin.agents.playground', [
            'agent' => $agent,
            'result' => null,
        ]);
    }

    public function runTest(Request $request, Agent $agent): View|RedirectResponse
    {
        $this->authorize('view', $agent);
        $data = $request->validate([
            'instruction' => ['required', 'string', 'max:4000'],
            'mode' => ['required', 'in:MOCK,DRY_RUN,SANDBOX,LIVE'],
        ]);

        try {
            $result = $this->playground->run(
                $request->user('admin'),
                $agent,
                $data['instruction'],
                $data['mode'],
            );
        } catch (\Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return view('admin.agents.playground', compact('agent', 'result'));
    }

    public function activate(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->agents->setStatus($request->user('admin'), $agent, Agent::STATUS_ACTIVE);

        return back()->with('success', 'Agent activated.');
    }

    public function pause(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->agents->setStatus($request->user('admin'), $agent, Agent::STATUS_PAUSED);

        return back()->with('success', 'Agent paused. New executions are blocked.');
    }

    public function resume(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->agents->setStatus($request->user('admin'), $agent, Agent::STATUS_ACTIVE);

        return back()->with('success', 'Agent resumed.');
    }

    public function disable(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:2000']])['reason'] ?? null;
        $this->agents->setStatus($request->user('admin'), $agent, Agent::STATUS_DISABLED, $reason);

        return back()->with('success', 'Agent disabled. New executions are blocked.');
    }

    public function emergencyStop(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:2000']])['reason'];
        $this->agents->emergencyStop($request->user('admin'), $agent, $reason);

        return back()->with('success', 'Emergency stop engaged.');
    }

    public function duplicate(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $copy = $this->agents->duplicate($request->user('admin'), $agent);

        return redirect()->route('admin.agents.edit', $copy)->with('success', 'Agent duplicated as draft.');
    }

    public function upgradeTemplate(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->templates->upgradeAgent($request->user('admin'), $agent);

        return back()->with('success', 'Agent upgraded to the latest template version. Review tools and permissions.');
    }

    public function restoreVersion(Request $request, Agent $agent, AgentVersion $version): RedirectResponse
    {
        $this->authorize('update', $agent);
        $this->agents->restoreVersion($request->user('admin'), $agent, $version);

        return redirect()->route('admin.agents.configuration', $agent)->with('success', 'Configuration restored from version '.$version->version.'.');
    }

    private function storeAvatar(Request $request, Agent $agent): void
    {
        if (! $request->hasFile('avatar')) {
            return;
        }
        $path = $request->file('avatar')->store('agents/avatars', 'public');
        $agent->avatar_path = $path;
        $agent->save();
    }
}
