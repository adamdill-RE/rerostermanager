<?php

declare(strict_types=1);

namespace Rerm\Roster;

/**
 * The eight metrics the import carries, seven of which are scored.
 *
 * The backing values are exactly the ENUM in member_metric.metric, so a
 * metric crosses the PDO boundary as ->value and comes back through from().
 *
 * SEVEN SCORED, IN TWO GROUPS (Phase 15, spec-v2 §25). The four the
 * committee has always been chased on are the Primary Compliance Items;
 * the three Rodeo Houston's export began carrying in 2026-27 — Legal Name
 * Verified, Code of Conduct and Handbook Acknowledged — are the Other
 * Compliance Items. Fully Complete is all seven. The group is a property
 * of the metric, spelled in group() and nowhere else.
 *
 * A SCORED METRIC COUNTS ONCE RODEO HOUSTON REPORTS IT. Handbook Acknowledged
 * is in this enum before it is in any export, so that the day the column
 * appears it is read and scored with no code change. Until then every
 * member is 'unknown' on it, and Rerm\Roster\Scoring leaves it out of every
 * figure — otherwise nobody would be Fully Complete until HLSR added a
 * column. scored() is still the whole list; Scoring::forYear() is the list
 * in effect, and that is what every roster row, card and roll-up iterates.
 *
 * Harassment training is the eighth: imported and displayed, tri-state, and
 * NEVER a chip on a list — it enters no completion percentage, and its
 * blank majority (1,716 of 1,954) renders as "Not reported", never as a
 * failure (spec 5.4, open item OI-3).
 */
enum Metric: string
{
    case HlsrDues             = 'hlsr_dues';
    case CommitteeDues        = 'committee_dues';
    case Indemnity            = 'indemnity';
    case BackgroundCheck      = 'background_check';
    case LegalNameVerified    = 'legal_name_verified';
    case CodeOfConduct        = 'code_of_conduct';
    case HandbookAcknowledged = 'handbook_acknowledged';
    case HarassmentTraining   = 'harassment_training';

    /**
     * The seven scored metrics, in the order every screen shows them: the
     * Primary group, then the Other group.
     *
     * @return array<int, self>
     */
    public static function scored(): array
    {
        return [
            self::HlsrDues, self::CommitteeDues, self::Indemnity, self::BackgroundCheck,
            self::LegalNameVerified, self::CodeOfConduct, self::HandbookAcknowledged,
        ];
    }

    /** Which of the two groups a scored metric belongs to; null for the unscored one. */
    public function group(): ?MetricGroup
    {
        return match ($this) {
            self::HlsrDues, self::CommitteeDues, self::Indemnity, self::BackgroundCheck => MetricGroup::Primary,
            self::LegalNameVerified, self::CodeOfConduct, self::HandbookAcknowledged   => MetricGroup::Other,
            self::HarassmentTraining                                                   => null,
        };
    }

    /** The full name, as headers, cards and the expanded row spell it. */
    public function label(): string
    {
        return match ($this) {
            self::HlsrDues             => 'HLSR Dues',
            self::CommitteeDues        => 'Committee Dues',
            self::Indemnity            => 'Indemnity',
            self::BackgroundCheck      => 'Background Check',
            self::LegalNameVerified    => 'Legal Name Verified',
            self::CodeOfConduct        => 'Code of Conduct',
            self::HandbookAcknowledged => 'Handbook Acknowledged',
            self::HarassmentTraining   => 'Harassment Training',
        };
    }

    /**
     * A short name for narrow places — a table header, the dashboard's
     * fold strip, a filter button — where seven full names would wrap.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::HlsrDues             => 'HLSR',
            self::CommitteeDues        => 'Committee',
            self::Indemnity            => 'Indemnity',
            self::BackgroundCheck      => 'Bg Check',
            self::LegalNameVerified    => 'Legal Name',
            self::CodeOfConduct        => 'Conduct',
            self::HandbookAcknowledged => 'Handbook',
            self::HarassmentTraining   => 'Harassment',
        };
    }

    /**
     * The shortest name, for INSIDE a chip (Phase 15): a roster row names
     * each open requirement beside its status word — "HLSR Open", "Conduct
     * Handling" — and three of those have to share one line of a 360px
     * card. Never shown without the full name in the chip's title.
     */
    public function abbr(): string
    {
        return match ($this) {
            self::HlsrDues             => 'HLSR',
            self::CommitteeDues        => 'Cmte',
            self::Indemnity            => 'Indem',
            self::BackgroundCheck      => 'BG Chk',
            self::LegalNameVerified    => 'Legal',
            self::CodeOfConduct        => 'Conduct',
            self::HandbookAcknowledged => 'Handbook',
            self::HarassmentTraining   => 'Harass',
        };
    }
}
