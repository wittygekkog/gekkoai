<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiOperationRequest;
use App\Models\TenantOperation;
use App\Services\Ai\McpResultReader;
use App\Services\Ai\McpVocabulary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Builds the structured cards ("artifacts") the workspace draws for assistant replies.
 * Cards are derived from stored results when the thread is read, so older replies get them too.
 * Every value is plain text; the browser inserts it with textContent.
 */
final class ReplyArtifactBuilder
{
    private const MAX_ROWS = 100;

    private const TEXT_KEYS = ['description', 'summary', 'excerpt', 'message', 'body', 'content', 'notes', 'admin_notes', 'creative_copy', 'audience', 'business_objective', 'hero_description', 'answer'];

    private const COLUMN_PREFERENCE = [
        'channel', 'category', 'product_title', 'buyer_name', 'type', 'partner_type', 'unit_type', 'role',
        'provider', 'direction', 'price', 'price_label', 'total', 'amount', 'daily_budget', 'planned_budget', 'setting_value',
        'start_date', 'starts_at', 'arrival', 'check_in', 'location', 'city', 'partner_name', 'email', 'source', 'capacity',
        'products_count', 'permissions_count', 'duration_ms', 'created_at',
    ];

    private const METRIC_PREFERENCE = [
        'active_campaign_count', 'campaign_count', 'revenue', 'total_marketing_cost', 'impressions', 'clicks', 'conversions',
        'transactions', 'roi', 'roas', 'orders', 'collected', 'gross', 'net', 'tickets', 'daily_budget', 'planned_budget',
        'total', 'price', 'amount', 'deposit', 'target_revenue', 'target_transactions', 'activities_count', 'products_count', 'guests', 'nights',
    ];

    private const ICONS = [
        'campaign' => 'megaphone', 'activity' => 'badge-ad', 'dashboard' => 'speedometer2', 'summary' => 'speedometer2',
        'report' => 'bar-chart-line', 'product' => 'box-seam', 'order' => 'receipt', 'customer' => 'people', 'user' => 'people',
        'admin' => 'shield-lock', 'partner' => 'briefcase', 'merchant' => 'shop', 'booking' => 'calendar-check',
        'availability' => 'calendar-check', 'channel' => 'broadcast', 'log' => 'journal-text', 'page' => 'file-earmark-text',
        'setting' => 'gear', 'role' => 'person-badge', 'pricing' => 'tags', 'price' => 'tags', 'category' => 'folder2',
        'lead' => 'person-plus', 'inquiry' => 'envelope', 'voucher' => 'ticket-perforated', 'package' => 'gift',
        'sbu' => 'buildings', 'error' => 'exclamation-octagon', 'location' => 'geo-alt', 'ticket' => 'ticket-perforated', 'provider' => 'plug', 'objective' => 'bullseye', 'unit' => 'house', 'performance' => 'graph-up-arrow', 'health' => 'heart-pulse',
    ];

    private const MONEY = '/(revenue|cost|budget|price|amount|margin|contribution|collected|gross|deposit|balance|commission|refunds|^net$|^total$|spend)/';

    /** @var array<string, array<string, mixed>> */
    private array $catalog = [];

    private string $currency = '';

    /** True when the SBU uses the built-in booking flow, which claims some wording for itself. */
    private bool $bookingFlow = false;

    public function __construct(
        private readonly McpResultReader $reader,
        private readonly McpVocabulary $vocabulary,
        private readonly ReadResultFormatter $format,
    ) {}

    /**
     * @return array<string, array<string, mixed>> message id => artifact
     */
    public function forConversation(AiConversation $conversation): array
    {
        try {
            $conversation->loadMissing(['messages', 'operations.approvals', 'operations.steps', 'tenant.operations']);
            $this->prepare($conversation);
        } catch (\Throwable $exception) {
            report($exception);

            return [];
        }
        $operations = $conversation->operations->keyBy('id');
        // Replies stored before they carried their operation are matched back to the request that produced them.
        $legacy = $operations->filter(static fn (AiOperationRequest $row): bool => $row->status === 'completed')->sortBy('id')->values()->all();

        $artifacts = [];
        foreach ($conversation->messages as $message) {
            if ($message->role === 'user') {
                continue;
            }
            $data = is_array($message->structured_content) ? $message->structured_content : [];
            $operation = $operations->get((string) ($data['operation_request_id'] ?? ''));
            if ($operation === null && ($data['kind'] ?? null) === 'read' && ! isset($data['operation']) && is_array($data['result'] ?? null)) {
                $operation = $this->legacyOperation($legacy, $data['result']);
            }
            try {
                $artifact = $this->forMessage($message, $data, $operation);
            } catch (\Throwable $exception) {
                // An unexpected payload shape falls back to the plain-text reply.
                report($exception);
                $artifact = null;
            }
            if ($artifact !== null) {
                $artifacts[(string) $message->id] = $artifact;
            }
        }

        return $artifacts;
    }

    /**
     * Read-only shortcuts drawn from the SBU's enabled MCP operations. Reading them never calls the SBU.
     *
     * @return list<array{label: string, prompt: string}>
     */
    public function startersFor(AiConversation $conversation): array
    {
        try {
            $conversation->loadMissing('tenant.operations');
            $this->prepare($conversation);

            return $this->starters();
        } catch (\Throwable $exception) {
            report($exception);

            return [];
        }
    }

    private function prepare(AiConversation $conversation): void
    {
        $this->bookingFlow = $conversation->tenant->operations->contains(static fn (TenantOperation $row): bool => str_starts_with((string) $row->operation_name, 'booking.'));
        $this->catalog = $this->vocabulary->catalog(
            $conversation->tenant->operations->where('enabled', true)->mapWithKeys(static fn (TenantOperation $row): array => [
                $row->operation_name => ['required' => $row->required_fields ?? [], 'read_only' => (bool) $row->read_only, 'description' => (string) $row->description, 'input_schema' => $row->input_schema ?? []],
            ])->all(),
        );
    }

    /**
     * @param  array<int, AiOperationRequest>  $candidates
     * @param  array<array-key, mixed>  $result
     */
    private function legacyOperation(array &$candidates, array $result): ?AiOperationRequest
    {
        foreach ($candidates as $index => $candidate) {
            foreach ($candidate->steps as $step) {
                if ($step->operation_name === $candidate->intent && $step->result == $result) {
                    unset($candidates[$index]);

                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function forMessage(AiMessage $message, array $data, ?AiOperationRequest $operation): ?array
    {
        $intent = (string) ($data['operation'] ?? $operation?->intent ?? '');
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];
        if ($intent === '' && array_key_exists('available', $result) && array_key_exists('availability', $result)) {
            $intent = 'booking.check_availability';
        }
        $content = (string) $message->content;

        return match ($data['kind'] ?? null) {
            'read' => $intent !== '' ? $this->read($intent, $result, $operation?->parameters ?? [], $content) : null,
            'executed' => $this->executed($intent, $result, $content),
            'unavailable' => $this->availability(is_array($data['availability'] ?? null) ? $data['availability'] : [], $content),
            'clarification' => $this->choices($content, $operation) ?? ['type' => 'question', 'text' => $content],
            'approval' => $this->approval($intent, $data, $operation, $content),
            'escalation' => ['type' => 'notice', 'tone' => ($data['reason'] ?? '') === 'unauthorized' ? 'bad' : 'wait', 'icon' => 'exclamation-triangle', 'title' => match ($data['reason'] ?? '') {
                'unsupported' => 'I can\'t do that here',
                'unauthorized' => 'Access restricted',
                default => 'Needs review',
            }, 'text' => $content, 'suggestions' => ($data['reason'] ?? '') === 'unsupported' ? $this->starters() : []],
            default => match ($message->message_type) {
                'execution_result' => ['type' => 'notice', 'tone' => 'bad', 'icon' => 'x-circle', 'title' => 'That didn\'t work', 'text' => $content, 'suggestions' => []],
                'assistant' => ['type' => 'notice', 'tone' => 'info', 'icon' => 'info-circle', 'title' => match (true) {
                    str_starts_with($content, 'I cancelled') => 'Draft cancelled',
                    str_starts_with($content, 'That request was already') => 'Already completed',
                    str_starts_with($content, 'The operation was rejected') => 'Rejected',
                    str_starts_with($content, 'Partial approval') => 'Approval recorded',
                    default => 'Update',
                }, 'text' => $content, 'suggestions' => []],
                default => null,
            },
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function approval(string $intent, array $data, ?AiOperationRequest $operation, string $content): array
    {
        $approval = $operation?->approvals->firstWhere('id', $data['approval_id'] ?? null);
        $state = (string) ($approval?->status ?? '');
        $quote = preg_match('/Quoted total .*$/s', $content, $match) === 1 ? ' '.trim($match[0]) : '';

        return [
            'type' => 'approval',
            'title' => match (true) {
                $intent === '' => 'Operation',
                ($this->catalog[$intent]['read_only'] ?? false) === true => 'View '.strtolower($this->title($intent)),
                default => $this->title($intent),
            },
            'risk' => $this->badge((string) ($data['risk_level'] ?? 'medium')),
            'state' => $state === '' ? null : ($state === 'pending' ? ['label' => 'Awaiting approval', 'tone' => 'wait'] : $this->badge($state)),
            'text' => ($state === 'pending' ? 'Review these details. Nothing runs until someone approves.' : 'Details submitted for approval.').$quote,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>|null
     */
    private function read(string $intent, array $result, array $parameters, string $content): ?array
    {
        $this->currency = $this->currencyOf($result);
        if ($intent === 'booking.check_availability') {
            return $this->availability($result, $content);
        }

        $tool = $this->catalog[$intent] ?? null;
        $items = $this->reader->items($intent, $result);
        if ($items !== null) {
            $title = $this->title($intent);
            $total = is_numeric($result['total'] ?? null) ? max(count($items), (int) $result['total']) : count($items);
            $filters = [];
            foreach ($parameters as $key => $value) {
                if (is_scalar($value) && ! in_array($key, ['limit', 'per_page', 'page'], true)) {
                    $key = (string) $key;
                    $filters[] = str_ends_with($key, '_id')
                        ? $this->format->label(substr($key, 0, -3)).' #'.$this->format->clip((string) $value, 40)
                        : $this->format->label($key).': '.$this->format->clip($this->format->value($key, $value), 40);
                }
            }
            $base = ['icon' => $this->icon($intent), 'title' => $title, 'filters' => $filters];
            if ($items === []) {
                return $base + ['type' => 'empty', 'text' => 'Nothing matched this request.', 'suggestions' => $filters !== [] && ! in_array(true, array_map(fn ($key): bool => $this->vocabulary->isIdField((string) $key), array_keys($parameters)), true)
                    ? [['label' => 'Show all '.strtolower($title), 'prompt' => 'List all '.strtolower($title)]] : []];
            }
            $entity = $tool !== null && $this->hasDetail($tool['entity']) ? $tool['entity'] : null;

            return $base + ['type' => 'table', 'lead' => 'I found '.number_format($total).' '.($total === 1 ? 'result' : 'results').'.', 'total' => $total] + $this->table($items, $entity);
        }

        $parts = $this->vocabulary->parts($intent);
        $overview = ($tool['kind'] ?? null) === McpVocabulary::OVERVIEW || array_intersect($parts, ['dashboard', 'summary', 'report', 'stat', 'overview', 'context', 'whoami']) !== [];
        $record = $overview ? null : $this->reader->record($intent, $result);
        if ($record !== null) {
            return $this->record($intent, $record, $tool['entity'] ?? null);
        }

        return $this->dashboard($intent, $result);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function table(array $items, ?string $entity): array
    {
        $items = array_slice($items, 0, self::MAX_ROWS);
        $sample = array_slice($items, 0, 20);

        $columns = [];
        foreach (self::COLUMN_PREFERENCE as $key) {
            if (count($columns) === 3) {
                break;
            }
            $filled = array_filter($sample, fn (array $item): bool => $this->cell($item, $key) !== '' && $this->cell($item, $key) !== $this->reader->label($item));
            if (count($filled) * 2 >= count($sample) && $filled !== []) {
                $first = reset($filled)[$key];
                $columns[] = ['key' => $key, 'label' => $this->format->label($key), 'numeric' => $this->isNumber($key, $first)];
            }
        }

        $rows = [];
        $hasStatus = false;
        foreach ($items as $item) {
            $id = $this->reader->id($item);
            $status = $this->reader->status($item);
            $hasStatus = $hasStatus || $status !== '';
            $cells = [];
            foreach ($columns as $column) {
                $raw = $item[$column['key']] ?? null;
                $cells[] = ['text' => $this->format->clip($this->cell($item, $column['key']), 80), 'sort' => $column['numeric'] && is_numeric($raw) ? (float) $raw : (is_scalar($raw) ? (string) $raw : $this->cell($item, $column['key']))];
            }
            $reference = $this->reference($item);
            $label = $this->reader->label($item);
            $rows[] = [
                'label' => $this->format->clip($label !== '' ? $this->humanize($label) : 'Record', 120),
                'meta' => implode(' · ', array_filter([$id !== null ? '#'.$id : '', $reference !== $label ? $reference : ''])),
                'status' => $status !== '' ? $this->badge($status) : null,
                'cells' => $cells,
                'prompt' => $entity !== null && $id !== null && preg_match('/^(\d{1,12}|[0-9a-f-]{36})$/i', (string) $id) === 1 ? $this->prompt('Show details of '.$entity.' #'.$id) : null,
            ];
        }

        return ['columns' => $columns, 'rows' => $rows, 'has_status' => $hasStatus];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function cell(array $item, string $key): string
    {
        $value = $item[$key] ?? null;
        if (is_array($value)) {
            return $this->format->isRelated($value) ? $this->reader->label($value) : '';
        }

        return $value === null || is_bool($value) ? '' : $this->display($key, $value);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function record(string $intent, array $record, ?string $entity): array
    {
        $label = $this->reader->label($record);
        $id = $this->reader->id($record);
        $status = $this->reader->status($record);
        $reference = $this->reference($record);
        $subtitle = is_string($record['subtitle'] ?? null) ? $this->format->clean($record['subtitle']) : '';

        $sections = $this->sections($record);
        // Lead with performance-style metrics when the record has them.
        $metrics = [];
        foreach ($sections as $index => $section) {
            if ($section['type'] === 'metrics') {
                $metrics = array_slice($section['metrics'], 0, 4);
                $sections[$index]['metrics'] = array_slice($section['metrics'], 4);
                if ($sections[$index]['metrics'] === [] && $sections[$index]['fields'] === []) {
                    unset($sections[$index]);
                }
                break;
            }
        }
        if ($metrics === []) {
            $metrics = array_slice($this->metrics($record, true), 0, 4);
        }
        $image = $this->image($record);
        $skip = ['subtitle', 'reference', 'reference_no', 'short_reference', ...array_column($metrics, 'key')];
        if ($status !== '') {
            array_push($skip, 'status', 'status_label', 'state');
        }
        if ($image !== null) {
            array_push($skip, ...array_map('strval', array_keys($record, $image, true)));
        }
        [$fields, $texts, $tags, $links] = $this->fields($record, $skip, $label);

        $suggestions = [];
        if ($entity !== null && $id !== null && ctype_digit((string) $id)) {
            foreach ($this->catalog as $other) {
                if ($other['kind'] !== McpVocabulary::COLLECTION || count($suggestions) >= 3) {
                    continue;
                }
                foreach ($other['required'] as $field) {
                    if (($other['id_entities'][$field] ?? null) === $entity && count($other['required']) === 1) {
                        $name = strtolower($this->title($other['name']));
                        $prompt = $this->prompt('List '.$name.' of '.$entity.' #'.$id);
                        if ($prompt !== null) {
                            $suggestions[] = ['label' => 'View '.$name, 'prompt' => $prompt];
                        }
                    }
                }
            }
        }

        return [
            'type' => 'record',
            'icon' => $this->icon($intent),
            'eyebrow' => $this->title($intent),
            'title' => $label !== '' ? $label : $this->title($intent),
            'subtitle' => $subtitle,
            'meta' => implode(' · ', array_filter([$id !== null ? '#'.$id : '', $reference !== $label ? $reference : ''])),
            'status' => $status !== '' ? $this->badge($status) : null,
            'image' => $image,
            'metrics' => $metrics,
            'texts' => $texts,
            'fields' => $fields,
            'tags' => $tags,
            'links' => $links,
            'sections' => array_values($sections),
            'suggestions' => $suggestions,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function dashboard(string $intent, array $result): ?array
    {
        unset($result['message'], $result['success']);
        $sections = $this->sections($result);
        $metrics = $this->metrics($result, false);
        [$fields, $texts, $tags, $links] = $this->fields($result, array_column($metrics, 'key'), '');

        $context = '';
        if (count($fields) === 1 && $metrics === [] && $sections !== []) {
            $context = $fields[0]['value'];
            $fields = [];
        }
        if (count($metrics) > 12) {
            array_unshift($sections, ['type' => 'metrics', 'title' => 'More figures', 'icon' => 'grid', 'metrics' => array_slice($metrics, 12), 'fields' => []]);
            $metrics = array_slice($metrics, 0, 12);
        }
        if ($metrics === [] && $fields === [] && $texts === [] && $sections === []) {
            return null;
        }

        return [
            'type' => 'dashboard',
            'icon' => $this->icon($intent),
            'title' => $intent === 'whoami' ? 'Signed-in account' : $this->title($intent),
            'subtitle' => $context,
            'metrics' => $metrics,
            'fields' => $fields,
            'texts' => $texts,
            'tags' => $tags,
            'links' => $links,
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function sections(array $data, int $depth = 0): array
    {
        $sections = [];
        foreach ($this->format->ordered($data) as $key => $value) {
            if (! is_array($value) || $value === [] || $this->format->hidden($key) || count($sections) >= 8) {
                continue;
            }
            $head = ['title' => $this->format->label($key), 'icon' => $this->icon($key)];
            if (array_is_list($value)) {
                $rows = array_values(array_filter($value, static fn ($row): bool => is_array($row) && ! isset($row['preventsLazyLoading'])));
                if ($rows === []) {
                    continue;
                }
                $chart = $this->chart($rows);
                if ($chart !== null) {
                    $sections[] = ['type' => 'chart'] + $head + $chart;
                } elseif (is_string($rows[0]['error'] ?? null) || (isset($rows[0]['message']) && $this->reader->label($rows[0]) === '')) {
                    $sections[] = ['type' => 'feed', 'total' => count($rows)] + $head + ['items' => array_map(fn (array $row): array => [
                        'text' => $this->format->clip($this->format->clean((string) (is_scalar($row['error'] ?? $row['message'] ?? null) ? ($row['error'] ?? $row['message']) : '')), 220),
                        'meta' => implode(' · ', array_filter([
                            is_string($row['action'] ?? null) ? $this->format->label($row['action']) : '',
                            is_string($row['created_at'] ?? null) ? $this->display('created_at', $row['created_at']) : '',
                        ])),
                    ], array_slice($rows, 0, 5))];
                } elseif ($this->reader->label($rows[0]) !== '') {
                    $sections[] = ['type' => 'table', 'total' => count($rows)] + $head + $this->table(array_slice($rows, 0, 25), $this->nestedEntity($key));
                }

                continue;
            }
            if ($this->format->isRelated($value)) {
                continue;
            }
            $metrics = $this->metrics($value, false);
            [$fields] = $this->fields($value, array_column($metrics, 'key'), '');
            if ($this->isBreakdown($value, $metrics)) {
                $sections[] = ['type' => 'breakdown'] + $head + ['bars' => array_map(fn (array $metric): array => ['label' => $metric['label'], 'value' => $metric['value'], 'raw' => $metric['raw'], 'tone' => $this->badge($metric['key'])['tone']], $metrics)];
            } elseif ($metrics !== [] || $fields !== []) {
                $sections[] = ['type' => 'metrics'] + $head + ['metrics' => array_slice($metrics, 0, 16), 'fields' => $fields];
            }
            if ($depth === 0) {
                array_push($sections, ...$this->sections($value, 1));
            }
        }

        return array_slice($sections, 0, 8);
    }

    /**
     * Counts split by status, such as products: {active: 21, draft: 22}.
     *
     * @param  array<array-key, mixed>  $value
     * @param  list<array<string, mixed>>  $metrics
     */
    private function isBreakdown(array $value, array $metrics): bool
    {
        if (count($metrics) < 2 || count($metrics) !== count($value)) {
            return false;
        }
        $known = 0;
        foreach ($metrics as $metric) {
            if ($metric['raw'] < 0 || floor($metric['raw']) !== $metric['raw']) {
                return false;
            }
            $known += $this->badge($metric['key'])['tone'] !== 'neutral' ? 1 : 0;
        }

        return $known >= 2 && array_sum(array_column($metrics, 'raw')) > 0;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function chart(array $rows): ?array
    {
        if (count($rows) < 3 || isset($rows[0]['id'])) {
            return null;
        }
        $axis = null;
        foreach (['date', 'day', 'month', 'period', 'week', 'label', 'bucket'] as $key) {
            if (is_string($rows[0][$key] ?? null)) {
                $axis = $key;
                break;
            }
        }
        if ($axis === null) {
            return null;
        }
        $rows = array_slice($rows, -31);
        $series = [];
        foreach ($this->metrics($rows[0], false) as $metric) {
            $points = array_map(static fn (array $row) => is_numeric($row[$metric['key']] ?? null) ? (float) $row[$metric['key']] : 0.0, $rows);
            if (max($points) != min($points) || max($points) != 0) {
                $series[] = ['label' => $metric['label'], 'points' => $points];
            }
            if (count($series) === 3) {
                break;
            }
        }

        return $series === [] ? null : ['labels' => array_map(fn (array $row): string => $this->display($axis, (string) ($row[$axis] ?? '')), $rows), 'series' => $series];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function metrics(array $data, bool $preferredOnly): array
    {
        $keys = array_values(array_unique([...array_intersect(self::METRIC_PREFERENCE, array_keys($data)), ...($preferredOnly ? [] : array_keys($this->format->ordered($data)))]));
        $metrics = [];
        foreach ($keys as $key) {
            $value = $data[$key];
            if ($this->format->hidden($key) || ! $this->isNumber($key, $value) || isset($data[$key.'_label']) || in_array($key, ['status', 'state', 'page', 'per_page', 'limit', 'last_page', 'current_page'], true)) {
                continue;
            }
            // Skip a duplicate figure such as planned budget equal to daily budget.
            if ($preferredOnly && $key === 'planned_budget' && isset($data['daily_budget']) && (float) $data['daily_budget'] === (float) $value) {
                continue;
            }
            $metrics[] = [
                'key' => $key,
                'label' => $this->format->label(str_ends_with($key, '_count') ? Str::plural(substr($key, 0, -6)) : $key),
                'value' => $this->display($key, $value),
                'raw' => (float) $value,
                'tone' => (float) $value < 0 ? 'bad' : 'neutral',
            ];
        }

        return $metrics;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $skip
     * @return array{0: list<array<string, string>>, 1: list<array<string, string>>, 2: list<string>, 3: list<array<string, string>>}
     */
    private function fields(array $data, array $skip, string $heading): array
    {
        $fields = $texts = $tags = $links = [];
        foreach ($this->format->ordered($data) as $key => $value) {
            if (in_array($key, $skip, true) || $this->format->hidden($key) || $value === null || $value === '' || $value === [] || is_string($data[$key.'_label'] ?? null)) {
                continue;
            }
            $name = str_ends_with($key, '_label') && array_key_exists(substr($key, 0, -6), $data) ? substr($key, 0, -6) : $key;
            $label = $this->format->label($name);

            if (is_array($value)) {
                if ($this->format->isRelated($value)) {
                    $fields[] = ['label' => $label, 'value' => $this->reader->label($value)];
                } elseif (array_is_list($value) && array_filter($value, 'is_array') === []) {
                    $list = array_values(array_filter(array_map(fn ($item): string => $this->format->clip($this->format->value($key, $item), 40), array_slice($value, 0, 10)), 'strlen'));
                    if (in_array($key, ['tags', 'keywords', 'categories'], true)) {
                        $tags = [...$tags, ...$list];
                    } elseif ($list !== []) {
                        $fields[] = ['label' => $label, 'value' => implode(', ', $list)];
                    }
                }

                continue;
            }
            if ($heading !== '' && is_string($value) && trim($value) === $heading) {
                continue;
            }
            $url = $this->url($value);
            if ($url !== null) {
                $links[] = ['label' => $key === 'url' ? 'Open link' : $label, 'url' => $url];

                continue;
            }
            $text = $this->display($key, $value);
            if ($text === '') {
                continue;
            }
            if ((in_array($key, self::TEXT_KEYS, true) && mb_strlen($text) > 40) || mb_strlen($text) > 110) {
                if (count($texts) < 5) {
                    $texts[] = ['label' => $label, 'value' => $this->format->clip($text, 1500)];
                }
            } elseif (count($fields) < 30) {
                $fields[] = ['label' => $label, 'value' => $text];
            }
        }
        // The main description leads.
        usort($texts, static fn (array $a, array $b): int => ($b['label'] === 'Description') <=> ($a['label'] === 'Description'));

        return [$fields, $texts, $tags, array_slice($links, 0, 3)];
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>
     */
    private function availability(array $result, string $content): array
    {
        $available = (bool) ($result['available'] ?? false);
        $pick = static fn (string $key): string => is_scalar($result[$key] ?? null) ? (string) $result[$key] : '';
        $metrics = [];
        foreach (['calculated' => 'Total', 'deposit' => 'Deposit', 'balance_after_deposit' => 'Balance', 'nights' => 'Nights', 'guests' => 'Guests'] as $key => $label) {
            if ($available && $pick($key) !== '') {
                $metrics[] = ['key' => $key, 'label' => $label, 'value' => $pick($key), 'raw' => 0.0, 'tone' => 'neutral'];
            }
        }
        $fields = [];
        foreach (['unit_name' => 'Unit', 'check_in' => 'Check-in', 'check_out' => 'Check-out', 'rate_note' => 'Rate'] as $key => $label) {
            if ($pick($key) !== '') {
                $fields[] = ['label' => $label, 'value' => $pick($key)];
            }
        }

        return [
            'type' => 'record', 'icon' => 'calendar-check', 'eyebrow' => 'Availability',
            'title' => $available ? 'These dates are available' : 'These dates are taken',
            'subtitle' => $available && $pick('availability') !== '' ? $pick('availability') : $content, 'meta' => '',
            'status' => ['label' => $available ? 'Available' : 'Unavailable', 'tone' => $available ? 'ok' : 'bad'],
            'image' => null, 'metrics' => $metrics, 'texts' => [], 'fields' => $fields, 'tags' => [], 'links' => [], 'sections' => [], 'suggestions' => [],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>
     */
    private function executed(string $intent, array $result, string $content): array
    {
        $this->currency = $this->currencyOf($result);
        $record = $this->reader->record($intent, $result);
        $fields = [];
        if ($record !== null) {
            $label = $this->reader->label($record);
            if ($label !== '' && $label !== ($record['reference'] ?? null)) {
                $fields[] = ['label' => 'Record', 'value' => $label];
            }
            [$more] = $this->fields($record, ['message', 'request_key'], $label);
            $fields = [...$fields, ...array_slice($more, 0, 7)];
        }

        return ['type' => 'notice', 'tone' => 'ok', 'icon' => 'check-circle', 'title' => 'Done', 'text' => $content, 'fields' => $fields, 'suggestions' => []];
    }

    /**
     * Turns the resolver's "Which campaign do you mean?" list into clickable options.
     *
     * @return array<string, mixed>|null
     */
    private function choices(string $content, ?AiOperationRequest $operation): ?array
    {
        if (preg_match('/^Which .* do you mean\?$/mu', $content) !== 1
            || preg_match_all('/^• #(\d{1,12}|[0-9a-f-]{36}) ?(.*?)(?: \(([^()]+)\))?$/mu', $content, $matches, PREG_SET_ORDER) < 1) {
            return null;
        }
        // Keep any further question the pipeline added after the list.
        $note = trim((string) (explode('Reply with its ID or name.', $content, 2)[1] ?? ''));
        $options = array_map(fn (array $match): array => [
            'id' => $match[1],
            'label' => $match[2],
            'status' => ($match[3] ?? '') !== '' ? $this->badge($match[3]) : null,
        ], $matches);
        $more = preg_match('/^…and (\d+) more\.$/mu', $content, $extra) === 1 ? (int) $extra[1] : 0;

        return ['type' => 'choices', 'title' => strtok($content, "\n"), 'options' => $options, 'more' => $more, 'note' => $note, 'open' => $operation === null || $operation->status === 'awaiting_clarification'];
    }

    /**
     * @return list<array{label: string, prompt: string}>
     */
    private function starters(): array
    {
        $suggestions = [];
        foreach ($this->catalog as $tool) {
            if ($tool['read_only'] && $tool['required'] === [] && (in_array('dashboard', $tool['nouns'], true) || $tool['kind'] === McpVocabulary::COLLECTION)) {
                $title = $this->title($tool['name']);
                $prompt = $this->prompt(in_array('dashboard', $tool['nouns'], true) ? 'Show the dashboard' : 'List '.strtolower($title));
                if ($prompt === null) {
                    continue;
                }
                $rank = match (true) {
                    in_array('dashboard', $tool['nouns'], true) => 0,
                    array_intersect($tool['nouns'], ['campaign', 'product', 'order', 'booking', 'customer', 'merchant', 'lead', 'package']) !== [] && count($tool['nouns']) === 1 => 1,
                    array_intersect($tool['nouns'], ['admin', 'audit', 'log', 'lookup', 'module', 'setting', 'role', 'permission', 'ai']) !== [] => 3,
                    default => 2,
                };
                $suggestions[] = ['label' => $prompt, 'prompt' => $prompt, 'rank' => $rank];
            }
        }
        usort($suggestions, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return array_map(static fn (array $item): array => ['label' => $item['label'], 'prompt' => $item['prompt']], array_slice($suggestions, 0, 4));
    }

    /**
     * Drop a shortcut whose wording the built-in booking flow would take over.
     */
    private function prompt(string $text): ?string
    {
        return $this->bookingFlow && preg_match('/\b(book|reserve|reservation|available|availability|stop|cancel)\b|^show .*\bbooking\b/i', $text) === 1 ? null : $text;
    }

    private function hasDetail(string $entity): bool
    {
        foreach ($this->catalog as $tool) {
            if ($tool['kind'] === McpVocabulary::DETAIL && $tool['entity'] === $entity) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rows inside a dashboard ("recent_campaigns") open the same detail view as a list.
     */
    private function nestedEntity(string $key): ?string
    {
        $entity = implode(' ', array_values(array_diff($this->vocabulary->parts($key), ['recent', 'latest', 'top', 'upcoming', 'active'])));

        foreach ($this->catalog as $tool) {
            if ($entity !== '' && $tool['kind'] === McpVocabulary::DETAIL && $tool['entity'] === $entity && count($tool['required']) <= 1) {
                return $entity;
            }
        }

        return null;
    }

    private function title(string $intent): string
    {
        if (str_starts_with($intent, 'booking.')) {
            $action = substr($intent, 8);

            return match ($action) {
                'get' => 'Booking',
                'check_availability' => 'Check availability',
                default => $this->format->label($action.' booking'),
            };
        }
        $name = str_contains($intent, '.') ? strstr($intent, '.', true) : $intent;
        if (str_contains($intent, '.') && str_ends_with($intent, '.search')) {
            $name = Str::plural($name);
        }
        $name = (string) preg_replace('/^(get|list|search|fetch|find|show|view|read|retrieve|load|browse)[_-]/i', '', $name);
        $name = (string) preg_replace('/_summary$/i', '', $name);

        return (string) preg_replace('/\bSbus\b/', 'SBUs', $this->format->label($name));
    }

    private function icon(string $name): string
    {
        foreach (array_reverse($this->vocabulary->parts($name)) as $part) {
            if (isset(self::ICONS[$part])) {
                return self::ICONS[$part];
            }
        }

        return 'grid-1x2';
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function badge(string $status): array
    {
        $key = strtolower(trim($status));
        $tone = match (true) {
            in_array($key, ['active', 'approved', 'published', 'paid', 'confirmed', 'success', 'succeeded', 'completed', 'complete', 'live', 'enabled', 'available', 'redeemed', 'low', 'linked', 'won'], true) => 'ok',
            in_array($key, ['pending', 'paused', 'draft', 'review', 'in_review', 'processing', 'unpaid', 'incomplete', 'medium', 'scheduled', 'on_hold', 'partial'], true) => 'wait',
            in_array($key, ['failed', 'failure', 'error', 'rejected', 'cancelled', 'canceled', 'suspended', 'expired', 'declined', 'deleted', 'blocked', 'high', 'critical', 'lost'], true) => 'bad',
            in_array($key, ['new', 'open'], true) => 'info',
            default => 'neutral',
        };

        return ['label' => ucfirst(str_replace(['_', '-'], ' ', $status)), 'tone' => $tone];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function reference(array $record): string
    {
        foreach (['short_reference', 'reference_no', 'reference'] as $key) {
            if (is_string($record[$key] ?? null) && $record[$key] !== '') {
                return $this->format->clip($record[$key], 40);
            }
        }

        return '';
    }

    private function isNumber(string $key, mixed $value): bool
    {
        return (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+\.\d+$/', $value) === 1))
            && preg_match('/year|code|phone|mobile|zip|number|ref|type|month|day$/i', $key) !== 1;
    }

    private function display(string $key, mixed $value): string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ](\d{2}:\d{2}))?/', $value, $match) === 1) {
            try {
                $date = CarbonImmutable::parse($value);
            } catch (\Throwable) {
                return $value;
            }

            return $date->format(($match[1] ?? '00:00') === '00:00' ? 'M j, Y' : 'M j, Y · g:i A');
        }
        if ($this->isNumber($key, $value)) {
            $number = (float) $value;
            if ($key === 'failure_rate' && $number >= 0 && $number <= 1) {
                return round($number * 100, 1).'%';
            }
            if (str_ends_with($key, '_percent')) {
                return $this->format->value($key, $value).'%';
            }
            if ($this->currency !== '' && preg_match(self::MONEY, $key) === 1 && preg_match('/count|rate|percent|ratio|transactions$/', $key) !== 1) {
                return ($number < 0 ? '-' : '').$this->currency.$this->format->value($key, abs($number));
            }
        }
        $text = $this->format->value($key, $value);

        return is_string($value) ? $this->humanize($text) : $text;
    }

    /**
     * Machine values such as paid_social read better as words.
     */
    private function humanize(string $text): string
    {
        return preg_match('/^[a-z]+(_[a-z]+)+$/', $text) === 1 ? ucfirst(str_replace('_', ' ', $text)) : $text;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function currencyOf(array $data): string
    {
        foreach ([$data, $data['sbu'] ?? null, $data['campaign'] ?? null] as $scope) {
            if (! is_array($scope)) {
                continue;
            }
            $symbol = $scope['currency_symbol'] ?? null;
            if (is_string($symbol) && $symbol !== '' && mb_strlen($symbol) <= 3) {
                return $symbol;
            }
            $code = $scope['currency'] ?? $scope['currency_code'] ?? null;
            if (is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                return ['PHP' => '₱', 'USD' => '$', 'EUR' => '€'][$code] ?? $code.' ';
            }
        }

        return '';
    }

    private function url(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 2000 && preg_match('#^https?://[^\s<>"]+$#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function image(array $record): ?string
    {
        foreach (['image_url', 'cover_url', 'thumbnail_url', 'hero_image', 'card_image', 'image', 'logo_url', 'banner_url'] as $key) {
            $url = $this->url($record[$key] ?? null);
            if ($url !== null && str_starts_with(strtolower($url), 'https://')) {
                return $url;
            }
        }

        return null;
    }
}
