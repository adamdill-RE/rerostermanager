<?php

declare(strict_types=1);

namespace Rerm\Roster;

use PDO;
use Rerm\Auth\TitleMap;

/**
 * Who is in a view, by kind (Phase 15.1, spec-v2 §26.3): the tile at the
 * top of View My Roster and My Roster Status.
 *
 * Four figures, one query, over the SAME predicate the list under it is
 * read through — the scope, the team picker and every filter in force — so
 * the tile describes exactly the people on the screen, as spec 7.1 has the
 * cards describe the list. The numbers are headcounts of people, not of
 * requirements, and they overlap deliberately: a rookie Captain is one
 * member, one officer and one rookie.
 *
 *   members   everyone the predicate reaches
 *   officers  Assistant Captain and above — a title-derived level of
 *             Officer or higher (`member.title_level`), which is Rodeo
 *             Houston's word for who holds a job and not this
 *             application's grants
 *   rookies   `is_rookie`, the export's Rookie column
 *   lifetime  the three Lifetime titles, as the export spells them
 *             (TitleMap::LIFETIME)
 *
 * A pure read: nothing here writes, and nothing here decides scope.
 */
final class Headcount
{
    /** The title levels that are officers — Assistant Captain and above. */
    public const OFFICER_LEVELS = ['officer', 'senior_officer', 'executive_officer', 'admin'];

    /**
     * @param string                    $where a WHERE body over alias `m`, scoped already
     * @param array<string, string|int> $bind  its bindings
     * @return array{members: int, officers: int, rookies: int, lifetime: int}
     */
    public static function count(PDO $pdo, string $where, array $bind): array
    {
        $levelPlaces = [];
        foreach (self::OFFICER_LEVELS as $i => $level) {
            $levelPlaces[]                 = ":hc_level_{$i}";
            $bind[":hc_level_{$i}"]        = $level;
        }
        $lifePlaces = [];
        foreach (TitleMap::LIFETIME as $i => $title) {
            $lifePlaces[]                  = ":hc_life_{$i}";
            $bind[":hc_life_{$i}"]         = $title;
        }

        $read = $pdo->prepare(
            'SELECT COUNT(*) AS members,'
            . ' COALESCE(SUM(m.title_level IN (' . implode(', ', $levelPlaces) . ')), 0) AS officers,'
            . ' COALESCE(SUM(m.is_rookie = 1), 0) AS rookies,'
            . ' COALESCE(SUM(m.title IN (' . implode(', ', $lifePlaces) . ')), 0) AS lifetime'
            . " FROM member m WHERE {$where}"
        );
        $read->execute($bind);
        $row = $read->fetch();

        return [
            'members'  => (int) ($row['members'] ?? 0),
            'officers' => (int) ($row['officers'] ?? 0),
            'rookies'  => (int) ($row['rookies'] ?? 0),
            'lifetime' => (int) ($row['lifetime'] ?? 0),
        ];
    }

    /** The four figures in order, each with the word the tile prints. */
    public static function labels(): array
    {
        return [
            'members'  => ['Members', 'Everyone in this view'],
            'officers' => ['Officers', 'Assistant Captain and above'],
            'rookies'  => ['Rookies', 'Rookie on the last import'],
            'lifetime' => ['Lifetime', 'Lifetime Committeemen, Vice Presidents and Directors'],
        ];
    }
}
