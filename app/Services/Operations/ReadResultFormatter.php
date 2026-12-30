<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Services\Ai\McpResultReader;
use App\Services\Ai\McpVocabulary;

/**
 * Turns a discovered MCP read result into readable chat text.
 * Plain text keeps the same answer usable in the web workspace and the mobile app.
 */
final class ReadResultFormatter
{
    private const MAX_LIST = 10;

    private const MAX_FIELDS = 24;

    private const MAX_LENGTH = 3500;

    /** Shown first. Stored JSON does not keep the SBU's key order. */
    private const PRIORITY = [
        'subtitle', 'reference', 'reference_no', 'short_reference', 'code', 'status', 'payment_status', 'type', 'category',
        'channel', 'subchannel', 'objective', 'business_objective', 'partner_name', 'product_title', 'buyer_name', 'owner',
        'description', 'summary', 'excerpt', 'start_date', 'end_date', 'starts_at', 'ends_at', 'arrival', 'departure',
        'check_in', 'check_out', 'location', 'venue_name', 'venue_address', 'city', 'email', 'phone', 'mobile',
        'total', 'price', 'amount', 'currency', 'daily_budget', 'planned_budget', 'approved_budget', 'budget_period',
        'target_revenue', 'target_transactions', 'target_roi', 'activities_count', 'products_count',
        'creative_headline', 'creative_copy', 'ad_format', 'placement', 'audience', 'call_to_action',
        'message', 'tags', 'url', 'website', 'destination_url',
        'campaign_count', 'active_campaign_count', 'total_marketing_cost', 'revenue', 'gross_margin', 'transactions', 'impressions', 'clicks', 'conversions', 'roi', 'roas', 'roi_status',
    ];

    private const HIDDEN = '/(password|passwd|secret|token|credential|api_?key|private_?key|hash|salt|otp|passport|ip_address|user_agent|remember)'
        .'|(^|_)(id|ids|uuid|slug|icon|sort_order|display_order|image|images|logo|thumbnail|avatar|photo|picture)($|_)'
        .'|(^|_)(path|cents|html)$|^(meta|seo|utm|cta)_|^(success|duplicate|deleted_at|updated_at|created_at|old_values|new_values|external_references)$'
        .'|^(incrementing|preventsLazyLoading|exists|wasRecentlyCreated|timestamps|usesUniqueIds)$/i';

    public function __construct(
        private readonly McpResultReader $reader,
        private readonly McpVocabulary $vocabulary,
    ) {}

    /**
     * @param  array<array-key, mixed>  $result
     */
    public function format(string $operation, array $result): string
    {
        $message = is_string($result['message'] ?? null) ? trim($result['message']) : '';

        $items = $this->reader->items($operation, $result);
        if ($items !== null) {
            return $this->limit($this->list($items, $result));
        }

        $parts = $this->vocabulary->parts($operation);
        $overview = array_intersect($parts, ['dashboard', 'summary', 'report', 'stat', 'overview', 'context', 'whoami']) !== [];
        $record = $overview ? null : $this->reader->record($operation, $result);
        if ($record !== null) {
            return $this->limit($this->detail($record, $message, $operation));
        }

        $body = $this->overview($result);
        $heading = $message !== '' ? $message : $this->label((string) preg_replace('/^(get|fetch|list|load)[_-]/i', '', $operation)).':';
        if ($body === '') {
            return $message !== '' ? $message : 'The '.$operation.' lookup finished.';
        }

        return $this->limit($heading."\n".$body);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<array-key, mixed>  $result
     */
    private function list(array $items, array $result): string
    {
        $count = count($items);
        if ($count === 0) {
            return 'No matching records found.';
        }
        $total = is_numeric($result['total'] ?? null) ? max($count, (int) $result['total']) : $count;
        $heading = 'Found '.$total.' record'.($total === 1 ? '' : 's');

        if ($count === 1 && $total === 1) {
            return $heading.': '.$this->line($items[0], true).'.';
        }

        $lines = [$heading.':'];
        foreach (array_slice($items, 0, self::MAX_LIST) as $item) {
            $lines[] = '• '.$this->line($item, true);
        }
        if ($total > min($count, self::MAX_LIST)) {
            $lines[] = '…and '.($total - min($count, self::MAX_LIST)).' more.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function line(array $item, bool $withId): string
    {
        $label = $this->reader->label($item);
        $id = $this->reader->id($item);
        $text = $label !== '' ? $this->clip($label, 90) : 'Record';
        if ($withId && $id !== null) {
            $text .= ' (#'.$id.')';
        }
        $extras = [];
        $status = $this->reader->status($item);
        if ($status !== '') {
            $extras[] = $status;
        }
        foreach (['price', 'total', 'amount'] as $key) {
            if (isset($item[$key]) && is_scalar($item[$key]) && $item[$key] !== '') {
                $extras[] = $this->value($key, $item[$key]);
                break;
            }
        }

        return $extras === [] ? $text : $text.' — '.implode(', ', $extras);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function detail(array $record, string $message, string $operation): string
    {
        $label = $this->reader->label($record);
        $heading = $label !== '' ? $label.' (#'.$this->reader->id($record).')' : ($message !== '' ? $message : ucfirst(str_replace(['_', '-', '.'], ' ', $operation)));

        $fields = $this->fields($record, self::MAX_FIELDS, $label);
        $sections = [];
        foreach ($this->ordered($record) as $key => $value) {
            if (! is_array($value) || $value === [] || $this->hidden($key)) {
                continue;
            }
            $section = $this->section($key, $value, true);
            if ($section !== '') {
                $sections[] = $section;
            }
        }

        return trim($heading."\n".implode("\n", $fields).($sections === [] ? '' : "\n\n".implode("\n\n", array_slice($sections, 0, 4))));
    }

    /**
     * @param  array<array-key, mixed>  $result
     */
    private function overview(array $result): string
    {
        unset($result['message'], $result['success']);
        $blocks = [];
        $fields = $this->fields($result, self::MAX_FIELDS, '');
        if ($fields !== []) {
            $blocks[] = implode("\n", $fields);
        }
        foreach ($this->ordered($result) as $key => $value) {
            if (! is_array($value) || $value === [] || $this->hidden($key)) {
                continue;
            }
            $section = $this->section($key, $value, false);
            if ($section !== '') {
                $blocks[] = $section;
            }
        }

        return implode("\n\n", array_slice($blocks, 0, 6));
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function section(string $key, array $value, bool $inRecord): string
    {
        if (array_is_list($value)) {
            $rows = array_values(array_filter($value, 'is_array'));
            if ($rows === []) {
                return '';
            }
            $lines = [];
            foreach ($rows as $row) {
                if ($this->reader->label($row) !== '') {
                    $lines[] = '• '.$this->line($row, true);
                } elseif (isset($row['error']) && is_string($row['error'])) {
                    $lines[] = '• '.$this->clip($this->clean($row['error']), 140);
                }
            }
            if ($lines === []) {
                return '';
            }
            $shown = array_slice($lines, 0, 5);
            if (count($lines) > 5) {
                $shown[] = '…and '.(count($lines) - 5).' more';
            }

            return $this->label($key).' ('.count($lines)."):\n".implode("\n", $shown);
        }

        // A related record is already shown inline as one field.
        if ($this->isRelated($value)) {
            return '';
        }
        $fields = $this->fields($value, $inRecord ? 12 : 14, '');
        foreach ($this->ordered($value) as $child => $nested) {
            if (is_array($nested) && array_is_list($nested) && $nested !== [] && is_array($nested[0]) && ! $this->hidden($child) && ! isset($nested[0]['preventsLazyLoading'])) {
                $fields[] = $this->label($child).': '.count($nested);
            }
        }

        return $fields === [] ? '' : $this->label($key).":\n".implode("\n", $fields);
    }

    // The helpers below are shared with ReplyArtifactBuilder so cards hide and format the same fields.

    /**
     * @param  array<array-key, mixed>  $value
     */
    public function isRelated(array $value): bool
    {
        return ! array_is_list($value) && $this->reader->label($value) !== '';
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function fields(array $data, int $max, string $heading): array
    {
        $lines = [];
        foreach ($this->ordered($data) as $key => $value) {
            if (count($lines) >= $max) {
                break;
            }
            if ($this->hidden($key) || $value === null || $value === '' || $value === []) {
                continue;
            }
            // Prefer the readable twin: status_label over status.
            if (isset($data[$key.'_label']) && is_string($data[$key.'_label'])) {
                continue;
            }
            if (is_array($value)) {
                if ($this->isRelated($value)) {
                    $text = $this->reader->label($value);
                } elseif (array_is_list($value) && array_filter($value, 'is_array') === []) {
                    $text = implode(', ', array_map(fn ($item): string => $this->value($key, $item), array_slice($value, 0, 8)));
                } else {
                    continue;
                }
            } else {
                if ($heading !== '' && is_string($value) && trim($value) === $heading && in_array($key, ['title', 'name', 'label', 'full_name', 'display_name', 'guest_name', 'menu_title'], true)) {
                    continue;
                }
                $text = $this->value($key, $value);
            }
            if ($text === '') {
                continue;
            }
            $name = str_ends_with($key, '_label') && array_key_exists(substr($key, 0, -6), $data) ? substr($key, 0, -6) : $key;
            $lines[] = $this->label($name).': '.$this->clip($text, in_array($key, ['description', 'summary', 'message', 'body', 'content'], true) ? 400 : 200);
        }

        return $lines;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    public function ordered(array $data): array
    {
        $rank = array_flip(self::PRIORITY);
        $keys = array_values(array_filter(array_keys($data), 'is_string'));
        $position = array_flip($keys);
        usort($keys, static function (string $a, string $b) use ($rank, $position): int {
            $left = $rank[preg_replace('/_label$/', '', $a)] ?? 1000;
            $right = $rank[preg_replace('/_label$/', '', $b)] ?? 1000;

            return [$left, $position[$a]] <=> [$right, $position[$b]];
        });
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $data[$key];
        }

        return $ordered;
    }

    public function hidden(string $key): bool
    {
        return preg_match(self::HIDDEN, $key) === 1;
    }

    public function label(string $key): string
    {
        $words = preg_split('/[\s_-]+/', (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $key), -1, PREG_SPLIT_NO_EMPTY) ?: [$key];
        $words = array_map(static fn (string $word): string => in_array(strtolower($word), ['roi', 'roas', 'url', 'sbu', 'ctr', 'cpc', 'cpm', 'kpi'], true) ? strtoupper($word) : strtolower($word), $words);
        if ($words[0] === 'is' && count($words) > 1) {
            array_shift($words);
        }

        return $key === 'reference_no' ? 'Reference' : ucfirst(implode(' ', $words));
    }

    public function value(string $key, mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if ($value === null) {
            return '';
        }
        if ((is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+\.\d+$/', $value) === 1)) && ! preg_match('/year|code|phone|mobile|zip|number|ref/i', $key)) {
            $number = (float) $value;
            if (floor($number) === $number) {
                return number_format($number);
            }
            $formatted = number_format($number, abs($number) < 1 ? 4 : 2);

            return abs($number) < 1 ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
        }
        $text = $this->clean((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $text, $match) === 1) {
            return $match[2] === '00:00' ? $match[1] : $match[1].' '.$match[2];
        }

        return $text;
    }

    public function clean(string $text): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('/<(br|\/p|\/div|\/li)[^>]*>/i', ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public function clip(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }

    private function limit(string $text): string
    {
        return $this->clip($text, self::MAX_LENGTH);
    }
}
