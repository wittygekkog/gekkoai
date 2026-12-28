<?php

declare(strict_types=1);

namespace App\Services\Agents;

use App\Models\Admin;
use App\Models\AgentSchedule;
use App\Models\AgentScheduleRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Due-schedule runner with overlap skip and unique (schedule_id, scheduled_for) locking.
 * New schedules must be inactive until explicitly activated.
 */
final class AgentScheduleRunner
{
    public function __construct(private readonly AgentOrchestrator $orchestrator) {}

    public function dispatchDue(?CarbonImmutable $now = null): int
    {
        $now = $now ?: CarbonImmutable::now('UTC');
        $due = AgentSchedule::query()
            ->with(['agent', 'tenant'])
            ->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit(100)
            ->get();

        $dispatched = 0;
        foreach ($due as $schedule) {
            if ($this->runOne($schedule, $now)) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    public function runOne(AgentSchedule $schedule, ?CarbonImmutable $now = null): bool
    {
        $now = $now ?: CarbonImmutable::now('UTC');
        $scheduledFor = ($schedule->next_run_at?->clone() ?? $now)->utc()->seconds(0);

        return DB::transaction(function () use ($schedule, $scheduledFor, $now): bool {
            $locked = AgentSchedule::query()->whereKey($schedule->id)->lockForUpdate()->first();
            if (! $locked instanceof AgentSchedule || ! $locked->is_active) {
                return false;
            }
            if ($locked->next_run_at === null || $locked->next_run_at->gt($now)) {
                return false;
            }

            if ($locked->overlap_policy === 'skip') {
                $running = AgentScheduleRun::query()
                    ->where('schedule_id', $locked->id)
                    ->whereIn('status', ['started', 'running'])
                    ->exists();
                if ($running) {
                    $locked->next_run_at = $this->nextOccurrence($locked, $now);
                    $locked->save();

                    return false;
                }
            }

            // Unique constraint prevents double-fire across workers.
            $existing = AgentScheduleRun::query()
                ->where('schedule_id', $locked->id)
                ->where('scheduled_for', $scheduledFor)
                ->first();
            if ($existing instanceof AgentScheduleRun) {
                $locked->next_run_at = $this->nextOccurrence($locked, $now);
                $locked->save();

                return false;
            }

            $run = new AgentScheduleRun;
            $run->schedule_id = $locked->id;
            $run->status = 'started';
            $run->scheduled_for = $scheduledFor;
            $run->started_at = $now;
            $run->lock_token = Str::random(32);
            $run->save();

            try {
                if (! $locked->agent || ! $locked->agent->canAcceptNewExecutions()) {
                    throw new RuntimeException('Assigned agent cannot accept scheduled tasks.');
                }

                $admin = $locked->created_by
                    ? Admin::query()->find($locked->created_by)
                    : Admin::query()->where('admin_type', 0)->where('status', 1)->first();
                if (! $admin instanceof Admin) {
                    throw new RuntimeException('No administrator available to own the scheduled task.');
                }

                $objective = (string) (($locked->task_template['objective'] ?? null) ?: $locked->name);
                $task = $this->orchestrator->createUserTask(
                    $locked->tenant,
                    $admin,
                    $objective,
                    array_merge($locked->execution_parameters ?? [], [
                        'schedule_id' => $locked->id,
                        'execute_pipeline' => false,
                        'role_key' => $locked->task_template['role_key'] ?? null,
                    ]),
                    null,
                    $locked->agent,
                    'schedule:'.$locked->id.':'.$scheduledFor->format('YmdHis'),
                    'normal',
                );
                $task = $this->orchestrator->queue($task, $admin);

                $run->task_id = $task->id;
                $run->status = 'queued';
                $run->finished_at = now();
                $run->save();
            } catch (\Throwable $exception) {
                $run->status = 'failed';
                $run->error_details = $exception->getMessage();
                $run->finished_at = now();
                $run->save();
            }

            $locked->last_run_at = $now;
            $locked->next_run_at = $this->nextOccurrence($locked, $now);
            $locked->save();

            return $run->status === 'queued';
        });
    }

    public function nextOccurrence(AgentSchedule $schedule, CarbonImmutable $from): CarbonImmutable
    {
        $tz = $schedule->timezone ?: 'Asia/Manila';
        $local = $from->timezone($tz);

        // Minimal cron support: "m h * * *" (minute hour).
        $cron = trim((string) $schedule->cron_expression);
        if (preg_match('/^(\d{1,2})\s+(\d{1,2})\s+\*\s+\*\s+\*$/', $cron, $match) === 1) {
            $minute = (int) $match[1];
            $hour = (int) $match[2];
            $candidate = $local->setTime($hour, $minute, 0);
            if ($candidate->lte($local)) {
                $candidate = $candidate->addDay();
            }

            return $candidate->utc();
        }

        // Fallback: every hour.
        return $local->addHour()->startOfHour()->utc();
    }
}
