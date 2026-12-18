<?php

declare(strict_types=1);

/**
 * Phase 15 (spec-v2 §25): seven requirements in two groups, and the rule
 * that a requirement counts once Rodeo Houston reports it for anyone.
 *
 * The pure half — MetricGroup, Scoring built with of(), the chip and the
 * group cell, the import's header constants and the whitelist that lets
 * `open=` travel. The half that reads a database is beside the screens it
 * proves: tests/status_test.php (the filter), tests/import_test.php (the
 * Code of Conduct column), tests/committee_test.php (the two-row header).
 */

require_once __DIR__ . '/../app/bootstrap.php';

use Rerm\Import\HeaderMap;
use Rerm\Roster\Metric;
use Rerm\Roster\MetricGroup;
use Rerm\Roster\MetricStatus;
use Rerm\Roster\Scoring;
use Rerm\View;

/** @return array<string, MetricStatus> every scored metric at one status */
function cp_statuses(MetricStatus $status, array $except = []): array
{
    $statuses = [];
    foreach (Metric::scored() as $metric) {
        $statuses[$metric->value] = $except[$metric->value] ?? $status;
    }

    return $statuses;
}

// ---------------------------------------------------------------------------
// The groups
// ---------------------------------------------------------------------------

test('the two groups hold the seven between them, four and three, in the order the screens show', function (): void {
    assertSame(
        ['hlsr_dues', 'committee_dues', 'indemnity', 'background_check'],
        array_map(static fn (Metric $m): string => $m->value, MetricGroup::Primary->metrics())
    );
    assertSame(
        ['legal_name_verified', 'code_of_conduct', 'handbook_acknowledged'],
        array_map(static fn (Metric $m): string => $m->value, MetricGroup::Other->metrics())
    );
    assertSame(
        array_merge(MetricGroup::Primary->metrics(), MetricGroup::Other->metrics()),
        Metric::scored(),
        'scored() is the Primary group then the Other group'
    );

    // Every scored metric has exactly one group; the unscored one has none.
    foreach (Metric::scored() as $metric) {
        assertTrue($metric->group() instanceof MetricGroup, "{$metric->value} has a group");
    }
    assertSame(null, Metric::HarassmentTraining->group());

    // The owner's words, spelled once.
    assertSame('Primary Compliance Items', MetricGroup::Primary->label());
    assertSame('Other Compliance Items', MetricGroup::Other->label());
    assertSame('Primary', MetricGroup::Primary->shortLabel());
    assertSame('Other', MetricGroup::Other->shortLabel());
});

test('every scored metric has three spellings, each short enough for where it goes', function (): void {
    foreach (Metric::scored() as $metric) {
        assertTrue($metric->label() !== '' && $metric->shortLabel() !== '' && $metric->abbr() !== '');
        // A chip's word shares a 360px card line with two others.
        assertTrue(mb_strlen($metric->abbr()) <= 8, "{$metric->value} abbr '{$metric->abbr()}' is too long for a chip");
        // A filter button or a table header.
        assertTrue(mb_strlen($metric->shortLabel()) <= 10, "{$metric->value} shortLabel is too long for a button");
    }
    assertSame('Legal Name Verified', Metric::LegalNameVerified->label());
    assertSame('Code of Conduct', Metric::CodeOfConduct->label());
    assertSame('Handbook Acknowledged', Metric::HandbookAcknowledged->label());
});

// ---------------------------------------------------------------------------
// Scoring: which requirements count
// ---------------------------------------------------------------------------

test('Scoring::of keeps scored metrics in display order, drops the unscored, and falls back to all seven', function (): void {
    $some = Scoring::of([Metric::CodeOfConduct, Metric::HlsrDues, Metric::HarassmentTraining]);
    assertSame(['hlsr_dues', 'code_of_conduct'], array_map(static fn (Metric $m): string => $m->value, $some->metrics()));
    assertSame(2, $some->count());
    assertTrue($some->has(Metric::HlsrDues) && !$some->has(Metric::Indemnity));
    assertTrue(!$some->has(Metric::HarassmentTraining), 'the unscored metric is never in effect');

    assertSame(
        ['committee_dues', 'indemnity', 'background_check', 'legal_name_verified', 'handbook_acknowledged'],
        array_map(static fn (Metric $m): string => $m->value, $some->missing())
    );

    // Before the first import nothing is reported, and the honest reading is
    // the old one: every requirement counts.
    assertSame(7, Scoring::of([])->count());
    assertSame(7, Scoring::of([Metric::HarassmentTraining])->count());
    assertSame(Metric::scored(), Scoring::all()->metrics());
    assertSame([], Scoring::all()->missing());
});

test('inGroup is the in-effect slice of one group', function (): void {
    $six = Scoring::of(array_filter(Metric::scored(), static fn (Metric $m): bool => $m !== Metric::HandbookAcknowledged));
    assertSame(MetricGroup::Primary->metrics(), $six->inGroup(MetricGroup::Primary));
    assertSame([Metric::LegalNameVerified, Metric::CodeOfConduct], $six->inGroup(MetricGroup::Other));
    assertSame([], Scoring::of(MetricGroup::Primary->metrics())->inGroup(MetricGroup::Other));
});

test('fully is every requirement in effect Complete — and a group with nothing in effect is never fully', function (): void {
    $six = Scoring::of(array_filter(Metric::scored(), static fn (Metric $m): bool => $m !== Metric::HandbookAcknowledged));

    // Complete on the six that count, unknown on the one that does not.
    $sixDone = cp_statuses(MetricStatus::Complete, ['handbook_acknowledged' => MetricStatus::NotReported]);
    assertTrue($six->fully($sixDone), 'the handbook does not hold anyone back until HLSR reports it');
    assertTrue(!Scoring::all()->fully($sixDone), 'with all seven in effect the same member is one short');
    assertSame(6, $six->complete($sixDone));
    assertSame(6, Scoring::all()->complete($sixDone));

    // A missing entry is not Complete.
    $noEntry = $sixDone;
    unset($noEntry['indemnity']);
    assertTrue(!$six->fully($noEntry));
    assertSame(5, $six->complete($noEntry));

    // Per group.
    $primaryOnly = cp_statuses(MetricStatus::Outstanding, [
        'hlsr_dues' => MetricStatus::Complete, 'committee_dues' => MetricStatus::Complete,
        'indemnity' => MetricStatus::Complete, 'background_check' => MetricStatus::Complete,
    ]);
    assertTrue($six->fully($primaryOnly, MetricGroup::Primary));
    assertTrue(!$six->fully($primaryOnly, MetricGroup::Other));
    assertTrue(!$six->fully($primaryOnly));

    // Nothing in effect in the group: false, not vacuously true.
    $four = Scoring::of(MetricGroup::Primary->metrics());
    assertTrue(!$four->fully(cp_statuses(MetricStatus::Complete), MetricGroup::Other), 'nobody is complete on a group nobody is reported on');
    assertTrue($four->fully(cp_statuses(MetricStatus::Complete)), 'and the whole is the four that count');
});

test('open is everything but Complete among the requirements in effect — Not reported included', function (): void {
    $six = Scoring::of(array_filter(Metric::scored(), static fn (Metric $m): bool => $m !== Metric::HandbookAcknowledged));

    $statuses = cp_statuses(MetricStatus::Complete, [
        'committee_dues'      => MetricStatus::InProgress,
        'legal_name_verified' => MetricStatus::NotReported,
        'code_of_conduct'     => MetricStatus::Reported,
        // Open on the handbook too, but it is not in effect.
        'handbook_acknowledged' => MetricStatus::Outstanding,
    ]);
    assertSame(
        ['committee_dues', 'legal_name_verified', 'code_of_conduct'],
        array_map(static fn (Metric $m): string => $m->value, $six->open($statuses))
    );
    assertSame([Metric::CommitteeDues], $six->open($statuses, MetricGroup::Primary));
    assertSame([Metric::LegalNameVerified, Metric::CodeOfConduct], $six->open($statuses, MetricGroup::Other));
    assertSame([], $six->open(cp_statuses(MetricStatus::Complete)));
});

test('the phrase says how many count, and that HLSR decides, in plain words', function (): void {
    assertSame('all seven requirements', Scoring::all()->phrase());
    assertSame('all four requirements', Scoring::all()->phrase(MetricGroup::Primary));
    assertSame('all three requirements', Scoring::all()->phrase(MetricGroup::Other));

    $six = Scoring::of(array_filter(Metric::scored(), static fn (Metric $m): bool => $m !== Metric::HandbookAcknowledged));
    assertSame('all six requirements Rodeo Houston reports', $six->phrase());
    assertSame('all four requirements', $six->phrase(MetricGroup::Primary), 'a group with nothing missing says nothing about HLSR');
    assertSame('both requirements Rodeo Houston reports', $six->phrase(MetricGroup::Other));

    $four = Scoring::of(MetricGroup::Primary->metrics());
    assertSame('none of its requirements yet reported', $four->phrase(MetricGroup::Other));
    $five = Scoring::of(array_merge(MetricGroup::Primary->metrics(), [Metric::LegalNameVerified]));
    assertSame('its one reported requirement', $five->phrase(MetricGroup::Other));
});

// ---------------------------------------------------------------------------
// The chip and the group cell
// ---------------------------------------------------------------------------

test('a metric chip names the requirement in its shortest form, and the full name rides in the title', function (): void {
    $chip = View::metricChip(Metric::BackgroundCheck, MetricStatus::InProgress);
    assertTrue(str_contains($chip, '<b class="mk">BG Chk</b> Handling'), 'abbreviation, then the chip word');
    assertTrue(str_contains($chip, 'title="Background Check — Member Handling"'), 'the full name and the full word');
    assertTrue(str_contains($chip, 'class="chip ' . MetricStatus::InProgress->chipClass() . '"'));

    // A filled chip wraps its word so the outline/fill CSS can read it; an
    // outlined one does not.
    assertTrue(str_contains($chip, '<span class="chip-word"><b class="mk">BG Chk</b> Handling</span>'));
    $complete = View::metricChip(Metric::HlsrDues, MetricStatus::Complete);
    assertTrue(str_contains($complete, '"><b class="mk">HLSR</b> Complete</span>'));
    assertTrue(!str_contains($complete, 'chip-word'));

    // Escaped: the abbreviation is e()'d like every rendered value.
    assertTrue(!str_contains(View::metricChip(Metric::LegalNameVerified, MetricStatus::Outstanding), '<b class="mk">Legal Name</b>'),
        'abbr(), not shortLabel(), inside a chip');
});

test('a group cell lists only the OPEN requirements of the group, or says All complete, or says not reported yet', function (): void {
    $six = Scoring::of(array_filter(Metric::scored(), static fn (Metric $m): bool => $m !== Metric::HandbookAcknowledged));

    $statuses = cp_statuses(MetricStatus::Complete, [
        'committee_dues'        => MetricStatus::Outstanding,
        'indemnity'             => MetricStatus::Reported,
        'code_of_conduct'       => MetricStatus::NotReported,
        'handbook_acknowledged' => MetricStatus::Outstanding,
    ]);

    $primary = View::groupCell($statuses, MetricGroup::Primary, $six);
    assertSame(2, substr_count($primary, '<span class="chip '), 'two open of four: two chips');
    assertTrue(str_contains($primary, '<b class="mk">Cmte</b> Open'));
    assertTrue(str_contains($primary, '<b class="mk">Indem</b> Reported'));
    assertTrue(!str_contains($primary, 'HLSR'), 'a Complete requirement is implied, not listed');
    assertTrue(strpos($primary, 'Cmte') < strpos($primary, 'Indem'), 'in display order');

    $other = View::groupCell($statuses, MetricGroup::Other, $six);
    assertSame(1, substr_count($other, '<span class="chip '), 'the handbook is open but not in effect: one chip, not two');
    assertTrue(str_contains($other, '<b class="mk">Conduct</b> Not reported'));
    assertTrue(!str_contains($other, 'Handbook'));

    $done = View::groupCell(cp_statuses(MetricStatus::Complete), MetricGroup::Primary, $six);
    assertSame('<span class="chip chip-ok" title="Primary Compliance Items: all 4 complete">All complete</span>', $done);

    // A member with no row at all on an in-effect requirement is open on it.
    $none = View::groupCell([], MetricGroup::Other, $six);
    assertSame(2, substr_count($none, '<span class="chip chip-muted"'));
    assertTrue(str_contains($none, '<b class="mk">Legal</b> Not reported') && str_contains($none, '<b class="mk">Conduct</b> Not reported'));

    // Nothing in effect in the group: not a claim of completion.
    $four = Scoring::of(MetricGroup::Primary->metrics());
    assertSame('<span class="why">not reported yet</span>', View::groupCell(cp_statuses(MetricStatus::Complete), MetricGroup::Other, $four));
});

// ---------------------------------------------------------------------------
// The import's headers, and the way the filter travels
// ---------------------------------------------------------------------------

test('the import knows the two new columns by name, in the export\'s order, and exports them', function (): void {
    assertSame('Code of Conduct', HeaderMap::CODE_OF_CONDUCT, 'as the 2026-27 export spells it');
    assertSame('Handbook Acknowledged', HeaderMap::HANDBOOK_ACKNOWLEDGED, 'a guess until HLSR ships the column — OI-15');
    assertSame('Legal Name Verified', HeaderMap::LEGAL_NAME_VERIFIED);

    $known = HeaderMap::KNOWN;
    $i     = array_search(HeaderMap::INDEMNITY, $known, true);
    assertTrue($i !== false);
    // Code of Conduct sits between Indemnity and Background Check Completed
    // in the real file; Handbook is slotted beside it for when it arrives.
    assertSame(HeaderMap::CODE_OF_CONDUCT, $known[$i + 1]);
    assertSame(HeaderMap::HANDBOOK_ACKNOWLEDGED, $known[$i + 2]);
    assertSame(HeaderMap::BACKGROUND_CHECK, $known[$i + 3]);

    foreach ([HeaderMap::LEGAL_NAME_VERIFIED, HeaderMap::CODE_OF_CONDUCT, HeaderMap::HANDBOOK_ACKNOWLEDGED] as $header) {
        assertTrue(in_array($header, HeaderMap::EXPORTED, true), "{$header} goes back out");
    }

    // Neither new column is required: a file without them imports, as the
    // 2025-26 file did and as the current one does without Handbook.
    foreach ([HeaderMap::CODE_OF_CONDUCT, HeaderMap::HANDBOOK_ACKNOWLEDGED] as $header) {
        assertTrue(!in_array($header, HeaderMap::REQUIRED, true), "{$header} is optional");
    }
});

test('the dashboard return whitelist lets open= travel as a metric or a group, and nothing else', function (): void {
    $source = (string) file_get_contents(__DIR__ . '/../public/index.php');
    assertSame(1, preg_match(
        '/function dashboard_return_query\(array \$input\): string\s*\{(.*?)\n\}/s',
        $source,
        $matches
    ));
    assertTrue(str_contains($matches[1], "'open'"), 'the filter is in the whitelist');
    assertTrue(str_contains($matches[1], 'Metric::scored()'), 'as the enum spells the metrics');
    assertTrue(str_contains($matches[1], 'MetricGroup::cases()'), 'and the groups');
});

test('the dashboard draws the filter buttons OUTSIDE the fold, one per requirement in effect, and the group bands inside it', function (): void {
    $view = (string) file_get_contents(__DIR__ . '/../app/views/dashboard.php');

    $fold    = strpos($view, '<div class="folded">');
    $filters = strpos($view, '<nav class="toggle filters"');
    $list    = strpos($view, '<h2 id="list">');
    assertTrue($fold !== false && $filters !== false && $list !== false);
    assertTrue($fold < $filters && $filters < $list, 'cards, then the buttons, then the list');
    assertTrue(strrpos(substr($view, 0, $filters), '</div>') > strrpos(substr($view, 0, $filters), '<div class="folded">'),
        'the fold closes before the buttons: they are how the list is worked on a phone');

    // The buttons are the requirements in effect — Scoring's list — and
    // the one that means "any".
    $nav = substr($view, $filters, $list - $filters);
    assertTrue(str_contains($nav, 'foreach ($scoring->metrics() as $metric)'));
    assertTrue(str_contains($nav, "\$href(['open' => \$metric->value])"));
    assertTrue(str_contains($nav, "\$href(['open' => null])"));
    assertTrue(str_contains($nav, 'Any requirement'));
    assertTrue(str_contains($nav, 'aria-current="page"'));

    // Two bands, by the enum.
    assertTrue(str_contains($view, 'foreach (MetricGroup::cases() as $group)'));
    assertSame(1, substr_count($view, '<section class="group"'));
    assertTrue(str_contains($view, '<div class="mcard off">'), 'a requirement not yet reported keeps a muted card');
});

test('every list that showed four chips shows two group cells, from one function', function (): void {
    foreach (['dashboard', 'roster', 'assign'] as $view) {
        $source = (string) file_get_contents(__DIR__ . '/../app/views/' . $view . '.php');
        assertSame(1, substr_count($source, 'View::groupCell($row'), "{$view} draws its group cells through the one function");
        assertTrue(str_contains($source, 'foreach (MetricGroup::cases() as $group)'), "{$view} draws one cell per group, by the enum");
        assertTrue(str_contains($source, 'View::groupCell($row[\'statuses\'], $group, $scoring)'), "{$view} hands Scoring in, so the cell and the figures agree");
        assertTrue(!str_contains($source, 'foreach (Metric::scored() as $metric)'), "{$view} no longer draws a chip per scored metric");
    }

    // The member card lists every requirement, by group, with the same chip.
    $member = (string) file_get_contents(__DIR__ . '/../app/views/member.php');
    assertTrue(str_contains($member, 'View::metricChip('));
    assertTrue(str_contains($member, 'foreach (MetricGroup::cases() as $group)'));
    assertTrue(str_contains($member, 'not in the roster Rodeo Houston sends yet'));
});
