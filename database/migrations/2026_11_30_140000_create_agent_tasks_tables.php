<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_tasks', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('parent_task_id')->nullable();
            $table->uuid('root_task_id')->nullable();
            $table->foreignUuid('assigned_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->foreignUuid('requesting_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->foreignUuid('requested_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('ai_conversations')->nullOnDelete();
            $table->foreignUuid('operation_request_id')->nullable()->constrained('ai_operation_requests')->nullOnDelete();
            $table->string('task_type', 40);
            $table->text('objective');
            $table->json('structured_input')->nullable();
            $table->json('structured_output')->nullable();
            $table->string('status', 40)->default('PENDING');
            $table->string('priority', 20)->default('normal');
            $table->decimal('confidence', 8, 4)->nullable();
            $table->string('risk_level', 20)->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->unsignedTinyInteger('delegation_depth')->default(0);
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_details')->nullable();
            $table->json('ai_usage')->nullable();
            $table->decimal('execution_cost', 14, 6)->nullable();
            $table->uuid('correlation_id');
            $table->string('idempotency_key', 191)->nullable();
            $table->string('required_output_schema', 120)->nullable();
            $table->json('approval_references')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'agent_tasks_tenant_status_idx');
            $table->index(['assigned_agent_id', 'status'], 'agent_tasks_agent_status_idx');
            $table->index(['priority', 'status'], 'agent_tasks_priority_status_idx');
            $table->index('correlation_id', 'agent_tasks_correlation_idx');
            $table->index('scheduled_for', 'agent_tasks_scheduled_idx');
            $table->index(['parent_task_id', 'status'], 'agent_tasks_parent_status_idx');
            $table->unique('idempotency_key', 'agent_tasks_idempotency_unique');
        });

        Schema::table('agent_tasks', function (Blueprint $table): void {
            $table->foreign('parent_task_id')->references('id')->on('agent_tasks')->nullOnDelete();
            $table->foreign('root_task_id')->references('id')->on('agent_tasks')->nullOnDelete();
        });

        Schema::create('agent_task_dependencies', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('agent_tasks')->cascadeOnDelete();
            $table->foreignUuid('depends_on_task_id')->constrained('agent_tasks')->cascadeOnDelete();
            $table->string('dependency_type', 40)->default('blocks');
            $table->timestamps();
            $table->unique(['task_id', 'depends_on_task_id'], 'agent_task_dependencies_unique');
        });

        Schema::create('agent_task_attempts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('agent_tasks')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->string('status', 40);
            $table->json('input_snapshot')->nullable();
            $table->json('output_snapshot')->nullable();
            $table->text('error_details')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['task_id', 'attempt_number'], 'agent_task_attempts_unique');
        });

        Schema::create('agent_task_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('agent_tasks')->cascadeOnDelete();
            $table->string('event_type', 60);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40)->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->foreignUuid('actor_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignUuid('actor_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['task_id', 'created_at'], 'agent_task_events_task_created_idx');
        });

        Schema::table('ai_operation_requests', function (Blueprint $table): void {
            $table->uuid('task_id')->nullable()->after('agent_id');
            $table->index('task_id', 'ai_operations_task_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_operation_requests', function (Blueprint $table): void {
            $table->dropIndex('ai_operations_task_idx');
            $table->dropColumn('task_id');
        });
        Schema::dropIfExists('agent_task_events');
        Schema::dropIfExists('agent_task_attempts');
        Schema::dropIfExists('agent_task_dependencies');
        Schema::table('agent_tasks', function (Blueprint $table): void {
            $table->dropForeign(['parent_task_id']);
            $table->dropForeign(['root_task_id']);
        });
        Schema::dropIfExists('agent_tasks');
    }
};
