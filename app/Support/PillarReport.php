<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Enums\TrainingPillar;
use App\Models\Registration;
use App\Models\Training;
use Illuminate\Support\Collection;

/**
 * Civil servants trained per training pillar — the figure the Civil Service
 * Institute asks the office to report.
 *
 * One class rather than a method on the analytics controller because the
 * screen and the spreadsheet both draw it, and a report handed upward that
 * disagrees with the page it was downloaded from is worse than no report.
 *
 * "Trained" means a registration marked Completed, the same status that
 * qualifies somebody for a certificate: registering, or being approved for a
 * run, is not having been trained. Two counts per pillar, because they answer
 * different questions and are routinely confused: `completions` counts a
 * person once per run they finished, `civil_servants` once per pillar however
 * many of its runs they finished.
 *
 * Every pillar is listed even at zero, so a quarter with no Digital Enablement
 * run says so rather than leaving the reader to wonder whether the row was
 * forgotten. Trainings that carry no pillar — every run created before the
 * field existed — get a "Not specified" row, shown only when there is
 * something in it, so the totals still reconcile with the rest of the report.
 *
 * Trainings conducted are the region's (a run belongs to no office); the
 * participant counts follow whatever scope the registrations passed in already
 * carry, which is how a field office sees its own people and nobody else's.
 */
final class PillarReport
{
    public const UNSPECIFIED = 'Not specified';

    /**
     * @param  Collection<int, Training>  $trainings
     * @param  Collection<int, Registration>  $registrations
     * @return array<int, array{pillar: string, trainings: int, completions: int, civil_servants: int}>
     */
    public static function rows(Collection $trainings, Collection $registrations): array
    {
        $pillarOf = $trainings->mapWithKeys(fn (Training $training) => [$training->getKey() => $training->pillar ?? '']);

        $completed = $registrations
            ->filter(fn (Registration $registration) => $registration->status === RegistrationStatus::Completed)
            ->groupBy(fn (Registration $registration) => $pillarOf->get($registration->training_id, ''));

        $row = function (string $key, string $label) use ($pillarOf, $completed): array {
            $finished = $completed->get($key, collect());

            return [
                'pillar' => $label,
                'trainings' => $pillarOf->filter(fn (string $pillar) => $pillar === $key)->count(),
                'completions' => $finished->count(),
                'civil_servants' => $finished->pluck('user_id')->unique()->count(),
            ];
        };

        $rows = array_map(
            fn (TrainingPillar $pillar) => $row($pillar->value, $pillar->label()),
            TrainingPillar::cases()
        );

        $unspecified = $row('', self::UNSPECIFIED);

        if ($unspecified['trainings'] > 0) {
            $rows[] = $unspecified;
        }

        return $rows;
    }

    /**
     * Civil servants trained across every pillar, each counted once.
     *
     * Not the sum of the per-pillar column: somebody who finished a Leadership
     * run and a Digital Enablement run appears in both rows and is still one
     * person.
     *
     * @param  Collection<int, Registration>  $registrations
     */
    public static function uniqueTrained(Collection $registrations): int
    {
        return $registrations
            ->filter(fn (Registration $registration) => $registration->status === RegistrationStatus::Completed)
            ->pluck('user_id')
            ->unique()
            ->count();
    }
}
