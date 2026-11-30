<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->uuid('agent_id')->nullable()->after('user_id');
            $table->string('routing_mode', 30)->default('legacy')->after('agent_id');
            $table->index('agent_id', 'ai_conversations_agent_idx');
        });

        Schema::table('ai_operation_requests', function (Blueprint $table): void {
            $table->uuid('agent_id')->nullable()->after('initiated_by');
            $table->unsignedTinyInteger('autonomy_level_snapshot')->nullable()->after('agent_id');
            $table->index('agent_id', 'ai_operations_agent_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_operation_requests', function (Blueprint $table): void {
            $table->dropIndex('ai_operations_agent_idx');
            $table->dropColumn(['agent_id', 'autonomy_level_snapshot']);
        });

        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->dropIndex('ai_conversations_agent_idx');
            $table->dropColumn(['agent_id', 'routing_mode']);
        });
    }
};
