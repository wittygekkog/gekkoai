<?php

declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Finds the list or the single record inside an MCP tool result, whatever key the SBU used.
 */
final class McpResultReader
{
    private const LIST_KEYS = ['items', 'results', 'records', 'rows', 'entries', 'list', 'data'];

    private const LABEL_KEYS = [
        'title', 'name', 'label', 'full_name', 'fullname', 'display_name', 'guest_name', 'menu_title', 'setting_label',
        'short_reference', 'reference', 'reference_no', 'ref', 'code', 'subject', 'username', 'email', 'slug',
        'setting_slug', 'action', 'event', 'key',
    ];

    public function __construct(private readonly McpVocabulary $vocabulary) {}

    /**
     * @param  array<array-key, mixed>  $result
     * @return list<array<string, mixed>>|null
     */
    public function items(string $operation, array $result): ?array
    {
        if ($result !== [] && array_is_list($result)) {
            return $this->records($result);
        }
        // runRead() adds success/message next to a bare list.
        $bare = array_filter($result, 'is_int', ARRAY_FILTER_USE_KEY);
        if ($bare !== [] && count($bare) >= count($result) - 3) {
            return $this->records(array_values($bare));
        }

        $parts = $this->vocabulary->parts($operation);
        $isList = array_intersect($parts, ['list', 'search', 'find', 'browse', 'query', 'index', 'filter']) !== [];

        foreach (self::LIST_KEYS as $key) {
            if (isset($result[$key]) && is_array($result[$key]) && array_is_list($result[$key])) {
                // An order's own line items are not a search result.
                if ($isList || ! isset($result['id'])) {
                    return $this->records($result[$key]);
                }
            }
        }
        if (! $isList) {
            return null;
        }

        $lists = [];
        foreach ($result as $key => $value) {
            if (is_string($key) && is_array($value) && array_is_list($value)) {
                $lists[$key] = $value;
            }
        }
        $head = end($parts);
        foreach ($lists as $key => $value) {
            $keyParts = $this->vocabulary->parts($key);
            if (end($keyParts) === $head) {
                return $this->records($value);
            }
        }

        return count($lists) === 1 ? $this->records(reset($lists)) : null;
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function record(string $operation, array $result): ?array
    {
        $parts = $this->vocabulary->parts($operation);
        $entity = implode('_', array_slice($parts, 1));
        $head = end($parts) ?: '';

        foreach ([$entity, $head, 'item', 'record', 'data'] as $key) {
            if ($key !== '' && isset($result[$key]) && is_array($result[$key]) && ! array_is_list($result[$key]) && $this->hasId($result[$key])) {
                return $result[$key];
            }
        }
        if ($this->hasId($result)) {
            return $result;
        }

        $nested = array_filter($result, fn ($value): bool => is_array($value) && ! array_is_list($value) && $this->hasId($value));

        return count($nested) === 1 ? reset($nested) : null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function id(array $record): int|string|null
    {
        foreach (['id', 'uuid'] as $key) {
            $value = $record[$key] ?? null;
            if (is_int($value) || (is_string($value) && $value !== '')) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function label(array $record): string
    {
        foreach (self::LABEL_KEYS as $key) {
            $value = $record[$key] ?? null;
            if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value)));
            }
        }
        if (isset($record['first_name']) && is_string($record['first_name'])) {
            return trim($record['first_name'].' '.(is_string($record['last_name'] ?? null) ? $record['last_name'] : ''));
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function status(array $record): string
    {
        foreach (['status_label', 'status', 'state'] as $key) {
            if (isset($record[$key]) && is_string($record[$key]) && $record[$key] !== '') {
                return $record[$key];
            }
        }

        return '';
    }

    /**
     * Compact memory of one earlier read, used to resolve follow-up questions.
     *
     * @param  array<string, array<string, mixed>>  $catalog
     * @param  array<string, mixed>  $parameters
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function remember(array $catalog, string $operation, array $parameters, array $result): ?array
    {
        $tool = $catalog[$operation] ?? null;
        if ($tool === null) {
            return null;
        }
        if ($tool['kind'] === McpVocabulary::COLLECTION) {
            $records = $this->items($operation, $result) ?? [];
        } elseif ($tool['kind'] === McpVocabulary::DETAIL) {
            $record = $this->record($operation, $result);
            $records = $record === null ? [] : [$record];
        } else {
            return null;
        }

        $compact = [];
        foreach (array_slice($records, 0, 200) as $record) {
            $id = $this->id($record);
            if ($id === null) {
                continue;
            }
            $refs = [];
            foreach (['reference', 'reference_no', 'short_reference', 'ref', 'code', 'slug', 'email', 'username'] as $key) {
                if (isset($record[$key]) && is_string($record[$key]) && strlen($record[$key]) >= 3) {
                    $refs[] = $record[$key];
                }
            }
            $links = [];
            foreach ($record as $key => $value) {
                if (is_string($key) && str_ends_with($key, '_id') && (is_int($value) || is_string($value))) {
                    $links[$key] = $value;
                }
            }
            $compact[] = [
                'id' => $id,
                'label' => $this->label($record),
                'status' => strtolower($this->status($record)),
                'refs' => $refs,
                'links' => $links,
            ];
        }
        if ($compact === []) {
            return null;
        }

        return ['entity' => $tool['entity'], 'operation' => $operation, 'parameters' => $parameters, 'records' => $compact];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function hasId(array $record): bool
    {
        return $this->id($record) !== null;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function records(array $items): array
    {
        $records = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $records[] = $item;
            } elseif (is_scalar($item)) {
                $records[] = ['name' => (string) $item];
            }
        }

        return $records;
    }
}
