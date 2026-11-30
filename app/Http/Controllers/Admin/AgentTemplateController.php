<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AgentTemplateRequest;
use App\Models\AgentTemplate;
use App\Services\Agents\AgentTemplateService;
use App\Services\Connectors\OperationCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AgentTemplateController extends Controller
{
    public function __construct(private readonly AgentTemplateService $templates) {}

    public function index(Request $request): View
    {
        abort_unless($request->user('admin')->isSuperAdmin() || $request->user('admin')->access_scope === 'platform', 403);
        $q = trim((string) $request->query('q', ''));
        $items = AgentTemplate::query()
            ->with('versions')
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->orderBy('name')
            ->paginate(150)
            ->withQueryString();

        return view('admin.agent-templates.index', compact('items', 'q'));
    }

    public function create(Request $request): View
    {
        abort_unless($request->user('admin')->isSuperAdmin() || $request->user('admin')->access_scope === 'platform', 403);

        return view('admin.agent-templates.form', [
            'template' => new AgentTemplate([
                'default_autonomy_level' => 1,
                'status' => 'active',
            ]),
            'version' => null,
            'catalog' => OperationCatalog::definitions(),
        ]);
    }

    public function store(AgentTemplateRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $template = $this->templates->create($request->user('admin'), null, $data);

        return redirect()->route('admin.agent-templates.edit', $template)
            ->with('success', 'Template created. Publishing edits creates a new version without changing production agents.');
    }

    public function edit(Request $request, AgentTemplate $template): View
    {
        abort_unless($request->user('admin')->isSuperAdmin() || $request->user('admin')->access_scope === 'platform', 403);
        $template->load('versions');
        $version = $template->versions()->where('version', $template->current_version)->first();

        return view('admin.agent-templates.form', [
            'template' => $template,
            'version' => $version,
            'catalog' => OperationCatalog::definitions(),
        ]);
    }

    public function update(AgentTemplateRequest $request, AgentTemplate $template): RedirectResponse
    {
        $this->templates->publishVersion($request->user('admin'), $template, $request->validated());

        return redirect()->route('admin.agent-templates.edit', $template)
            ->with('success', 'New template version published. Existing agents keep their pinned version until upgraded.');
    }
}
