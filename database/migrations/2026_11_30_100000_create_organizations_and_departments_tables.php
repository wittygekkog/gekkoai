<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('timezone', 64)->default('Asia/Manila');
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->uuid('organization_id')->nullable()->after('id');
            $table->index('organization_id', 'tenants_organization_idx');
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['organization_id', 'slug'], 'departments_org_slug_unique');
            $table->index(['tenant_id', 'status'], 'departments_tenant_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropIndex('tenants_organization_idx');
            $table->dropColumn('organization_id');
        });
        Schema::dropIfExists('organizations');
    }
};
