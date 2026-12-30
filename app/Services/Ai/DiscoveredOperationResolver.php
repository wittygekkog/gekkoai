<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Closure;

/**
 * Maps a chat instruction to one discovered MCP operation and fills its schema fields.
 * Follow-ups such as "details of this campaign" resolve against earlier reads in the same conversation.
 */
final class DiscoveredOperationResolver
{
    /** Spoken write verbs mapped to the verbs MCP tools use. */
    private const WRITE_VERBS = [
        'create' => ['create', 'add', 'save', 'store', 'insert', 'new'],
        'add' => ['add', 'create', 'save', 'store', 'insert'],
        'update' => ['update', 'edit', 'save', 'set', 'modify', 'change'],
        'edit' => ['update', 'edit', 'save', 'set', 'modify'],
        'modify' => ['update', 'edit', 'save', 'set', 'modify'],
        'change' => ['update', 'edit', 'save', 'set', 'change', 'override'],
        'set' => ['set', 'update', 'save', 'override'],
        'save' => ['save', 'update', 'create'],
        'delete' => ['delete', 'remove', 'destroy'],
        'remove' => ['remove', 'delete', 'destroy', 'clear'],
        'pause' => ['pause'],
        'resume' => ['resume'],
        'unpause' => ['resume'],
        'publish' => ['publish'],
        'unpublish' => ['unpublish'],
        'archive' => ['archive'],
        'clone' => ['clone', 'duplicate', 'copy'],
        'duplicate' => ['duplicate', 'clone', 'copy'],
        'sync' => ['sync', 'synchronize'],
        'synchronize' => ['sync', 'synchronize'],
        'approve' => ['approve'],
        'decline' => ['decline', 'reject'],
        'reject' => ['reject', 'decline'],
        'restore' => ['restore'],
        'cancel' => ['cancel'],
        'toggle' => ['toggle'],
        'reorder' => ['reorder'],
        'redeem' => ['redeem'],
        'regenerate' => ['regenerate'],
        'override' => ['override'],
        'refund' => ['refund'],
        'send' => ['send'],
        'activate' => ['activate', 'enable', 'set', 'toggle'],
        'deactivate' => ['deactivate', 'disable', 'set', 'toggle'],
        'link' => ['link'],
        'switch' => ['switch', 'select'],
        'select' => ['select', 'switch'],
        'complete' => ['complete'],
        'clear' => ['clear'],
    ];

    /** Verbs that are also common nouns or adjectives, so they count only as the leading word. */
    private const WEAK_WRITE_VERBS = ['set', 'save', 'link', 'switch', 'select', 'complete', 'clear', 'change', 'add', 'send', 'sync', 'duplicate', 'refund'];

    private const STATUSES = ['active', 'inactive', 'paused', 'draft', 'pending', 'archived', 'published', 'completed', 'cancelled', 'canceled', 'approved', 'rejected', 'suspended', 'expired', 'paid', 'unpaid', 'confirmed', 'failed'];

    private const DETAIL_WORDS = ['detail', 'info', 'information', 'specific', 'specifics', 'describe', 'description', 'inspect', 'open', 'profile', 'elaborate', 'explain', 'breakdown'];

    private const ORDINALS = ['first' => 0, '1st' => 0, 'second' => 1, '2nd' => 1, 'third' => 2, '3rd' => 2, 'fourth' => 3, '4th' => 3, 'fifth' => 4, '5th' => 4, 'last' => -1];

    /** @var array<string, array<string, mixed>> */
    private array $catalog = [];

    /** @var list<array<string, mixed>> */
    private array $memory = [];

    private ?Closure $lookup = null;

    private int $lookups = 0;

    public function __construct(
        private readonly McpVocabulary $vocabulary,
        private readonly McpResultReader $reader,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $operations
     */
    public function handles(string $intent, array $operations): bool
    {
        return isset($operations[$intent]) && ! str_starts_with($intent, 'booking.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{intent: string, parameters: array<string, mixed>, missing: list<string>, ambiguities: list<string>}|null
     */
    public function resolve(array $input): ?array
    {
        $operations = is_array($input['operations'] ?? null) ? $input['operations'] : [];
        $this->catalog = $this->vocabulary->catalog($operations);
        if ($this->catalog === []) {
            return null;
        }
        $this->lookup = ($input['lookup'] ?? null) instanceof Closure ? $input['lookup'] : null;
        $this->lookups = 0;
        $this->memory = $this->loadMemory(is_array($input['history'] ?? null) ? $input['history'] : []);

        $text = $this->withoutTenantName(trim((string) ($input['instruction'] ?? '')), (string) ($input['tenant_name'] ?? ''));
        $draftIntent = is_string($input['draft_intent'] ?? null) && isset($this->catalog[$input['draft_intent']]) ? $input['draft_intent'] : null;
        $draft = $draftIntent !== null && is_array($input['draft_parameters'] ?? null) ? $input['draft_parameters'] : [];

        $named = $this->namedRecords($text);
        $scan = $this->withoutNames($text, $named);

        if ($draftIntent !== null && $this->answersDraft($scan, $this->catalog[$draftIntent], $draft)) {
            return $this->answerDraft($text, $this->catalog[$draftIntent], $draft, $named);
        }

        $tool = $this->choose($scan, $named);
        if ($tool === null) {
            return $draftIntent !== null ? $this->answerDraft($text, $this->catalog[$draftIntent], $draft, $named) : null;
        }

        $carried = $draftIntent === $tool['name'] ? $draft : [];

        return $this->fill($text, $scan, $tool, $carried, $named, is_array($input['extracted'] ?? null) ? $input['extracted'] : []);
    }

    /**
     * Apply values typed into the clarification form.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $overrides
     * @param  array<string, array<string, mixed>>  $operations
     * @return array{parameters: array<string, mixed>, missing: list<string>}
     */
    public function override(string $intent, array $parameters, array $overrides, array $operations): array
    {
        $tool = $this->vocabulary->catalog($operations)[$intent];
        foreach ($overrides as $field => $value) {
            if (! is_string($field) || ! isset($tool['properties'][$field]) || ! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $clean = $this->coerce($tool, $field, is_string($value) ? trim($value) : $value);
            if ($clean !== null) {
                $parameters[$field] = $clean;
            }
        }

        return ['parameters' => $parameters, 'missing' => $this->missing($tool, $parameters)];
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return list<array<string, mixed>>
     */
    private function loadMemory(array $history): array
    {
        $memory = [];
        foreach ($history as $entry) {
            if (! is_array($entry) || ! is_array($entry['result'] ?? null)) {
                continue;
            }
            $group = $this->reader->remember(
                $this->catalog,
                (string) ($entry['operation'] ?? ''),
                is_array($entry['parameters'] ?? null) ? $entry['parameters'] : [],
                $entry['result'],
            );
            if ($group !== null) {
                $memory[] = $group;
            }
        }

        return $memory;
    }

    private function withoutTenantName(string $text, string $tenant): string
    {
        $letters = preg_replace('/[^a-z0-9]/', '', strtolower((string) preg_replace('/\.[a-z]{2,}$/i', '', $tenant))) ?? '';
        if (strlen($letters) < 5) {
            return $text;
        }
        // "campaign IQ" names the SBU, so it should not select a campaign tool.
        $pattern = '/\b'.implode('[\s-]?', str_split($letters)).'(\.[a-z]{2,})?\b/i';
        $stripped = trim((string) preg_replace($pattern, ' ', $text));

        return $this->vocabulary->words($stripped) === [] ? $text : $stripped;
    }

    /**
     * @return array<string, array<string, mixed>> entity => record
     */
    private function namedRecords(string $text): array
    {
        $haystack = ' '.$this->plain($text).' ';
        $found = [];
        $lengths = [];
        foreach ($this->memory as $group) {
            $entity = $group['entity'];
            if (isset($found[$entity])) {
                continue;
            }
            foreach ($group['records'] as $record) {
                foreach ([$record['label'], ...$record['refs']] as $candidate) {
                    $needle = $this->plain($candidate);
                    if (strlen($needle) < 3 || ctype_digit($needle) || ! str_contains($haystack, ' '.$needle.' ')) {
                        continue;
                    }
                    // A one-word label that is also a tool noun ("Sales", "Dashboard") is too ambiguous.
                    if (! str_contains($needle, ' ') && ($this->isToolNoun($needle) || $this->vocabulary->isStopWord($needle) || in_array($needle, self::STATUSES, true))) {
                        continue;
                    }
                    if (strlen($needle) > ($lengths[$entity] ?? 0)) {
                        $found[$entity] = $record;
                        $lengths[$entity] = strlen($needle);
                    }
                }
            }
        }

        // Prefer the longest label when one record name contains another.
        arsort($lengths);
        $kept = [];
        $keptLabels = [];
        foreach (array_keys($lengths) as $entity) {
            $label = $this->plain($found[$entity]['label']);
            foreach ($keptLabels as $longer) {
                if ($label !== '' && $label !== $longer && str_contains($longer, $label)) {
                    continue 2;
                }
            }
            $kept[$entity] = $found[$entity];
            $keptLabels[] = $label;
        }

        return $kept;
    }

    private function isToolNoun(string $word): bool
    {
        $word = $this->vocabulary->normalize($word);
        foreach ($this->catalog as $tool) {
            if (in_array($word, $tool['nouns'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $named
     */
    private function withoutNames(string $text, array $named): string
    {
        foreach ($named as $record) {
            if ($record['label'] !== '') {
                $text = str_ireplace($record['label'], ' ', $text);
            }
        }

        return trim((string) preg_replace('/["“][^"”]{2,}["”]/u', ' ', $text));
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $draft
     */
    private function answersDraft(string $scan, array $tool, array $draft): bool
    {
        if ($scan === '' || $this->missing($tool, $draft) === []) {
            return $scan === '';
        }
        if ($this->writeVerb($scan) !== null) {
            return false;
        }
        $raw = $this->vocabulary->rawWords($scan);
        if (array_intersect($raw, ['list', 'show', 'what', 'which', 'how', 'give', 'provide', 'find', 'search', 'display', 'tell']) !== [] && count($raw) > 2) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $draft
     * @param  array<string, array<string, mixed>>  $named
     * @return array{intent: string, parameters: array<string, mixed>, missing: list<string>, ambiguities: list<string>}
     */
    private function answerDraft(string $text, array $tool, array $draft, array $named): array
    {
        $parameters = $this->keyedValues($text, $tool) + $draft;
        $missing = $this->missing($tool, $parameters);
        $ambiguities = [];
        $answer = trim($text, " \t\n\r\"'.");

        if ($missing !== [] && $answer !== '') {
            $field = $missing[0];
            $value = null;
            if (in_array($field, $tool['ids'], true)) {
                $entity = $tool['id_entities'][$field] ?? '';
                $value = $named[$entity]['id'] ?? $this->explicitId($answer, $field, $entity, true);
                if ($value === null && preg_match('/^(?:id\s*|#)?(\d{1,12})$/i', $answer, $match) === 1) {
                    $value = $match[1];
                }
                if ($value === null) {
                    $group = $this->groupFor($entity) ?? $this->fetchGroup($entity, [], $parameters);
                    $record = $group === null ? null : ($this->ordinalRecord($answer, $group['records']) ?? $this->bestMatch($answer, $group['records']));
                    $value = $record['id'] ?? null;
                }
            } else {
                $value = $answer;
            }
            $clean = $value === null ? null : $this->coerce($tool, $field, $value);
            if ($clean !== null) {
                $parameters[$field] = $clean;
            }
        }

        $parameters = $this->fillLinkedIds($tool, $parameters);

        return $this->outcome($tool, $parameters, $ambiguities);
    }

    /**
     * @param  array<string, array<string, mixed>>  $named
     * @return array<string, mixed>|null
     */
    private function choose(string $scan, array $named): ?array
    {
        $raw = $this->vocabulary->rawWords($scan);
        $words = array_values(array_unique($this->vocabulary->words($scan)));
        $writeVerb = $this->writeVerb($scan);

        $candidates = array_filter($this->catalog, function (array $tool) use ($writeVerb): bool {
            if ($writeVerb === null) {
                return $tool['read_only'];
            }

            return ! $tool['read_only'] && in_array($tool['verb'], self::WRITE_VERBS[$writeVerb] ?? [$writeVerb], true);
        });

        $mentioned = $this->mentionedEntities($words);
        $focus = $this->focusEntity($scan, $mentioned);
        $implicit = false;
        if ($focus === null) {
            $focus = array_key_first($named);
            if ($focus === null && $this->memory !== [] && $this->refersBack($raw) && ! $this->matchesAnyNoun($words, $candidates)) {
                $focus = $this->memory[0]['entity'];
            }
            $implicit = $focus !== null;
        }

        $wantsDetail = $this->wantsDetail($scan, $raw, $focus, $named, $implicit);

        $best = null;
        $bestScore = 0.0;
        foreach ($candidates as $tool) {
            $score = $this->score($tool, $words, $raw, $focus, $implicit, $wantsDetail, $writeVerb);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $tool;
            }
        }

        return $bestScore >= 3.0 ? $best : null;
    }

    private function writeVerb(string $scan): ?string
    {
        $raw = $this->vocabulary->rawWords($scan);
        $lead = ['please', 'kindly', 'can', 'could', 'would', 'will', 'you', 'i', 'we', 'want', 'need', 'would', 'like', 'to', 'now', 'then', 'and', 'ok', 'okay', 'just', 'go', 'ahead', 'help', 'me', 'lets', 'let', 'us', 'also'];
        $index = 0;
        while (isset($raw[$index]) && in_array($raw[$index], $lead, true)) {
            $index++;
        }
        $first = $raw[$index] ?? '';
        if (isset(self::WRITE_VERBS[$first])) {
            return $first;
        }
        foreach ($this->catalog as $tool) {
            if (! $tool['read_only'] && $tool['verb'] === $first && ! in_array($first, ['record', 'quote', 'check', 'get'], true)) {
                return $first;
            }
        }
        if (in_array($first, ['list', 'show', 'what', 'whats', 'which', 'how', 'who', 'when', 'where', 'why', 'is', 'are', 'give', 'provide', 'get', 'find', 'search', 'display', 'view', 'tell', 'check', 'see'], true)) {
            return null;
        }
        foreach ($raw as $position => $word) {
            if (isset(self::WRITE_VERBS[$word]) && ! in_array($word, self::WEAK_WRITE_VERBS, true)) {
                $previous = $raw[$position - 1] ?? '';
                if (! in_array($previous, ['the', 'a', 'an', 'of', 'last', 'latest'], true)) {
                    return $word;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private function mentionedEntities(array $words): array
    {
        $entities = [];
        foreach ($this->catalog as $tool) {
            if (in_array($tool['kind'], [McpVocabulary::COLLECTION, McpVocabulary::DETAIL], true) && $tool['nouns'] !== []) {
                $hits = count(array_intersect($tool['nouns'], $words));
                if ($hits > 0 && in_array(end($tool['nouns']), $words, true)) {
                    $entities[$tool['entity']] = $hits;
                }
            }
        }

        return array_map('strval', array_keys($entities));
    }

    /**
     * The thing being asked for: "ads of this campaign" asks for ads, "campaign objectives" for objectives.
     *
     * @param  list<string>  $mentioned
     */
    private function focusEntity(string $scan, array $mentioned): ?string
    {
        if ($mentioned === []) {
            return null;
        }
        $byHead = [];
        foreach ($mentioned as $entity) {
            $parts = explode(' ', $entity);
            $byHead[end($parts)][] = $entity;
        }
        $words = $this->vocabulary->words($scan);
        $pick = function (string $head) use ($byHead, $words): string {
            $options = $byHead[$head];
            usort($options, function (string $a, string $b) use ($words): int {
                $rate = static fn (string $entity): int => count(array_intersect(explode(' ', $entity), $words)) * 10 - count(array_diff(explode(' ', $entity), $words));

                return $rate($b) <=> $rate($a);
            });

            return $options[0];
        };

        $focus = null;
        $previousWasEntity = false;
        foreach ($this->vocabulary->rawWords($scan) as $raw) {
            $word = $this->vocabulary->normalize($raw);
            if (isset($byHead[$word]) && ! $this->vocabulary->isStopWord($raw)) {
                if ($focus === null || $previousWasEntity) {
                    $focus = $pick($word);
                }
                $previousWasEntity = true;

                continue;
            }
            if ($focus !== null && in_array($raw, ['of', 'for', 'in', 'from', 'under', 'on', 'inside', 'within', 'about', 'and', 'or', 'with', 'by', 'to', 'at', 'belonging', 'related'], true)) {
                break;
            }
        }

        return $focus;
    }

    /**
     * @param  list<string>  $raw
     */
    private function refersBack(array $raw): bool
    {
        return array_intersect($raw, ['it', 'its', 'this', 'that', 'detail', 'details', 'info', 'information', 'more', ...array_map('strval', array_keys(self::ORDINALS))]) !== [];
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, array<string, mixed>>  $candidates
     */
    private function matchesAnyNoun(array $words, array $candidates): bool
    {
        foreach ($candidates as $tool) {
            if (array_intersect($tool['nouns'], $words) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $raw
     * @param  array<string, array<string, mixed>>  $named
     */
    private function wantsDetail(string $scan, array $raw, ?string $focus, array $named, bool $implicit): bool
    {
        if ($focus === null) {
            return false;
        }
        $parts = explode(' ', $focus);
        $head = end($parts);
        $position = null;
        foreach ($raw as $index => $word) {
            if ($this->vocabulary->normalize($word) === $head) {
                $position = $index;
                break;
            }
        }
        $plural = $position !== null && $this->vocabulary->isPlural($raw[$position]);
        $before = $position === null ? [] : array_slice($raw, max(0, $position - 3), min(3, $position));

        $detailTool = $this->toolFor($focus, McpVocabulary::DETAIL);
        if ($detailTool !== null && $this->explicitId($scan, (string) $detailTool['primary'], $focus, true) !== null) {
            return true;
        }
        if (isset($named[$focus]) || $implicit) {
            return ! $plural || array_intersect($raw, ['list', 'all']) === [];
        }
        if (array_intersect($raw, ['list', 'all', 'every', 'many', 'search', 'browse']) !== []) {
            return false;
        }
        if ($plural) {
            return false;
        }
        if (array_intersect($before, ['this', 'that', 'same', 'said', 'above', ...array_map('strval', array_keys(self::ORDINALS))]) !== []) {
            return true;
        }
        foreach ($raw as $word) {
            if (in_array($this->vocabulary->singular($word), self::DETAIL_WORDS, true) || in_array($word, self::DETAIL_WORDS, true)) {
                return true;
            }
        }
        if (preg_match('/\b(more|tell me|know)\b.*\babout\b|\babout (the|this|that)\b/i', $scan) === 1) {
            return true;
        }
        // "the status of the campaign", "when does the campaign end"
        if (preg_match('/\b(status|budget|performance|results?|summary|owner|schedule|price|cost|revenue|roi|clicks|impressions|dates?|location)\s+(of|for)\b/i', $scan) === 1) {
            return true;
        }
        if (preg_match('/\b(when|where|who)\b/i', $scan) === 1 && $position !== null) {
            return true;
        }

        // "show the active campaign" after a list, or "show campaign Unwind".
        if ($position !== null && in_array('the', $before, true) && $this->groupFor($focus) !== null) {
            return true;
        }

        return $position !== null && $detailTool !== null && $this->trailingName($scan, $focus) !== null;
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  list<string>  $words
     * @param  list<string>  $raw
     */
    private function score(array $tool, array $words, array $raw, ?string $focus, bool $implicit, bool $wantsDetail, ?string $writeVerb): float
    {
        $nouns = $tool['nouns'];
        $hits = array_values(array_intersect($nouns, $words));
        $isFocus = $focus !== null && ($tool['entity'] === $focus || ($tool['kind'] === McpVocabulary::WRITE && str_starts_with($tool['entity'].' ', $focus.' ')));

        $descriptionHits = 0;
        if ($hits === [] && ! $isFocus) {
            $description = array_unique($this->vocabulary->words($tool['description']));
            $descriptionHits = count(array_diff(array_intersect($words, $description), [...self::STATUSES, 'list', 'get', 'show', 'search', 'find', 'return', 'load', 'detail', 'info', 'status', 'sbu']));
            if ($descriptionHits === 0 || $focus !== null) {
                return 0.0;
            }
            // Description-only matches need two words, or one distinctive word for a lookup-style tool.
            $score = $descriptionHits * 2.0 + ($descriptionHits === 1 && $this->distinctive($words, $tool) ? 1.5 : 0.0);
        } else {
            $score = 4.0 * count($hits);
            if ($isFocus) {
                $score += $implicit ? 6.0 : 3.0;
            }
            $score -= 1.5 * count(array_diff($nouns, $words)) * ($implicit && $isFocus ? 0 : 1);
            if ($nouns !== [] && ! $isFocus && ! in_array(end($nouns), $words, true)) {
                $score -= 1.5;
            }
            $description = array_unique($this->vocabulary->words($tool['description']));
            $score += min(1.5, 0.5 * count(array_diff(array_intersect($words, $description), $nouns)));
        }

        if ($tool['kind'] === McpVocabulary::WRITE) {
            $preferred = self::WRITE_VERBS[$writeVerb] ?? [$writeVerb];
            $score += $tool['verb'] === $preferred[0] ? 1.0 : 0.0;
            if (in_array($writeVerb, ['activate', 'deactivate'], true) && in_array('status', $nouns, true)) {
                $score += 3.0;
            }
            // "sync campaigns from providers" versus "to providers".
            foreach (['from', 'to'] as $direction) {
                if (in_array($direction, $this->vocabulary->parts($tool['name']), true) && in_array($direction, $raw, true)) {
                    $score += 1.0;
                }
            }

            return $score - 0.1 * count($tool['required']);
        }

        if ($tool['kind'] === McpVocabulary::DETAIL) {
            $score += $wantsDetail ? 4.0 : -3.0;
        } elseif ($tool['kind'] === McpVocabulary::COLLECTION) {
            $score += $wantsDetail ? -1.0 : 3.0;
        } else {
            if (in_array('dashboard', $nouns, true) && in_array('dashboard', $words, true)) {
                $score += 8.0;
            }
            if ($hits !== [] && count($hits) === count($nouns)) {
                $score += 2.0;
            }
        }

        return $score - 0.1 * count($tool['required']);
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, mixed>  $tool
     */
    private function distinctive(array $words, array $tool): bool
    {
        $description = $this->vocabulary->words($tool['description']);
        foreach (array_intersect($words, $description) as $word) {
            if (strlen($word) < 5 || in_array($word, [...self::STATUSES, 'search', 'return', 'detail', 'status', 'information'], true)) {
                continue;
            }
            $uses = 0;
            foreach ($this->catalog as $other) {
                if ($other['read_only'] === $tool['read_only'] && in_array($word, $this->vocabulary->words($other['description']), true)) {
                    $uses++;
                }
            }
            if ($uses === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toolFor(string $entity, string $kind): ?array
    {
        foreach ($this->catalog as $tool) {
            if ($tool['kind'] === $kind && $tool['entity'] === $entity) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @param  array<string, array<string, mixed>>  $named
     * @param  array<string, mixed>  $extracted
     * @return array{intent: string, parameters: array<string, mixed>, missing: list<string>, ambiguities: list<string>}
     */
    private function fill(string $text, string $scan, array $tool, array $parameters, array $named, array $extracted): array
    {
        $parameters = $this->keyedValues($text, $tool) + $parameters;
        $properties = $tool['properties'];
        $ambiguities = [];
        $status = $this->status($scan);

        // Values the shared parser already found, kept only when this tool declares them.
        foreach (['email', 'mobile', 'guests', 'arrival', 'departure', 'reference'] as $field) {
            if (isset($properties[$field], $extracted[$field]) && ! isset($parameters[$field])) {
                $parameters[$field] = $extracted[$field];
            }
        }
        $parameters = $this->fillDates($tool, $parameters, $extracted);

        $searchField = $this->searchField($tool);
        $query = $this->searchQuery($text);

        // Primary record first so a linked parent id can be copied from it.
        $fields = $tool['ids'];
        usort($fields, static fn (string $a, string $b): int => ($b === $tool['primary']) <=> ($a === $tool['primary']));
        foreach ($fields as $field) {
            $parameters = $this->fillLinkedIds($tool, $parameters);
            if (isset($parameters[$field])) {
                continue;
            }
            $entity = $tool['id_entities'][$field] ?? '';
            $primary = $field === $tool['primary'];
            $required = in_array($field, $tool['required'], true);

            $id = $this->explicitId($scan, $field, $entity, $primary);
            if ($id === null && isset($named[$entity])) {
                $id = $named[$entity]['id'];
            }
            if ($id === null) {
                $referenced = $this->references($scan, $entity);
                $mentioned = $this->mentions($scan, $entity);
                $wanted = $primary || $required || (! in_array($field, $tool['scope'], true) && $mentioned && $tool['kind'] === McpVocabulary::COLLECTION)
                    || (in_array($field, $tool['scope'], true) && $mentioned && $this->groupFor($entity) !== null);
                if (! $wanted) {
                    continue;
                }
                // A write never guesses its target from an unrelated earlier read.
                if (! $tool['read_only'] && $primary && ! $referenced && $this->trailingName($scan, $entity) === null && $query === null && $this->ordinal($scan) === null) {
                    continue;
                }
                $name = ($primary ? $query : null) ?? $this->trailingName($scan, $entity);
                // For "active ads", the status describes the ads, but a parent of that status is the best first guess.
                [$id, $question] = $this->resolveRecord($entity, $primary || ! $this->mentions($scan, $tool['entity']) || $this->ordinalNear($scan, $entity) ? $scan : '', $name, $status, $parameters);
                if ($question !== null && ($primary || $required)) {
                    $ambiguities[] = $question;
                }
            }
            if ($id !== null) {
                $clean = $this->coerce($tool, $field, $id);
                if ($clean !== null) {
                    $parameters[$field] = $clean;
                }
            }
        }
        $parameters = $this->fillLinkedIds($tool, $parameters);

        if ($tool['kind'] === McpVocabulary::DETAIL && isset($properties['reference']) && ! isset($parameters['reference']) && ! isset($parameters[(string) $tool['primary']])) {
            if (preg_match('/\b([A-Z]{2,}[A-Z0-9]*-[A-Z0-9-]{2,})\b/', $text, $match) === 1) {
                $parameters['reference'] = $match[1];
                $ambiguities = [];
            }
        }

        if ($status !== null && isset($properties['status']) && ! isset($parameters['status'])
            && ($tool['kind'] === McpVocabulary::COLLECTION || (! $tool['read_only'] && (in_array('status', $tool['required'], true) || preg_match('/\b(to|as)\s+'.$status.'\b/i', $scan) === 1)))) {
            $clean = $this->statusValue($tool, $status);
            if ($clean !== null) {
                $parameters['status'] = $clean;
            }
        }

        if ($searchField !== null && ! isset($parameters[$searchField])) {
            $query ??= isset($extracted['reference']) ? (string) $extracted['reference'] : null;
            if ($query === null && $tool['kind'] === McpVocabulary::COLLECTION) {
                $query = isset($named[$tool['entity']]) ? $named[$tool['entity']]['label'] : $this->trailingName($scan, $tool['entity']);
            }
            if ($query !== null && $query !== '') {
                $parameters[$searchField] = $query;
            }
        }

        if ($tool['kind'] === McpVocabulary::COLLECTION && preg_match('/\b(?:top|first|last|latest|recent)\s+(\d{1,3})\b|\b(\d{1,3})\s+(?:latest|recent|last)\b/i', $scan, $match) === 1) {
            $limit = (int) (($match[1] ?? '') !== '' ? $match[1] : $match[2]);
            foreach (['limit', 'per_page', 'page_size'] as $field) {
                if (isset($properties[$field]) && $limit > 0) {
                    $parameters[$field] = $limit;
                    break;
                }
            }
        }

        if (! $tool['read_only']) {
            $parameters = $this->fillWriteValues($text, $tool, $parameters);
        }

        return $this->outcome($tool, $parameters, $ambiguities);
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $ambiguities
     * @return array{intent: string, parameters: array<string, mixed>, missing: list<string>, ambiguities: list<string>}
     */
    private function outcome(array $tool, array $parameters, array $ambiguities): array
    {
        $parameters = array_intersect_key($parameters, $tool['properties']);
        $missing = $this->missing($tool, $parameters);
        if ($missing !== [] && $ambiguities === []) {
            foreach ($missing as $field) {
                if (in_array($field, $tool['ids'], true)) {
                    $entity = $tool['id_entities'][$field] ?? '';
                    $group = $this->groupFor($entity);
                    if ($group !== null && count($group['records']) > 1) {
                        $ambiguities[] = $this->choiceQuestion($entity, $group['records']);
                        break;
                    }
                }
            }
        }

        return ['intent' => $tool['name'], 'parameters' => $parameters, 'missing' => $missing, 'ambiguities' => $missing === [] ? [] : $ambiguities];
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @return list<string>
     */
    private function missing(array $tool, array $parameters): array
    {
        $missing = [];
        foreach ($tool['required'] as $field) {
            if (! isset($parameters[$field]) || $parameters[$field] === '') {
                $missing[] = $field;
            }
        }
        // Tools such as get_order accept either an id or a reference, but need one of them.
        $primary = $tool['primary'];
        if ($tool['kind'] === McpVocabulary::DETAIL && $primary !== null && ! isset($parameters[$primary]) && ! in_array($primary, $missing, true)) {
            $alternatives = array_intersect(['reference', 'slug', 'code', 'email'], array_keys($tool['properties']));
            if ($alternatives !== [] && array_intersect($alternatives, array_keys($parameters)) === [] && ! in_array($primary, $tool['scope'], true)) {
                $missing[] = $primary;
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: int|string|null, 1: ?string}
     */
    private function resolveRecord(string $entity, string $scan, ?string $name, ?string $status, array $context): array
    {
        $group = $this->groupFor($entity);

        // "details of the unwind campaign": a distinctive word from a record seen earlier.
        if ($name === null && $group !== null && $this->ordinal($scan) === null && preg_match('/\b(this|that|it|its)\b/i', $scan) !== 1) {
            $loose = $this->looseMatches($entity, $scan);
            if (count($loose) === 1) {
                return [$loose[0]['id'], null];
            }
        }

        if ($name !== null) {
            $known = [];
            foreach ($this->memory as $earlier) {
                if ($earlier['entity'] === $entity) {
                    array_push($known, ...$earlier['records']);
                }
            }
            $matches = $this->matches($name, $known);
            if ($matches === []) {
                $fetched = $this->fetchGroup($entity, ['query' => $name], $context);
                $matches = $fetched === null ? [] : $this->matches($name, $fetched['records']);
                if ($matches === [] && $fetched !== null && count($fetched['records']) === 1 && $fetched['searched']) {
                    $matches = $fetched['records'];
                }
            }
            if (count($matches) === 1) {
                return [$matches[0]['id'], null];
            }
            if (count($matches) > 1) {
                return [null, $this->choiceQuestion($entity, $matches)];
            }

            return [null, 'I could not find '.$this->article($entity).' '.$entity.' named "'.$name.'".'];
        }

        if ($group !== null && $this->ordinal($scan) !== null) {
            // Ordinals refer to the most recent list of that entity.
            foreach ($this->memory as $earlier) {
                if ($earlier['entity'] === $entity && ($this->catalog[$earlier['operation']]['kind'] ?? '') === McpVocabulary::COLLECTION) {
                    $record = $this->ordinalRecord($scan, $earlier['records']);
                    if ($record !== null) {
                        return [$record['id'], null];
                    }
                    break;
                }
            }
        }

        $records = $group['records'] ?? [];
        if ($status !== null) {
            $filtered = array_values(array_filter($records, static fn (array $record): bool => $record['status'] === $status));
            $hasStatuses = array_filter(array_column($records, 'status')) !== [];
            if ($filtered !== [] || ! $hasStatuses && $records !== []) {
                $records = $filtered !== [] ? $filtered : $records;
            } else {
                $records = [];
            }
        }
        if ($records === []) {
            $fetched = $this->fetchGroup($entity, $status !== null ? ['status' => $status] : [], $context);
            $records = $fetched['records'] ?? [];
            if ($status !== null) {
                $filtered = array_values(array_filter($records, static fn (array $record): bool => $record['status'] === $status));
                $records = $filtered !== [] ? $filtered : $records;
            }
        }

        return match (count($records)) {
            0 => [null, null],
            1 => [$records[0]['id'], null],
            default => [null, $this->choiceQuestion($entity, $records)],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function looseMatches(string $entity, string $scan): array
    {
        $terms = array_filter(
            $this->vocabulary->rawWords($scan),
            fn (string $word): bool => strlen($word) >= 4 && ! ctype_digit($word) && ! $this->vocabulary->isStopWord($word)
                && ! in_array($word, self::STATUSES, true) && ! in_array($this->vocabulary->singular($word), self::DETAIL_WORDS, true)
                && ! isset(self::WRITE_VERBS[$word]) && ! $this->isToolNoun($word),
        );
        if ($terms === []) {
            return [];
        }
        $scores = [];
        $records = [];
        foreach ($this->memory as $group) {
            if ($group['entity'] !== $entity) {
                continue;
            }
            foreach ($group['records'] as $record) {
                $hits = count(array_intersect($terms, $this->vocabulary->rawWords($record['label'])));
                if ($hits > 0) {
                    $scores[(string) $record['id']] = $hits;
                    $records[(string) $record['id']] = $record;
                }
            }
        }
        if ($scores === []) {
            return [];
        }
        $top = max($scores);

        return array_values(array_intersect_key($records, array_filter($scores, static fn (int $score): bool => $score === $top)));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function groupFor(string $entity): ?array
    {
        foreach ($this->memory as $group) {
            if ($group['entity'] === $entity) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Run the entity's own list tool through the pipeline's authorized lookup.
     *
     * @param  array<string, string>  $filters
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function fetchGroup(string $entity, array $filters, array $context): ?array
    {
        $tool = $this->toolFor($entity, McpVocabulary::COLLECTION);
        if ($tool === null || $this->lookup === null || $this->lookups >= 2) {
            return null;
        }
        $parameters = $this->fillLinkedIds($tool, array_intersect_key($context, array_flip($tool['ids'])));
        if ($this->missing($tool, $parameters) !== []) {
            return null;
        }
        $searched = false;
        $searchField = $this->searchField($tool);
        if (isset($filters['query']) && $searchField !== null) {
            $parameters[$searchField] = $filters['query'];
            $searched = true;
        }
        if (isset($filters['status'], $tool['properties']['status'])) {
            $value = $this->statusValue($tool, $filters['status']);
            if ($value !== null) {
                $parameters['status'] = $value;
            }
        }
        $this->lookups++;
        $result = ($this->lookup)($tool['name'], $parameters);
        if (! is_array($result)) {
            return null;
        }
        $group = $this->reader->remember($this->catalog, $tool['name'], $parameters, $result);
        if ($group === null) {
            return null;
        }
        $this->memory[] = $group;

        return $group + ['searched' => $searched];
    }

    /**
     * Copy parent ids (campaign_id of an ad) from the chosen record or from earlier reads.
     *
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function fillLinkedIds(array $tool, array $parameters): array
    {
        $primary = $tool['primary'];
        $record = null;
        if ($primary !== null && isset($parameters[$primary])) {
            foreach ($this->memory as $group) {
                if ($group['entity'] !== $tool['entity']) {
                    continue;
                }
                foreach ($group['records'] as $candidate) {
                    if ((string) $candidate['id'] === (string) $parameters[$primary]) {
                        $record = $candidate['links'] + $group['parameters'];
                        break 2;
                    }
                }
            }
        }
        foreach ($tool['ids'] as $field) {
            if (isset($parameters[$field]) || $field === $primary || ! in_array($field, $tool['required'], true)) {
                continue;
            }
            $value = $record[$field] ?? null;
            if ($value !== null && ($clean = $this->coerce($tool, $field, $value)) !== null) {
                $parameters[$field] = $clean;
            }
        }

        return $parameters;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function choiceQuestion(string $entity, array $records): string
    {
        $lines = ['Which '.($entity !== '' ? $entity : 'record').' do you mean?'];
        foreach (array_slice($records, 0, 8) as $record) {
            $lines[] = '• #'.$record['id'].' '.$record['label'].($record['status'] !== '' ? ' ('.$record['status'].')' : '');
        }
        if (count($records) > 8) {
            $lines[] = '…and '.(count($records) - 8).' more.';
        }
        $lines[] = 'Reply with its ID or name.';

        return implode("\n", $lines);
    }

    private function article(string $word): string
    {
        return preg_match('/^[aeiou]/i', $word) === 1 ? 'an' : 'a';
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function matches(string $name, array $records): array
    {
        $needle = $this->plain($name);
        if ($needle === '') {
            return [];
        }
        $exact = [];
        $partial = [];
        $terms = explode(' ', $needle);
        foreach ($records as $record) {
            $key = (string) $record['id'];
            foreach ([$record['label'], ...$record['refs']] as $candidate) {
                $haystack = $this->plain($candidate);
                if ($haystack === '') {
                    continue;
                }
                if ($haystack === $needle) {
                    $exact[$key] = $record;
                    break;
                }
                $all = true;
                foreach ($terms as $term) {
                    if (! str_contains($haystack, $term)) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    $partial[$key] = $record;
                }
            }
        }

        return array_values($exact !== [] ? $exact : $partial);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    private function bestMatch(string $name, array $records): ?array
    {
        $matches = $this->matches($name, $records);
        if ($matches === []) {
            $terms = array_diff($this->vocabulary->rawWords($name), ['the', 'one', 'that', 'this', 'it', 'is', 'use', 'a', 'please', 'i', 'mean']);
            $matches = $terms === [] ? [] : $this->matches(implode(' ', $terms), $records);
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function ordinal(string $scan): ?int
    {
        foreach ($this->vocabulary->rawWords($scan) as $word) {
            if (array_key_exists($word, self::ORDINALS)) {
                // "last 5 orders" and "last week" are not ordinals.
                if ($word === 'last' && preg_match('/\blast\s+(\d|week|month|year|night|days?|time|sync|update)/i', $scan) === 1) {
                    return null;
                }

                return self::ORDINALS[$word];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    private function ordinalRecord(string $scan, array $records): ?array
    {
        $index = $this->ordinal($scan);
        if ($index === null || $records === []) {
            return null;
        }

        return $index === -1 ? $records[count($records) - 1] : ($records[$index] ?? null);
    }

    private function ordinalNear(string $scan, string $entity): bool
    {
        $pattern = $this->entityPattern($entity);

        return $pattern !== null && preg_match('/\b('.implode('|', array_keys(self::ORDINALS)).')\s+(\w+\s+)?'.$pattern.'\b/i', $scan) === 1;
    }

    private function mentions(string $scan, string $entity): bool
    {
        $parts = explode(' ', $entity);

        return $entity !== '' && in_array(end($parts), $this->vocabulary->words($scan), true);
    }

    private function references(string $scan, string $entity): bool
    {
        if (preg_match('/\b(it|its|this|that|same|above)\b/i', $scan) !== 1) {
            return false;
        }

        return $this->mentions($scan, $entity) || preg_match('/\b(it|its|this one|that one)\b/i', $scan) === 1;
    }

    /**
     * Raw words in the text that stand for the entity, including synonyms.
     */
    private function entityPattern(string $entity): ?string
    {
        $parts = explode(' ', $entity);
        $head = end($parts);
        if ($head === '') {
            return null;
        }
        $options = [$head.'(?:e?s)?'];
        if (str_ends_with($head, 'y')) {
            $options[] = substr($head, 0, -1).'ies';
        }
        foreach (['ad', 'ads', 'advert', 'adverts', 'advertisement', 'advertisements', 'event', 'events', 'ticket', 'tickets', 'project', 'projects', 'enquiry', 'enquiries', 'administrator', 'client', 'clients', 'buyer', 'reservation', 'coupon', 'plan'] as $alias) {
            if ($this->vocabulary->normalize($alias) === $head) {
                $options[] = $alias;
            }
        }

        return '(?:'.implode('|', $options).')';
    }

    private function explicitId(string $scan, string $field, string $entity, bool $primary): ?string
    {
        $id = '(\d{1,12}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';
        $end = '(?![\w\/-]|[.,:]\d)';
        if ($field !== 'id' && preg_match('/\b'.preg_quote($field, '/').'\s*[:=#]?\s*'.$id.$end.'/i', $scan, $match) === 1) {
            return $match[1];
        }
        $pattern = $this->entityPattern($entity);
        if ($pattern !== null && preg_match('/\b'.$pattern.'\s*(?:(?:with\s+)?(?:id|no\.?|number)\s*[:=#]?\s*|#\s*)?'.$id.$end.'/i', $scan, $match) === 1) {
            return $match[1];
        }
        if ($primary && preg_match('/(?:#|\b(?:id|number)\s*[:=#]?\s*)'.$id.$end.'/i', $scan, $match, PREG_OFFSET_CAPTURE) === 1) {
            // In "activities of campaign #36" the id belongs to the campaign.
            $before = substr($scan, 0, $match[0][1]);
            $parts = explode(' ', $entity);
            if (preg_match('/([a-z]+)[\s:]*$/i', $before, $owner) === 1) {
                $word = $this->vocabulary->normalize(strtolower($owner[1]));
                if ($word !== end($parts) && $this->mentionedEntities([$word]) !== []) {
                    return null;
                }
            }

            return $match[1][0];
        }

        return null;
    }

    private function searchQuery(string $text): ?string
    {
        if (preg_match('/["“]([^"”]{2,120})["”]/u', $text, $match) === 1) {
            return trim($match[1]);
        }
        if (preg_match('/\b(?:named|called|titled|containing|contains|matching|that match(?:es)?|with (?:the )?(?:name|title)|search(?:ing)? for|looking for)\s+(.{2,80}?)[?.!]*$/i', $text, $match) === 1) {
            return trim($match[1]);
        }

        return null;
    }

    /**
     * A proper name right after the entity noun: "show campaign Unwind Weekend".
     */
    private function trailingName(string $scan, string $entity): ?string
    {
        $pattern = $this->entityPattern($entity);
        if ($pattern === null || preg_match('/\b(?i:'.$pattern.')\s*:?\s+([\p{Lu}\d][\p{L}\p{N}@&\'’\/ .-]{1,80}?)[?.!]*$/u', $scan, $match) !== 1) {
            return null;
        }
        $name = trim($match[1]);
        $name = trim((string) preg_replace('/\s+(?:to|as|with|from|for|in|on|and|please)\b.*$/i', '', $name));
        $first = strtolower((string) strtok($name, ' '));
        if ($name === '' || ctype_digit($name) || $this->vocabulary->isStopWord($first) || $this->isToolNoun($first) || in_array($first, ['id', 'iq', 'details', 'info', 'information'], true)) {
            return null;
        }
        if (preg_match('/^(to|as|with|from|for|in|on|and|budget|status)\b/i', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $tool
     */
    private function searchField(array $tool): ?string
    {
        foreach (['q', 'search', 'query', 'keyword', 'keywords', 'term'] as $field) {
            if (isset($tool['properties'][$field])) {
                return $field;
            }
        }

        return null;
    }

    private function status(string $scan): ?string
    {
        foreach ($this->vocabulary->rawWords($scan) as $word) {
            if (in_array($word, self::STATUSES, true)) {
                return $word;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $tool
     */
    private function statusValue(array $tool, string $status): int|string|bool|null
    {
        $schema = $tool['properties']['status'];
        $type = $this->vocabulary->type($schema);
        if ($type === 'boolean') {
            return in_array($status, ['active', 'published'], true) ? true : (in_array($status, ['inactive', 'archived'], true) ? false : null);
        }
        // Numeric status codes differ per SBU, so they are never guessed.
        if ($type !== 'string') {
            return null;
        }

        return $this->coerce($tool, 'status', $status);
    }

    /**
     * @param  array<string, mixed>  $tool
     * @return array<string, mixed>
     */
    private function keyedValues(string $text, array $tool): array
    {
        $values = [];
        if (preg_match_all('/\b([a-z][a-z0-9_]*)\s*[=:]\s*(?:"([^"]*)"|([^\s,;]+))/i', $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($matches as $match) {
            $field = strtolower($match[1]);
            if (! isset($tool['properties'][$field])) {
                continue;
            }
            $raw = ($match[3] ?? '') !== '' ? rtrim($match[3], '.') : $match[2];
            $clean = $this->coerce($tool, $field, $raw);
            if ($clean !== null) {
                $values[$field] = $clean;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    private function fillDates(array $tool, array $parameters, array $extracted): array
    {
        $from = $extracted['arrival'] ?? null;
        $to = $extracted['departure'] ?? null;
        if ($from === null) {
            return $parameters;
        }
        $pairs = [['date_from', 'date_to'], ['from', 'to'], ['from_date', 'to_date'], ['since', 'until'], ['start', 'end'], ['start_date', 'end_date']];
        foreach ($pairs as [$start, $end]) {
            if (isset($tool['properties'][$start], $tool['properties'][$end])) {
                $parameters[$start] ??= $from;
                if ($to !== null) {
                    $parameters[$end] ??= $to;
                }
                break;
            }
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function fillWriteValues(string $text, array $tool, array $parameters): array
    {
        $properties = $tool['properties'];
        $name = $this->searchQuery($text) ?? (in_array($tool['verb'], ['create', 'add', 'save'], true) ? $this->trailingName($text, $tool['entity']) : null);
        if ($name !== null) {
            foreach (['name', 'title', 'label'] as $field) {
                if (isset($properties[$field])) {
                    $parameters[$field] ??= $name;
                    break;
                }
            }
        }

        // "update the budget to 200"
        if (preg_match('/\b(?:to|=|at|of)\s*(?:php|₱|\$)?\s*(\d[\d,]*(?:\.\d+)?)\s*[.!]?\s*$/iu', $text, $match) === 1) {
            $amount = str_replace(',', '', $match[1]);
            $numeric = array_values(array_filter(
                array_map('strval', array_keys($properties)),
                fn (string $field): bool => ! in_array($field, $tool['ids'], true) && $field !== 'status'
                    && (in_array($this->vocabulary->type($properties[$field]), ['integer', 'number'], true) || preg_match('/amount|budget|price|total/', $field) === 1),
            ));
            $required = array_values(array_intersect($numeric, $tool['required']));
            $words = $this->vocabulary->words($text);
            $spoken = array_values(array_filter($numeric, fn (string $field): bool => array_intersect($this->vocabulary->parts($field), $words) !== []));
            $target = count($required) === 1 ? $required[0] : (count($spoken) === 1 ? $spoken[0] : null);
            if ($target !== null && ! isset($parameters[$target])) {
                $clean = $this->coerce($tool, $target, $amount);
                if ($clean !== null) {
                    $parameters[$target] = $clean;
                }
            }
        }

        if (isset($properties['status']) && ! isset($parameters['status']) && preg_match('/\b(activate|deactivate)\b/i', $text, $match) === 1) {
            $clean = $this->statusValue($tool, strtolower($match[1]) === 'activate' ? 'active' : 'inactive');
            if ($clean !== null) {
                $parameters['status'] = $clean;
            }
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $tool
     */
    private function coerce(array $tool, string $field, mixed $value): mixed
    {
        $schema = $tool['properties'][$field] ?? [];
        $type = $this->vocabulary->type($schema);
        if (is_string($value) && in_array($field, $tool['ids'], true)) {
            $value = ltrim($value, '#');
        }

        $clean = match ($type) {
            'integer' => is_numeric($value) && (float) $value == (int) $value ? (int) $value : null,
            'number' => is_numeric($value) ? $value + 0 : null,
            'boolean' => is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'array' => is_array($value) ? $value : array_values(array_filter(array_map('trim', explode(',', (string) $value)), 'strlen')),
            'object' => is_array($value) ? $value : null,
            default => is_scalar($value) ? mb_substr((string) $value, 0, 4000) : null,
        };
        if ($clean === null || $clean === '' || $clean === []) {
            return null;
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            foreach ($schema['enum'] as $option) {
                if (is_scalar($option) && is_scalar($clean) && strcasecmp((string) $option, (string) $clean) === 0) {
                    return $option;
                }
            }

            return null;
        }

        return $clean;
    }
}
