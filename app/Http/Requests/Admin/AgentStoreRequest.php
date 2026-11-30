<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AgentStoreRequest extends FormRequest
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
            'organization_id' => ['nullable', 'uuid', 'exists:organizations,id'],
            'tenant_id' => ['nullable', 'uuid', 'exists:tenants,id'],
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'],
            'template_id' => ['nullable', 'uuid', 'exists:agent_templates,id'],
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:5000'],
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
            'min_confidence_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'clarification_threshold' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'max_clarification_attempts' => ['nullable', 'integer', 'min:1', 'max:20'],
            'avatar' => ['nullable', 'image', 'mimes:webp,jpg,jpeg,png', 'max:2048'],
        ];
    }
}
