<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConnectorUpdateRequest;
use App\Models\AiAuditLog;
use App\Models\AiEvaluationRun;
use App\Models\AiModelVersion;
use App\Models\TenantConnector;
use App\Services\AccessService;
use App\Services\Connectors\Mcp\McpChannel;
use App\Services\Connectors\Mcp\McpOperationAdapter;
use App\Services\Connectors\Mcp\McpOperationDiscovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;

class SystemController extends Controller
{
    public function __construct(
        private readonly AccessService $access,
        private readonly McpChannel $channel,
        private readonly McpOperationAdapter $adapter,
        private readonly McpOperationDiscovery $discovery,
    ) {}

    public function connectors(Request $request): View
    {
        $ids = $this->access->scopedTenantIds($request->user('admin'), $request->session()->get('selected_tenant_id'));
        $connectors = TenantConnector::query()->with('tenant')->whereIn('tenant_id', $ids)->orderBy('status')->get();

        return view('admin.system.connectors', compact('connectors'));
    }

    public function editConnector(Request $request, TenantConnector $connector): View
    {
        $this->access->assert($request->user('admin'), $connector->tenant, 'ai.connectors.manage');
        $connector->load('tenant');

        return view('admin.system.connector-form', [
            'connector' => $connector,
            'blockers' => $this->channel->selectionBlockers($connector),
            'hasToken' => $this->channel->token($connector) !== '',
        ]);
    }

    public function updateConnector(ConnectorUpdateRequest $request, TenantConnector $connector): RedirectResponse
    {
        $this->access->assert($request->user('admin'), $connector->tenant, 'ai.connectors.manage');
        $data = $request->validated();
        $connector->mode = McpChannel::MODE;
        $connector->authentication_type = McpChannel::AUTH;
        $connector->connector_version = 'mcp-1.0';
        $connector->base_url = rtrim((string) $data['base_url'], '/');
        $credentials = $connector->encrypted_credentials ?? [];
        if (filled($data['token'] ?? null)) {
            $credentials['token'] = trim((string) $data['token']);
        }
        $connector->encrypted_credentials = $credentials;
        $connector->status = McpChannel::STATUS_NOT_CONFIGURED;
        $connector->last_health_message = 'MCP settings saved. Run a health check before selecting this SBU.';
        $connector->save();

        return redirect()->route('admin.connectors.edit', $connector)->with('success', 'MCP channel saved. Run a health check next.');
    }

    public function health(Request $request, TenantConnector $connector): RedirectResponse
    {
        $this->access->assert($request->user('admin'), $connector->tenant, 'ai.connectors.manage');
        $connector->load('tenant');
        $connector->last_health_check_at = now();

        try {
            $tools = $this->adapter->probe($connector);
            $operations = $this->discovery->sync($connector);
            $connector->status = McpChannel::STATUS_READY;
            $connector->last_health_message = 'MCP channel is ready. '.count($tools).' tools listed. '.$operations.' operations enabled.';
        } catch (BusinessRuleException $exception) {
            $connector->status = $this->channel->isConfigured($connector)
                ? McpChannel::STATUS_UNHEALTHY
                : McpChannel::STATUS_NOT_CONFIGURED;
            $connector->last_health_message = $exception->getMessage();
        } catch (\Throwable) {
            $connector->status = McpChannel::STATUS_UNHEALTHY;
            $connector->last_health_message = 'The MCP channel could not be reached.';
        }
        $connector->save();

        return back()->with($connector->status === McpChannel::STATUS_READY ? 'success' : 'error', $connector->last_health_message);
    }

    public function models(): View
    {
        return view('admin.system.models', [
            'models' => AiModelVersion::query()->orderBy('purpose')->get(),
        ]);
    }

    public function storeModel(Request $request): RedirectResponse
    {
        abort_unless($request->user('admin')->isSuperAdmin(), 403);
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:80'],
            'model_name' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'in:intent,extraction,conversation,retrieval,planning,transcription'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
        ]);
        $model = new AiModelVersion;
        $model->provider = $data['provider'];
        $model->model_name = $data['model_name'];
        $model->purpose = $data['purpose'];
        $model->version = 'configured';
        $model->deployment_status = 'inactive';
        $model->configuration = [
            'base_url' => $data['base_url'] ?? null,
            'api_key' => $data['api_key'] ? Crypt::encryptString($data['api_key']) : null,
        ];
        $model->created_at = now();
        $model->save();

        return back()->with('success', 'Model configuration stored. It is inactive until an evaluation passes.');
    }

    public function confidence(): View
    {
        return view('admin.system.confidence', [
            'runs' => AiEvaluationRun::query()->latest('evaluated_at')->limit(20)->get(),
        ]);
    }

    public function audit(Request $request): View
    {
        $selected = $request->session()->get('selected_tenant_id');
        $ids = $this->access->scopedTenantIds($request->user('admin'), $selected);
        $logs = AiAuditLog::query()
            ->where(function ($query) use ($ids, $selected): void {
                $query->whereIn('tenant_id', $ids);
                if (! $this->access->isSpecificTenant($selected)) {
                    $query->orWhereNull('tenant_id');
                }
            })
            ->latest('created_at')
            ->paginate(150);

        return view('admin.system.audit', compact('logs'));
    }
}
