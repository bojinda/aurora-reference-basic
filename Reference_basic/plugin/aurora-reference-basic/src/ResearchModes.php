<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Installation-wide Lite modes. The browser continues to submit the established research request. */
final class ResearchModes
{
    public const DEFAULT = 'fast';

    public static function options(): array
    {
        return [
            'fast' => ['Fast', 'Prioritizes response speed using fewer processing stages.'],
            'evidence-first' => ['Evidence-first', 'Prioritizes relevant evidence without a final evidence-reduction pass.'],
            'economy' => ['Economy', 'Reduces unnecessary evidence to help lower AI usage costs, but may take longer.'],
        ];
    }

    public static function passes(string $mode): array
    {
        return match ($mode) {
            'fast' => [],
            'evidence-first' => ['protection'],
            'economy' => ['protection', 'refinement'],
            default => throw new \InvalidArgumentException('Choose an available research mode.'),
        };
    }

    public static function renderHelp(): void
    {
        settings_help('research-modes', 'Research modes', array_column(self::options(), 1, 0));
    }
}
