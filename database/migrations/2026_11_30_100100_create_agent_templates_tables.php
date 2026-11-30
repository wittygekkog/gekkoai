<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_templates', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->string('role_key', 80);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('default_autonomy_level')->default(1);
            $table->boolean('is_system')->default(true);
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('current_version')->default(1);
            $table->timestamps();
            $table->unique(['slug'], 'agent_templates_slug_unique');
            $table->index(['role_key', 'status'], 'agent_templates_role_status_idx');
        });

        Schema::create('agent_template_versions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_template_id')->constrained('agent_templates')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->text('system_instructions')->nullable();
            $table->json('default_objectives')->nullable();
            $table->json('default_tools')->nullable();
            $table->json('default_permissions')->nullable();
            $table->json('default_knowledge_requirements')->nullable();
            $table->unsignedTinyInteger('default_autonomy_level')->default(1);
            $table->json('default_escalation_rules')->nullable();
            $table->json('default_kpis')->nullable();
            $table->json('default_schedules')->nullable();
            $table->json('default_approval_requirements')->nullable();
            $table->json('ai_defaults')->nullable();
            $table->json('operational_defaults')->nullable();
            $table->text('change_notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['agent_template_id', 'version'], 'agent_template_versions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_template_versions');
        Schema::dropIfExists('agent_templates');
    }
};
