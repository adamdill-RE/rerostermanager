<?php

declare(strict_types=1);

namespace Rerm\Roster;

/**
 * The two groups the seven scored requirements fall into (Phase 15,
 * spec-v2 §25).
 *
 * The owner's words: the four the committee has always been chased on —
 * HLSR dues, committee dues, indemnity and the background check — are the
 * **Primary Compliance Items**; the three Rodeo Houston's roster began
 * carrying in the 2026-27 export — legal name verified, code of conduct and
 * handbook acknowledged — are the **Other Compliance Items**. Fully Complete
 * means all seven; each group also has a figure of its own, so a Captain can
 * see at a glance whether the gap is dues or paperwork.
 *
 * The group is a property of the metric (Metric::group()), spelled once
 * here, so a screen that groups chips, cards or filter buttons cannot file
 * one requirement under two headings.
 */
enum MetricGroup: string
{
    case Primary = 'primary';
    case Other   = 'other';

    /** The owner's full name, as headings spell it. */
    public function label(): string
    {
        return match ($this) {
            self::Primary => 'Primary Compliance Items',
            self::Other   => 'Other Compliance Items',
        };
    }

    /** The one word a table header or a chip row carries. */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Primary => 'Primary',
            self::Other   => 'Other',
        };
    }

    /** What the group IS, for the definitions at the foot of the dashboard. */
    public function definition(): string
    {
        return match ($this) {
            self::Primary => 'HLSR dues, committee dues, indemnity and the background check: '
                . 'the four requirements the committee has always been chased on.',
            self::Other   => 'Legal name verified, the code of conduct and the handbook: the three '
                . 'acknowledgements Rodeo Houston\'s roster began reporting in the 2026-27 export.',
        };
    }

    /**
     * The scored metrics in this group, in the order every screen shows them.
     *
     * @return array<int, Metric>
     */
    public function metrics(): array
    {
        return array_values(array_filter(
            Metric::scored(),
            fn (Metric $metric): bool => $metric->group() === $this
        ));
    }
}
