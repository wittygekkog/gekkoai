<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\AiEvaluationRun;

/**
 * Multi-signal confidence score with an uncalibrated cap until labeled samples exist.
 * Model self-reported confidence is never accepted as the sole factor.
 */
final class ConfidenceEvaluator
{
    /**
     * @param  bool|array<string, mixed>  $context  Legacy callers may pass a bool; ignored.
     * @return array<string, mixed>
     */
    public function evaluate(AnalysisResult $analysis, bool|array $context = []): array
    {
        if (is_bool($context)) {
            $context = [];
        }

        $samples = $this->samples();
        $complete = $analysis->missingFields === [] ? 1.0 : max(0.0, 1 - (count($analysis->missingFields) * 0.2));
        $knowledgeQuality = $this->clamp((float) ($context['knowledge_quality'] ?? (($context['knowledge_hits'] ?? 0) > 0 ? 0.85 : 0.7)));
        $toolAvailability = ! empty($context['tool_unavailable']) ? 0.2 : 1.0;
        $dataFreshness = $this->clamp((float) ($context['data_freshness'] ?? 0.9));
        $policyConsistency = ! empty($context['policy_conflict']) ? 0.25 : 1.0;
        $entityMatch = $this->clamp((float) ($context['entity_match'] ?? ($analysis->extractionConsistent ? 0.95 : 0.45)));

        $signals = [
            'intent_clarity' => $analysis->supported ? ($analysis->ambiguities === [] ? 1.0 : 0.45) : 0.0,
            'schema_completeness' => round($complete, 4),
            'ambiguity' => $analysis->ambiguities === [] ? 1.0 : 0.35,
            'entity_match' => round($entityMatch, 4),
            'knowledge_quality' => round($knowledgeQuality, 4),
            'policy_consistency' => round($policyConsistency, 4),
            'tool_availability' => round($toolAvailability, 4),
            'data_freshness' => round($dataFreshness, 4),
            'extraction_consistency' => $analysis->extractionConsistent ? 1.0 : 0.4,
            'prompt_injection_free' => $analysis->promptInjectionDetected ? 0.0 : 1.0,
        ];

        $raw = min($signals);
        $enough = $samples >= (int) config('gekko.minimum_calibration_samples');
        $score = $enough ? $raw : min($raw, (float) config('gekko.uncalibrated_confidence_cap'));
        if (! $analysis->supported) {
            $score = min($score, 0.2);
        }
        if ($analysis->promptInjectionDetected) {
            $score = min($score, 0.1);
        }

        return [
            'understanding_confidence' => round($score, 4),
            'extraction_confidence' => round($signals['schema_completeness'] * ($analysis->extractionConsistent ? 1 : 0.5), 4),
            'signals' => $signals,
            'calibrated' => $enough,
            'calibration_samples' => $samples,
            'calibration_version' => $enough ? 'multi-signal-v2' : 'uncalibrated-cap',
            'method' => $enough ? 'multi_signal_min' : 'conservative_cap',
        ];
    }

    private function samples(): int
    {
        $latest = AiEvaluationRun::query()->orderByDesc('evaluated_at')->first();
        if ($latest === null) {
            return 0;
        }

        return (int) ($latest->metrics['examples'] ?? 0);
    }

    private function clamp(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
