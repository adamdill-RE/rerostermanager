<?php

declare(strict_types=1);

namespace Rerm\Forms;

use DateTimeImmutable;
use PDO;
use Rerm\App;
use Rerm\Auth\Level;
use Rerm\Auth\TitleMap;
use Rerm\Auth\User;
use Rerm\Roster\EligibleOfficers;
use Rerm\Roster\RosterPage;
use Rerm\Roster\ScopedQuery;

/**
 * What the Roster Change Form screen offers, and what it makes of what comes
 * back (spec-v2 §2.2).
 *
 * `RosterChangeForm` draws the file; this decides what may go on it. The
 * split matters because the three lists below are the whole permission
 * surface of the feature, and they are three different answers on purpose:
 *
 * **Members are SCOPED, like every other member read in this application.**
 * The picker offers `ScopedQuery::forUser()` intersected with the chosen
 * sub-committee, so an Officer filling in a form sees their own team and a
 * Division Chairman sees their division. Nothing about producing a form is a
 * reason to widen who can enumerate 1,954 people's names and member numbers,
 * and the free-text half of the same control (below) already covers the
 * member who is not in the list.
 *
 * **Sub-committees are the whole committee, because a transfer has to be able
 * to name its destination.** A team list is not personal data — it is 96
 * names Rodeo Houston publishes — and "S = Sub-Committee Change" means moving
 * somebody to a team that is by definition not the one the form is about.
 * Only teams and divisions that actually hold somebody are offered: a list
 * that includes an empty team is a list that invites a move to nowhere.
 *
 * **Officers are the whole committee, deliberately.** The submitter defaults
 * to whoever is signed in and may be changed to any officer, and the sponsor
 * for a new recruit "must be a VC or higher" — which is frequently somebody
 * outside the submitter's own team, so a scoped list could not answer it.
 * What is exposed is a name, a title and a team, and nothing else: no
 * address, no phone number, no email, no compliance status. The title travels
 * with the name so that the "VC or higher" rule can be checked by eye.
 *
 * **`(No Division)` is never offered and never printed.** It is this
 * application's bookkeeping for the 72 members who arrive with a blank
 * `Subcommittee 3`, and the rule that it must not travel back to Rodeo
 * Houston as though it were their data (CLAUDE.md; spec §5.1a rule 2) applies
 * to a form at least as much as to the export. Its TEAMS are real and are
 * offered, under their own names, with nothing prefixed.
 */
final class RcfPage
{
    /**
     * A member is TWO cells, number and name, and the number decides
     * (Phase 14.5, spec-v2 §19.1).
     *
     * The form has two columns, HLS&R NO and MEMBER NAME, and so does the
     * screen. A number that is on the roster carries the roster's name —
     * whatever was typed beside it — so a row about a known member can
     * never say one thing in the number cell and another in the name cell.
     * A name picked from the list with the number left blank is resolved
     * back to its number, when it names exactly one person on the list.
     * Somebody not on the roster yet is typed in both cells, and both go
     * on the form as typed: an addition is a person "from the ether that is
     * membership", who by definition has no row here yet.
     *
     * The number cell is still read forgivingly — `1234567 - Jane Smith`
     * in either order, as the one-cell control took it — because a person
     * who has filled this in before is not copying a format.
     */
    private const NUMBER_FIRST = '/^(\S+)\s*[-\x{2010}-\x{2015}]\s*(.+)$/u';
    private const NAME_FIRST   = '/^(.+?)\s*[-\x{2010}-\x{2015}]\s*(\S+)$/u';

    /**
     * What a member number looks like: unbroken, at least four characters,
     * letters and digits only, and carrying AT LEAST ONE DIGIT.
     *
     * Not `\d{6,7}`, though every real one is. `member_number` is
     * `VARCHAR(32)` because it is an identifier and never arithmetic — the
     * seeded master administrator is `987654321`, and leading zeros have to
     * survive a round trip (CLAUDE.md). The digit requirement is what keeps
     * "Jane Sample-Smith" a name: no part of it is a number, so the whole of
     * it is the name.
     */
    private const NUMBERISH = '/^[A-Za-z0-9]{4,32}$/';

    /**
     * The cap on the member picker, MEASURED rather than guessed: 300 people
     * is a ~16KB datalist, and the largest real division is 675, which is
     * ~36KB — a third of spec §10's whole 100KB first-paint budget for one
     * control. Past the cap the list is dropped and the field stays a text
     * box that still accepts anything, so the feature degrades to "type it
     * in" — which is a thing it can already do — rather than to a page that
     * will not load in a parking lot.
     *
     * A team, which is what an RCF is normally about, is twenty people.
     */
    public const PICKER_LIMIT = 300;

    /**
     * How many of the form's twenty-five rows the screen draws to begin with,
     * and how many more each press of the button adds.
     *
     * The paper form has twenty-five rows and so does the file; the SCREEN
     * does not have to, and drawing all of them costs ~45KB of controls
     * against a 100KB budget for a page that usually carries three names. A
     * row that was never drawn submits nothing and prints blank, which is
     * exactly what an untouched row on the paper form does.
     *
     * The count never shrinks below what is already filled in: a row with
     * somebody on it cannot be hidden by a button, or their change would be
     * on the file with no way to see it.
     */
    public const VISIBLE_ROWS = 5;
    public const VISIBLE_STEP = 5;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromApp(App $app): self
    {
        return new self($app->db());
    }

    /**
     * Everything the screen needs.
     *
     * @param array<string, mixed> $input the raw query string or POST, untrusted
     * @return array<string, mixed>
     */
    public function page(User $user, array $input): array
    {
        $subcommittees = $this->subcommittees();
        $selected      = self::pick($subcommittees, (string) ($input['subcommittee'] ?? ''));

        $officers = $this->officers();
        $entries  = self::entries($input);

        return [
            'year'          => $this->showYearLabel(),
            'officers'      => $officers,
            'submitter'     => self::pickOfficer($officers, (string) ($input['submitter'] ?? ''), $user),
            'date'          => self::date((string) ($input['date'] ?? '')),
            'subcommittees' => $subcommittees,
            'subcommittee'  => $selected,
            'members'       => $selected === null ? [] : $this->membersFor($user, $selected),
            'types'         => RosterChangeForm::TYPES,
            'reasons'       => RosterChangeForm::REMOVE_REASONS,
            'titles'        => $this->titles(),
            'may_sponsor'   => self::maySponsor($user),
            'rows'          => RosterChangeForm::ROWS,
            'visible_rows'  => self::visibleRows($input, $entries),
            'entries'       => $entries,
        ];
    }

    /**
     * The titles the CHANGE/ADD TITLE cell may hold (Phase 14.7, spec-v2
     * §21.5): every title on the roster today, and every title the export
     * is known to spell (`TitleMap::MAP`), as one sorted list.
     *
     * A list rather than a text box because the cell is read by Rodeo
     * Houston against their own vocabulary, and "Asst Captain", "Assistant
     * Capt." and "assistant captain" are three forms that question instead
     * of being processed. The roster's titles are the spellings the export
     * actually uses; the map's are the same spellings for a title nobody
     * happens to hold this week — a committee with no Officer in Charge
     * today can still appoint one. Read through the visibility predicate,
     * so a purged member's title is not offered on their account alone.
     *
     * @return array<int, string>
     */
    public function titles(): array
    {
        $titles = [];
        foreach (array_keys(TitleMap::MAP) as $title) {
            $titles[$title] = $title;
        }

        $read = $this->pdo->query(
            'SELECT DISTINCT m.title FROM member m WHERE ' . ScopedQuery::visible('m') . " AND m.title <> ''"
        );
        foreach ($read->fetchAll() as $row) {
            $title = trim((string) $row['title']);
            if ($title !== '') {
                $titles[$title] = $title;
            }
        }

        $titles = array_values($titles);
        usort($titles, static fn (string $a, string $b): int => strcasecmp($a, $b));

        return $titles;
    }

    /**
     * May this user fill in INTERVIEW REQUIRED OR SPONSORED BY (Phase 14.7,
     * spec-v2 §21.4)? A Division Vice Chairman and above: an Admin, an
     * Executive Officer, or a Senior Officer whose title's breadth is the
     * division — which is every Senior Officer title except `Vice
     * Chairman`, the one Senior Officer who sees a single team
     * (`TitleMap::BREADTH`). A granted Senior Officer with a member's title
     * has the division's breadth and may.
     *
     * Read on the signed-in user, whichever of the two grid screens they
     * are on, and asked again on the server when the row is resolved: for
     * anybody else the cell is drawn disabled and whatever arrives in it is
     * dropped, because a control hidden on the screen hides nothing.
     */
    public static function maySponsor(User $user): bool
    {
        return match ($user->level) {
            Level::Admin, Level::ExecutiveOfficer => true,
            Level::SeniorOfficer => TitleMap::breadth($user->title) !== TitleMap::BREADTH_TEAM,
            default => false,
        };
    }

    /**
     * The submitted screen as the arguments `RosterChangeForm::build()`
     * takes.
     *
     * Nothing a person typed reaches the file unresolved: the sub-committee
     * and the submitter are looked up by key in the lists this class built,
     * so a POST naming a team that is not offered produces no sub-committee
     * rather than a sub-committee of the caller's choosing.
     *
     * @param array<string, mixed> $input
     * @return array{year: string, submitter: string, date: string, subcommittee: string,
     *     entries: array<int, array<string, string>>}
     */
    public function formFromInput(User $user, array $input): array
    {
        $page = $this->page($user, $input);

        /** @var array<string, mixed>|null $subcommittee */
        $subcommittee = $page['subcommittee'];

        $entries  = [];
        $problems = [];
        $confirm  = [];
        foreach ($page['entries'] as $i => $entry) {
            $resolved   = $this->entry($user, $entry, $page['subcommittees'], $page['members'], $subcommittee, $page['titles']);
            $entries[]  = $resolved['entry'];
            $problems   = [...$problems, ...self::problems(
                $i + 1,
                $resolved['entry'],
                $entry,
                $page['subcommittees'],
                $resolved['on_roster']
            )];
            if ($resolved['confirm'] !== null) {
                $confirm[] = $resolved['confirm'];
            }
        }

        return [
            // What is WRONG with the rows, one sentence each naming the row
            // (Phase 14.7, spec-v2 §21.2, §21.5), and what needs a second
            // look before the form goes anywhere (§21.3). Neither screen
            // builds a file or writes an entry while `problems` holds
            // anything; `confirm` holds until the caller says so, through
            // confirmed(). The key is what they say it to.
            'problems'    => $problems,
            'confirm'     => $confirm,
            'confirm_key' => self::confirmKey($confirm, $subcommittee),
            'year'         => (string) $page['year'],
            'submitter'    => $page['submitter'] === null
                ? ''
                : (string) $page['submitter']['form_name'],
            'date'         => self::american((string) $page['date']),
            'subcommittee' => $subcommittee === null ? '' : (string) $subcommittee['form_label'],
            'entries'      => $entries,

            // What the three header cells NAMED, for the kept record (Phase
            // 11, spec-v2 §12): the ISO date the American one was made from,
            // the submitter's member number, and which team or division the
            // sub-committee label stands for. `RosterChangeForm::build()`
            // reads none of these; `RcfStore` reads all of them.
            'form_date'        => (string) $page['date'],
            'submitter_number' => $page['submitter'] === null
                ? ''
                : (string) $page['submitter']['member_number'],
            'division_id'      => $subcommittee === null ? null : $subcommittee['division_id'],
            'team_id'          => $subcommittee === null ? null : $subcommittee['team_id'],
        ];
    }

    /**
     * One submitted row, resolved.
     *
     * The member is the number's call (the class comment): a number on the
     * roster, in the caller's scope, carries the roster's name over anything
     * typed beside it; a name alone is matched against the list the screen
     * offered and takes that person's number when it names exactly one of
     * them; anything else goes on the form as typed, number and name both.
     *
     * One more thing is filled in FOR the officer rather than asked of them:
     * their PREVIOUS TITLE, when they left it blank — a title change is a
     * request to replace a title we are already holding, and making
     * somebody retype it is how it ends up disagreeing with the roster. A
     * typed previous title still wins.
     *
     * The lookup is through the caller's own scope, so it can only ever
     * fill in a member they could already read.
     *
     * Three more things since Phase 14.7 (spec-v2 §21), each a rule the
     * paper form only implied:
     *
     *   * CHANGE/ADD TITLE is one of titles() or nothing. A title typed
     *     that is not on the list is dropped here and named by problems(),
     *     never written: the cell is read against Rodeo Houston's own
     *     vocabulary (§21.5).
     *   * An ADDITION carries the team they will be added to in NEW
     *     SUB-COMMITTEE. Left blank on a form headed with a team, it is
     *     filled from the heading — the same courtesy the previous title
     *     gets; on a form headed with a division it has to be picked, and
     *     problems() says so (§21.2).
     *   * INTERVIEW REQUIRED OR SPONSORED BY is kept only for a caller
     *     maySponsor() allows, whatever arrived in the cell (§21.4).
     *
     * And the row says whether it needs a SECOND LOOK (§21.3): a filled
     * row about somebody on the roster that names no team anywhere — the
     * heading is a division and NEW SUB-COMMITTEE is blank — or a team
     * change with no destination, comes back with `confirm` carrying what
     * the roster says their team is, for the screen to ask about.
     *
     * @param array<string, string> $entry
     * @param array<int, array<string, mixed>> $subcommittees
     * @param array<int, array<string, string>> $members the list the screen offered
     * @param array<string, mixed>|null $chosen the sub-committee the form is headed with
     * @param array<int, string> $titles titles()
     * @return array{entry: array<string, string>, confirm: ?array<string, string>}
     */
    private function entry(User $user, array $entry, array $subcommittees, array $members, ?array $chosen, array $titles): array
    {
        $resolved = RosterChangeForm::emptyEntry();

        [$number, $typed] = self::memberCells($entry);

        $known = null;
        if ($number !== '') {
            $known = $this->memberInScope($user, $number);
        } elseif ($typed !== '') {
            $known = self::matchMember($members, $typed);
        }

        $resolved['type']          = self::oneOf((string) ($entry['type'] ?? ''), array_keys(RosterChangeForm::TYPES));
        $resolved['member_number'] = $known !== null ? (string) $known['member_number'] : $number;
        $resolved['member_name']   = $known !== null ? (string) $known['form_name'] : $typed;
        $resolved['new_title']     = self::oneOf(self::text((string) ($entry['new_title'] ?? '')), $titles);
        $resolved['previous_title'] = self::text((string) ($entry['previous_title'] ?? ''));
        // The reason is the cell's NUMBER, `1` to `6`, and it is compared as
        // the string the <select> posted. REMOVE_REASONS is keyed by those
        // numbers, and PHP stores a numeric string key as an int, so
        // array_keys() hands back ints — which a strict comparison against
        // the posted "4" can never match. Phase 9 shipped exactly that, and
        // every removal's reason was silently blanked on the way to the
        // form and to the request until Phase 14.10 (spec-v2 §24.1). oneOf()
        // now compares as strings; this is why.
        $resolved['remove_reason'] = self::oneOf(
            (string) ($entry['remove_reason'] ?? ''),
            array_keys(RosterChangeForm::REMOVE_REASONS)
        );

        if ($resolved['previous_title'] === '' && $known !== null) {
            $resolved['previous_title'] = (string) $known['title'];
        }

        // The destination team, matched against the same list the screen
        // offered. A row's NEW SUB-COMMITTEE column is thirty characters wide
        // and does not wrap, so it carries the team's OWN name — which is
        // also exactly what Rodeo Houston's `Subcommittee 1` column holds. The
        // division belongs on the heading at the top of the form, where there
        // is room for it.
        //
        // Matched by LABEL rather than by key because this is one control
        // repeated twenty-five times: a <select> of a hundred teams, drawn
        // twenty-five times over, is 150KB of options on a phone with a
        // 100KB budget (spec §10). A <datalist> is emitted once and shared.
        // A value that matches nothing is kept as typed rather than dropped:
        // a datalist is a text box wearing a list, an older browser shows
        // only the text box, and silently discarding what somebody wrote into
        // it is how a member gets left off a form.
        $resolved['new_subcommittee'] = self::matchLabel(
            $subcommittees,
            (string) ($entry['new_subcommittee'] ?? '')
        );

        // An addition's team is the heading's, when the heading is a team
        // and the cell was left blank (the class comment). A heading that is
        // a division fills nothing: the officer picks, and problems() asks.
        if ($resolved['type'] === 'A' && $resolved['new_subcommittee'] === ''
            && $chosen !== null && ($chosen['team_id'] ?? null) !== null
        ) {
            $resolved['new_subcommittee'] = (string) $chosen['name'];
        }

        $resolved['sponsor'] = self::maySponsor($user) ? self::text((string) ($entry['sponsor'] ?? '')) : '';

        // ROOKIE and WAIT LIST are CHECKBOX cells on the paper form, not text
        // (RosterChangeForm's class comment has how that was established), so
        // they are tick boxes here and `1`/`0` in the file — on every row,
        // exactly as the blank form Rodeo Houston sends out already is.
        //
        // An unticked box submits NOTHING, which is why the value is derived
        // rather than read: `RosterChangeForm::entryIsBlank()` ignores both
        // columns for the same reason, or twenty-five untouched rows would
        // all look filled in.
        foreach (['rookie', 'wait_list'] as $tick) {
            $resolved[$tick] = (string) ($entry[$tick] ?? '') === RosterChangeForm::TICKED
                ? RosterChangeForm::TICKED
                : RosterChangeForm::UNTICKED;
        }

        return [
            'entry'     => $resolved,
            // Whether the two member cells landed on somebody the caller can
            // see, for problems() (Phase 14.10, spec-v2 §24.2): a number the
            // roster did not answer, with no name typed beside it, is a row
            // about nobody in particular and is refused rather than kept.
            'on_roster' => $known !== null,
            'confirm'   => self::needsConfirming($resolved, $chosen)
                ? [
                    'member_number' => $resolved['member_number'],
                    'member_name'   => $resolved['member_name'],
                    'type'          => $resolved['type'],
                    'type_label'    => RosterChangeForm::TYPES[$resolved['type']] ?? ($resolved['type'] === '' ? 'No type' : $resolved['type']),
                    // What the roster says, for the question. Blank when the
                    // row is about nobody the caller can see — which the
                    // screen says in words, because "nothing" is an answer.
                    'roster_team'   => $known !== null ? (string) ($known['team_name'] ?? '') : '',
                    'on_roster'     => $known !== null ? '1' : '',
                ]
                : null,
        ];
    }

    /**
     * Does this resolved row need the officer to look at the member's team
     * before the form goes anywhere (Phase 14.7, spec-v2 §21.3)?
     *
     * Two shapes, both the shape of a team change that was meant and not
     * written: a filled row that names NO team anywhere — the heading is a
     * division and NEW SUB-COMMITTEE is blank — and a team change (S, or S
     * & T) whose destination is blank whatever the heading. An addition is
     * never here: problems() already refuses one with no team. A blank row
     * is nothing.
     *
     * @param array<string, string>     $resolved
     * @param array<string, mixed>|null $chosen
     */
    public static function needsConfirming(array $resolved, ?array $chosen): bool
    {
        if (RosterChangeForm::entryIsBlank($resolved) || $resolved['type'] === 'A') {
            return false;
        }
        if ($resolved['new_subcommittee'] !== '') {
            return false;
        }
        if (in_array($resolved['type'], ['S', 'S & T'], true)) {
            return true;
        }

        return $chosen === null || ($chosen['team_id'] ?? null) === null;
    }

    /**
     * What is wrong with one resolved row, as sentences naming it (Phase
     * 14.7). Nothing for a blank row. The RAW row is read too, so a title
     * that was typed and dropped is named rather than reported as missing.
     *
     * Three more rules since Phase 14.10 (spec-v2 §24.2), each one a form
     * that reached a Division Chairman with a member cell wrong and had to
     * be retyped by hand: a filled row that names NOBODY — no number and no
     * name — is refused; a bare NAME standing in the HLS&R NO. cell, beside
     * a name in the name cell, is named back rather than printed in the
     * number column of a form Rodeo Houston reads; and a NUMBER the roster
     * the caller can see does not answer, with the name cell left blank, is
     * refused with the two things it can mean, because "a number carries
     * the roster's name" is the promise the screen made and this is the
     * row it could not keep it on. `$onRoster` is entry()'s answer to that
     * lookup — a dropped member, a purged one and one outside the caller's
     * scope all read the same, deliberately: the roster they can see is the
     * only roster this screen speaks for.
     *
     * @param array<string, string> $resolved
     * @param array<string, string> $raw as submitted
     * @param array<int, array<string, mixed>> $subcommittees
     * @param bool $onRoster whether the member cells landed on somebody the caller can see
     * @return array<int, string>
     */
    public static function problems(int $row, array $resolved, array $raw, array $subcommittees, bool $onRoster = false): array
    {
        if (RosterChangeForm::entryIsBlank($resolved)) {
            return [];
        }

        $problems = [];
        $type     = $resolved['type'];
        $number   = trim((string) ($resolved['member_number'] ?? ''));
        $name     = trim((string) ($resolved['member_name'] ?? ''));

        // Who the row is about (§24.2). A row with the two cells blank is a
        // request about nobody; one with a name where the number belongs
        // prints that name in the HLS&R NO. column; and a number nobody on
        // the visible roster has, with no name beside it, cannot be filled
        // in and is not left to travel as a bare number either.
        if ($number === '' && $name === '') {
            $problems[] = "Row {$row}: say who this is about — their member number under HLS&R no., "
                . 'or, for somebody not on the roster yet, their name under Member name.';
        } elseif ($number !== '' && !self::isNumberish($number)) {
            $problems[] = "Row {$row}: \"{$number}\" under HLS&R no. is not a member number. "
                . 'Put the number there, or leave it blank and put the name under Member name.';
        } elseif ($number !== '' && $name === '' && !$onRoster) {
            $problems[] = "Row {$row}: {$number} is not on the roster you can see, so there is no name to fill in. "
                . 'Check the number, or type their name under Member name if they are not on the roster yet.';
        }

        // A title is required where the form's own instructions put one: an
        // addition, a title change, and a team-and-title change (§21.5).
        if (in_array($type, ['A', 'T', 'S & T'], true) && $resolved['new_title'] === '') {
            $typed = self::text((string) ($raw['new_title'] ?? ''));
            $problems[] = $typed === ''
                ? "Row {$row}: pick the title under Change/add title — it is required for "
                    . mb_strtolower((string) RosterChangeForm::TYPES[$type]) . '.'
                : "Row {$row}: \"{$typed}\" is not a title on the roster. Pick one from the list under Change/add title.";
        }

        // An addition names the team they will be added to, and it is a
        // team: a division is a heading, not somewhere a person is placed
        // (§21.2).
        if ($type === 'A') {
            $option = self::matchOption($subcommittees, $resolved['new_subcommittee']);
            if ($resolved['new_subcommittee'] === '') {
                $problems[] = "Row {$row}: an addition needs the team they will be added to. Pick it under New sub-committee.";
            } elseif ($option === null) {
                $problems[] = "Row {$row}: \"{$resolved['new_subcommittee']}\" is not a team on the roster. "
                    . 'Pick the team they will be added to from the list under New sub-committee.';
            } elseif (($option['team_id'] ?? null) === null) {
                $problems[] = "Row {$row}: \"{$resolved['new_subcommittee']}\" is a division. "
                    . 'Pick the team they will be added to from the list under New sub-committee.';
            }
        }

        return $problems;
    }

    /**
     * The one thing a confirmation is good for: these rows, on this form.
     * A hash of what was asked about, so a row changed after the question
     * was answered is asked about again, and an answer never travels to a
     * different set of rows. Empty when nothing needs confirming.
     *
     * @param array<int, array<string, string>> $confirm
     * @param array<string, mixed>|null         $chosen
     */
    public static function confirmKey(array $confirm, ?array $chosen): string
    {
        if ($confirm === []) {
            return '';
        }

        return hash('sha256', json_encode([
            'subcommittee' => $chosen === null ? '' : (string) $chosen['key'],
            'rows'         => array_map(
                static fn (array $c): array => [$c['member_number'], $c['member_name'], $c['type']],
                $confirm
            ),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Has the caller confirmed what formFromInput() asked about? True when
     * nothing needed it, or when the input carries the key for exactly these
     * rows. Compared in constant time, like a token, because it is one.
     *
     * @param array<string, mixed> $form  formFromInput()'s answer
     * @param array<string, mixed> $input the raw POST
     */
    public static function confirmed(array $form, array $input): bool
    {
        if (($form['confirm'] ?? []) === []) {
            return true;
        }

        $key = (string) ($form['confirm_key'] ?? '');

        return $key !== '' && hash_equals($key, (string) ($input['confirm_teams'] ?? ''));
    }

    /**
     * Every officer on the committee: name, title and team, and nothing else.
     *
     * "Officer" is `EligibleOfficers`' own definition — a visible member
     * whose EFFECTIVE level (`granted_level ?? title_level`) is Officer or
     * above — read through that class so this list and the assignment picker
     * cannot disagree about who is one. The rank comparison happens in PHP:
     * the level column is an ENUM declared low to high, so `>= 'officer'` in
     * SQL would sort 'admin' below it and the Chairman would stop being an
     * officer.
     *
     * @return array<int, array<string, mixed>>
     */
    public function officers(): array
    {
        [$in, $bind] = EligibleOfficers::levelIn('rcf');

        $read = $this->pdo->prepare(
            'SELECT m.id, m.member_number, m.first_name, m.last_name, m.preferred_name,'
            . ' m.full_name, m.title, t.name AS team_name'
            . ' FROM member m'
            . ' LEFT JOIN app_user u ON u.member_id = m.id'
            . ' LEFT JOIN team t ON t.id = m.team_id'
            . ' WHERE ' . ScopedQuery::visible('m')
            . ' AND ' . EligibleOfficers::effectiveLevel('m', 'u') . " IN {$in}"
            . ' ORDER BY m.last_name, m.first_name, m.member_number'
        );
        $read->execute($bind);

        $officers = [];
        foreach ($read->fetchAll() as $row) {
            $officers[] = [
                'member_number' => (string) $row['member_number'],
                'name'          => RosterPage::displayName(
                    (string) $row['preferred_name'],
                    (string) $row['first_name'],
                    (string) $row['last_name'],
                    (string) $row['member_number']
                ),
                'title'     => (string) $row['title'],
                'team_name' => (string) ($row['team_name'] ?? ''),

                // What goes on the paper: "Name & Title of whom is submitting
                // this form" asks for both, so both are written.
                'form_name' => trim(self::formalName($row) . ', ' . (string) $row['title'], ', '),
            ];
        }

        return $officers;
    }

    /**
     * Every division and team that actually holds somebody, as one list the
     * screen groups and the writer prints.
     *
     * `is_placeholder` divisions are not offered as sub-committees — see the
     * class comment — but their teams are, ungrouped and unprefixed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function subcommittees(): array
    {
        $visible = ScopedQuery::visible('m');

        $divisions = $this->pdo->query(
            'SELECT d.id, d.name, d.is_placeholder, COUNT(m.id) AS members'
            . ' FROM division d'
            . " INNER JOIN member m ON m.division_id = d.id AND {$visible}"
            . ' GROUP BY d.id, d.name, d.is_placeholder'
            . ' ORDER BY d.name'
        )->fetchAll();

        $teams = $this->pdo->query(
            'SELECT t.id, t.name, d.name AS division_name, d.is_placeholder, COUNT(m.id) AS members'
            . ' FROM team t'
            . " INNER JOIN member m ON m.team_id = t.id AND {$visible}"
            . ' LEFT JOIN division d ON d.id = t.division_id'
            . ' GROUP BY t.id, t.name, d.name, d.is_placeholder'
            . ' ORDER BY t.name'
        )->fetchAll();

        $options = [];

        foreach ($divisions as $division) {
            if ((int) $division['is_placeholder'] === 1) {
                continue;
            }

            $options[] = [
                'key'        => 'd:' . (int) $division['id'],
                'group'      => (string) $division['name'],
                'name'       => (string) $division['name'],
                'label'      => (string) $division['name'],
                'form_label' => (string) $division['name'],
                'members'    => (int) $division['members'],
                'division_id' => (int) $division['id'],
                'team_id'    => null,
            ];
        }

        foreach ($teams as $team) {
            $division = (int) $team['is_placeholder'] === 1 ? '' : (string) ($team['division_name'] ?? '');

            $options[] = [
                'key'   => 't:' . (int) $team['id'],
                'group' => $division !== '' ? $division : (string) ($team['division_name'] ?? ''),
                'name'  => (string) $team['name'],

                // The team, prefixed by its division, which is how a list of
                // 96 becomes findable. A team filed under the placeholder
                // carries no prefix at all: that name is ours, and a form
                // that showed it would be showing Rodeo Houston their own
                // roster with our bookkeeping written into it.
                'label' => $division !== ''
                    ? $division . ' - ' . (string) $team['name']
                    : (string) $team['name'],
                'form_label' => $division !== ''
                    ? $division . ' - ' . (string) $team['name']
                    : (string) $team['name'],
                'members'     => (int) $team['members'],
                'division_id' => null,
                'team_id'     => (int) $team['id'],
            ];
        }

        return $options;
    }

    /**
     * The members the picker offers: this caller's scope, narrowed to the
     * sub-committee the form is about.
     *
     * @param array<string, mixed> $subcommittee
     * @return array<int, array<string, string>>
     */
    public function membersFor(User $user, array $subcommittee): array
    {
        $scoped = ScopedQuery::forUser($user);
        $where  = $scoped->predicate();
        $bind   = $scoped->bindings();

        if ($subcommittee['team_id'] !== null) {
            $where .= ' AND m.team_id = :rcf_team';
            $bind[':rcf_team'] = (int) $subcommittee['team_id'];
        } else {
            $where .= ' AND m.division_id = :rcf_division';
            $bind[':rcf_division'] = (int) $subcommittee['division_id'];
        }

        $read = $this->pdo->prepare(
            'SELECT m.member_number, m.first_name, m.last_name, m.preferred_name,'
            . ' m.full_name, m.title, t.name AS team_name'
            . ' FROM member m LEFT JOIN team t ON t.id = m.team_id'
            . " WHERE {$where}"
            . ' ORDER BY m.last_name, m.first_name, m.member_number'
            . ' LIMIT ' . (self::PICKER_LIMIT + 1)
        );
        $read->execute($bind);

        $rows = $read->fetchAll();

        // Past the cap the control degrades to a plain text box rather than
        // to a page that will not load. See PICKER_LIMIT.
        if (count($rows) > self::PICKER_LIMIT) {
            return [];
        }

        $members = [];
        foreach ($rows as $row) {
            $members[] = [
                'member_number' => (string) $row['member_number'],
                'form_name'     => self::memberName($row),
                'full_name'     => self::formalName($row),
                'known_as'      => RosterPage::displayName(
                    (string) $row['preferred_name'],
                    (string) $row['first_name'],
                    (string) $row['last_name'],
                    (string) $row['member_number']
                ),
                'title'         => (string) $row['title'],
                // Their team as the roster has it, for the second look
                // (Phase 14.7, spec-v2 §21.3). Not drawn on the screen.
                'team_name'     => (string) ($row['team_name'] ?? ''),
            ];
        }

        return $members;
    }

    /**
     * One member, by number, INSIDE the caller's scope — the lookup behind
     * the two fields that fill themselves in.
     *
     * Scoped rather than global on purpose. An officer typing a number
     * belonging to somebody they cannot see gets nothing filled in, which is
     * the same answer every other screen gives them, and the row still goes
     * on the form with what they typed.
     *
     * @return array<string, string>|null
     */
    public function memberInScope(User $user, string $number): ?array
    {
        $scoped = ScopedQuery::forUser($user);

        $read = $this->pdo->prepare(
            'SELECT m.member_number, m.first_name, m.last_name, m.preferred_name,'
            . ' m.full_name, m.title, t.name AS team_name'
            . ' FROM member m LEFT JOIN team t ON t.id = m.team_id'
            . ' WHERE ' . $scoped->predicate()
            . ' AND m.member_number = :rcf_number LIMIT 1'
        );
        $read->execute($scoped->bindings() + [':rcf_number' => $number]);

        $row = $read->fetch();

        if (!is_array($row)) {
            return null;
        }

        return [
            'member_number' => (string) $row['member_number'],
            'form_name'     => self::memberName($row),
            'full_name'     => self::formalName($row),
            'title'         => (string) $row['title'],
            'team_name'     => (string) ($row['team_name'] ?? ''),
        ];
    }

    /**
     * The two member cells of a submitted row as a number and a typed name,
     * before either is looked up.
     *
     * Both cells are read forgivingly. The number cell takes `1234567`, or
     * `1234567 - Jane Smith` in either order (the one-cell control's
     * format, which hands still know); a bare name in it is the name when
     * the name cell is empty, and is otherwise kept as the number as typed
     * — dropping it is how a row loses what somebody wrote. The name cell
     * takes a name, or the same number-and-name pair when the number cell
     * is empty.
     *
     * @param array<string, string> $entry
     * @return array{0: string, 1: string} member number, typed name
     */
    public static function memberCells(array $entry): array
    {
        [$number, $spill] = self::parseMember((string) ($entry['member_number'] ?? ''));
        $name = self::text((string) ($entry['member_name'] ?? ''));

        if ($number === '' && $spill !== '') {
            if ($name === '') {
                $name = $spill;
            } else {
                $number = mb_substr($spill, 0, 32);
            }
        } elseif ($name === '') {
            $name = $spill;
        }

        if ($number === '' && $name !== '') {
            [$fromName, $rest] = self::parseMember($name);
            if ($fromName !== '') {
                $number = $fromName;
                $name   = $rest;
            }
        }

        return [$number, $name];
    }

    /**
     * The one person on the offered list a typed name picks out, or null.
     *
     * Exact, case- and space-insensitive, against the name as the form
     * prints it (`Last, First`), the name as Rodeo Houston spells it
     * (`First Last`) and the name they are known by — the things the list
     * showed, and the one way round a person types a name when they are not
     * copying the list. Two people with that name is nobody: the number is the key,
     * and a name that cannot decide is left as typed with the number blank
     * rather than guessed (CLAUDE.md: never key on a name). A list the
     * screen did not offer (over PICKER_LIMIT) matches nothing, which is
     * also what the screen offered.
     *
     * @param array<int, array<string, string>> $members the list the screen offered
     * @return array<string, string>|null
     */
    public static function matchMember(array $members, string $typed): ?array
    {
        $wanted = mb_strtolower(self::text($typed));
        if ($wanted === '') {
            return null;
        }

        $found = null;
        foreach ($members as $member) {
            if (mb_strtolower((string) $member['form_name']) !== $wanted
                && mb_strtolower((string) $member['known_as']) !== $wanted
                && mb_strtolower((string) ($member['full_name'] ?? '')) !== $wanted
            ) {
                continue;
            }
            if ($found !== null && (string) $found['member_number'] !== (string) $member['member_number']) {
                return null;
            }
            $found = $member;
        }

        return $found;
    }

    /**
     * `1234567 - Jane Smith`, in either order, or either half alone.
     *
     * @return array{0: string, 1: string} member number, member name
     */
    public static function parseMember(string $raw): array
    {
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');

        if ($raw === '') {
            return ['', ''];
        }

        if (preg_match(self::NUMBER_FIRST, $raw, $match) === 1 && self::isNumberish($match[1])) {
            return [$match[1], self::text($match[2])];
        }

        if (preg_match(self::NAME_FIRST, $raw, $match) === 1 && self::isNumberish($match[2])) {
            return [$match[2], self::text($match[1])];
        }

        if (self::isNumberish($raw)) {
            return [$raw, ''];
        }

        // A name and nothing else. The form still takes it: HLS&R NO is a
        // column somebody at Rodeo Houston can fill in, and refusing the row
        // would lose the request.
        return ['', self::text($raw)];
    }

    /** Could this token be a member number? See NUMBERISH. */
    private static function isNumberish(string $token): bool
    {
        return preg_match(self::NUMBERISH, $token) === 1 && preg_match('/\d/', $token) === 1;
    }

    /**
     * The MEMBER NAME cell: `Last, First` (Phase 14.6, spec-v2 §20.3) — the
     * way a roster is read and the way Rodeo Houston's own `Name` column
     * spells it — from the roster's first and last names, NEVER the
     * preferred name: "Bud" is what an officer calls him and not what is on
     * the membership record this form asks them to change. Whichever half is
     * blank is left out, and a row with neither falls back to the name as
     * Rodeo Houston spells it (formalName()).
     *
     * The grid fills the cell from this, the name list offers it, and so a
     * kept line and an entry carry it. The officer's own name on the form's
     * G4 and in the sponsor list stays `First Last, Title` — that cell is
     * read as a signature, not looked up in a list.
     *
     * @param array<string, mixed> $row
     */
    public static function memberName(array $row): string
    {
        $first = trim((string) ($row['first_name'] ?? ''));
        $last  = trim((string) ($row['last_name'] ?? ''));

        if ($first !== '' && $last !== '') {
            return $last . ', ' . $first;
        }
        if ($first !== '' || $last !== '') {
            return $last . $first;
        }

        return self::formalName($row);
    }

    /**
     * The name Rodeo Houston spells: `full_name` as it arrived, else first
     * and last. NOT the preferred name — "Bud" is what an officer calls him
     * and not what is on the membership record this form asks them to change.
     * The submitter's G4 cell and the sponsor list print this; the MEMBER
     * NAME cell prints memberName().
     *
     * @param array<string, mixed> $row
     */
    public static function formalName(array $row): string
    {
        $full = trim((string) ($row['full_name'] ?? ''));
        if ($full !== '') {
            return $full;
        }

        $name = trim(trim((string) ($row['first_name'] ?? '')) . ' ' . trim((string) ($row['last_name'] ?? '')));

        return $name !== '' ? $name : (string) ($row['member_number'] ?? '');
    }

    /**
     * The option a key names, or null. Never the key itself: a submitted
     * value is only ever a lookup into a list this application built.
     *
     * @param array<int, array<string, mixed>> $options
     * @return array<string, mixed>|null
     */
    public static function pick(array $options, string $key): ?array
    {
        foreach ($options as $option) {
            if ((string) $option['key'] === $key) {
                return $option;
            }
        }

        return null;
    }

    /**
     * The canonical name of the option whose LABEL was typed, or the text
     * itself when nothing matches. Case- and space-insensitive, because a
     * person retyping "bus ops team a" means the team.
     *
     * @param array<int, array<string, mixed>> $options
     */
    public static function matchLabel(array $options, string $typed): string
    {
        $typed  = self::text($typed);
        $option = self::matchOption($options, $typed);

        return $option === null ? $typed : (string) $option['name'];
    }

    /**
     * The option whose label or name was typed, or null — matchLabel() with
     * the whole option, for a caller that needs to know whether what was
     * typed is a team or a division (Phase 14.7, spec-v2 §21.2).
     *
     * @param array<int, array<string, mixed>> $options
     * @return array<string, mixed>|null
     */
    public static function matchOption(array $options, string $typed): ?array
    {
        $typed = self::text($typed);

        if ($typed === '') {
            return null;
        }

        $wanted = mb_strtolower($typed);

        foreach ($options as $option) {
            if (mb_strtolower((string) $option['label']) === $wanted
                || mb_strtolower((string) $option['name']) === $wanted
            ) {
                return $option;
            }
        }

        return null;
    }

    /**
     * The officer a member number names, defaulting to whoever is signed in.
     *
     * The default is the point: the person filling the form in is nearly
     * always the person submitting it, and the dropdown exists for the times
     * they are filling it in for somebody else.
     *
     * @param array<int, array<string, mixed>> $officers
     * @return array<string, mixed>|null
     */
    public static function pickOfficer(array $officers, string $number, User $user): ?array
    {
        foreach ($officers as $officer) {
            if ((string) $officer['member_number'] === $number) {
                return $officer;
            }
        }

        foreach ($officers as $officer) {
            if ((string) $officer['member_number'] === $user->memberNumber) {
                return $officer;
            }
        }

        return null;
    }

    /**
     * The twenty-five rows as they were submitted, always exactly
     * RosterChangeForm::ROWS of them however many arrived.
     *
     * `max_input_vars` is 1000 on this host and PHP truncates past it in
     * SILENCE (CLAUDE.md). Twenty-five rows of eleven fields is 275, plus the
     * header and the token — comfortably inside it, and the reason the form
     * is one page rather than a growing list.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, string>>
     */
    private static function entries(array $input): array
    {
        $submitted = is_array($input['row'] ?? null) ? $input['row'] : [];
        $entries   = [];

        for ($i = 0; $i < RosterChangeForm::ROWS; $i++) {
            $row = is_array($submitted[$i] ?? null) ? $submitted[$i] : [];

            $entries[$i] = [
                'type'             => self::text((string) ($row['type'] ?? '')),
                'rookie'           => self::text((string) ($row['rookie'] ?? '')),
                'member_number'    => self::text((string) ($row['member_number'] ?? ''), 160),
                'member_name'      => self::text((string) ($row['member_name'] ?? '')),
                'new_title'        => self::text((string) ($row['new_title'] ?? '')),
                'previous_title'   => self::text((string) ($row['previous_title'] ?? '')),
                'wait_list'        => self::text((string) ($row['wait_list'] ?? '')),
                'remove_reason'    => self::text((string) ($row['remove_reason'] ?? '')),
                'new_subcommittee' => self::text((string) ($row['new_subcommittee'] ?? '')),
                'sponsor'          => self::text((string) ($row['sponsor'] ?? '')),
            ];
        }

        return $entries;
    }

    /**
     * How many rows to draw: five, or as many as are already filled in, or
     * five more than last time if the button was pressed — never more than
     * the form has, and never fewer than five.
     *
     * @param array<string, mixed> $input
     * @param array<int, array<string, string>> $entries
     */
    private static function visibleRows(array $input, array $entries): int
    {
        $filled = 0;
        foreach ($entries as $index => $entry) {
            foreach ($entry as $value) {
                if ($value !== '') {
                    $filled = $index + 1;

                    break;
                }
            }
        }

        $visible = max(self::VISIBLE_ROWS, $filled, (int) ($input['visible'] ?? 0));

        if (($input['action'] ?? '') === 'rows') {
            $visible += self::VISIBLE_STEP;
        }

        return (int) min(RosterChangeForm::ROWS, $visible);
    }

    /**
     * A value that must be one of a fixed list, or nothing at all.
     *
     * Compared as STRINGS on both sides: what arrives is always a string,
     * and a list keyed by numbers (REMOVE_REASONS) hands its keys back as
     * ints, which a strict in_array() against "4" would never match. Strict
     * rather than loose, still — `0 == "anything"` is the other way this
     * goes wrong.
     *
     * @param array<int, int|string> $allowed
     */
    private static function oneOf(string $value, array $allowed): string
    {
        return in_array($value, array_map('strval', $allowed), true) ? $value : '';
    }

    /**
     * Free text on its way to a cell: collapsed, trimmed and bounded.
     *
     * The bound is the narrowest of the columns it can land in rather than
     * the format's 32,767: a title is a title, and a paragraph pasted into
     * one produces a form that prints as a grey smear.
     */
    private static function text(string $value, int $limit = 120): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) : $value;
    }

    /** The submitted date as `YYYY-MM-DD`, defaulting to today in Houston. */
    private static function date(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $value) {
                return $value;
            }
        }

        return (new DateTimeImmutable('now', new \DateTimeZone('America/Chicago')))->format('Y-m-d');
    }

    /**
     * `YYYY-MM-DD` as `M/D/YYYY`, which is what the cell's own number format
     * would render and what everybody in Houston reads.
     *
     * Written as a STRING rather than as a date serial, deliberately: this
     * application has no numeric cell type (`FormSheet`), because that is
     * what keeps a member number from becoming 1234567.0. A string that
     * already reads the way the format would render it costs nothing and
     * keeps that rule whole.
     */
    private static function american(string $isoDate): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);

        return $parsed instanceof DateTimeImmutable ? $parsed->format('n/j/Y') : '';
    }

    /**
     * The show year the form is for — the active one, which is the year an
     * officer is working. It goes in the title bar, so a form produced in
     * 2028 says RODEO 2028.
     */
    private function showYearLabel(): string
    {
        $label = $this->pdo
            ->query('SELECT label FROM show_year ORDER BY is_active DESC, label DESC LIMIT 1')
            ->fetchColumn();

        return is_string($label) ? $label : '';
    }
}
