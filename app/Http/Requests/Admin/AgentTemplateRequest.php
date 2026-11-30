<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AgentTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return $admin !== null && ($admin->isSuperAdmin() || $admin->access_scope === 'platform');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:80'],
            'role_key' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:5000'],
            'default_autonomy_level' => ['required', 'integer', 'min:1', 'max:4'],
            'status' => ['required', 'in:active,inactive'],
            'system_instructions' => ['nullable', 'string', 'max:50000'],
            'default_tools' => ['nullable', 'array'],
            'default_tools.*' => ['string', 'max:120'],
            'default_permissions' => ['nullable', 'array'],
            'default_permissions.*' => ['string', 'max:120'],
            'change_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
