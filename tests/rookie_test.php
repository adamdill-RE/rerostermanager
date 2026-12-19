<?php

declare(strict_types=1);

/**
 * Phase 15.1 (spec-v2 §26): the Rookie word on every list, the row mark,
 * and the headcount tile — the pure half. The database-backed half sits
 * beside the screens it proves: tests/status_test.php, tests/roster_test.php
 * and tests/committee_test.php.
 */

require_once __DIR__ . '/../app/bootstrap.php';

use Rerm\Auth\TitleMap;
use Rerm\Roster\Headcount;
use Rerm\View;

test('a member\'s title reads ", Rookie" after it when the export says so, and never otherwise', function (): void {
    assertSame('Committee Member', View::memberTitle('Committee Member', false));
    assertSame('Committee Member, <span class="rk">Rookie</span>', View::memberTitle('Committee Member', true));
    assertSame('Captain, <span class="rk">Rookie</span>', View::memberTitle(' Captain ', true), 'trimmed, like every imported string');
    assertSame('<span class="rk">Rookie</span>', View::memberTitle('', true), 'a blank title and the flag read Rookie alone');
    assertSame('', View::memberTitle('', false));

    // Escaped: the title is Rodeo Houston's text.
    assertSame('A &amp; B, <span class="rk">Rookie</span>', View::memberTitle('A & B', true));
});

test('the headcount tile prints four figures in order, links only a figure that has a filter and a count', function (): void {
    $counts = ['members' => 1234, 'officers' => 3, 'rookies' => 0, 'lifetime' => 2];
    $plain  = View::headcount($counts);
    assertTrue(str_starts_with($plain, '<div class="headcount" role="group" aria-label="Who is in this view">'));
    assertSame(1, preg_match('/<b>1,234<\/b> <span>Members<\/span>.*<b>3<\/b> <span>Officers<\/span>.*<b>0<\/b> <span>Rookies<\/span>.*<b>2<\/b> <span>Lifetime<\/span>/s', $plain));
    assertTrue(!str_contains($plain, '<a '), 'no links without hrefs');
    assertSame(4, substr_count($plain, '<div class="hc" title="'), 'each figure says what it counts');

    $linked = View::headcount($counts, ['rookies' => '/x?rookie=yes', 'members' => '/x']);
    assertTrue(str_contains($linked, '<a href="/x"><b>1,234</b> <span>Members</span></a>'));
    assertTrue(!str_contains($linked, 'rookie=yes'), 'a figure of nought links nowhere: there is nobody to land on');

    $some = View::headcount(['members' => 5, 'officers' => 1, 'rookies' => 2, 'lifetime' => 0], ['rookies' => '/x?rookie=yes&amp;a=b']);
    assertTrue(str_contains($some, '<a href="/x?rookie=yes&amp;amp;a=b"><b>2</b>'), 'the href is escaped like every attribute');
});

test('officers are Assistant Captain and above by title level, and Lifetime is the export\'s three titles', function (): void {
    assertSame(['officer', 'senior_officer', 'executive_officer', 'admin'], Headcount::OFFICER_LEVELS);
    assertSame(['Lifetime Committeemen', 'Lifetime Vice Presidents', 'Lifetime Director'], TitleMap::LIFETIME);
    foreach (TitleMap::LIFETIME as $title) {
        assertSame('member', TitleMap::MAP[$title], "{$title} is a Member title with no login");
    }
    foreach (['Captain', 'Assistant Captain'] as $title) {
        assertSame('officer', TitleMap::MAP[$title]);
    }
    assertSame(['members', 'officers', 'rookies', 'lifetime'], array_keys(Headcount::labels()));

    // The query names the four figures and nothing else, over alias m.
    $source = (string) file_get_contents(__DIR__ . '/../app/src/Roster/Headcount.php');
    assertTrue(str_contains($source, 'COUNT(*) AS members'));
    assertTrue(str_contains($source, 'm.title_level IN ('));
    assertTrue(str_contains($source, 'SUM(m.is_rookie = 1)'));
    assertTrue(str_contains($source, 'm.title IN ('));
    assertTrue(!str_contains($source, 'INSERT') && !str_contains($source, 'UPDATE') && !str_contains($source, 'DELETE'), 'a pure read');
});

test('every list prints the title through memberTitle, the two rosters mark the row, and the CSS marks it with a word beside it', function (): void {
    foreach (['dashboard', 'roster', 'assign', 'member', 'dropped', 'lookup'] as $view) {
        $source = (string) file_get_contents(__DIR__ . '/../app/views/' . $view . '.php');
        assertTrue(str_contains($source, 'View::memberTitle('), "{$view} prints the title through the one helper");
    }
    foreach (['dashboard', 'roster'] as $view) {
        $source = (string) file_get_contents(__DIR__ . '/../app/views/' . $view . '.php');
        assertTrue(str_contains($source, "\$row['is_rookie'] ? ' rookie' : ''"), "{$view} marks the row");
        assertTrue(str_contains($source, 'View::headcount('), "{$view} draws the tile");
    }

    $css = (string) file_get_contents(__DIR__ . '/../app/views/layout.php');
    assertTrue(str_contains($css, '.roster tbody.member.rookie > tr.entry > td:first-child { box-shadow: inset 4px 0 0 var(--rodeo-orange); }'),
        'the mark is a rule of the accent colour, never white text on it');
    assertTrue(str_contains($css, '.rk { font-weight: 700; color: var(--action-orange); }'), 'the word is in Action Orange, which text may wear');
    assertTrue(str_contains($css, '.headcount {'));
    assertTrue(str_contains($css, 'grid-template-columns: repeat(4, 1fr);'), 'four across at every width');
});

test('the dashboard return whitelist lets rookie=yes travel and nothing else for it', function (): void {
    $source = (string) file_get_contents(__DIR__ . '/../public/index.php');
    assertSame(1, preg_match('/function dashboard_return_query\(array \$input\): string\s*\{(.*?)\n\}/s', $source, $m));
    assertTrue(str_contains($m[1], "'rookie'   => ['yes']"));
});
