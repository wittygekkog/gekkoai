<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_operations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            // Original MCP tool name discovered from tools/list. Catalog aliases keep this null.
            $table->string('mcp_tool', 120)->nullable()->after('operation_name');
            // catalog = seeded Inner Cove aliases; mcp = auto-added from the SBU channel.
            $table->string('source', 20)->default('catalog')->after('mcp_tool');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_operations', function (Blueprint $table): void {
            $table->dropColumn(['mcp_tool', 'source']);
        });
    }
};
