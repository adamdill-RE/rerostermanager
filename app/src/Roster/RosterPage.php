<?php

declare(strict_types=1);

namespace Rerm\Roster;

use PDO;
use Rerm\App;
use Rerm\Auth\Level;
use Rerm\Auth\User;

/**
 * The View My Roster read (spec 7.2): everyone in scope, searched, filtered,
 * sorted and paginated — one count, one page, and one batched query each for
 * metrics, contacts and assignments, whatever the page size. Never a query
 * per row: the database is on another machine (docs/hosting.md), and an N+1
 * at 100 rows is 200 round trips against a 500ms budget.
 *
 * Every row comes through ScopedQuery::forUser() — this class never writes
 * its own visibility or scope conditions, so it cannot get them wrong, and
 * tests/roster_test.php holds the whole path (scope + search + filter +
 * pagination together) to "exactly their team / exactly their division"
 * against a fixture at the real roster's 1,954-row shape.
 *
 * Everything user-supplied travels as a binding; the three things that reach
 * the SQL string — sort column, direction, LIMIT/OFFSET — are a whitelist, a
 * whitelist, and integers cast in PHP, because ORDER BY cannot take a bound
 * parameter and a string-bound LIMIT fails on the native protocol.
 */
final class RosterPage
{
    /**
     * Sort keys as the URL spells them -> the column each one means. The
     * user's value chooses FROM this table and never reaches the SQL string
     * itself, not even validated. Every sort gets a stable name-and-id
     * tiebreak appended so pagination never shows a row twice.
     *
     * last_contact ascending puts NULL — never contacted — first, which is
     * the spec 7.1 ordering: the top of the list is the next call to make.
     */
    private const SORTS = [
        'name'    => 'm.last_name',
        'team'    => 't.name',
        'contact' => 'lc.last_contact_at',
        'number'  => 'm.member_number',
    ];

    /**
     * The search floor, public since Phase 10.2: My Roster Status carries the
     * same search box, and a second constant would be a second floor.
     */
    public const SEARCH_MIN_CHARS = 3;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $pageSizeDefault,
        private readonly int $pageSizeLarge,
    ) {
    }

    public static function fromApp(App $app): self
    {
        return new self(
            $app->db(),
            (int) $app->config()->get('roster.page_size_mobile', 50),
            (int) $app->config()->get('roster.page_size_desktop', 100),
        );
    }

    /**
     * One page of the roster, plus everything the screen needs to describe
     * it honestly: the exact total, the from/to of this page, and the state
     * of every filter as it was actually applied — not as it was requested.
     *
     * $input is the raw query string ($_GET); everything in it is untrusted
     * and normalised here, in one place, so the view renders only decided
     * values.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function page(User $user, int $showYearId, array $input): array
    {
        $scoped = ScopedQuery::forUser($user);
        $where  = $scoped->predicate();
        $bind   = $scoped->bindings();

        // Search: a 3-character floor, enforced server-side (decided 2 — a
        // GET form, no keystroke endpoint). Shorter input is not an error; it
        // gets the unfiltered scoped list and a sentence saying so.
        $searchRaw = trim((string) ($input['q'] ?? ''));
        $tooShort  = $searchRaw !== '' && mb_strlen($searchRaw) < self::SEARCH_MIN_CHARS;
        $search    = $tooShort ? '' : $searchRaw;

        if ($search !== '') {
            [$clause, $searchBind] = self::searchClause($search);
            $where .= ' AND ' . $clause;
            $bind  += $searchBind;
        }

        // The team filter is for Senior Officer and above only — an Officer's
        // team IS their scope, so for them the input is dropped, not applied.
        // The ids are cast to int and still intersect the scope predicate, so
        // an out-of-scope id yields nothing rather than something.
        $canFilterTeams = $user->level->atLeast(Level::SeniorOfficer);
        $selectedTeams  = $canFilterTeams ? self::teamIds($input['team'] ?? []) : [];

        if ($selectedTeams !== []) {
            $places = [];
            foreach (array_values($selectedTeams) as $i => $teamId) {
                $places[]              = ":filter_team_{$i}";
                $bind[":filter_team_{$i}"] = $teamId;
            }
            $where .= ' AND m.team_id IN (' . implode(', ', $places) . ')';
        }

        // The count first: the page number clamps to what actually exists,
        // and the "Showing X–Y of Z" line is exact, always (spec 7.2).
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM member m WHERE {$where}");
        $count->execute($bind);
        $total = (int) $count->fetchColumn();

        // Sort and direction both map through whitelists. An unknown key is
        // the default, never an error and never the input.
        $sortKey = is_string($input['sort'] ?? null) && isset(self::SORTS[$input['sort']])
            ? $input['sort']
            : 'name';
        $dir     = ($input['dir'] ?? '') === 'desc' ? 'desc' : 'asc';
        $orderBy = self::SORTS[$sortKey] . ' ' . strtoupper($dir)
            . ', m.last_name ASC, m.first_name ASC, m.id ASC';

        // Page size is one of exactly two configured values — 50 by choice,
        // 100 by request, never by device sniffing (decided 3).
        $size = (int) ($input['size'] ?? $this->pageSizeDefault);
        if ($size !== $this->pageSizeDefault && $size !== $this->pageSizeLarge) {
            $size = $this->pageSizeDefault;
        }

        $pages  = max(1, (int) ceil($total / $size));
        $page   = min(max(1, (int) ($input['page'] ?? 1)), $pages);
        $offset = ($page - 1) * $size;

        // The one page. LIMIT and OFFSET are integers interpolated after the
        // casts above — a string-bound LIMIT fails on the native protocol.
        // The last-contact join exists for the sort and costs one aggregate
        // over this year's contact_log; the rows' own history comes from the
        // batch below.
        $read = $this->pdo->prepare(
            'SELECT m.id, m.member_number, m.first_name, m.last_name, m.preferred_name,'
            . ' m.phone, m.phone_e164, m.phone_type, m.email, m.division_id, m.team_id,'
            . ' m.title, m.is_rookie,'
            . ' t.name AS team_name, d.name AS division_name, lc.last_contact_at'
            . ' FROM member m'
            . ' LEFT JOIN team t ON t.id = m.team_id'
            . ' INNER JOIN division d ON d.id = m.division_id'
            . ' LEFT JOIN (SELECT member_id, MAX(occurred_at) AS last_contact_at'
            . '   FROM contact_log WHERE show_year_id = :contact_year GROUP BY member_id) lc'
            . '   ON lc.member_id = m.id'
            . " WHERE {$where} ORDER BY {$orderBy} LIMIT {$size} OFFSET {$offset}"
        );
        $read->execute($bind + [':contact_year' => $showYearId]);
        $members = $read->fetchAll();

        // The batched reads shared with My Roster Status (MemberReads): one
        // query each for the whole page, never one per row.
        $reads       = new MemberReads($this->pdo);
        $ids         = array_map(static fn (array $m): int => (int) $m['id'], $members);
        $metrics     = $reads->metricsFor($ids, $showYearId);
        $contacts    = $reads->contactsFor($ids, $showYearId);
        $assignments = $reads->assignmentsFor($ids, $showYearId);

        $rows = [];
        foreach ($members as $member) {
            $id        = (int) $member['id'];
            $history   = $contacts[$id] ?? [];
            $contacted = $history !== [];

            $statuses = [];
            foreach (Metric::cases() as $metric) {
                $values = $metrics[$id][$metric->value] ?? null;
                // A member with no metric row for this show year has never
                // been covered by an import here: 'unknown', not a failure.
                $statuses[$metric->value] = MetricStatus::derive(
                    $values['imported_value'] ?? 'unknown',
                    $values['progress'] ?? 'not_started',
                    $contacted
                );
            }

            $rows[] = [
                'id'            => $id,
                'member_number' => (string) $member['member_number'],
                'display_name'  => self::displayName(
                    (string) $member['preferred_name'],
                    (string) $member['first_name'],
                    (string) $member['last_name'],
                    (string) $member['member_number']
                ),
                // The imported title and the Rookie flag (Phase 15.1): the
                // row reads "Committee Member, Rookie" and is marked.
                'title'         => (string) ($member['title'] ?? ''),
                'is_rookie'     => (int) ($member['is_rookie'] ?? 0) === 1,
                'team_name'     => (string) ($member['team_name'] ?? ''),
                'division_name' => (string) $member['division_name'],
                'phone'         => (string) $member['phone'],
                'phone_e164'    => (string) ($member['phone_e164'] ?? ''),
                'phone_type'    => (string) $member['phone_type'],
                'email'         => trim((string) ($member['email'] ?? '')),
                'statuses'      => $statuses,

                // The contact actions, decided HERE so the rule is testable
                // without rendering: sms: only for CELL PHONE — 116 members
                // hold numbers a text silently fails against — and mailto:
                // only when an address exists. Absent, never disabled.
                'can_call'  => (string) ($member['phone_e164'] ?? '') !== '',
                'can_text'  => (string) ($member['phone_e164'] ?? '') !== ''
                    && (string) $member['phone_type'] === 'CELL PHONE',
                'can_email' => trim((string) ($member['email'] ?? '')) !== '',

                'contacts'     => $history,
                'last_contact' => $history[0] ?? null,
                'officers'     => $assignments[$id] ?? [],
            ];
        }

        // The people the team is waiting for (Phase 14.8, spec-v2 §22.2):
        // additions asked for on an RCF that the roster does not list yet,
        // drawn as ghost rows under the members whenever the screen shows a
        // team — the teams ticked, or the team the caller's scope IS. A
        // whole division or the whole committee is not a team view and
        // draws none. Counted nowhere above: they are not on the roster.
        $teamsInView = $selectedTeams !== [] ? $selectedTeams : ScopedQuery::teamIdsOf($user);
        $pending     = $teamsInView === []
            ? []
            : (new PendingAdditions($this->pdo))->forTeams($user, $teamsInView, $search);

        return [
            'rows'             => $rows,
            // Who is in the view (Phase 15.1): members, officers, rookies,
            // lifetime — over the same predicate as the list.
            'headcount'        => Headcount::count($this->pdo, $where, $bind),
            // Which requirements count this show year (Phase 15): the two
            // group cells and the log sheet draw from it.
            'scoring'          => Scoring::forYear($this->pdo, $showYearId),
            'total'            => $total,
            'page'             => $page,
            'pages'            => $pages,
            'size'             => $size,
            'size_default'     => $this->pageSizeDefault,
            'size_large'       => $this->pageSizeLarge,
            'from'             => $total === 0 ? 0 : $offset + 1,
            'to'               => $offset + count($rows),
            'pending'          => $pending,
            'search'           => $searchRaw,
            'search_applied'   => $search !== '',
            'search_too_short' => $tooShort,
            'search_min_chars' => self::SEARCH_MIN_CHARS,
            'sort'             => $sortKey,
            'dir'              => $dir,
            'can_filter_teams' => $canFilterTeams,
            'selected_teams'   => $selectedTeams,
            'teams'            => $canFilterTeams ? $this->teamsInScope($user) : [],

            // Which row's log-contact sheet is open (?log=id), the same one
            // row at a time rule My Roster Status keeps (Phase 10.2): the
            // sheet is ~1.6KB of repeated <option> text, and a hundred copies
            // would be the spec 10 first-paint budget by themselves.
            'log_open'         => (int) ($input['log'] ?? 0),
        ];
    }

    /**
     * The most words a search is split into. Six is more than any name has
     * and bounds the statement: every word is four LIKEs.
     */
    public const SEARCH_MAX_TOKENS = 6;

    /**
     * The search as a SQL fragment over `m`, with its bindings — ONE spelling
     * for every screen that searches a roster (spec 7.2, spec 7.1 since
     * Phase 10.2, Designate Users and Import History since Phase 10.3). The
     * caller has already applied the floor.
     *
     * A TERM IS WORDS, AND EVERY WORD HAS TO LAND (Phase 10.3). The natural
     * thing to type is a first name and a last name, and one pattern tested
     * against four columns separately finds nobody for "John Smith" — no
     * column holds both words — which reads as "this member is gone" on a
     * screen whose empty state cannot correct it. So the term is split on
     * whitespace and commas, each word must match ONE of the four columns,
     * and the words are ANDed: "John Smith", "Smith John" and "Smith, John"
     * all find the same person, and "Jo Smi" finds them too.
     *
     * %, _ and \ typed by a person are literals, not operators: a member
     * named 100% must be findable and %%% must match nobody. Four columns
     * means four placeholders PER WORD — a named placeholder cannot be
     * reused within one statement here.
     *
     * @return array{0: string, 1: array<string, string>} the parenthesised
     *         clause, and the bindings it needs
     */
    public static function searchClause(string $search): array
    {
        $parts = [];
        $bind  = [];

        foreach (self::searchTokens($search) as $i => $token) {
            $like = '%' . self::escapeLike($token) . '%';
            $p    = ':search' . $i;

            $parts[] = "(m.preferred_name LIKE {$p}p ESCAPE '\\\\'"
                . " OR m.first_name LIKE {$p}f ESCAPE '\\\\'"
                . " OR m.last_name LIKE {$p}l ESCAPE '\\\\'"
                . " OR m.member_number LIKE {$p}n ESCAPE '\\\\')";

            $bind[$p . 'p'] = $like;
            $bind[$p . 'f'] = $like;
            $bind[$p . 'l'] = $like;
            $bind[$p . 'n'] = $like;
        }

        return ['(' . implode(' AND ', $parts) . ')', $bind];
    }

    /**
     * The words of a search term: split on whitespace and commas, emptied of
     * blanks, de-duplicated, and capped. A term with no words in it — ",,,"
     * — is one word, itself, so the clause is never empty: it then matches
     * exactly the nobody it should.
     *
     * @return array<int, string>
     */
    public static function searchTokens(string $search): array
    {
        $tokens = preg_split('/[\s,]+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_values(array_unique(is_array($tokens) ? $tokens : []));

        if ($tokens === []) {
            return [trim($search)];
        }

        return array_slice($tokens, 0, self::SEARCH_MAX_TOKENS);
    }

    /**
     * What a list calls a member: preferred name, else first name, else the
     * member number — never a blank. preferred_name was sentinel-scrubbed on
     * import (N/A, None -> ''), so the fallback chain is safe to trust.
     */
    public static function displayName(
        string $preferred,
        string $first,
        string $last,
        string $memberNumber
    ): string {
        $given = trim($preferred) !== '' ? trim($preferred) : trim($first);
        $name  = trim($given . ' ' . trim($last));

        return $name !== '' ? $name : $memberNumber;
    }

    /**
     * A user-typed search term as a LIKE literal: %, _ and \ escaped, so the
     * pattern the database sees contains no operator the user wrote.
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * The team[] input as ints: digits only, de-duplicated, and capped well
     * past the 96 real teams — a thousand-value query string must not become
     * a thousand-placeholder statement.
     *
     * Public since Phase 7: spec 7.3's drill-down applies the SAME team[]
     * filter to My Roster Status, and a second normaliser would be a second
     * place for the cap and the digits-only rule to drift.
     *
     * @return array<int, int>
     */
    public static function teamIds(mixed $input): array
    {
        $ids = [];
        foreach ((array) $input as $value) {
            if (is_string($value) || is_int($value)) {
                $value = (string) $value;
                if ($value !== '' && ctype_digit($value)) {
                    $ids[(int) $value] = (int) $value;
                }
            }
        }

        return array_slice(array_values($ids), 0, 200);
    }

    /**
     * The teams the filter can offer: those that actually hold members in
     * this user's scope, through the same predicate as the roster itself.
     *
     * @return array<int, array<string, mixed>>
     */
    private function teamsInScope(User $user): array
    {
        $scoped = ScopedQuery::forUser($user);

        $read = $this->pdo->prepare(
            'SELECT DISTINCT t.id, t.name FROM member m'
            . ' INNER JOIN team t ON t.id = m.team_id'
            . ' WHERE ' . $scoped->predicate()
            . ' ORDER BY t.name'
        );
        $read->execute($scoped->bindings());

        return $read->fetchAll();
    }

}
