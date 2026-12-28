<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_approvals', function (Blueprint $table): void {
            $table->uuid('task_id')->nullable()->after('operation_request_id');
            $table->string('risk_level', 20)->nullable()->after('status');
            $table->decimal('financial_impact', 14, 2)->nullable()->after('risk_level');
            $table->unsignedSmallInteger('required_steps')->default(1)->after('financial_impact');
            $table->unsignedSmallInteger('completed_steps')->default(0)->after('required_steps');
            $table->string('decision', 40)->nullable()->after('completed_steps');
            $table->index(['tenant_id', 'status'], 'ai_approvals_tenant_status_idx');
        });

        Schema::table('ai_escalations', function (Blueprint $table): void {
            $table->foreignUuid('backup_assignee_id')->nullable()->after('assigned_to')->constrained('admins')->nullOnDelete();
            $table->timestamp('sla_due_at')->nullable()->after('priority');
            $table->string('department', 80)->nullable()->after('sla_due_at');
            $table->index(['tenant_id', 'status'], 'ai_escalations_tenant_status_idx');
        });

        Schema::create('approval_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('approval_id')->constrained('ai_approvals')->cascadeOnDelete();
            $table->unsignedSmallInteger('step_number');
            $table->string('required_role', 40)->nullable();
            $table->foreignUuid('assigned_to')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignUuid('decided_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('decision', 40)->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['approval_id', 'step_number'], 'approval_steps_unique');
        });

        Schema::create('agent_schedules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignUuid('agent_id')->constrained('agents')->restrictOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('schedule_type', 40)->default('cron');
            $table->string('cron_expression', 120)->nullable();
            $table->string('timezone', 64)->default('Asia/Manila');
            $table->json('task_template')->nullable();
            $table->json('execution_parameters')->nullable();
            $table->json('retry_policy')->nullable();
            $table->string('overlap_policy', 40)->default('skip');
            $table->unsignedInteger('max_execution_seconds')->default(900);
            $table->json('notification_recipients')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'slug'], 'agent_schedules_tenant_slug_unique');
            $table->index(['is_active', 'next_run_at'], 'agent_schedules_due_idx');
        });

        Schema::create('agent_schedule_runs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_id')->constrained('agent_schedules')->cascadeOnDelete();
            $table->foreignUuid('task_id')->nullable()->constrained('agent_tasks')->nullOnDelete();
            $table->string('status', 40)->default('started');
            $table->timestamp('scheduled_for');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error_details')->nullable();
            $table->string('lock_token', 64)->nullable();
            $table->timestamps();
            $table->unique(['schedule_id', 'scheduled_for'], 'agent_schedule_runs_unique');
        });

        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->string('event_type', 120);
            $table->json('conditions')->nullable();
            $table->json('actions')->nullable();
            $table->foreignUuid('assigned_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->timestamps();
            $table->index(['tenant_id', 'event_type', 'is_active'], 'automation_rules_match_idx');
        });

        Schema::create('business_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('event_type', 120);
            $table->string('external_event_id', 191);
            $table->string('source', 80)->default('webhook');
            $table->json('payload');
            $table->string('status', 40)->default('received');
            $table->uuid('correlation_id');
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'external_event_id'], 'business_events_external_unique');
            $table->index(['tenant_id', 'event_type', 'status'], 'business_events_type_status_idx');
        });

        Schema::create('event_deliveries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('business_event_id')->constrained('business_events')->cascadeOnDelete();
            $table->foreignUuid('automation_rule_id')->nullable()->constrained('automation_rules')->nullOnDelete();
            $table->foreignUuid('task_id')->nullable()->constrained('agent_tasks')->nullOnDelete();
            $table->string('status', 40)->default('pending');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->text('error_details')->nullable();
            $table->timestamps();
        });

        Schema::create('dead_letter_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('business_event_id')->nullable()->constrained('business_events')->nullOnDelete();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('event_type', 120)->nullable();
            $table->json('payload')->nullable();
            $table->text('error_details');
            $table->timestamps();
        });

        Schema::create('emergency_control_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignUuid('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->string('scope', 40);
            $table->string('control_type', 60);
            $table->boolean('active')->default(true);
            $table->text('reason');
            $table->foreignUuid('activated_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('activated_at');
            $table->foreignUuid('cleared_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
            $table->index(['active', 'scope', 'control_type'], 'emergency_controls_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_control_events');
        Schema::dropIfExists('dead_letter_events');
        Schema::dropIfExists('event_deliveries');
        Schema::dropIfExists('business_events');
        Schema::dropIfExists('automation_rules');
        Schema::dropIfExists('agent_schedule_runs');
        Schema::dropIfExists('agent_schedules');
        Schema::dropIfExists('approval_steps');

        Schema::table('ai_escalations', function (Blueprint $table): void {
            $table->dropIndex('ai_escalations_tenant_status_idx');
            $table->dropConstrainedForeignId('backup_assignee_id');
            $table->dropColumn(['sla_due_at', 'department']);
        });

        Schema::table('ai_approvals', function (Blueprint $table): void {
            $table->dropIndex('ai_approvals_tenant_status_idx');
            $table->dropColumn(['task_id', 'risk_level', 'financial_impact', 'required_steps', 'completed_steps', 'decision']);
        });
    }
};
