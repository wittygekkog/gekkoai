<?php

declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Reads the shape of discovered MCP tools from their names and input schemas.
 * Pure string handling: it never calls a connector or grants a tool.
 */
final class McpVocabulary
{
    public const COLLECTION = 'collection';

    public const DETAIL = 'detail';

    public const OVERVIEW = 'overview';

    public const WRITE = 'write';

    private const COLLECTION_VERBS = ['list', 'search', 'find', 'browse', 'query', 'index', 'filter'];

    private const READ_VERBS = ['get', 'fetch', 'show', 'view', 'read', 'retrieve', 'describe', 'load', 'lookup', 'quote', 'check'];

    /** Spoken words mapped to the noun an MCP tool may use. Applied only when the SBU lacks the spoken word. */
    private const SYNONYMS = [
        'ad' => 'activity',
        'advert' => 'activity',
        'advertisement' => 'activity',
        'advertising' => 'activity',
        'event' => 'product',
        'ticket' => 'product',
        'project' => 'category',
        'enquiry' => 'inquiry',
        'administrator' => 'admin',
        'overview' => 'dashboard',
        'stat' => 'dashboard',
        'statistic' => 'dashboard',
        'kpi' => 'dashboard',
        'metric' => 'dashboard',
        'client' => 'customer',
        'buyer' => 'customer',
        'reservation' => 'booking',
        'coupon' => 'voucher',
        'price' => 'pricing',
        'plan' => 'pricing',
    ];

    private const STOP_WORDS = [
        'the', 'a', 'an', 'of', 'for', 'to', 'and', 'or', 'me', 'my', 'our', 'us', 'we', 'i', 'you', 'your', 'please', 'kindly',
        'give', 'provide', 'tell', 'what', 'whats', 'which', 'who', 'whom', 'when', 'where', 'why', 'how', 'are', 'is', 'was',
        'were', 'be', 'been', 'do', 'does', 'did', 'can', 'could', 'would', 'will', 'should', 'may', 'from', 'these', 'those',
        'this', 'that', 'it', 'its', 'them', 'their', 'they', 'with', 'without', 'in', 'on', 'at', 'by', 'about', 'into', 'under',
        'mcp', 'tool', 'all', 'any', 'some', 'one', 'ones', 'there', 'here', 'have', 'has', 'had', 'want', 'need', 'like', 'know',
        'see', 'let', 'just', 'now', 'again', 'also', 'more', 'much', 'many', 'currently', 'current', 'only', 'then', 'so',
        'as', 'if', 'not', 'no', 'yes', 'named', 'called', 'titled', 'id', 'number', 'record', 'records', 'item', 'items',
        'first', 'second', 'third', 'fourth', 'fifth', 'last', 'latest', 'recent', 'same', 'above', 'previous', 'selected',
    ];

    /** @var array<string, true> */
    private array $known = [];

    /**
     * @param  array<string, array<string, mixed>>  $operations
     * @return array<string, array<string, mixed>>
     */
    public function catalog(array $operations): array
    {
        $this->known = [];
        $catalog = [];
        foreach ($operations as $name => $meta) {
            if (! is_string($name) || ! is_array($meta) || str_starts_with($name, 'booking.')) {
                continue;
            }
            // Synonyms yield only to nouns the SBU can actually list or show.
            foreach (($meta['read_only'] ?? false) ? $this->parts($name) : [] as $part) {
                $this->known[$part] = true;
            }
            $catalog[$name] = $meta + ['name' => $name];
        }

        // A field used optionally across many unrelated tools scopes the call (sbu_id, tenant_id).
        $optionalUse = [];
        foreach ($catalog as $meta) {
            foreach (array_keys($this->properties($meta)) as $field) {
                if ($this->isIdField((string) $field) && ! in_array($field, $meta['required'] ?? [], true)) {
                    $optionalUse[$field] = ($optionalUse[$field] ?? 0) + 1;
                }
            }
        }
        $scope = array_keys(array_filter($optionalUse, static fn (int $count): bool => $count >= max(4, (int) (count($catalog) / 3))));

        foreach ($catalog as $name => $meta) {
            $catalog[$name] = $this->describe($name, $meta, $scope);
        }

        // Learn aliases such as tenant_id => merchant from tools that own that field.
        $aliases = [];
        foreach ([self::DETAIL, self::WRITE] as $kind) {
            foreach ($catalog as $tool) {
                if ($tool['kind'] === $kind && $tool['primary'] !== null && $tool['primary'] !== 'id') {
                    $aliases[$tool['primary']] ??= $tool['entity'];
                }
            }
        }
        foreach ($catalog as $name => $tool) {
            foreach ($tool['ids'] as $field) {
                $entity = $field === $tool['primary'] ? $tool['entity'] : ($aliases[$field] ?? $this->entityForField($field, $catalog));
                $catalog[$name]['id_entities'][$field] = $entity;
            }
        }

        return $catalog;
    }

    /**
     * @return list<string>
     */
    public function parts(string $name): array
    {
        $spaced = preg_replace('/([a-z])([A-Z])/', '$1 $2', $name) ?? $name;
        $parts = preg_split('/[^a-z0-9]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map($this->singular(...), $parts);
    }

    /**
     * Content words of an instruction, in order, normalized to the SBU vocabulary.
     *
     * @return list<string>
     */
    public function words(string $text): array
    {
        $words = [];
        foreach ($this->rawWords($text) as $raw) {
            if (in_array($raw, self::STOP_WORDS, true) || ctype_digit($raw) || strlen($raw) < 2) {
                continue;
            }
            $words[] = $this->normalize($raw);
        }

        return $words;
    }

    /**
     * @return list<string>
     */
    public function rawWords(string $text): array
    {
        $text = str_replace(['’s', "'s", '’', "'"], '', mb_strtolower($text));

        return preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function normalize(string $raw): string
    {
        $word = $this->singular(strtolower($raw));
        if (isset($this->known[$word])) {
            return $word;
        }
        $synonym = self::SYNONYMS[$word] ?? null;

        return $synonym !== null && isset($this->known[$synonym]) ? $synonym : $word;
    }

    public function isStopWord(string $raw): bool
    {
        return in_array($raw, self::STOP_WORDS, true);
    }

    public function isPlural(string $raw): bool
    {
        return $this->singular($raw) !== $raw;
    }

    public function singular(string $word): string
    {
        $word = strtolower($word);
        $length = strlen($word);
        if ($length < 3 || ! str_ends_with($word, 's')) {
            return $word;
        }
        if (in_array($word, ['status', 'stats', 'news', 'analytics', 'insights', 'address', 'access', 'business', 'this', 'has', 'was', 'does', 'its', 'yes', 'sms', 'cms', 'pos', 'series', 'always', 'previous', 'various', 'analysis', 'basis', 'bonus', 'canvas', 'alias', 'plus', 'gas', 'bus', 'lens', 'whats'], true)) {
            return match ($word) {
                'stats' => 'stat',
                'insights' => 'insight',
                default => $word,
            };
        }
        if (str_ends_with($word, 'ss') || str_ends_with($word, 'us') || str_ends_with($word, 'is')) {
            return $word;
        }
        if ($length > 4 && str_ends_with($word, 'ies')) {
            return substr($word, 0, -3).'y';
        }
        if (preg_match('/(ss|x|ch|sh|zz|status)es$/', $word) === 1) {
            return substr($word, 0, -2);
        }

        return substr($word, 0, -1);
    }

    public function isIdField(string $field): bool
    {
        return $field === 'id' || $field === 'uuid' || str_ends_with($field, '_id') || str_ends_with($field, '_uuid');
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, array<string, mixed>>
     */
    public function properties(array $meta): array
    {
        $properties = $meta['input_schema']['properties'] ?? [];
        if (! is_array($properties)) {
            return [];
        }
        unset($properties['confirm']);

        return array_map(static fn ($schema): array => is_array($schema) ? $schema : [], $properties);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function type(array $schema): string
    {
        $type = $schema['type'] ?? 'string';
        if (is_array($type)) {
            $type = array_values(array_diff($type, ['null']))[0] ?? 'string';
        }

        return is_string($type) ? $type : 'string';
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $scope
     * @return array<string, mixed>
     */
    private function describe(string $name, array $meta, array $scope): array
    {
        $parts = $this->parts($name);
        $readOnly = (bool) ($meta['read_only'] ?? false);
        $required = array_values(array_map('strval', is_array($meta['required'] ?? null) ? $meta['required'] : []));
        $properties = $this->properties($meta);

        $verb = $parts[0] ?? '';
        $nouns = array_slice($parts, 1);
        // Catalog aliases such as order.search put the verb last.
        if (str_contains($name, '.') && count($parts) === 2) {
            [$nouns, $verb] = [[$parts[0]], $parts[1]];
        } elseif ($readOnly && ! in_array($verb, [...self::COLLECTION_VERBS, ...self::READ_VERBS], true)) {
            $verb = '';
            $nouns = $parts;
        }
        $nouns = array_values(array_unique(array_map($this->normalize(...), array_diff($nouns, ['from', 'to', 'of', 'for', 'the', 'by', 'with', 'and', 'on', 'in']))));

        $ids = array_values(array_filter(array_map('strval', array_keys($properties)), $this->isIdField(...)));
        $collection = $readOnly && in_array($verb, self::COLLECTION_VERBS, true);
        $creates = in_array($verb, ['create', 'add', 'new', 'save', 'store', 'insert'], true);

        $primary = null;
        if (! $collection && ! $creates) {
            $bestRank = -1;
            foreach ($ids as $field) {
                $fieldParts = $this->parts((string) preg_replace('/_?(id|uuid)$/', '', $field));
                $head = end($fieldParts);
                $rank = $head === false ? false : array_search($head, $nouns, true);
                if ($rank !== false && $rank > $bestRank) {
                    $bestRank = $rank;
                    $primary = $field;
                }
            }
            if ($primary === null) {
                $primary = in_array('id', $ids, true) ? 'id' : (in_array('uuid', $ids, true) ? 'uuid' : null);
            }
            if ($primary === null && $nouns !== [] && ! in_array('dashboard', $nouns, true)) {
                $requiredIds = array_values(array_intersect($ids, $required));
                $ownsAlias = count($ids) === 1 && (in_array($ids[0], $required, true) || $this->mentionsAlias($ids[0], (string) ($meta['description'] ?? ''), $name));
                if (count($requiredIds) === 1 && $this->isGenericId($requiredIds[0])) {
                    $primary = $requiredIds[0];
                } elseif ($ownsAlias && ($readOnly || in_array($ids[0], $required, true) || in_array($verb, ['update', 'select'], true))) {
                    $primary = $ids[0];
                }
            }
        }

        $kind = match (true) {
            ! $readOnly => self::WRITE,
            $collection => self::COLLECTION,
            $primary !== null => self::DETAIL,
            default => self::OVERVIEW,
        };

        $entityParts = $nouns;
        if ($kind === self::WRITE && count($entityParts) > 1) {
            $entityParts = $this->trimWriteEntity($entityParts, $primary);
        }

        return [
            'name' => $name,
            'verb' => $verb,
            'nouns' => $nouns,
            'entity' => implode(' ', $entityParts),
            'kind' => $kind,
            'read_only' => $readOnly,
            'required' => $required,
            'properties' => $properties,
            'ids' => $ids,
            'primary' => $primary,
            'scope' => array_values(array_intersect($ids, $scope)),
            'id_entities' => [],
            'description' => (string) ($meta['description'] ?? ''),
        ];
    }

    /**
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function trimWriteEntity(array $parts, ?string $primary): array
    {
        if ($primary !== null && ! in_array($primary, ['id', 'uuid'], true)) {
            $fieldParts = $this->parts((string) preg_replace('/_?(id|uuid)$/', '', $primary));
            $rank = array_search(end($fieldParts), $parts, true);
            if ($rank !== false) {
                return array_slice($parts, 0, $rank + 1);
            }
        }
        while (count($parts) > 1 && in_array(end($parts), ['status', 'budget', 'price', 'total', 'featured', 'payment', 'result', 'listing', 'facebook'], true)) {
            array_pop($parts);
        }

        return $parts;
    }

    private function isGenericId(string $field): bool
    {
        return in_array($field, ['record_id', 'entity_id', 'item_id', 'object_id', 'tenant_id'], true);
    }

    private function mentionsAlias(string $field, string $description, string $name): bool
    {
        // get_merchant(tenant_id) and similar single-key detail tools.
        return $field === 'tenant_id' || str_contains($description, $field);
    }

    /**
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function entityForField(string $field, array $catalog): string
    {
        $parts = $this->parts((string) preg_replace('/_?(id|uuid)$/', '', $field));
        $entity = implode(' ', $parts);
        $entities = array_column(array_filter($catalog, static fn (array $tool): bool => $tool['kind'] === self::COLLECTION), 'entity');
        if (in_array($entity, $entities, true) || $parts === []) {
            return $entity;
        }
        $head = end($parts);
        if (in_array($parts[0], ['meta', 'external', 'provider', 'facebook', 'google', 'stripe'], true)) {
            return $entity;
        }
        foreach ($entities as $candidate) {
            $candidateParts = explode(' ', $candidate);
            if (end($candidateParts) === $head) {
                return $candidate;
            }
        }

        return $entity;
    }
}
