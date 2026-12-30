<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

/**
 * Classifies a discovered MCP tool for GekkoAI policy.
 * Annotations win when present. Name heuristics are the fallback. Unknown tools fail closed as writes.
 */
final class McpToolClassifier
{
    /** @var list<string> */
    private const SECRET_FIELDS = ['password', 'password_confirmation', 'token', 'short_lived_token', 'secret', 'api_key', 'channel_credentials', 'credentials'];

    /**
     * @param  array<string, mixed>  $tool
     * @return array{
     *     name: string,
     *     description: string,
     *     input_schema: array<string, mixed>,
     *     required_fields: list<string>,
     *     read_only: bool,
     *     approval_required: bool,
     *     risk: string,
     *     chat_blocked: bool,
     *     confirm_required: bool
     * }|null
     */
    public function classify(array $tool): ?array
    {
        $name = trim((string) ($tool['name'] ?? ''));
        if (! $this->validName($name)) {
            return null;
        }

        $schema = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = [];
        foreach ($schema['required'] ?? [] as $field) {
            if (is_string($field) && $field !== '' && $field !== 'confirm') {
                $required[] = $field;
            }
        }

        $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
        $readOnly = $this->isReadOnly($name, $annotations);
        $destructive = ($annotations['destructiveHint'] ?? false) === true || $this->looksDestructive($name);
        $risk = $readOnly ? 'low' : ($destructive ? 'high' : 'medium');
        $description = trim((string) ($tool['description'] ?? ''));
        if ($description === '') {
            $description = 'MCP tool '.$name.'.';
        }

        return [
            'name' => $name,
            'description' => $description,
            'input_schema' => $schema,
            'required_fields' => array_values(array_unique($required)),
            'read_only' => $readOnly,
            'approval_required' => ! $readOnly,
            'risk' => $risk,
            'chat_blocked' => $this->requiresSecret($properties, $required),
            'confirm_required' => array_key_exists('confirm', $properties) || in_array('confirm', $schema['required'] ?? [], true),
        ];
    }

    public function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $name) === 1;
    }

    /**
     * @param  array<string, mixed>  $annotations
     */
    private function isReadOnly(string $name, array $annotations): bool
    {
        if (array_key_exists('readOnlyHint', $annotations)) {
            return $annotations['readOnlyHint'] === true;
        }

        return preg_match('/^(get|list|search|quote|whoami|dashboard)([-_]|$)/i', $name) === 1
            || str_ends_with(strtolower($name), '_summary');
    }

    private function looksDestructive(string $name): bool
    {
        return preg_match('/^(delete|destroy|wipe|drop|archive|cancel)([-_]|$)/i', $name) === 1;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     */
    private function requiresSecret(array $properties, array $required): bool
    {
        foreach (array_merge(array_keys($properties), $required) as $field) {
            if (in_array(strtolower((string) $field), self::SECRET_FIELDS, true)) {
                return true;
            }
        }

        return false;
    }
}
