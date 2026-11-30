<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AgentUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'],
            'autonomy_level' => ['required', 'integer', 'min:1', 'max:4'],
            'primary_language' => ['nullable', 'string', 'max:12'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:999'],
            'human_supervisor_id' => ['nullable', 'uuid', 'exists:admins,id'],
            'manager_agent_id' => ['nullable', 'uuid', 'exists:agents,id'],
            'system_instructions' => ['nullable', 'string', 'max:50000'],
            'ai_provider' => ['nullable', 'string', 'max:80'],
            'ai_model' => ['nullable', 'string', 'max:120'],
            'fallback_model' => ['nullable', 'string', 'max:120'],
            'max_output_tokens' => ['nullable', 'integer', 'min:1'],
            'max_execution_steps' => ['nullable', 'integer', 'min:1', 'max:500'],
            'max_task_duration_seconds' => ['nullable', 'integer', 'min:30', 'max:86400'],
            'min_confidence_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'clarification_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'max_clarification_attempts' => ['nullable', 'integer', 'min:1', 'max:20'],
            'max_transaction_amount' => ['nullable', 'numeric', 'min:0'],
            'max_discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_daily_spending' => ['nullable', 'numeric', 'min:0'],
            'daily_task_limit' => ['nullable', 'integer', 'min:1'],
            'max_concurrent_tasks' => ['nullable', 'integer', 'min:1', 'max:100'],
            'scheduled_execution_enabled' => ['nullable', 'boolean'],
            'daily_ai_budget' => ['nullable', 'numeric', 'min:0'],
            'monthly_ai_budget' => ['nullable', 'numeric', 'min:0'],
            'max_cost_per_task' => ['nullable', 'numeric', 'min:0'],
            'budget_warning_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'budget_suspend_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'change_notes' => ['nullable', 'string', 'max:2000'],
            'avatar' => ['nullable', 'image', 'mimes:webp,jpg,jpeg,png', 'max:2048'],
        ];
    }
}
