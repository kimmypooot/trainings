<?php

namespace App\Enums;

/**
 * The pillar of the office's learning and development agenda a training
 * serves.
 *
 * Kept separate from Curriculum on purpose: curriculum says what *kind* of
 * course it is (technical, leadership, foundation), the pillar says which
 * strategic area it is counted against, and one run answers both. Values are
 * the display text itself, as with Curriculum, so nothing needs a mapping
 * table to show the right spelling.
 */
enum TrainingPillar: string
{
    case OdAndStrategicManagement = 'OD and Strategic Management';
    case Leadership = 'Leadership';
    case PublicServiceValues = 'Public Service Values';
    case DigitalEnablement = 'Digital Enablement';

    public function label(): string
    {
        return $this->value;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $pillar) => ['value' => $pillar->value, 'label' => $pillar->label()],
            self::cases()
        );
    }
}
