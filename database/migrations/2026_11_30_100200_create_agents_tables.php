<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('agent_templates')->nullOnDelete();
            $table->foreignUuid('template_version_id')->nullable()->constrained('agent_template_versions')->nullOnDelete();
            $table->uuid('manager_agent_id')->nullable();
            $table->foreignUuid('human_supervisor_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('avatar_path')->nullable();
            $table->unsignedTinyInteger('autonomy_level')->default(1);
            $table->string('status', 20)->default('draft');
            $table->string('operational_status', 40)->default('idle');
            $table->string('primary_language', 12)->default('en');
            $table->json('supported_languages')->nullable();
            $table->string('timezone', 64)->default('Asia/Manila');
            $table->unsignedSmallInteger('priority')->default(100);
            $table->unsignedInteger('config_version')->default(1);
            $table->string('ai_provider', 80)->nullable();
            $table->string('ai_model', 120)->nullable();
            $table->string('fallback_model', 120)->nullable();
            $table->text('system_instructions')->nullable();
            $table->json('business_objectives')->nullable();
            $table->json('reasoning_config')->nullable();
            $table->unsignedInteger('max_output_tokens')->nullable();
            $table->unsignedInteger('max_execution_steps')->default(20);
            $table->unsignedInteger('max_task_duration_seconds')->default(900);
            $table->decimal('min_confidence_threshold', 8, 4)->default(0.9000);
            $table->decimal('clarification_threshold', 8, 4)->default(0.7000);
            $table->unsignedTinyInteger('max_clarification_attempts')->default(3);
            $table->json('memory_config')->nullable();
            $table->json('allowed_actions')->nullable();
            $table->json('restricted_actions')->nullable();
            $table->json('approval_required_actions')->nullable();
            $table->decimal('max_transaction_amount', 14, 2)->nullable();
            $table->decimal('max_discount_percentage', 8, 4)->nullable();
            $table->decimal('max_daily_spending', 14, 2)->nullable();
            $table->unsignedInteger('daily_task_limit')->nullable();
            $table->unsignedInteger('max_concurrent_tasks')->default(3);
            $table->json('working_hours')->nullable();
            $table->boolean('scheduled_execution_enabled')->default(false);
            $table->json('escalation_contacts')->nullable();
            $table->json('communication_channels')->nullable();
            $table->json('retry_policy')->nullable();
            $table->json('notification_preferences')->nullable();
            $table->decimal('daily_ai_budget', 14, 4)->nullable();
            $table->decimal('monthly_ai_budget', 14, 4)->nullable();
            $table->decimal('max_cost_per_task', 14, 4)->nullable();
            $table->decimal('budget_warning_threshold', 8, 4)->default(0.7000);
            $table->decimal('budget_suspend_threshold', 8, 4)->default(1.0000);
            $table->timestamp('emergency_stopped_at')->nullable();
            $table->foreignUuid('emergency_stopped_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('emergency_stop_reason')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'slug'], 'agents_org_slug_unique');
            $table->index(['tenant_id', 'status'], 'agents_tenant_status_idx');
            $table->index(['status', 'operational_status'], 'agents_status_ops_idx');
        });

        Schema::table('agents', function (Blueprint $table): void {
            $table->foreign('manager_agent_id')->references('id')->on('agents')->nullOnDelete();
        });

        Schema::create('agent_versions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->text('change_notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'version'], 'agent_versions_unique');
        });

        Schema::create('agent_permissions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('permission_key', 120);
            $table->boolean('granted')->default(true);
            $table->timestamps();
            $table->unique(['agent_id', 'permission_key'], 'agent_permissions_unique');
        });

        Schema::create('agent_tool_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('tool_slug', 120);
            $table->string('tool_version', 20)->default('1.0.0');
            $table->boolean('enabled')->default(true);
            $table->boolean('approval_required_override')->nullable();
            $table->timestamps();
            $table->unique(['agent_id', 'tool_slug'], 'agent_tools_unique');
        });

        Schema::create('agent_relationships', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignUuid('related_agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('relationship_type', 40);
            $table->timestamps();
            $table->unique(['agent_id', 'related_agent_id', 'relationship_type'], 'agent_relationships_unique');
        });

        Schema::create('agent_knowledge_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignUuid('knowledge_document_id')->constrained('ai_knowledge_documents')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'knowledge_document_id'], 'agent_knowledge_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_knowledge_assignments');
        Schema::dropIfExists('agent_relationships');
        Schema::dropIfExists('agent_tool_assignments');
        Schema::dropIfExists('agent_permissions');
        Schema::dropIfExists('agent_versions');
        Schema::table('agents', function (Blueprint $table): void {
            $table->dropForeign(['manager_agent_id']);
        });
        Schema::dropIfExists('agents');
    }
};
