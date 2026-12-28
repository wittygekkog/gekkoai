<?php

use App\Http\Controllers\Admin\AccessController;
use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\AgentTemplateController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeployController;
use App\Http\Controllers\Admin\EmergencyControlController;
use App\Http\Controllers\Admin\KnowledgeController;
use App\Http\Controllers\Admin\LogicController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\ObjectiveController;
use App\Http\Controllers\Admin\PasswordController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\TaskController;
use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Admin\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth('admin')->check() ? 'admin.dashboard' : 'admin.login');
});

Route::middleware('guest:admin')->group(function (): void {
    Route::get('/admin/login', [LoginController::class, 'create'])->name('admin.login');
    Route::post('/admin/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('admin.login.store');
});

Route::post('/github/deploy', [DeployController::class, 'webhook'])->name('github.deploy.webhook');

Route::middleware(['auth:admin', 'admin.active'])->group(function (): void {
    Route::post('/admin/logout', [LoginController::class, 'destroy'])->name('admin.logout');
    Route::get('/admin/password', [PasswordController::class, 'edit'])->name('admin.password.edit');
    Route::post('/admin/password', [PasswordController::class, 'update'])->name('admin.password.update');
});

Route::middleware(['auth:admin', 'admin.active', 'password.changed'])->group(function (): void {
    Route::get('/admin', [DashboardController::class, 'index'])->name('admin.dashboard');
    Route::post('/admin/tenant', [DashboardController::class, 'switchTenant'])->name('admin.tenant.switch');

    Route::get('/admin/workspace', [WorkspaceController::class, 'index'])->name('admin.workspace.index');
    Route::post('/admin/workspace', [WorkspaceController::class, 'start'])->name('admin.workspace.start');
    Route::get('/admin/workspace/{conversation}', [WorkspaceController::class, 'show'])->name('admin.workspace.show');
    Route::post('/admin/workspace/{conversation}/messages', [WorkspaceController::class, 'message'])->middleware('throttle:ai')->name('admin.workspace.message');
    Route::post('/admin/workspace/{conversation}/audio', [WorkspaceController::class, 'audio'])->middleware('throttle:ai')->name('admin.workspace.audio');
    Route::post('/admin/workspace/{conversation}/transcript', [WorkspaceController::class, 'confirmTranscript'])->name('admin.workspace.transcript');

    Route::get('/admin/conversations', [WorkspaceController::class, 'conversations'])->name('admin.conversations.index');
    Route::get('/admin/objective', [ObjectiveController::class, 'index'])->name('admin.objective.index');
    Route::post('/admin/objective/chat', [ObjectiveController::class, 'chat'])->middleware('throttle:ai')->name('admin.objective.chat');
    Route::post('/admin/objective', [ObjectiveController::class, 'store'])->name('admin.objective.store');
    Route::patch('/admin/objective/{objective}', [ObjectiveController::class, 'update'])->name('admin.objective.update');

    Route::get('/admin/logic', [LogicController::class, 'index'])->name('admin.logic.index');
    Route::post('/admin/logic/chat', [LogicController::class, 'chat'])->middleware('throttle:ai')->name('admin.logic.chat');
    Route::post('/admin/logic', [LogicController::class, 'store'])->name('admin.logic.store');
    Route::patch('/admin/logic/{rule}', [LogicController::class, 'update'])->name('admin.logic.update');
    Route::get('/admin/operations', [ReviewController::class, 'operations'])->name('admin.operations.index');
    Route::get('/admin/operations/{operation}', [ReviewController::class, 'showOperation'])->name('admin.operations.show');
    Route::post('/admin/operations/{operation}/reconcile', [ReviewController::class, 'reconcile'])->name('admin.operations.reconcile');
    Route::post('/admin/operations/{operation}/cancel', [ReviewController::class, 'cancel'])->name('admin.operations.cancel');

    Route::get('/admin/approvals', [ReviewController::class, 'approvals'])->name('admin.approvals.index');
    Route::get('/admin/approvals/{approval}', [ReviewController::class, 'showApproval'])->name('admin.approvals.show');
    Route::post('/admin/approvals/{approval}/approve', [ReviewController::class, 'approve'])->name('admin.approvals.approve');
    Route::post('/admin/approvals/{approval}/reject', [ReviewController::class, 'reject'])->name('admin.approvals.reject');

    Route::get('/admin/escalations', [ReviewController::class, 'escalations'])->name('admin.escalations.index');
    Route::post('/admin/escalations/{escalation}/resolve', [ReviewController::class, 'resolveEscalation'])->name('admin.escalations.resolve');

    Route::get('/admin/emergency', [EmergencyControlController::class, 'index'])->name('admin.emergency.index');
    Route::post('/admin/emergency', [EmergencyControlController::class, 'store'])->name('admin.emergency.store');
    Route::post('/admin/emergency/{control}/clear', [EmergencyControlController::class, 'clear'])->name('admin.emergency.clear');

    Route::get('/admin/tenants', [TenantController::class, 'index'])->name('admin.tenants.index');
    Route::get('/admin/tenants/create', [TenantController::class, 'create'])->name('admin.tenants.create');
    Route::post('/admin/tenants', [TenantController::class, 'store'])->name('admin.tenants.store');
    Route::get('/admin/tenants/{tenant}', [TenantController::class, 'show'])->name('admin.tenants.show');
    Route::get('/admin/tenants/{tenant}/edit', [TenantController::class, 'edit'])->name('admin.tenants.edit');
    Route::patch('/admin/tenants/{tenant}', [TenantController::class, 'update'])->name('admin.tenants.update');

    Route::get('/admin/connectors', [SystemController::class, 'connectors'])->name('admin.connectors.index');
    Route::get('/admin/connectors/{connector}/edit', [SystemController::class, 'editConnector'])->name('admin.connectors.edit');
    Route::patch('/admin/connectors/{connector}', [SystemController::class, 'updateConnector'])->name('admin.connectors.update');
    Route::post('/admin/connectors/{connector}/health', [SystemController::class, 'health'])->name('admin.connectors.health');
    Route::get('/admin/models', [SystemController::class, 'models'])->name('admin.models.index');
    Route::post('/admin/models', [SystemController::class, 'storeModel'])->name('admin.models.store');
    Route::get('/admin/knowledge', [KnowledgeController::class, 'index'])->name('admin.knowledge.index');
    Route::post('/admin/knowledge', [KnowledgeController::class, 'store'])->name('admin.knowledge.store');
    Route::patch('/admin/knowledge/{document}', [KnowledgeController::class, 'update'])->name('admin.knowledge.update');
    Route::delete('/admin/knowledge/{document}', [KnowledgeController::class, 'destroy'])->name('admin.knowledge.destroy');
    Route::get('/admin/knowledge/{document}/file', [KnowledgeController::class, 'file'])->name('admin.knowledge.file');
    Route::post('/admin/knowledge/{document}/approve', [KnowledgeController::class, 'approve'])->name('admin.knowledge.approve');
    Route::get('/admin/learning', [KnowledgeController::class, 'learning'])->name('admin.learning.index');
    Route::post('/admin/feedback', [KnowledgeController::class, 'feedback'])->name('admin.feedback.store');
    Route::post('/admin/learning/{example}/approve', [KnowledgeController::class, 'approveExample'])->name('admin.learning.approve');
    Route::post('/admin/learning/evaluate', [KnowledgeController::class, 'evaluate'])->name('admin.learning.evaluate');
    Route::get('/admin/confidence', [SystemController::class, 'confidence'])->name('admin.confidence.index');
    Route::get('/admin/audit', [SystemController::class, 'audit'])->name('admin.audit.index');

    Route::get('/admin/access', [AccessController::class, 'index'])->name('admin.access.index');
    Route::get('/admin/access/create', [AccessController::class, 'create'])->name('admin.access.create');
    Route::post('/admin/access', [AccessController::class, 'store'])->name('admin.access.store');
    Route::get('/admin/access/{admin}/edit', [AccessController::class, 'edit'])->name('admin.access.edit');
    Route::patch('/admin/access/{admin}', [AccessController::class, 'update'])->name('admin.access.update');
    Route::delete('/admin/access/{admin}', [AccessController::class, 'destroy'])->name('admin.access.destroy');

    Route::middleware('agents.enabled')->group(function (): void {
        Route::get('/admin/agents', [AgentController::class, 'index'])->name('admin.agents.index');
        Route::get('/admin/agents/create', [AgentController::class, 'create'])->name('admin.agents.create');
        Route::post('/admin/agents', [AgentController::class, 'store'])->name('admin.agents.store');
        Route::get('/admin/agents/{agent}', [AgentController::class, 'show'])->name('admin.agents.show');
        Route::get('/admin/agents/{agent}/edit', [AgentController::class, 'edit'])->name('admin.agents.edit');
        Route::patch('/admin/agents/{agent}', [AgentController::class, 'update'])->name('admin.agents.update');
        Route::get('/admin/agents/{agent}/configuration', [AgentController::class, 'configuration'])->name('admin.agents.configuration');
        Route::get('/admin/agents/{agent}/permissions', [AgentController::class, 'permissions'])->name('admin.agents.permissions');
        Route::post('/admin/agents/{agent}/permissions', [AgentController::class, 'updatePermissions'])->name('admin.agents.permissions.update');
        Route::get('/admin/agents/{agent}/tools', [AgentController::class, 'tools'])->name('admin.agents.tools');
        Route::post('/admin/agents/{agent}/tools', [AgentController::class, 'updateTools'])->name('admin.agents.tools.update');
        Route::get('/admin/agents/{agent}/knowledge', [AgentController::class, 'knowledge'])->name('admin.agents.knowledge');
        Route::post('/admin/agents/{agent}/knowledge', [AgentController::class, 'updateKnowledge'])->name('admin.agents.knowledge.update');
        Route::get('/admin/agents/{agent}/schedules', [AgentController::class, 'schedules'])->name('admin.agents.schedules');
        Route::post('/admin/agents/{agent}/schedules', [AgentController::class, 'storeSchedule'])->name('admin.agents.schedules.store');
        Route::post('/admin/agents/{agent}/schedules/{schedule}/toggle', [AgentController::class, 'toggleSchedule'])->name('admin.agents.schedules.toggle');
        Route::get('/admin/agents/{agent}/tasks', [AgentController::class, 'tasks'])->name('admin.agents.tasks');
        Route::get('/admin/agents/{agent}/conversations', [AgentController::class, 'conversations'])->name('admin.agents.conversations');
        Route::get('/admin/agents/{agent}/performance', [AgentController::class, 'performance'])->name('admin.agents.performance');
        Route::get('/admin/agents/{agent}/logs', [AgentController::class, 'logs'])->name('admin.agents.logs');
        Route::get('/admin/agents/{agent}/test', [AgentController::class, 'test'])->name('admin.agents.test');
        Route::post('/admin/agents/{agent}/test', [AgentController::class, 'runTest'])->name('admin.agents.test.run');
        Route::post('/admin/agents/{agent}/activate', [AgentController::class, 'activate'])->name('admin.agents.activate');
        Route::post('/admin/agents/{agent}/pause', [AgentController::class, 'pause'])->name('admin.agents.pause');
        Route::post('/admin/agents/{agent}/resume', [AgentController::class, 'resume'])->name('admin.agents.resume');
        Route::post('/admin/agents/{agent}/disable', [AgentController::class, 'disable'])->name('admin.agents.disable');
        Route::post('/admin/agents/{agent}/emergency-stop', [AgentController::class, 'emergencyStop'])->name('admin.agents.emergency-stop');
        Route::post('/admin/agents/{agent}/duplicate', [AgentController::class, 'duplicate'])->name('admin.agents.duplicate');
        Route::post('/admin/agents/{agent}/upgrade-template', [AgentController::class, 'upgradeTemplate'])->name('admin.agents.upgrade-template');
        Route::post('/admin/agents/{agent}/versions/{version}/restore', [AgentController::class, 'restoreVersion'])->name('admin.agents.restore-version');

        Route::get('/admin/agent-templates', [AgentTemplateController::class, 'index'])->name('admin.agent-templates.index');
        Route::get('/admin/agent-templates/create', [AgentTemplateController::class, 'create'])->name('admin.agent-templates.create');
        Route::post('/admin/agent-templates', [AgentTemplateController::class, 'store'])->name('admin.agent-templates.store');
        Route::get('/admin/agent-templates/{template}/edit', [AgentTemplateController::class, 'edit'])->name('admin.agent-templates.edit');
        Route::patch('/admin/agent-templates/{template}', [AgentTemplateController::class, 'update'])->name('admin.agent-templates.update');

        Route::get('/admin/tasks', [TaskController::class, 'index'])->name('admin.tasks.index');
        Route::get('/admin/tasks/running', [TaskController::class, 'running'])->name('admin.tasks.running');
        Route::get('/admin/tasks/pending', [TaskController::class, 'pending'])->name('admin.tasks.pending');
        Route::get('/admin/tasks/failed', [TaskController::class, 'failed'])->name('admin.tasks.failed');
        Route::get('/admin/tasks/escalated', [TaskController::class, 'escalated'])->name('admin.tasks.escalated');
        Route::get('/admin/tasks/{task}', [TaskController::class, 'show'])->name('admin.tasks.show');
        Route::post('/admin/tasks/{task}/cancel', [TaskController::class, 'cancel'])->name('admin.tasks.cancel');
        Route::post('/admin/tasks/{task}/retry', [TaskController::class, 'retry'])->name('admin.tasks.retry');
        Route::post('/admin/tasks/{task}/escalate', [TaskController::class, 'escalate'])->name('admin.tasks.escalate');
        Route::post('/admin/tasks/{task}/reassign', [TaskController::class, 'reassign'])->name('admin.tasks.reassign');
    });
});

Route::middleware(['auth:admin', 'admin.active', 'password.changed', 'superadmin'])->group(function (): void {
    Route::get('/admin/settings', [SettingController::class, 'index'])->name('admin.settings.index');
    Route::get('/admin/settings/create', [SettingController::class, 'create'])->name('admin.settings.create');
    Route::post('/admin/settings', [SettingController::class, 'store'])->name('admin.settings.store');
    Route::get('/admin/settings/{setting}/edit', [SettingController::class, 'edit'])->name('admin.settings.edit');
    Route::patch('/admin/settings/{setting}', [SettingController::class, 'update'])->name('admin.settings.update');
    Route::delete('/admin/settings/{setting}', [SettingController::class, 'destroy'])->name('admin.settings.destroy');
    Route::get('/github/deploy', [DeployController::class, 'index'])->name('github.deploy');
});
