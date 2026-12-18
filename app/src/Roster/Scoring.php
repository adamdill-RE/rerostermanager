<?php

declare(strict_types=1);

namespace Rerm\Roster;

use PDO;

/**
 * Which scored requirements are IN EFFECT for a show year (Phase 15,
 * spec-v2 §25.2) — and the one place "complete on all of them" is counted.
 *
 * Metric::scored() is the seven requirements the committee is scored on.
 * Rodeo Houston's export does not carry all seven yet: Code of Conduct
 * arrived in the 2026-27 file, Handbook Acknowledged has been promised and
 * not delivered. A requirement nobody has a Y or an N for cannot be
 * outstanding for anybody, and counting it would put every member one short
 * of Fully Complete until HLSR added a column — a dashboard reading 0% for
 * a reason no officer could do anything about.
 *
 * So the rule is: A REQUIREMENT COUNTS ONCE RODEO HOUSTON REPORTS IT FOR
 * ANYONE. forYear() reads which metrics have a Y or an N in any
 * member_metric row of the year (one GROUP BY over the roll-up index) and
 * holds that list. Everything that counts — Fully Complete, the group
 * figures, a card's outstanding, the Result word, the filter buttons, the
 * export's Fully column — iterates metrics() rather than Metric::scored(),
 * and says in words which requirements it left out (missing()).
 *
 * What does NOT change: a member with no row for a requirement that IS in
 * effect is still 'unknown' → Not reported → outstanding, decided 4's rule
 * that nobody vanishes. The exclusion is committee-wide, never per member.
 *
 * Before the first import of a year nothing has a value, and the honest
 * reading of that is the old one — every requirement outstanding, every
 * member Not reported — so an empty answer falls back to all seven.
 *
 * Pure apart from forYear(): a test builds one with of() and proves the
 * counting without a database.
 */
final class Scoring
{
    /** @var array<int, Metric> */
    private readonly array $metrics;

    /** @param array<int, Metric> $metrics scored metrics in effect, in display order */
    private function __construct(array $metrics)
    {
        $this->metrics = array_values($metrics);
    }

    /** Every scored requirement, in effect — the state before Phase 15. */
    public static function all(): self
    {
        return new self(Metric::scored());
    }

    /**
     * Exactly these scored metrics, in Metric::scored()'s order whatever
     * order they were given in. Anything unscored is dropped.
     *
     * @param array<int, Metric> $metrics
     */
    public static function of(array $metrics): self
    {
        $wanted = [];
        foreach ($metrics as $metric) {
            $wanted[$metric->value] = true;
        }

        $kept = array_filter(
            Metric::scored(),
            static fn (Metric $metric): bool => isset($wanted[$metric->value])
        );

        return $kept === [] ? self::all() : new self($kept);
    }

    /** The requirements Rodeo Houston has reported for anyone this show year. */
    public static function forYear(PDO $pdo, int $showYearId): self
    {
        $read = $pdo->prepare(
            'SELECT metric FROM member_metric'
            . " WHERE show_year_id = :year AND imported_value IN ('Y', 'N') GROUP BY metric"
        );
        $read->execute([':year' => $showYearId]);

        $reported = [];
        foreach ($read->fetchAll() as $row) {
            $metric = Metric::tryFrom((string) $row['metric']);
            if ($metric !== null) {
                $reported[] = $metric;
            }
        }

        return self::of($reported);
    }

    /** @return array<int, Metric> in effect, in display order */
    public function metrics(): array
    {
        return $this->metrics;
    }

    /** How many requirements count. */
    public function count(): int
    {
        return count($this->metrics);
    }

    public function has(Metric $metric): bool
    {
        return in_array($metric, $this->metrics, true);
    }

    /**
     * The scored requirements NOT in effect — the ones no export has
     * carried yet, named on the dashboard so the omission is visible.
     *
     * @return array<int, Metric>
     */
    public function missing(): array
    {
        return array_values(array_filter(
            Metric::scored(),
            fn (Metric $metric): bool => !$this->has($metric)
        ));
    }

    /**
     * The requirements in effect within one group, in order.
     *
     * @return array<int, Metric>
     */
    public function inGroup(MetricGroup $group): array
    {
        return array_values(array_filter(
            $this->metrics,
            static fn (Metric $metric): bool => $metric->group() === $group
        ));
    }

    /**
     * How many of the requirements in effect a member's statuses show
     * Complete. $statuses is metric value => MetricStatus, as every page
     * derives it; a requirement with no entry is not Complete.
     *
     * @param array<string, MetricStatus> $statuses
     */
    public function complete(array $statuses, ?MetricGroup $group = null): int
    {
        $n = 0;
        foreach ($group === null ? $this->metrics : $this->inGroup($group) as $metric) {
            if (($statuses[$metric->value] ?? null) === MetricStatus::Complete) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Fully Complete: every requirement in effect is Complete. With a group,
     * every requirement of that group that is in effect.
     *
     * A group with nothing in effect — Other before HLSR reports any of its
     * three — is nobody's achievement, so it is false rather than vacuously
     * true; the band says why.
     *
     * @param array<string, MetricStatus> $statuses
     */
    public function fully(array $statuses, ?MetricGroup $group = null): bool
    {
        $wanted = $group === null ? $this->metrics : $this->inGroup($group);

        return $wanted !== [] && $this->complete($statuses, $group) === count($wanted);
    }

    /**
     * The requirements in effect a member is still open on — everything
     * but Complete, Not reported included, as the cards count outstanding.
     *
     * @param array<string, MetricStatus> $statuses
     * @return array<int, Metric>
     */
    public function open(array $statuses, ?MetricGroup $group = null): array
    {
        return array_values(array_filter(
            $group === null ? $this->metrics : $this->inGroup($group),
            static fn (Metric $metric): bool => ($statuses[$metric->value] ?? null) !== MetricStatus::Complete
        ));
    }

    /**
     * "all seven requirements", or "all six requirements Rodeo Houston
     * reports" when one is not in effect ("both requirements" for two) — the phrase every Fully Complete
     * headline and definition uses, so the number on the screen is never
     * one a reader has to reconcile with a list of seven. PLAIN text.
     */
    public function phrase(?MetricGroup $group = null): string
    {
        $inEffect = $group === null ? $this->metrics : $this->inGroup($group);
        $ofAll    = $group === null ? Metric::scored() : $group->metrics();
        $n        = count($inEffect);

        $words = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven'];
        $word  = $words[$n] ?? (string) $n;

        if ($n === 0) {
            return 'none of its requirements yet reported';
        }
        if ($n === 1) {
            return 'its one reported requirement';
        }

        return ($n === 2 ? 'both' : 'all ' . $word) . ' requirements'
            . ($n < count($ofAll) ? ' Rodeo Houston reports' : '');
    }
}
