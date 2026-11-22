<?php

namespace App\Console\Commands;

use App\Enums\TrainingStatus;
use App\Models\Training;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Mark trainings that have ended as Completed.
 *
 * Ported from OTRS's `cron/auto_complete_trainings.php`, which did the same
 * every night: a run whose last day has passed is finished whether or not
 * anybody remembered to change its status, and leaving it Published keeps it
 * looking open in every list that filters on status.
 *
 * Deliberately narrow. Only Published and Closed runs move — a Draft was
 * never held and a Cancelled one did not happen, and neither is "completed".
 * And it changes the *training's* status only: participants' registrations,
 * attendance and certificates are HRD's decisions on the roster, and nothing
 * here marks anybody complete or issues anything. A run is due the day
 * after it ends, never on its last day, so a session still in the room is
 * never closed under it.
 *
 * Each run it moves is written to the audit trail with no actor, which is
 * how the trail says "the system did this".
 */
class CompleteEndedTrainings extends Command
{
    protected $signature = 'tims:complete-ended-trainings
                            {--dry-run : List the trainings that would be completed without changing them}';

    protected $description = 'Mark Published or Closed trainings whose last day has passed as Completed';

    public function handle(): int
    {
        $today = CarbonImmutable::now()->startOfDay();

        $due = Training::query()
            ->whereIn('status', [TrainingStatus::Published, TrainingStatus::Closed])
            ->where('ends_at', '<', $today)
            ->orderBy('ends_at')
            ->get();

        if ($due->isEmpty()) {
            $this->info('No ended trainings to complete.');

            return self::SUCCESS;
        }

        foreach ($due as $training) {
            $this->line(sprintf('  %s — ended %s', $training->title, $training->ends_at->format('d M Y')));
        }

        if ($this->option('dry-run')) {
            $this->info("{$due->count()} training(s) would be completed.");

            return self::SUCCESS;
        }

        foreach ($due as $training) {
            $from = $training->status;

            $training->forceFill(['status' => TrainingStatus::Completed])->save();

            ActivityLogger::recordTransition(
                'training.completed',
                $training,
                $from,
                TrainingStatus::Completed,
                'Marked completed automatically after its last day.',
            );
        }

        $this->info("{$due->count()} training(s) completed.");

        return self::SUCCESS;
    }
}
