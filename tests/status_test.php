<?php

declare(strict_types=1);

/**
 * My Roster Status (spec 7.1, Phase 5): the dashboard roll-up proven EQUAL
 * to the list — both computed from one fixture — the My members / My team
 * toggle on both branches, the default outstanding-only filter and its
 * next-call-first ordering, and the log-a-contact write path: the happy
 * path, the per-metric progress writes, the out-of-scope refusal (through
 * the real route-shaped input, not the screen), the closed-show-year
 * refusal, the correction-is-a-new-row rule, and the full effective-status
 * lifecycle an officer walks a member through.
 *
 * Generated, never real: this repository is public. Member numbers here are
 * 'ST000001', phones are the reserved (555) 555-01xx fiction range, and
 * addresses are @example.com.
 */

require_once __DIR__ . '/../app/bootstrap.php';

use Rerm\App;
use Rerm\Auth\Capability;
use Rerm\Auth\Level;
use Rerm\Auth\User;
use Rerm\Roster\ContactOutcome;
use Rerm\Roster\LogContact;
use Rerm\Roster\Metric;
use Rerm\Roster\MetricGroup;
use Rerm\Roster\MetricStatus;
use Rerm\Roster\RosterPage;
use Rerm\Roster\StatusPage;
use Rerm\Routes;
use Rerm\View;

// ---------------------------------------------------------------------------
// Routes and labels — no database needed
// ---------------------------------------------------------------------------

test('the dashboard route is "dashboard", never /status — that is the health check', function (): void {
    assertSame(Capability::ViewStatusDashboard->value, Routes::guard('dashboard'));
    assertSame(Routes::STATUS_KEY, Routes::guard('status'), 'the Phase 0 ops check is untouched');
});

test('the landing path stays SIGNED_IN, the menu has its own route, the write is guarded', function (): void {
    assertSame(Routes::SIGNED_IN, Routes::guard(''), 'what the landing path renders is the handler\'s, not the guard\'s');
    assertSame(Routes::SIGNED_IN, Routes::guard('menu'));
    assertSame(Capability::LogContact->value, Routes::guard('log-contact'));
});

test('a sign-in lands on the menu, for every level, and the dashboard keeps its own route', function (): void {
    // Phase 14.6 (spec-v2 §20.1): the owner's rule — on login, the main
    // menu. Read from the front controller, because the landing page is a
    // dispatch arm and not a route: the arm for '' renders the menu and no
    // longer swaps My Roster Status in for anyone, and a successful login
    // 303s to that arm (or to /password for the forced first change).
    $source = (string) file_get_contents(__DIR__ . '/../public/index.php');

    assertSame(1, preg_match("/case '':\\s*\\n(.*?)\\n\\s*break;/s", $source, $arm), 'the landing arm is there');
    assertTrue(str_contains($arm[1], "render(\$app, 'menu', 'Menu'"), 'and it renders the menu');
    assertSame(0, substr_count($arm[1], 'dashboard_screen('), 'with no swap to the dashboard');
    assertSame(0, substr_count($arm[1], 'mayUse('), 'for every level alike');

    assertTrue(str_contains($source, "redirect(\$app, (int) \$account['must_change_password'] === 1 ? 'password' : '');"),
        'a login lands on the landing page, or on the forced first change');
    assertTrue(str_contains($source, "case 'dashboard':\n        dashboard_screen(\$app, \$user);"), 'My Roster Status is one tap away, by name');
});

test('the renamed labels and their definitions come from the one enum', function (): void {
    // Decided 5: three renames, three unchanged. The chips on View My Roster
    // and every dashboard legend spell these through the same label().
    assertSame('Reported Complete', MetricStatus::Reported->label());
    assertSame('Member Handling', MetricStatus::InProgress->label());
    assertSame('Open/No Contact', MetricStatus::Outstanding->label());
    assertSame('Complete', MetricStatus::Complete->label());
    assertSame('Contacted', MetricStatus::Contacted->label());
    assertSame('Not reported', MetricStatus::NotReported->label());

    // Decided 6: every status explains itself, and Not reported is never a
    // failure.
    foreach (MetricStatus::cases() as $status) {
        assertTrue($status->definition() !== '', $status->value . ' has a definition');
    }
    assertTrue(str_contains(MetricStatus::NotReported->definition(), 'never a failure'));
});

// ---------------------------------------------------------------------------
// The database under test — the same accessor pattern as roster_test
// ---------------------------------------------------------------------------

function st_pdo(): PDO
{
    static $pdo = null;
    static $failure = null;

    if ($failure !== null) {
        skip($failure);
    }
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    /** @var App $app */
    $app = $GLOBALS['rerm_app'];

    try {
        $pdo = $app->db();
    } catch (Throwable $e) {
        $failure = 'no database: ' . $e->getMessage();
        skip($failure);
    }

    $ready = (int) $pdo->query(
        'SELECT COUNT(*) FROM information_schema.TABLES '
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_metric'"
    )->fetchColumn();

    if ($ready === 0) {
        $failure = 'database is not migrated — run: php bin/migrate.php';
        skip($failure);
    }

    return $pdo;
}

function st_teardown(PDO $pdo): void
{
    // RESTRICT-safe order: everything hanging off ST members first, then the
    // members, then the teams.
    $pdo->exec("DELETE FROM contact_log WHERE member_id IN (SELECT id FROM member WHERE member_number LIKE 'ST%')");
    $pdo->exec("DELETE FROM assignment WHERE member_id IN (SELECT id FROM member WHERE member_number LIKE 'ST%')");
    $pdo->exec("DELETE FROM member_metric WHERE member_id IN (SELECT id FROM member WHERE member_number LIKE 'ST%')");
    $pdo->exec("DELETE FROM app_user WHERE member_id IN (SELECT id FROM member WHERE member_number LIKE 'ST%')");
    $pdo->exec("DELETE FROM member WHERE member_number LIKE 'ST%'");
    $pdo->exec("DELETE FROM team WHERE name LIKE 'ST Team %'");
}

/**
 * The fixture: three teams across two divisions, one member per effective
 * status the dashboard can show, and the EXPECTED tallies computed while
 * generating — by a transcription of the 5.4 table, not by the function
 * under test — so every card assertion is against numbers the code being
 * tested never touched.
 *
 * Team 1 (officer one's):
 *   fully       all four imported Y — the one Fully Complete member
 *   mixed       two Y, two N
 *   claimed     all N, committee_dues claimed_complete  -> Reported Complete
 *   handling    all N, indemnity in_progress            -> Member Handling
 *   contact5    all N, contacted 5 days ago             -> Contacted
 *   contact20   all N, contacted 20 days ago
 *   opena/openb all N, never contacted                  -> Open/No Contact
 *   norow       NO metric rows                          -> Not reported
 *   assigned    all N, contacted 1 day ago, ASSIGNED to officer one
 *   officer one themselves — a member of team 1, no metric rows
 *
 * Team 2, same division: t2open (all N), t2full (all Y), officer two (who
 * holds no assignments — the launch state).
 * Team 3, the other division: outsider (all N) — the out-of-scope target.
 *
 * @return array<string, mixed>
 */
function st_fixture(): array
{
    static $fixture = null;

    if ($fixture !== null) {
        return $fixture;
    }

    $pdo = st_pdo();
    st_teardown($pdo);

    $year = (int) $pdo->query('SELECT id FROM show_year WHERE is_active = 1')->fetchColumn();
    assertTrue($year > 0, 'the seeded active show year exists');

    $real = [];
    foreach ($pdo->query('SELECT id FROM division WHERE is_placeholder = 0 ORDER BY id')->fetchAll() as $row) {
        $real[] = (int) $row['id'];
    }
    assertTrue(count($real) >= 2, 'two real divisions to span');
    [$divisionA, $divisionB] = $real;

    $teams      = [];
    $insertTeam = $pdo->prepare('INSERT INTO team (name, division_id) VALUES (:name, :division)');
    foreach ([1 => $divisionA, 2 => $divisionA, 3 => $divisionB] as $n => $division) {
        $insertTeam->execute([':name' => sprintf('ST Team %02d', $n), ':division' => $division]);
        $teams[$n] = (int) $pdo->lastInsertId();
    }

    // Per-member specs. metrics: metric => [imported, progress], or absent
    // from the map for no member_metric row at all. contacted_days: null
    // means never contacted this show year.
    $allN = [
        'hlsr_dues'        => ['N', 'not_started'],
        'committee_dues'   => ['N', 'not_started'],
        'indemnity'        => ['N', 'not_started'],
        'background_check' => ['N', 'not_started'],
    ];
    $allY = [
        'hlsr_dues'        => ['Y', 'not_started'],
        'committee_dues'   => ['Y', 'not_started'],
        'indemnity'        => ['Y', 'not_started'],
        'background_check' => ['Y', 'not_started'],
    ];

    $specs = [
        'fully'     => ['team' => 1, 'metrics' => $allY, 'contacted_days' => null],
        'mixed'     => ['team' => 1, 'metrics' => array_merge($allN, [
            'hlsr_dues'      => ['Y', 'not_started'],
            'committee_dues' => ['Y', 'not_started'],
        ]), 'contacted_days' => null],
        'claimed'   => ['team' => 1, 'metrics' => array_merge($allN, [
            'committee_dues' => ['N', 'claimed_complete'],
        ]), 'contacted_days' => null],
        'handling'  => ['team' => 1, 'metrics' => array_merge($allN, [
            'indemnity' => ['N', 'in_progress'],
        ]), 'contacted_days' => null],
        'contact5'  => ['team' => 1, 'metrics' => $allN, 'contacted_days' => 5],
        'contact20' => ['team' => 1, 'metrics' => $allN, 'contacted_days' => 20],
        'opena'     => ['team' => 1, 'metrics' => $allN, 'contacted_days' => null],
        'openb'     => ['team' => 1, 'metrics' => $allN, 'contacted_days' => null],
        'norow'     => ['team' => 1, 'metrics' => [], 'contacted_days' => null],
        'assigned'  => ['team' => 1, 'metrics' => $allN, 'contacted_days' => 1],

        't2open'    => ['team' => 2, 'metrics' => $allN, 'contacted_days' => null],
        't2full'    => ['team' => 2, 'metrics' => $allY, 'contacted_days' => null],

        'outsider'  => ['team' => 3, 'metrics' => $allN, 'contacted_days' => null],
    ];

    $insertMember = $pdo->prepare(
        'INSERT INTO member (member_number, first_name, last_name, preferred_name, division_id, team_id,'
        . ' phone, phone_e164, phone_type, email)'
        . " VALUES (:number, 'Member', :last, '', :division, :team,"
        . " '(555) 555-0102', '+15555550102', 'CELL PHONE', :email)"
    );

    $members = [];
    $n       = 0;
    foreach ($specs as $key => $spec) {
        $n++;
        $number   = sprintf('ST%06d', $n);
        $division = $spec['team'] === 3 ? $divisionB : $divisionA;
        $insertMember->execute([
            ':number'   => $number,
            ':last'     => sprintf('St%06d', $n),
            ':division' => $division,
            ':team'     => $teams[$spec['team']],
            ':email'    => strtolower($number) . '@example.com',
        ]);
        $members[$key] = [
            'id'       => (int) $pdo->lastInsertId(),
            'number'   => $number,
            'last'     => sprintf('St%06d', $n),
            'division' => $division,
            'team'     => $spec['team'],
        ];
    }

    // The two officers, members of their teams like any Captain, each with
    // an account — LogContact's contacted_by is an app_user id.
    $insertOfficer = $pdo->prepare(
        'INSERT INTO member (member_number, first_name, last_name, preferred_name, division_id, team_id,'
        . " phone, phone_e164, phone_type, email, title, title_level)"
        . " VALUES (:number, :first, :last, '', :division, :team,"
        . " '(555) 555-0103', '+15555550103', 'CELL PHONE', :email, 'Captain', 'officer')"
    );
    $insertAccount = $pdo->prepare(
        "INSERT INTO app_user (member_id, level, password_hash, must_change_password, is_active)"
        . " VALUES (:member, 'officer', '*', 0, 1)"
    );

    $officers = [];
    foreach ([1 => ['STOFF01', 'Ada', 'Stofficer'], 2 => ['STOFF02', 'Bea', 'Stcaptain']] as $team => $who) {
        [$number, $first, $last] = $who;
        $insertOfficer->execute([
            ':number'   => $number,
            ':first'    => $first,
            ':last'     => $last,
            ':division' => $divisionA,
            ':team'     => $teams[$team],
            ':email'    => strtolower($number) . '@example.com',
        ]);
        $memberId = (int) $pdo->lastInsertId();
        $insertAccount->execute([':member' => $memberId]);
        $officers[$team] = [
            'member_id' => $memberId,
            'user_id'   => (int) $pdo->lastInsertId(),
            'number'    => $number,
        ];
    }

    // Metric rows, exactly as specified.
    $insertMetric = $pdo->prepare(
        'INSERT INTO member_metric (member_id, show_year_id, metric, imported_value, progress)'
        . ' VALUES (:member, :year, :metric, :imported, :progress)'
    );
    foreach ($specs as $key => $spec) {
        foreach ($spec['metrics'] as $metric => [$imported, $progress]) {
            $insertMetric->execute([
                ':member'   => $members[$key]['id'],
                ':year'     => $year,
                ':metric'   => $metric,
                ':imported' => $imported,
                ':progress' => $progress,
            ]);
        }
    }

    // Two rookies and one Lifetime title (Phase 15.1): the word on the row,
    // the mark, the rookie filter and the headcount tile all read these.
    // 'opena' keeps its blank title, so the word stands alone on that row.
    $pdo->prepare('UPDATE member SET is_rookie = 1 WHERE id IN (:a, :b)')
        ->execute([':a' => $members['opena']['id'], ':b' => $members['norow']['id']]);
    $pdo->prepare("UPDATE member SET title = 'Lifetime Director', title_level = 'member' WHERE id = :id")
        ->execute([':id' => $members['contact20']['id']]);

    // Contacts, by officer one, at the specified ages.
    $insertContact = $pdo->prepare(
        'INSERT INTO contact_log (member_id, show_year_id, contacted_by, contact_type, occurred_at, notes)'
        . " VALUES (:member, :year, :by, 'call', :at, 'Fixture call.')"
    );
    foreach ($specs as $key => $spec) {
        if ($spec['contacted_days'] !== null) {
            $insertContact->execute([
                ':member' => $members[$key]['id'],
                ':year'   => $year,
                ':by'     => $officers[1]['user_id'],
                ':at'     => gmdate('Y-m-d H:i:s', time() - $spec['contacted_days'] * 86400),
            ]);
        }
    }

    // The one assignment: officer one owns 'assigned'. Officer two holds
    // none — the launch state, and the other toggle branch.
    $pdo->prepare(
        'INSERT INTO assignment (member_id, officer_member_id, show_year_id, assigned_by)'
        . ' VALUES (:member, :officer, :year, :by)'
    )->execute([
        ':member'  => $members['assigned']['id'],
        ':officer' => $officers[1]['member_id'],
        ':year'    => $year,
        ':by'      => $officers[1]['user_id'],
    ]);

    // ------------------------------------------------------------------
    // The expected team-1 tallies, from a TRANSCRIPTION of the 5.4 table —
    // the derivation under test never touches these numbers.
    // ------------------------------------------------------------------

    $statusOf = static function (?array $mp, bool $contacted): string {
        if ($mp === null) {
            return 'not_reported';
        }
        [$imported, $progress] = $mp;
        if ($imported === 'Y') {
            return 'complete';
        }
        if ($imported !== 'N') {
            return 'not_reported';
        }
        if ($progress === 'claimed_complete') {
            return 'reported';
        }
        if ($progress === 'in_progress') {
            return 'in_progress';
        }

        return $contacted ? 'contacted' : 'outstanding';
    };

    $scored   = ['hlsr_dues', 'committee_dues', 'indemnity', 'background_check'];
    $expected = ['total' => 0, 'fully' => 0, 'cards' => []];
    foreach ($scored as $metric) {
        $expected['cards'][$metric] = [
            'complete' => 0, 'reported' => 0, 'in_progress' => 0,
            'contacted' => 0, 'outstanding' => 0, 'not_reported' => 0,
        ];
    }

    // Everyone team 1 shows: the ten specs plus officer one (no metric rows,
    // never contacted).
    $team1Rows = [];
    foreach ($specs as $key => $spec) {
        if ($spec['team'] === 1) {
            $team1Rows[] = ['metrics' => $spec['metrics'], 'contacted' => $spec['contacted_days'] !== null];
        }
    }
    $team1Rows[] = ['metrics' => [], 'contacted' => false];

    foreach ($team1Rows as $row) {
        $expected['total']++;
        $complete = 0;
        foreach ($scored as $metric) {
            $status = $statusOf($row['metrics'][$metric] ?? null, $row['contacted']);
            $expected['cards'][$metric][$status]++;
            if ($status === 'complete') {
                $complete++;
            }
        }
        if ($complete === 4) {
            $expected['fully']++;
        }
    }

    register_shutdown_function(static fn () => st_teardown(st_pdo()));

    return $fixture = [
        'year'      => $year,
        'teams'     => $teams,
        'divisionA' => $divisionA,
        'divisionB' => $divisionB,
        'members'   => $members,
        'officers'  => $officers,
        'expected'  => $expected,
    ];
}

/** Officer one: team 1, holds the fixture's one assignment. */
function st_officer1(): User
{
    $f = st_fixture();

    return new User(
        $f['officers'][1]['user_id'],
        $f['officers'][1]['member_id'],
        'STOFF01',
        Level::Officer,
        $f['divisionA'],
        $f['teams'][1],
        false,
        'Ada Stofficer'
    );
}

/** Officer two: team 2, holds no assignments — the launch state. */
function st_officer2(): User
{
    $f = st_fixture();

    return new User(
        $f['officers'][2]['user_id'],
        $f['officers'][2]['member_id'],
        'STOFF02',
        Level::Officer,
        $f['divisionA'],
        $f['teams'][2],
        false,
        'Bea Stcaptain'
    );
}

/**
 * The requirements in effect for the fixture's show year (Phase 15): the
 * fixture writes the four Primary ones, so the three Other ones are not in
 * effect and every figure is over the four — which is Scoring's rule, and
 * the tests below read the list from it rather than assuming four.
 *
 * @return array<int, Metric>
 */
function st_scored(): array
{
    return Rerm\Roster\Scoring::forYear(st_pdo(), (int) st_fixture()['year'])->metrics();
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function st_page(User $user, array $input = []): array
{
    return (new StatusPage(st_pdo(), 50, 100))->page($user, (int) st_fixture()['year'], $input);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function st_log(User $user, array $input): array
{
    return (new LogContact(st_pdo()))->log($user, $input);
}

function st_contact_count(int $memberId): int
{
    $read = st_pdo()->prepare('SELECT COUNT(*) FROM contact_log WHERE member_id = :m');
    $read->execute([':m' => $memberId]);

    return (int) $read->fetchColumn();
}

// ---------------------------------------------------------------------------
// The toggle — both branches (spec 7.1)
// ---------------------------------------------------------------------------

test('an officer with no assignments lands on My team — the launch state', function (): void {
    $result = st_page(st_officer2());

    assertSame('team', $result['mode'], 'no assignments, so the default is the team');
    assertSame(false, $result['has_assignments']);

    // Team 2 outstanding: t2open and officer two themselves (no metric rows
    // reads Not reported, which counts as outstanding); t2full is complete.
    assertSame(2, $result['total']);
});

test('an officer with assignments lands on My members, holding exactly them', function (): void {
    $fixture = st_fixture();
    $result  = st_page(st_officer1());

    assertSame('mine', $result['mode'], 'assignments exist, so the default is My members');
    assertSame(true, $result['has_assignments']);
    assertSame(1, $result['total']);
    assertSame($fixture['members']['assigned']['number'], $result['rows'][0]['member_number']);
});

test('the toggle overrides the default in both directions', function (): void {
    $team = st_page(st_officer1(), ['mode' => 'team']);
    assertSame('team', $team['mode']);
    assertSame(10, $team['total'], 'eleven in scope, minus the one fully complete');

    // My members with nothing assigned is an honest empty state, not an
    // error and never everybody.
    $mine = st_page(st_officer2(), ['mode' => 'mine']);
    assertSame('mine', $mine['mode']);
    assertSame(0, $mine['total']);
    assertSame([], $mine['rows']);
    assertSame(0, $mine['dashboard']['total'], 'the dashboard describes the same empty set');
});

// ---------------------------------------------------------------------------
// The dashboard — decided 3 and 4: derived in PHP, proven against numbers
// the derivation never touched, and proven equal to the list
// ---------------------------------------------------------------------------

test('the banner and every card match the transcribed expectations exactly', function (): void {
    $expected = st_fixture()['expected'];
    $dash     = st_page(st_officer1(), ['mode' => 'team'])['dashboard'];

    assertSame($expected['total'], $dash['total']);
    assertSame($expected['fully'], $dash['fully_complete'], 'Fully Complete = Complete on all four');

    foreach ($expected['cards'] as $metric => $counts) {
        foreach ($counts as $status => $count) {
            assertSame($count, $dash['cards'][$metric]['statuses'][$status],
                "{$metric} {$status}");
        }
        assertSame($counts['complete'], $dash['cards'][$metric]['complete']);
        // Outstanding is EVERY effective status except Complete (decided 4):
        // Reported Complete and Member Handling still count, and so does
        // Not reported, so nobody vanishes from the working set. A
        // requirement not in effect (Phase 15) has no outstanding at all.
        assertSame(
            $dash['cards'][$metric]['in_effect'] ? $expected['total'] - $counts['complete'] : 0,
            $dash['cards'][$metric]['outstanding']
        );
    }

    // The fixture reports the four Primary requirements and none of the
    // Other three, so that is what is in effect, and what the cards say.
    foreach (Metric::scored() as $metric) {
        assertSame($metric->group() === Rerm\Roster\MetricGroup::Primary, $dash['cards'][$metric->value]['in_effect'], $metric->value);
    }
    assertSame(4, $dash['groups']['primary']['in_effect']);
    assertSame(0, $dash['groups']['other']['in_effect']);
    assertSame($expected['fully'], $dash['groups']['primary']['fully'], 'with only Primary in effect, its figure is Fully Complete');
    assertSame(0, $dash['groups']['other']['fully'], 'nothing in effect is nobody\'s achievement');
});

test('the cards are exactly the four scored metrics — harassment training is not among them', function (): void {
    $dash = st_page(st_officer1(), ['mode' => 'team'])['dashboard'];

    assertSame(
        array_map(static fn (Metric $m): string => $m->value, Metric::scored()),
        array_keys($dash['cards'])
    );
});

/**
 * Walks every page of a view and returns the rows.
 *
 * @param array<string, mixed> $input
 * @return array<int, array<string, mixed>>
 */
function st_all_rows(User $user, array $input): array
{
    $rows = [];
    $page = 1;
    do {
        $result = st_page($user, $input + ['size' => 100, 'page' => $page]);
        foreach ($result['rows'] as $row) {
            $rows[] = $row;
        }
        $page++;
    } while ($page <= $result['pages']);

    return $rows;
}

test('every card figure equals the list filtered to that status — two scopes, one rule', function (): void {
    $fixture = st_fixture();

    $scopes = [
        'officer team' => [st_officer1(), ['mode' => 'team', 'show' => 'all']],
        'senior division' => [
            new User(1, 999999, 'STUSER', Level::SeniorOfficer, $fixture['divisionA'], null, false, 'Senior Fixture'),
            ['show' => 'all'],
        ],
    ];

    foreach ($scopes as $name => [$user, $input]) {
        $result = st_page($user, $input);
        $rows   = st_all_rows($user, $input);

        assertSame($result['dashboard']['total'], count($rows), "{$name}: show=all lists the whole scope");

        $fully = 0;
        $tally = [];
        foreach ($rows as $row) {
            $complete = 0;
            foreach (Metric::scored() as $metric) {
                $status = $row['statuses'][$metric->value];
                $tally[$metric->value][$status->value] = ($tally[$metric->value][$status->value] ?? 0) + 1;
                if ($status === MetricStatus::Complete) {
                    $complete++;
                }
            }
            if ($complete === count(st_scored())) {
                $fully++;
                assertSame(true, $row['fully']);
            }
        }

        assertSame($result['dashboard']['fully_complete'], $fully, "{$name}: the banner equals the list");
        foreach ($result['dashboard']['cards'] as $metric => $card) {
            foreach ($card['statuses'] as $status => $count) {
                assertSame($count, $tally[$metric][$status] ?? 0, "{$name}: {$metric} {$status}");
            }
        }
    }
});

test('a Senior Officer\'s view holds exactly their division — the outsider is not in it', function (): void {
    $fixture = st_fixture();
    $senior  = new User(1, 999999, 'STUSER', Level::SeniorOfficer, $fixture['divisionA'], null, false, 'Senior Fixture');

    $numbers = array_map(
        static fn (array $r): string => (string) $r['member_number'],
        st_all_rows($senior, ['show' => 'all'])
    );
    sort($numbers);

    $expected = ['STOFF01', 'STOFF02'];
    foreach ($fixture['members'] as $key => $member) {
        if ($member['team'] !== 3) {
            $expected[] = $member['number'];
        }
    }
    sort($expected);

    assertSame($expected, $numbers, 'teams 1 and 2 whole, team 3 absent');
});

// ---------------------------------------------------------------------------
// The list — the default filter and the next-call-first ordering
// ---------------------------------------------------------------------------

test('the default filter is outstanding-on-any: the fully complete appear only on request', function (): void {
    $fixture = st_fixture();
    $officer = st_officer1();

    $default = st_page($officer, ['mode' => 'team']);
    assertSame('outstanding', $default['show']);
    assertSame(10, $default['total']);
    $numbers = array_map(static fn (array $r): string => (string) $r['member_number'], $default['rows']);
    assertTrue(!in_array($fixture['members']['fully']['number'], $numbers, true),
        'complete on all four means out of the working set');

    $all = st_page($officer, ['mode' => 'team', 'show' => 'all']);
    assertSame(11, $all['total']);
    $numbers = array_map(static fn (array $r): string => (string) $r['member_number'], $all['rows']);
    assertTrue(in_array($fixture['members']['fully']['number'], $numbers, true));

    // A member who merely CLAIMS completion is still in the working set:
    // outstanding until Rodeo Houston's roster confirms Y (decided 4).
    assertTrue(in_array($fixture['members']['claimed']['number'],
        array_map(static fn (array $r): string => (string) $r['member_number'], $default['rows']), true));
});

test('open= narrows the list to the members open on one requirement, and equals that card\'s outstanding', function (): void {
    // Phase 15 (spec-v2 §25.5): the filter buttons under the cards. The
    // list is exactly the people the card counted, the cards themselves are
    // untouched by it, and the figure on the button is the card's.
    $fixture = st_fixture();
    $officer = st_officer1();

    $plain = st_page($officer, ['mode' => 'team']);
    assertSame(null, $plain['open']);
    assertSame('', $plain['open_label']);

    foreach (st_scored() as $metric) {
        $result = st_page($officer, ['mode' => 'team', 'open' => $metric->value]);
        assertSame($metric->value, $result['open']);
        assertSame($metric->label(), $result['open_label']);
        assertSame('outstanding', $result['show'], 'a requirement filter is always the working set');

        $rows     = st_all_rows($officer, ['mode' => 'team', 'open' => $metric->value]);
        $expected = array_filter(
            st_all_rows($officer, ['mode' => 'team', 'show' => 'all']),
            static fn (array $r): bool => $r['statuses'][$metric->value] !== MetricStatus::Complete
        );
        assertSame(
            array_values(array_map(static fn (array $r): string => (string) $r['member_number'], $expected)),
            array_map(static fn (array $r): string => (string) $r['member_number'], $rows),
            "{$metric->value}: the list is the people open on it, in the call order"
        );
        assertSame($result['total'], (int) $result['dashboard']['cards'][$metric->value]['outstanding'],
            "{$metric->value}: the count is the card's");
        assertSame($plain['dashboard'], $result['dashboard'], 'the cards describe the view, not the filter');
    }

    // Committee dues: 'mixed' and 'fully' are Complete on it, everyone else
    // on the team is open — 9 of 11.
    $dues = st_page($officer, ['mode' => 'team', 'open' => 'committee_dues']);
    assertSame(9, $dues['total']);
    $numbers = array_map(static fn (array $r): string => (string) $r['member_number'], $dues['rows']);
    assertTrue(!in_array($fixture['members']['mixed']['number'], $numbers, true));
    assertTrue(in_array($fixture['members']['claimed']['number'], $numbers, true), 'claimed is still open until HLSR says Y');
    assertTrue(in_array($fixture['members']['norow']['number'], $numbers, true), 'no row at all is Not reported, and open');
});

test('open= takes a group, is ignored for a requirement not in effect, and never widens the list', function (): void {
    $fixture = st_fixture();
    $officer = st_officer1();

    // The fixture reports the four Primary requirements and none of the
    // Other three, so Other is not in effect and neither is any of its
    // requirements.
    assertSame(MetricGroup::Primary->metrics(), st_scored());

    $primary = st_page($officer, ['mode' => 'team', 'open' => 'primary']);
    assertSame('primary', $primary['open']);
    assertSame('Primary Compliance Items', $primary['open_label']);
    assertSame(10, $primary['total'], 'everyone but fully is open on something Primary');

    foreach (['other', 'handbook_acknowledged', 'code_of_conduct', 'nonsense', ''] as $raw) {
        $result = st_page($officer, ['mode' => 'team', 'show' => 'all', 'open' => $raw]);
        assertSame(null, $result['open'], "'{$raw}' is no filter here");
        assertSame(11, $result['total'], "'{$raw}' leaves the list as it was");
    }

    // The group bands: Primary has a figure, Other says it is not in effect.
    $groups = $primary['dashboard']['groups'];
    assertSame(4, $groups['primary']['in_effect'], 'four of the four reported');
    assertSame(4, $groups['primary']['of']);
    assertSame(1, $groups['primary']['fully'], 'one member complete on all four');
    assertSame(10, $groups['primary']['outstanding']);
    assertSame(0, $groups['other']['in_effect'], 'none of the three reported');
    assertSame(3, $groups['other']['of']);
    assertSame(0, $groups['other']['fully']);
    assertSame(0, $groups['other']['outstanding'], 'nobody is outstanding on a group nobody is reported on');

    // The filter narrows within the scope; it cannot reach the outsider.
    $numbers = array_map(static fn (array $r): string => (string) $r['member_number'], st_all_rows($officer, ['mode' => 'team', 'open' => 'primary']));
    assertTrue(!in_array($fixture['members']['outsider']['number'], $numbers, true));
});

test('the filter rides on every link of the screen, the button in force is marked, and the sheet carries it home', function (): void {
    $target = st_fixture()['members']['opena'];
    $html   = st_render(['mode' => 'team', 'open' => 'indemnity', 'log' => (string) $target['id']]);

    assertTrue(str_contains($html, '<nav class="toggle filters" aria-label="Open on which requirement">'));
    assertSame(1, preg_match('/<a href="[^"]*open=indemnity[^"]*"\s+title="Indemnity" class="current" aria-current="page">Indemnity/', $html),
        'the button for the requirement in force is the current one');
    assertSame(1, preg_match('/<a href="[^"]*open=hlsr_dues[^"]*"\s+title="HLSR Dues">HLSR/', $html), 'the others are plain links');
    assertSame(1, substr_count($html, 'aria-label="Open on which requirement"'), 'one row of buttons');

    // Four requirements in effect, four buttons and Any.
    assertSame(5, preg_match_all('/<a href="[^"]*"(?:\s+title="[^"]*")?(?: class="current" aria-current="page")?>(?:Any requirement|HLSR|Committee|Indemnity|Bg Check)\s/', $html));
    assertTrue(!str_contains($html, '>Handbook\n'), 'no button for a requirement nobody is reported on');

    assertTrue(str_contains($html, '<h2 id="list">'), 'the list heading');
    assertTrue(str_contains($html, 'Open on Indemnity'), 'and it names the requirement');

    // The state carried by the sheet and the page links holds the filter.
    assertSame(1, preg_match('/name="return" value="[^"]*open=indemnity/', $html),
        'the log sheet brings the officer back to the filtered list');
    assertTrue(str_contains($html, '<input type="hidden" name="open" value="indemnity">'), 'the search form keeps it too');
});

test('the headcount tile counts the view: members, officers, rookies and lifetime, over the same people as the cards', function (): void {
    // Phase 15.1 (spec-v2 §26.3). Team 1 is ten fixture members and the
    // Captain who works it; two are rookies, one holds a Lifetime title.
    $fixture = st_fixture();
    $officer = st_officer1();

    $team = st_page($officer, ['mode' => 'team'])['dashboard']['headcount'];
    assertSame(['members' => 11, 'officers' => 1, 'rookies' => 2, 'lifetime' => 1], $team);
    assertSame(11, st_page($officer, ['mode' => 'team', 'show' => 'all'])['total'], 'members is the whole view');

    // The tile narrows with the view, exactly as the cards do: My members
    // is the one assigned member, a search is the people it finds.
    assertSame(['members' => 1, 'officers' => 0, 'rookies' => 0, 'lifetime' => 0],
        st_page($officer, ['mode' => 'mine'])['dashboard']['headcount']);
    assertSame(['members' => 1, 'officers' => 0, 'rookies' => 1, 'lifetime' => 0],
        st_page($officer, ['mode' => 'team', 'q' => $fixture['members']['opena']['number']])['dashboard']['headcount']);

    // And the figures are headcounts of people that may overlap: the
    // Captain is a member and an officer, never a member OR an officer.
    assertTrue($team['members'] >= $team['officers'] + $team['lifetime']);
});

test('rookie=yes lists exactly the rookies, is a drill-down, and rides on every link', function (): void {
    // Phase 15.1 (spec-v2 §26.2): the Committee Dashboard's Rookies figure
    // and the tile's own link both land here.
    $fixture = st_fixture();
    $officer = st_officer1();

    $result  = st_page($officer, ['mode' => 'team', 'show' => 'all', 'rookie' => 'yes']);
    $numbers = array_map(static fn (array $r): string => (string) $r['member_number'], $result['rows']);
    sort($numbers);
    $expected = [$fixture['members']['opena']['number'], $fixture['members']['norow']['number']];
    sort($expected);
    assertSame($expected, $numbers, 'the two rookies and nobody else');
    assertSame('yes', $result['filters']['rookie']);
    assertTrue($result['filters']['drilled'], 'a figure somebody linked to, so the team picker stands aside');
    assertSame(2, $result['dashboard']['total'], 'the cards describe the two as well');
    assertSame(['members' => 2, 'officers' => 0, 'rookies' => 2, 'lifetime' => 0], $result['dashboard']['headcount']);

    // Anything but "yes" is no filter at all.
    assertSame(null, st_page($officer, ['mode' => 'team', 'rookie' => 'no'])['filters']['rookie']);
    assertSame(11, st_page($officer, ['mode' => 'team', 'show' => 'all', 'rookie' => '1'])['total']);

    // Every row says whether it is a rookie, and the word is on the row.
    foreach (st_all_rows($officer, ['mode' => 'team', 'show' => 'all']) as $row) {
        assertTrue(array_key_exists('is_rookie', $row));
        assertSame(in_array($row['member_number'], $expected, true), $row['is_rookie'], $row['member_number']);
    }

    $html = st_render(['mode' => 'team', 'show' => 'all', 'rookie' => 'yes', 'log' => (string) $fixture['members']['opena']['id']]);
    assertTrue(str_contains($html, 'rookies only'), 'the banner names the filter');
    assertSame(2, substr_count($html, '<tbody class="member rookie"'), 'both rows are marked');
    assertSame(1, preg_match('/' . preg_quote($fixture['members']['opena']['number'], '/') . ' &middot; <span class="rk">Rookie<\/span>/', $html),
        'a rookie with no title reads Rookie on its own');
    assertSame(1, preg_match('/name="return" value="[^"]*rookie=yes/', $html), 'the sheet returns to the rookies');
    foreach (['mode' => 'mine', 'show' => 'outstanding', 'page' => 2] as $k => $v) {
        // Links around the screen keep the filter; the one way out drops it.
    }
    $kept = 0;
    foreach (preg_match_all('/href="([^"]*dashboard\?[^"]*)"/', $html, $m) ? $m[1] : [] as $href) {
        $href = html_entity_decode($href, ENT_QUOTES);
        if (str_contains($href, 'rookie=yes')) {
            $kept++;
        }
    }
    assertTrue($kept >= 3, 'the toggle, the pager and the buttons keep rookie=yes: ' . $kept);
});

test('the rows and the tile wear the rookie and the Lifetime title, and the tile links to the rookies', function (): void {
    $fixture = st_fixture();
    $html    = st_render(['mode' => 'team', 'show' => 'all']);

    assertTrue(str_contains($html, '<div class="headcount" role="group" aria-label="Who is in this view">'));
    assertSame(1, preg_match('/<b>11<\/b> <span>Members<\/span>/', $html), 'members');
    assertSame(1, preg_match('/<b>1<\/b> <span>Officers<\/span>/', $html), 'officers');
    assertSame(1, preg_match('/<a href="[^"]*rookie=yes[^"]*"><b>2<\/b> <span>Rookies<\/span><\/a>/', $html), 'rookies link to the rookies');
    assertSame(1, preg_match('/<b>1<\/b> <span>Lifetime<\/span>/', $html), 'lifetime');
    assertTrue(!preg_match('/<a[^>]*><b>1<\/b> <span>Lifetime/', $html), 'lifetime has no filter, so no link');

    assertSame(2, substr_count($html, '<tbody class="member rookie"'), 'the two rookies are marked, nobody else');
    assertTrue(str_contains($html, 'Lifetime Director'), 'the Lifetime title is the title');
    assertTrue(str_contains($html, 'STOFF01</span>') || str_contains($html, 'STOFF01 &middot; Captain'), 'the Captain still reads Captain');
    assertTrue(!str_contains($html, 'Captain, <span class="rk">Rookie'), 'and is not a rookie');
});

test('the top of the list is the next call to make: never contacted first, then oldest first', function (): void {
    $fixture = st_fixture();
    $rows    = st_page(st_officer1(), ['mode' => 'team'])['rows'];

    assertSame(10, count($rows));

    // The first seven have never been contacted; the contacted tail runs
    // oldest to newest, so a contact freshly logged sinks to the bottom.
    foreach (array_slice($rows, 0, 7) as $row) {
        assertSame(null, $row['last_contact'], $row['member_number'] . ' leads because nobody has called');
    }
    $tail = array_map(static fn (array $r): string => (string) $r['member_number'], array_slice($rows, 7));
    assertSame([
        $fixture['members']['contact20']['number'],
        $fixture['members']['contact5']['number'],
        $fixture['members']['assigned']['number'],
    ], $tail);
});

test('page size is one of exactly two configured values, and the count line is exact', function (): void {
    $officer = st_officer1();

    $result = st_page($officer, ['mode' => 'team', 'size' => '37']);
    assertSame(50, $result['size'], 'anything else is the default');
    assertSame(1, $result['from']);
    assertSame(10, $result['to']);
    assertSame(10, $result['total']);
});

// ---------------------------------------------------------------------------
// Log a contact — the first per-member mutation, through route-shaped input
// ---------------------------------------------------------------------------

test('the happy path: a call is logged and Open/No Contact becomes Contacted', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['opena'];

    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'call',
        'note'         => 'Left a voicemail about dues.',
    ]);

    assertSame('logged', $result['outcome']);
    assertSame('Member ' . $target['last'], $result['member_name']);
    assertSame(0, $result['progress_changes']);

    // The row, exactly as spec 7.1 requires it: this user, this show year,
    // the server's moment — the input carried no timestamp to trust.
    $read = st_pdo()->prepare(
        'SELECT contacted_by, show_year_id, contact_type, notes, occurred_at FROM contact_log'
        . ' WHERE member_id = :m ORDER BY id DESC'
    );
    $read->execute([':m' => $target['id']]);
    $row = $read->fetch();
    assertSame($fixture['officers'][1]['user_id'], (int) $row['contacted_by']);
    assertSame((int) $fixture['year'], (int) $row['show_year_id']);
    assertSame('call', $row['contact_type']);
    assertSame('Left a voicemail about dues.', $row['notes']);
    assertTrue(abs(time() - strtotime((string) $row['occurred_at'] . ' UTC')) < 300,
        'occurred_at is the server\'s now, never back-dated');

    // And the effective status moved, on the same screen that will show it.
    $rows = st_all_rows(st_officer1(), ['mode' => 'team']);
    foreach ($rows as $row) {
        if ($row['member_number'] === $target['number']) {
            foreach (st_scored() as $metric) {
                assertSame(MetricStatus::Contacted, $row['statuses'][$metric->value]);
            }

            return;
        }
    }
    assertTrue(false, 'the contacted member is still in the outstanding list');
});

test('the lifecycle: Contacted -> Member Handling -> Reported Complete, one write each', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['opena'];
    $officer = st_officer1();

    $statusNow = static function () use ($officer, $target): MetricStatus {
        foreach (st_all_rows($officer, ['mode' => 'team']) as $row) {
            if ($row['member_number'] === $target['number']) {
                return $row['statuses'][Metric::Indemnity->value];
            }
        }
        throw new RuntimeException('member fell out of the list');
    };

    // They said they are taking care of it.
    $result = st_log($officer, [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'text',
        'note'         => 'Says the indemnity form is on their desk.',
        'progress'     => [Metric::Indemnity->value => 'in_progress'],
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(1, $result['progress_changes']);
    assertSame(MetricStatus::InProgress, $statusNow(), 'Member Handling');

    // The write is attributed: ours, with author, moment and note (spec 6.6).
    $read = st_pdo()->prepare(
        'SELECT progress, progress_by, progress_at, progress_note FROM member_metric'
        . " WHERE member_id = :m AND show_year_id = :y AND metric = 'indemnity'"
    );
    $read->execute([':m' => $target['id'], ':y' => $fixture['year']]);
    $metric = $read->fetch();
    assertSame('in_progress', $metric['progress']);
    assertSame($fixture['officers'][1]['user_id'], (int) $metric['progress_by']);
    assertTrue($metric['progress_at'] !== null);
    assertSame('Says the indemnity form is on their desk.', $metric['progress_note']);

    // They say it is done.
    $result = st_log($officer, [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'call',
        'note'         => 'Confirmed they signed and mailed it.',
        'progress'     => [Metric::Indemnity->value => 'claimed_complete'],
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(MetricStatus::Reported, $statusNow(), 'Reported Complete, awaiting the next import');

    // (Import's Y -> Complete, and the progress reset that goes with it, is
    // Phase 2's, proven in import_test.)
});

test('progress on a member no import has covered creates the row and stays Not reported', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['norow'];

    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'in_person',
        'note'         => str_repeat('x', 600),
        'progress'     => [Metric::HlsrDues->value => 'in_progress'],
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(1, $result['progress_changes']);

    $read = st_pdo()->prepare(
        'SELECT imported_value, progress, progress_note FROM member_metric'
        . " WHERE member_id = :m AND show_year_id = :y AND metric = 'hlsr_dues'"
    );
    $read->execute([':m' => $target['id'], ':y' => $fixture['year']]);
    $row = $read->fetch();
    assertTrue(is_array($row), 'the upsert created the missing row');
    assertSame('unknown', $row['imported_value'], 'the import\'s column is untouched — no import has spoken');
    assertSame('in_progress', $row['progress']);
    assertSame(500, mb_strlen((string) $row['progress_note']), 'progress_note is capped at its column length');

    // Effective status is still Not reported: unknown short-circuits the 5.4
    // function, and unknown is never a failure.
    foreach (st_all_rows(st_officer1(), ['mode' => 'team']) as $row) {
        if ($row['member_number'] === $target['number']) {
            assertSame(MetricStatus::NotReported, $row['statuses'][Metric::HlsrDues->value]);
        }
    }
});

test('a correction is a new row: contact_log only ever grows, and old notes survive', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['opena'];

    // Three contacts so far from the tests above.
    assertSame(3, st_contact_count($target['id']));

    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'other',
        'note'         => 'Correction: the earlier note was about the WRONG member.',
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(4, st_contact_count($target['id']), 'a fourth row, not an edit');

    $read = st_pdo()->prepare(
        'SELECT notes FROM contact_log WHERE member_id = :m ORDER BY id'
    );
    $read->execute([':m' => $target['id']]);
    $notes = array_map(static fn (array $r): string => (string) $r['notes'], $read->fetchAll());
    assertSame('Left a voicemail about dues.', $notes[0],
        'the first note is untouched — who said what, and when, stays answerable');
});

// ---------------------------------------------------------------------------
// The refusals — server-side, whatever the screen showed
// ---------------------------------------------------------------------------

test('an out-of-scope member is refused server-side, indistinguishably from a missing one', function (): void {
    $fixture  = st_fixture();
    $outsider = $fixture['members']['outsider'];

    // Officer one holds team 1; the outsider is another division entirely.
    // The request is route-shaped — exactly what a forged POST carries.
    $result = st_log(st_officer1(), [
        'member_id'    => (string) $outsider['id'],
        'contact_type' => 'call',
        'note'         => 'should never land',
        'progress'     => [Metric::HlsrDues->value => 'claimed_complete'],
    ]);
    assertSame('not_found', $result['outcome'], 'out of scope reads as not found — nothing to discuss');
    assertSame(0, st_contact_count($outsider['id']), 'no contact row');

    $read = st_pdo()->prepare(
        "SELECT progress FROM member_metric WHERE member_id = :m AND metric = 'hlsr_dues'"
    );
    $read->execute([':m' => $outsider['id']]);
    assertSame('not_started', $read->fetchColumn(), 'no progress write either');

    // A member id that does not exist at all gets the same answer.
    $result = st_log(st_officer1(), [
        'member_id' => '999999999', 'contact_type' => 'call', 'note' => '',
    ]);
    assertSame('not_found', $result['outcome']);

    // And a Member-level user is refused by the level floor before scope is
    // even asked.
    $member = new User(
        $fixture['officers'][1]['user_id'],
        $fixture['officers'][1]['member_id'],
        'STOFF01',
        Level::Member,
        $fixture['divisionA'],
        $fixture['teams'][1],
        false,
        'Demoted Fixture'
    );
    $result = st_log($member, [
        'member_id'    => (string) $fixture['members']['openb']['id'],
        'contact_type' => 'call',
        'note'         => '',
    ]);
    assertSame('not_found', $result['outcome']);
});

test('an unknown contact type is refused and writes nothing', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['openb'];
    $before  = st_contact_count($target['id']);

    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'carrier_pigeon',
        'note'         => 'no',
    ]);
    assertSame('bad_type', $result['outcome']);
    assertSame($before, st_contact_count($target['id']));
});

test('a closed show year refuses the contact and the progress write alike', function (): void {
    $fixture = st_fixture();
    $target  = $fixture['members']['openb'];
    $pdo     = st_pdo();
    $before  = st_contact_count($target['id']);

    $pdo->prepare('UPDATE show_year SET is_open = 0 WHERE id = :y')
        ->execute([':y' => $fixture['year']]);

    try {
        $result = st_log(st_officer1(), [
            'member_id'    => (string) $target['id'],
            'contact_type' => 'call',
            'note'         => 'should be refused',
            'progress'     => [Metric::Indemnity->value => 'in_progress'],
        ]);
        assertSame('year_closed', $result['outcome'], 'closed means read-only (spec 5.1)');
        assertSame($before, st_contact_count($target['id']));

        $read = $pdo->prepare(
            "SELECT progress FROM member_metric WHERE member_id = :m AND metric = 'indemnity'"
        );
        $read->execute([':m' => $target['id']]);
        assertSame('not_started', $read->fetchColumn());
    } finally {
        $pdo->prepare('UPDATE show_year SET is_open = 1 WHERE id = :y')
            ->execute([':y' => $fixture['year']]);
    }
});

// ---------------------------------------------------------------------------
// The Result column (spec-v2 §6) — what the last contact PRODUCED
//
// The derivation is re-transcribed here rather than called, the same ritual
// the permission matrix and the effective-status table get: a change to what
// a contact result means has to be made twice, on purpose.
// ---------------------------------------------------------------------------

test('the outcome table, transcribed: one word for what the member actually said', function (): void {
    $c = MetricStatus::Complete;
    $r = MetricStatus::Reported;
    $h = MetricStatus::InProgress;
    $t = MetricStatus::Contacted;
    $o = MetricStatus::Outstanding;
    $n = MetricStatus::NotReported;

    /** @var array<string, array{0: array<int, MetricStatus>, 1: bool, 2: ContactOutcome, 3: int, 4: int}> $cases */
    $cases = [
        // four statuses, contacted?, outcome, at, open
        'all four met'                => [[$c, $c, $c, $c], true,  ContactOutcome::Settled, 0, 0],
        'all met, never rung'         => [[$c, $c, $c, $c], false, ContactOutcome::Settled, 0, 0],
        'nothing said, nobody rang'   => [[$o, $o, $o, $c], false, ContactOutcome::NotContacted, 0, 3],
        'rung, nothing committed'     => [[$t, $t, $c, $c], true,  ContactOutcome::NoCommitment, 2, 2],
        'handling one of three'       => [[$h, $t, $t, $c], true,  ContactOutcome::Handling, 1, 3],
        'handling everything open'    => [[$h, $h, $c, $c], true,  ContactOutcome::Handling, 2, 2],
        'reported beats handling'     => [[$r, $h, $c, $c], true,  ContactOutcome::Reported, 1, 2],
        'reported everything open'    => [[$r, $r, $r, $c], true,  ContactOutcome::Reported, 3, 3],
        'reported one, two untouched' => [[$r, $t, $t, $c], true,  ContactOutcome::Reported, 1, 3],

        // Not reported is OPEN, because the cards call every status but
        // Complete outstanding and the working list keeps these members. A
        // Result reading "Nothing outstanding" beside four grey chips would
        // contradict the list that put them on the screen.
        'unknown is open, and grey'   => [[$n, $n, $n, $n], true,  ContactOutcome::NoCommitment, 4, 4],
        'unknown alongside a met one' => [[$c, $c, $n, $n], false, ContactOutcome::NotContacted, 0, 2],
        'handling, two unknown'       => [[$n, $h, $n, $c], true,  ContactOutcome::Handling, 1, 3],

        // What they SAID stands whether or not a contact was logged beside
        // it: an import may clear progress, and the two are written together
        // but read apart.
        'said it is done, no log'     => [[$r, $o, $o, $c], false, ContactOutcome::Reported, 1, 3],
        'said they are on it, no log' => [[$h, $o, $o, $o], false, ContactOutcome::Handling, 1, 4],
    ];

    // Four statuses, so four requirements in effect (Phase 15): the Scoring
    // says which the word is over, exactly as every screen hands it one.
    $four = Rerm\Roster\Scoring::of(Rerm\Roster\MetricGroup::Primary->metrics());

    foreach ($cases as $why => [$statuses, $contacted, $outcome, $at, $open]) {
        $map = [];
        foreach ($four->metrics() as $i => $metric) {
            $map[$metric->value] = $statuses[$i];
        }

        $got = ContactOutcome::summarise($map, $contacted, $four);

        assertSame($outcome, $got['outcome'], $why);
        assertSame($at, $got['at'], $why . ' — how many sit at that word');
        assertSame($open, $got['open'], $why . ' — how many are open at all');
    }
});

test('every combination obeys the rules, not just the twelve written down', function (): void {
    // 6 statuses ^ 4 metrics x contacted-or-not = 2,592 combinations. The
    // table above says what the interesting ones ARE; this says what none of
    // them may be.
    $all     = MetricStatus::cases();
    $four    = Rerm\Roster\Scoring::of(Rerm\Roster\MetricGroup::Primary->metrics());
    $scored  = $four->metrics();
    $counted = 0;

    foreach ($all as $a) {
        foreach ($all as $b) {
            foreach ($all as $cc) {
                foreach ($all as $d) {
                    foreach ([true, false] as $contacted) {
                        $map = [];
                        foreach ([$a, $b, $cc, $d] as $i => $status) {
                            $map[$scored[$i]->value] = $status;
                        }

                        $got     = ContactOutcome::summarise($map, $contacted, $four);
                        $outcome = $got['outcome'];
                        $counted++;

                        $open      = 0;
                        $committed = 0;
                        foreach ([$a, $b, $cc, $d] as $status) {
                            if ($status !== MetricStatus::Complete) {
                                $open++;
                            }
                            if ($status === MetricStatus::Reported || $status === MetricStatus::InProgress) {
                                $committed++;
                            }
                        }

                        assertSame($open, $got['open'], 'open is everything but Complete');
                        assertTrue($got['at'] <= $got['open'], 'a word can never cover more than is open');

                        // Nothing open is Settled whatever anybody did, and
                        // Settled is nothing else — it is the row's own Fully
                        // Complete flag arrived at from the same statuses.
                        assertTrue(
                            ($open === 0) === ($outcome === ContactOutcome::Settled),
                            'Settled means, and only means, all four met'
                        );

                        // The word never contradicts the chips: it claims a
                        // commitment only where one of them shows one.
                        $claims = $outcome === ContactOutcome::Reported
                            || $outcome === ContactOutcome::Handling;
                        assertTrue(
                            $claims === ($committed > 0),
                            'a commitment is claimed exactly when a chip shows one'
                        );

                        // Reached-but-silent needs the contact; not reached
                        // needs its absence. Neither may appear where the
                        // member committed to something.
                        if ($outcome === ContactOutcome::NoCommitment) {
                            assertTrue($contacted, 'reached and non-committal needs a contact');
                            assertSame($open, $got['at'], 'no commitment covers everything open');
                        }
                        if ($outcome === ContactOutcome::NotContacted) {
                            assertTrue(!$contacted, 'no contact means no contact');
                            assertSame(0, $got['at'], 'nothing was committed to count');
                        }
                    }
                }
            }
        }
    }

    assertSame(2592, $counted, 'every combination was walked');
});

test('the Result words are the chips\' words — one spelling, from the one enum', function (): void {
    // Two of the five delegate. A rename that moved the chip and not the
    // outcome would put two spellings of one state in one row.
    assertSame(MetricStatus::Reported->label(), ContactOutcome::Reported->label());
    assertSame(MetricStatus::InProgress->label(), ContactOutcome::Handling->label());
    assertSame(MetricStatus::Reported->chipClass(), ContactOutcome::Reported->chipClass());
    assertSame(MetricStatus::InProgress->chipClass(), ContactOutcome::Handling->chipClass());

    // And the three this column has of its own still explain themselves —
    // the definitions at the foot of the screen render every case.
    foreach (ContactOutcome::cases() as $outcome) {
        assertTrue($outcome->label() !== '', $outcome->value . ' has a word');
        assertTrue($outcome->definition() !== '', $outcome->value . ' has a definition');
    }
});

test('the chip carries the coverage only when the answer did not cover everything', function (): void {
    $render = static function (ContactOutcome $outcome, int $at, int $open): string {
        return View::outcome(['outcome' => $outcome, 'at' => $at, 'open' => $open]);
    };

    // Never contacted is the em dash the empty cells already use — the cell
    // beside it says "Never contacted" and fifty repeats of that is bytes.
    assertSame('&mdash;', $render(ContactOutcome::NotContacted, 0, 3));

    $partial = $render(ContactOutcome::Reported, 1, 3);
    assertTrue(str_contains($partial, MetricStatus::Reported->label()), 'the word is there');
    assertTrue(str_contains($partial, '1 of 3'), 'and how far it reached');

    $whole = $render(ContactOutcome::Handling, 2, 2);
    assertTrue(str_contains($whole, MetricStatus::InProgress->label()));
    assertTrue(!str_contains($whole, ' of '), 'a qualifier that qualifies nothing is not drawn');

    // The filled chip keeps its inner span, exactly as the metric chip does,
    // because the word has to take the page colour off a filled background.
    assertTrue(str_contains($whole, 'chip-word'), 'Member Handling is the filled chip');
});

// ---------------------------------------------------------------------------
// What a row carries — title, result, history (spec-v2 §6)
// ---------------------------------------------------------------------------

test('every row carries the title the last import gave the member', function (): void {
    $rows = st_all_rows(st_officer1(), ['mode' => 'team', 'show' => 'all']);

    $byNumber = [];
    foreach ($rows as $row) {
        assertTrue(array_key_exists('title', $row), 'the row has a title at all');
        $byNumber[$row['member_number']] = $row;
    }

    // The officer is a member of their own team, and the fixture gives them
    // Rodeo Houston's word for the job: Captain. It is the TITLE, not the
    // level derived from it — the two are different sentences (spec 6.6).
    assertSame('Captain', $byNumber['STOFF01']['title'] ?? null);

    // Everybody else in the fixture arrived with no title, which is a blank
    // string and never a null: a row that has to be tested for null before it
    // can be printed is a row every screen gets wrong once.
    $fixture = st_fixture();
    assertSame('', $byNumber[$fixture['members']['opena']['number']]['title'] ?? null);
});

test('the result of the contact rides on the row, and agrees with the chips', function (): void {
    $fixture = st_fixture();
    $rows    = st_all_rows(st_officer1(), ['mode' => 'team', 'show' => 'all']);

    $byNumber = [];
    foreach ($rows as $row) {
        $byNumber[$row['member_number']] = $row;
    }

    // The fixture as the write tests above have left it: opena has been
    // walked through the whole lifecycle and now claims its indemnity is
    // done, and norow has one contact and a progress row an import has never
    // spoken about. openb is the one nobody has touched.
    /** @var array<string, ContactOutcome> $expected */
    $expected = [
        // All four imported Y: nothing to chase, and nobody rang them.
        'fully'     => ContactOutcome::Settled,
        // Two met, two open, never rung.
        'mixed'     => ContactOutcome::NotContacted,
        // All N, never contacted: the calls still to make.
        'openb'     => ContactOutcome::NotContacted,
        // Rung, and committed to nothing on any of the four.
        'contact5'  => ContactOutcome::NoCommitment,
        'contact20' => ContactOutcome::NoCommitment,
        'assigned'  => ContactOutcome::NoCommitment,
        // Progress set with no contact_log row beside it — what the member
        // SAID stands on its own, and the chip says so too.
        'claimed'   => ContactOutcome::Reported,
        'handling'  => ContactOutcome::Handling,
        // Walked Contacted -> Member Handling -> Reported Complete above.
        'opena'     => ContactOutcome::Reported,
        // No import has covered them, so all four chips are Not reported —
        // open, exactly as the cards count them, and rung once with nothing
        // committed. Never "Nothing outstanding": the list is showing them.
        'norow'     => ContactOutcome::NoCommitment,
    ];

    foreach ($expected as $key => $outcome) {
        $number = $fixture['members'][$key]['number'];
        $row    = $byNumber[$number] ?? null;
        assertTrue($row !== null, $key . ' is in the officer\'s team view');
        assertSame($outcome, $row['outcome']['outcome'], $key);

        // The word is derived from the very chips printed beside it, so it
        // can never name a state none of them is in.
        if ($outcome === ContactOutcome::Reported || $outcome === ContactOutcome::Handling) {
            $want = $outcome === ContactOutcome::Reported
                ? MetricStatus::Reported
                : MetricStatus::InProgress;
            $found = 0;
            foreach (Metric::scored() as $metric) {
                if ($row['statuses'][$metric->value] === $want) {
                    $found++;
                }
            }
            assertSame($found, $row['outcome']['at'], $key . ': the count is the chips\' count');
        }
    }

    // And across the whole view, "Nothing outstanding" is the same members
    // the banner counts as Fully Complete — two readings of one fact.
    foreach ($rows as $row) {
        assertSame(
            (bool) $row['fully'],
            $row['outcome']['outcome'] === ContactOutcome::Settled,
            $row['member_number'] . ': Settled is Fully Complete'
        );
    }
});

test('the row carries the whole show year of contacts, newest first', function (): void {
    $fixture = st_fixture();
    $officer = st_officer1();
    $target  = (int) $fixture['members']['openb']['id'];

    // Two contacts, logged one after the other. contact_log is append-only,
    // so this is also the shape a correction takes.
    assertSame('logged', st_log($officer, [
        'member_id' => $target, 'contact_type' => 'call', 'note' => 'First call',
    ])['outcome']);
    assertSame('logged', st_log($officer, [
        'member_id' => $target, 'contact_type' => 'email', 'note' => 'Then an email',
    ])['outcome']);

    $rows = st_all_rows($officer, ['mode' => 'team', 'show' => 'all']);
    $row  = null;
    foreach ($rows as $candidate) {
        if ((int) $candidate['id'] === $target) {
            $row = $candidate;
        }
    }

    assertTrue($row !== null, 'the member is in the view');
    assertSame(2, count($row['contacts']), 'the expansion gets every entry, not just the newest');
    assertSame('Then an email', (string) $row['contacts'][0]['notes'], 'newest first');
    assertSame('First call', (string) $row['contacts'][1]['notes']);

    // The row's own "last contact" cell reads the same list, so the summary
    // and the expansion cannot disagree about when they last spoke.
    assertSame($row['contacts'][0], $row['last_contact']);

    // And a contact with nothing committed is a contact: the result says so.
    assertSame(ContactOutcome::NoCommitment, $row['outcome']['outcome']);
});

// ---------------------------------------------------------------------------
// The search (Phase 10.2) — spec 7.2's box, on the screen the calls are
// made from. It narrows the SAME predicate the cards and the list share,
// under the toggle and inside the scope, by RosterPage's own clause.
// ---------------------------------------------------------------------------

/**
 * The fixture's members are named by their position: member n has last name
 * St00000n and number ST00000n, so a search for either finds exactly one.
 */
function st_number_of(string $key): string
{
    return st_fixture()['members'][$key]['number'];
}

test('a search narrows the list AND the cards to the members it matches', function (): void {
    $officer = st_officer1();

    // 'mixed' — two Y, two N — is one member of team 1, and outstanding, so
    // the working list shows them.
    $result = st_page($officer, ['mode' => 'team', 'q' => st_number_of('mixed')]);

    assertSame(true, $result['search_applied']);
    assertSame(false, $result['search_too_short']);
    assertSame(st_number_of('mixed'), $result['search']);

    assertSame(1, $result['dashboard']['total'], 'the banner counts the one match');
    assertSame(1, $result['total'], 'and so does the list');
    assertSame(st_number_of('mixed'), $result['rows'][0]['member_number']);

    // Every card describes exactly that one person: spec 7.1's rule that a
    // figure equals the list filtered to it has to survive a search too.
    foreach ($result['dashboard']['cards'] as $metric => $card) {
        if (!$card['in_effect']) {
            assertSame(0, $card['outstanding'], "{$metric} is not in effect, so nobody is outstanding on it");
            continue;
        }
        assertSame(1, $card['complete'] + $card['outstanding'], "{$metric} counts one member");
    }
    assertSame(1, $result['dashboard']['cards']['hlsr_dues']['complete'], 'HLSR Y');
    assertSame(0, $result['dashboard']['cards']['indemnity']['complete'], 'indemnity N');
});

test('a search finds by last name and by member number, from three characters', function (): void {
    $officer = st_officer1();
    $fixture = st_fixture();

    $byLast = st_page($officer, ['mode' => 'team', 'q' => $fixture['members']['opena']['last']]);
    assertSame(1, $byLast['total']);
    assertSame(st_number_of('opena'), $byLast['rows'][0]['member_number']);

    // The officer's own row, by their real surname.
    $byName = st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => 'Stofficer']);
    assertSame(1, $byName['total']);
    assertSame('STOFF01', $byName['rows'][0]['member_number']);

    // Below the floor is not an error: the whole view, and a flag the
    // screen turns into a sentence.
    $whole = st_page($officer, ['mode' => 'team']);
    $short = st_page($officer, ['mode' => 'team', 'q' => 'St']);
    assertSame(true, $short['search_too_short']);
    assertSame(false, $short['search_applied']);
    assertSame('St', $short['search'], 'the term as typed comes back for the box');
    assertSame($whole['total'], $short['total'], 'nothing was filtered');
    assertSame($whole['dashboard']['total'], $short['dashboard']['total']);
    assertSame(RosterPage::SEARCH_MIN_CHARS, $short['search_min_chars'], 'one floor, RosterPage\'s');
});

test('a search stays inside scope and under the toggle — it only ever subtracts', function (): void {
    $officer = st_officer1();

    // The outsider is in the other division; t2open is on the other team of
    // the officer's own division. Neither is theirs, and a search for either
    // finds nobody rather than somebody.
    foreach (['outsider', 't2open'] as $key) {
        $result = st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => st_number_of($key)]);
        assertSame(true, $result['search_applied']);
        assertSame(0, $result['dashboard']['total'], "{$key} is not in this officer's scope");
        assertSame(0, $result['total']);
    }

    // Under My members the search finds the one assigned member and NOT a
    // team-mate who is not assigned — the toggle still narrows first.
    $mine = st_page($officer, ['mode' => 'mine', 'q' => st_number_of('assigned')]);
    assertSame(1, $mine['total']);
    assertSame(st_number_of('assigned'), $mine['rows'][0]['member_number']);

    $notMine = st_page($officer, ['mode' => 'mine', 'q' => st_number_of('opena')]);
    assertSame(0, $notMine['total'], 'on the team, not assigned: absent from My members');
    assertSame(1, st_page($officer, ['mode' => 'team', 'q' => st_number_of('opena')])['total'],
        'and present on My team');

    // has_assignments is computed on the UNFILTERED scope, so a search that
    // matches nobody assigned does not flip the default toggle.
    assertSame(true, $notMine['has_assignments']);
});

test('a fully complete match is counted, and the outstanding-only list says why it is not shown', function (): void {
    $officer = st_officer1();

    $result = st_page($officer, ['mode' => 'team', 'q' => st_number_of('fully')]);
    assertSame(1, $result['dashboard']['total'], 'found');
    assertSame(1, $result['dashboard']['fully_complete']);
    assertSame(0, $result['total'], 'but the default list is outstanding-only');

    // The list's own empty state carries "show everyone anyway"; asking for
    // everyone shows the one row. The search never widens `show` by itself.
    $all = st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => st_number_of('fully')]);
    assertSame(1, $all['total']);
    assertSame(st_number_of('fully'), $all['rows'][0]['member_number']);
});

test('the dashboard search treats typed wildcards as literals, like View My Roster', function (): void {
    $officer = st_officer1();

    assertSame(0, st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => '%%%'])['total']);
    assertSame(0, st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => '___'])['total']);
    assertSame(0, st_page($officer, ['mode' => 'team', 'show' => 'all', 'q' => 'St%'])['total']);

    // And a non-string `q` is nothing, never an error.
    $odd = st_page($officer, ['mode' => 'team', 'q' => ['St000001']]);
    assertSame('', $odd['search']);
    assertSame(false, $odd['search_applied']);
});

/**
 * My Roster Status rendered for officer one, the way index.php renders it —
 * body then layout — so the search box's hidden fields and the sheet's return
 * state can be read off the HTML.
 *
 * @param array<string, mixed> $input
 */
function st_render(array $input): string
{
    /** @var App $app */
    $app = $GLOBALS['rerm_app'];

    $_SESSION ??= [];
    $user       = st_officer1();
    $year       = ['id' => (int) st_fixture()['year'], 'label' => 'ST-2027', 'is_open' => true];
    $wide       = true;
    $title      = 'My Roster Status';
    $notices    = [];
    $statusPage = StatusPage::fromApp($app)->page($user, (int) st_fixture()['year'], $input);

    ob_start();
    require $app->path('app/views/dashboard.php');
    $body = (string) ob_get_clean();

    ob_start();
    require $app->path('app/views/layout.php');

    return (string) ob_get_clean();
}

test('the search box is on the screen, and the term rides on every link and the sheet', function (): void {
    $target = st_fixture()['members']['opena'];
    $html   = st_render([
        'mode' => 'team', 'show' => 'all', 'q' => $target['number'], 'log' => (string) $target['id'],
    ]);

    // The box, with the term still in it, and the way out beside it.
    assertSame(1, preg_match('/<input type="search" id="q" name="q" value="([^"]*)"/', $html, $m));
    assertSame($target['number'], html_entity_decode($m[1], ENT_QUOTES));
    assertTrue(str_contains($html, 'Clear the search'), 'the search says it is on and offers the way out');
    assertTrue(str_contains($html, 'Find a member'), 'the label');

    // The form carries the toggle and the filter in hidden fields: a search
    // that dropped "My team" or "show=all" would be a quiet subtraction.
    assertSame(1, preg_match('/<form class="quick find"(.*?)<\/form>/s', $html, $form), 'the find form');
    assertTrue(str_contains($form[1], 'name="mode" value="team"'), 'mode travels — officer one defaults to mine');
    assertTrue(str_contains($form[1], 'name="show" value="all"'), 'show travels');

    // Every dashboard link keeps the term: the toggle, and the list controls.
    assertSame(1, preg_match('/<nav class="toggle"(.*?)<\/nav>/s', $html, $nav));
    assertSame(2, preg_match_all('/href="[^"]*q=' . preg_quote($target['number'], '/') . '[^"]*"/', $nav[1]),
        'both halves of the toggle carry the search');

    // And the log-contact sheet's return state, so the 303 after the write
    // lands on the one member that was found.
    assertSame(1, preg_match('/name="return" value="([^"]*)"/', $html, $r), 'the sheet is open on the row');
    $state = urldecode(html_entity_decode($r[1], ENT_QUOTES));
    assertTrue(str_contains($state, 'q=' . $target['number']), "the return state lost the search: {$state}");
    assertTrue(str_contains($html, 'name="screen" value="dashboard"'), 'the sheet names its screen');

    // The sheet is View's — one renderer for the two screens.
    assertSame(1, substr_count($html, 'name="contact_type"'), 'exactly one sheet, on the one row');
});

test('a search that matches nobody says so — not "no members are assigned to you"', function (): void {
    $html = st_render(['mode' => 'mine', 'q' => st_number_of('opena')]);

    assertTrue(str_contains($html, 'Nobody matches'), 'the search empty state');
    assertTrue(str_contains($html, 'search My team'), 'and the wider place to look');
    assertTrue(!str_contains($html, 'No members are assigned to you yet'),
        'the assignment empty state would be false: one member is assigned');

    $short = st_render(['mode' => 'team', 'q' => 'St']);
    assertTrue(str_contains($short, 'Search starts at 3 characters'), 'below the floor, the sentence');
});

test('the return whitelist carries the search term, bounded, like Designate Users\' own', function (): void {
    $source = (string) file_get_contents(__DIR__ . '/../public/index.php');

    assertSame(1, preg_match(
        '/function dashboard_return_query\(array \$input\): string\s*\{(.*?)\n\}/s',
        $source,
        $matches
    ), 'the dashboard return whitelist is where it was');
    assertTrue(str_contains($matches[1], "'q'        => ['text' => 120]"), 'q travels as bounded text');
});

// ---------------------------------------------------------------------------
// Cleanup — always last in this file
// ---------------------------------------------------------------------------

test('one answer for everything open applies to every open requirement, and a per-metric choice wins', function (): void {
    // Phase 10.4. A member outstanding on all four who says "I'll sort it
    // all this week" is one answer, not four selections.
    $fixture = st_fixture();
    $target  = $fixture['members']['openb'];

    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'call',
        'progress_all' => 'in_progress',
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(4, $result['progress_changes'], 'all four open requirements in effect took the answer');

    $read = st_pdo()->prepare('SELECT metric, progress FROM member_metric WHERE member_id = :m AND show_year_id = :y');
    $read->execute([':m' => $target['id'], ':y' => $fixture['year']]);
    $progress = [];
    foreach ($read->fetchAll() as $row) {
        $progress[(string) $row['metric']] = (string) $row['progress'];
    }
    foreach (st_scored() as $metric) {
        assertSame('in_progress', $progress[$metric->value], $metric->value);
    }
    // A requirement not in effect (Phase 15) took nothing: no export has
    // reported it, so "everything open" does not reach it.
    assertTrue(!isset($progress[Metric::HandbookAcknowledged->value]), 'no row was written for a requirement nobody is reported on');

    // The per-metric select wins where one was chosen; the rest take the answer.
    $result = st_log(st_officer1(), [
        'member_id'    => (string) $target['id'],
        'contact_type' => 'call',
        'progress_all' => 'in_progress',
        'progress'     => ['hlsr_dues' => 'claimed_complete'],
    ]);
    assertSame(4, $result['progress_changes']);
    $read->execute([':m' => $target['id'], ':y' => $fixture['year']]);
    $progress = [];
    foreach ($read->fetchAll() as $row) {
        $progress[(string) $row['metric']] = (string) $row['progress'];
    }
    assertSame('claimed_complete', $progress['hlsr_dues'], 'the specific answer');
    assertSame('in_progress', $progress['committee_dues'], 'the general one');

    // A word that is not a progress value is ignored, never an error.
    $result = st_log(st_officer1(), [
        'member_id' => (string) $target['id'], 'contact_type' => 'call', 'progress_all' => 'sideways',
    ]);
    assertSame('logged', $result['outcome']);
    assertSame(0, $result['progress_changes']);
});

test('the member card is one row of the roster: the same statuses, the same Result, the same flags', function (): void {
    // Phase 10.4, spec-v2 §9.1. MemberPage derives with the functions the
    // lists use, so the card cannot disagree with the row it was opened from.
    $fixture = st_fixture();
    $target  = $fixture['members']['openb'];
    $page    = Rerm\Roster\MemberPage::fromApp($GLOBALS['rerm_app'])
        ->page(st_officer1(), (int) $fixture['year'], (int) $target['id']);

    assertTrue($page !== null, 'in scope, so a card');
    assertSame($target['number'], $page['member_number']);
    assertSame(false, $page['dropped']);
    assertSame(MetricStatus::Reported, $page['statuses']['hlsr_dues'], 'the test above left this claimed');
    assertSame(MetricStatus::InProgress, $page['statuses']['committee_dues']);
    assertSame(Rerm\Roster\ContactOutcome::Reported, $page['outcome']['outcome'], 'the furthest the member committed');
    assertTrue(count($page['contacts']) >= 3, 'the whole show year of contacts');
    assertSame([], $page['other_years'], 'and no other year yet');

    // The row on the working list says the same.
    foreach (st_all_rows(st_officer1(), ['mode' => 'team', 'show' => 'all']) as $row) {
        if ($row['member_number'] === $target['number']) {
            // The row carries the four scored statuses; the card those and
            // harassment training, which the working list never scores.
            foreach (Metric::scored() as $metric) {
                assertSame($row['statuses'][$metric->value], $page['statuses'][$metric->value], 'the card and the row agree on ' . $metric->value);
            }
            assertSame($row['outcome']['outcome'], $page['outcome']['outcome']);
        }
    }

    // Nobody, and an id that is not a member: null, which the route makes a 404.
    assertSame(null, Rerm\Roster\MemberPage::fromApp($GLOBALS['rerm_app'])->page(st_officer1(), (int) $fixture['year'], 0));
    assertSame(null, Rerm\Roster\MemberPage::fromApp($GLOBALS['rerm_app'])->page(st_officer1(), (int) $fixture['year'], 999999999));

    // The card renders, with the form open and the dial buttons first.
    $app = $GLOBALS['rerm_app'];
    $_SESSION ??= [];
    $user = st_officer1(); $year = ['id' => $fixture['year'], 'label' => 'ST', 'is_open' => true, 'ends_on' => null];
    $member = $page; $from = 'dashboard'; $back = 'mode=team'; $backPath = 'dashboard?mode=team'; $backWord = 'My Roster Status';
    $wide = false; $notices = [];
    ob_start();
    require $app->path('app/views/member.php');
    $html = (string) ob_get_clean();
    assertTrue(str_contains($html, 'name="screen" value="member"'), 'the form returns to the card');
    assertTrue(str_contains($html, 'name="progress_all"'), 'with one answer for what is open');
    assertTrue(str_contains($html, '&larr; My Roster Status'), 'and the way back');
    assertTrue(str_contains($html, 'href="/rerm/dashboard?mode=team"'), 'which keeps the list\'s state');
    assertTrue(strlen($html) < 12 * 1024, 'a page a tenth the size of the list: ' . strlen($html));

    // A rookie's card says so in the lede (Phase 15.1), and the fact is on
    // the page array for the view to read rather than re-derive.
    $rookie = Rerm\Roster\MemberPage::fromApp($app)->page(st_officer1(), (int) $fixture['year'], (int) $fixture['members']['opena']['id']);
    assertSame(true, $rookie['is_rookie']);
    assertSame(false, $page['is_rookie']);
    $member = $rookie;
    ob_start();
    require $app->path('app/views/member.php');
    $html = (string) ob_get_clean();
    assertSame(1, preg_match('/<p class="lede">\s*' . preg_quote($fixture['members']['opena']['number'], '/') . ' &middot; <span class="rk">Rookie<\/span>/', $html),
        'the lede carries the word');
});

test('status fixtures are cleaned up', function (): void {
    st_teardown(st_pdo());

    assertSame(
        0,
        (int) st_pdo()->query("SELECT COUNT(*) FROM member WHERE member_number LIKE 'ST%'")->fetchColumn()
    );
    assertSame(
        0,
        (int) st_pdo()->query("SELECT COUNT(*) FROM team WHERE name LIKE 'ST Team %'")->fetchColumn()
    );
});
