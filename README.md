# Rodeo Express — Roster Management (RERM)

Tracks the ~1,950 members of the Rodeo Express Committee against four
compliance metrics — HLSR dues, committee dues, background check, indemnity —
and gives every officer a scoped, phone-first list of the people they are
responsible for chasing.

Server-rendered PHP 8.2 and MySQL 8.0. No build step, no Composer, deployed by
file copy.

| Document | What it is |
| --- | --- |
| **`CLAUDE.md`** | Constraints, topology, access model and the phase plan. Start here. |
| **`docs/spec-v1.md`** | Authoritative screen-by-screen specification for v1. Closed — the record of what was decided and why. |
| **`docs/spec-v2.md`** | v2, from Create Forms on. Cross-references v1 rather than editing it. |
| **`docs/data-findings.md`** | What the real Rodeo Houston export contains. Read before writing import or permission code. |
| **`docs/hosting.md`** | The measured server environment. |

## Where this build stands

### For the next session

This branch is **1.15.1**: Phase 15.1, the rookie on every list and who is
in this view (`docs/spec-v2.md` §26) — the owner's next request, the same
week. **A rookie reads "Committee Member, Rookie"** on every list, through
one `View::memberTitle()`, and their row on the two rosters is marked with
a Rodeo Orange rule and a faint wash beside the word; the **Committee
Dashboard has a Rookies column** beside Members, within it, drilling to
`rookie=yes` on My Roster Status (a drill-down filter like
`contact=never`); and both rosters carry a **headcount tile** — Members,
Officers (Assistant Captain and above, by title level), Rookies, Lifetime
(the export's three Lifetime titles) — over exactly the people the list
shows, with Rookies linking to them where the screen has the filter.
`Rerm\Roster\Headcount` is the one query. No migration; `is_rookie` has
been imported since Phase 2 and nothing here writes. After Deploy HEAD
Commit: footer at 1.15.1, open View My Roster on a phone and find the
marked rows, then the Committee Dashboard's Rookies column and tap one.
Before it, `main` was **1.15.0**: Phase 15, seven requirements in two groups
(`docs/spec-v2.md` §25) — one request from the owner on the day the 2026-27
roster was imported. **The committee is now scored on seven requirements**:
the four it has always been chased on are the *Primary Compliance Items*,
and `Legal Name Verified`, the new `Code of Conduct` column and the
promised-but-not-delivered `Handbook Acknowledged` are the *Other
Compliance Items*. A requirement counts once Rodeo Houston reports it for
anyone (`Rerm\Roster\Scoring`), so the missing Handbook column holds
nobody back and every headline says in words how many count. My Roster
Status is one Fully Complete headline, a band per group with its own
figure and its cards, and **a row of buttons under the cards — one per
requirement in effect, with its outstanding count — that narrows the list
to the people open on it**; every list shows two cells, Primary and Other,
listing only what is open as chips that name their requirement (*Indem
Open*, *Conduct Handling*) or one *All complete*; the Committee Dashboard
has seven columns under a two-row header; the member card lists all
seven. One migration, `016_compliance_groups.sql`, to run **before** the
next import — it widens `member_metric.metric` by the three values, and
the import after it writes the new rows. After Deploy HEAD Commit: run the
migration, re-import the 2026-12-18 roster, read the footer at 1.15.0, open
My Roster Status on a phone and tap *Conduct*. Before it, `main` was
**1.14.10**: Phase 14.10, the member cells and the reason
that never arrived (`docs/spec-v2.md` §24) — three reports from a Division
Chairman after a round of real requests: an RCF with two names and no
member number, one with a number and no name, and a resignation whose
drop code "is not publishing" however often it was put back. The last is a
bug as old as Create Forms: `REMOVE_REASONS` is keyed by the numbers `1`
to `6`, PHP stores those keys as ints, and `RcfPage::oneOf()` compared the
posted `"4"` against them strictly, so **every removal's reason was blanked
on the way to the form and to the request since Phase 9**. It compares as
strings now, and a test posts all six. The first two were rows the screen
accepted and should not have: `RcfPage::problems()` now refuses, by row
and in words, on both grid screens, a filled row with neither member cell,
a bare name standing in `HLS&R no.` beside a name in `Member name`, and a
number the roster the caller can see does not answer with the name cell
blank (a dropped member, a purged one and one outside the caller's scope
all read the same). A name typed alone in either cell, and a number with a
name beside it, still go on as typed. No migration; nothing kept changes.
After Deploy HEAD Commit: the footer reading 1.14.10; then, as a Vice
Chairman through Sign In As, a removal with a reason and read the reason
on *Your requests*; then a row with a name in the number cell and read the
refusal. The requests already in the chain with no member or two names
stay as they are: their approver returns them with a note, and the officer
asks again. Before it, `main` was **1.14.9**: Phase 14.9, routed by an Admin
(`docs/spec-v2.md` §23) — one request from the owner. **An Admin can now
start RCF requests on somebody else's chain.** Create RCF Requests gains,
for an Admin only, a **Route to** select under Submit: the accounts in the
approval flow, grouped as *Yourself* (where the Admin is drawn in a chain),
*On the chain for* the sub-committee loaded above (the Vice Chairman
placed on that team, then her Division Vice Chairman, then the Division
Chairman — each option saying where it goes next) and *Elsewhere in the
flow*. Chosen, the rows are written pending with that account instead of
approved on the Admin's own submission, and from there the request goes up
that account's chain through the same Approve screen as any other; the
account is emailed with *routed them to you*, its Approve screen says
*routed to Erin Delta by an Admin*, the Admin stays the requester and may
withdraw it, and the audit verb is `route_rcf_entry`. Left blank, nothing
changes. `route_rcf_entries` is Admin / Everywhere, its own row (twenty-six
now), asked when the control is drawn and again at the write. No migration.
After Deploy HEAD Commit: the footer reading 1.14.9; then, as an Admin,
load a team on Create RCF Requests, read the Route to list, route one
request to its Vice Chairman, and through Sign In As approve it as her and
watch it reach her Division Vice Chairman. Three judgment calls are the
owner's to overturn (§23.6): a chain that leads back to the Admin ends with
the account before them rather than returning for the Admin's approval; the
Admin, not the account routed to, is the requester; and Executive Officers
do not hold the capability yet. Before it, `main` was **1.14.8**: Phase 14.8,
the email log and the people a team is waiting for (`docs/spec-v2.md` §22)
— two requests from the owner.
**Every email the application tries to send is now logged**: the Mailer
writes one `email_log` row per attempt (`015_email_log.sql`, a migration to
run) with what prompted it, who it went to, and what became of it — sent,
filed, logged, blocked and by which interlock, refused, failed, or no
address on the roster — and an Admin reads it at **Email Log** under
Administer, on the Audit Log's capability, filtered by outcome, purpose,
date and recipient. Nothing about the interlocks moves and no body is kept.
And **a team's roster shows who is on the way to it**: on View My Roster and
My Roster Status, whenever the screen is a team view, every RCF *addition*
the roster has not yet answered — a kept form's line not yet landed, or a
request still in the chain — is drawn as a dashed, muted **ghost** row
under the list with the chip *Pending RCF*, the team, the title asked for
and where the form or request stands, counted on no card and in no total
(`Rerm\Roster\PendingAdditions`, one partial for both screens). After
Deploy HEAD Commit: `php bin/migrate.php`, then ask for a password reset
and read the row on Email Log; then, through Sign In As, open a Captain's
View My Roster for a team with an addition on a kept form and see the
ghost. Three judgment calls are the owner's to overturn (§22.4): a pending
*removal* does not mark the member's row; the log sits on `view_audit_log`
rather than a row of its own; and a division view draws no ghosts. Before
it, `main` was **1.14.7**, merged as
[#39](https://github.com/adamdill-RE/rerostermanager/pull/39): Phase 14.7,
the team on every line and four rules the paper form only implied
(`docs/spec-v2.md` §21) — five requests from the owner after a round of
real RCF requests. Every list of RCF lines
and requests now carries a **Team** column: what is on the form first (an
addition's destination, or the heading's team), the roster's team second
with *from the roster — not on the form* beside it, from one
`RcfTracking::teamFor()` and one `View::rcfTeam()`. An **addition** names
the team it joins in NEW SUB-COMMITTEE, filled in from a team heading and
required under a division one. A row that names no team anywhere, or a team
change with no destination, is held for a **second look** — a card above
the grid showing what the roster says, with a key for exactly those rows;
no script, a server round trip — before the form is downloaded or the
requests are written. INTERVIEW REQUIRED OR SPONSORED BY is a **Division
Vice Chairman's cell and above**, drawn disabled and dropped for everybody
else, decided off the title's breadth (`User` now carries the title). And
CHANGE/ADD TITLE is a **`<select>`** of every title on the roster plus the
export's known spellings, required on an addition and a title change,
refusing anything typed off the list by row. No migration; the byte-budget
test re-measured and its full-expansion ceiling moved (§21.5). **It was
merged, not deployed**: the next session's first act is cPanel's Deploy
HEAD Commit, the footer reading 1.14.7, and then — through Sign In As — a
division-headed request from a Division Vice Chairman, to see the second
look come back, confirm it, and read the Team column with its *from the
roster* note on the Division Chairman's Approve screen. Two judgment calls
in it are the owner's to overturn (§21.7): Coordinator and Ambassador may
sponsor, because "DVC and above" was read as the level above a Vice
Chairman (V2-39, one line in `RcfPage::maySponsor()`); and the title list
carries `TitleMap`'s spellings as well as the roster's current titles, so a
title nobody holds this week can still be appointed. Before it,
`main` was **1.14.6**: Phase 14.6, the menu on sign-in, the approver's
email and `Last, First` on the form (§20), and **1.14.5**: Phase 14.5, two
cells for one person and the top of the chain (§19). Before those, `main`
was **1.14.4**: Phase 14.4, the menu by the owner's groups and
the shell (`docs/spec-v2.md` §18). The menu is reordered into **RCFs, Dues
& Compliance, Team Functions, Administer**, with *Create RCF Requests*,
*Approve RCF Requests* and *Export Approved Requests to RCF Forms* retitled
on the menu and on their own screens, and *request* is the word everywhere
a person reads one — body copy, strip, flashes, refusals, audit verb labels
(routes, capabilities, tables and audit verb values keep *entry*). The
tiles are written once, in `Rerm\Menu`, and drawn twice: on the menu page
and in a new **drop-down** in the bar of every signed-in screen — a
`<details>`, no JavaScript, filtered by capability, the current screen
marked, two columns for an Admin. The bar is **one line on a phone** (it
was three to four, a quarter of the screen); the strip of working screens
stays at a desk; the brand is a link home. The audit behind it, done in a
real browser at both widths and both themes, also fixed the desktop
segmented toggles running the full page width, a 56px select beside every
48px desktop button (one `--control` token now), the bar wrapping on
narrow-column screens, and the member card's select overflowing a phone.
No migration. Before it, `main` was **1.14.3**: Phase 14.3, the download one tap nearer
(`docs/spec-v2.md` §17.4) — the first thing the owner noticed generating
as a Division Chairman was that the file was a page away. One generated
form now lands on its own page, every row of *Forms you have generated*
carries a Download button (the same logged POST the form's page makes),
and a consolidated form says *again* only once it has been downloaded.
§15.5's rule that Generate keeps rather than downloads is unchanged. No
migration. Before it, `main` was **1.14.2**: Phase 14.2, After the form —
the two housekeeping requests that followed testing Phase 14
(`docs/spec-v2.md` §17). Every list of RCF entries now carries **Rodeo Houston's answer**: a
generated entry reads *not yet in the roster* until an import records the
change it asked for, then **In the roster** with the import, derived from
`import_change` exactly as the form's page derives it; and one trail line
under the chip spells every hand the entry passed through. And a
**consolidated form can be voided** by the account that generated it or an
Admin, with a required note: the form and the entries it was cut from are
stamped, never deleted, and filtered out of every read — Track RCFs, every
entry list, the member card, Look Up Members — so a test run of the flow
disappears for everybody in the chain and is named only in the Audit Log.
**It needs a migration**: `014_rcf_void.sql`, guarded and run twice
against MariaDB 10.11 locally; until it is applied the entry screens say
so rather than failing. Before it, `main` was 1.14.1: Phase 14.1, Sign In
As — the tool the owner asked for to **test** Phase 14: an Admin runs their
session as another account, sees exactly what that account sees, walks the
approval flow as each person in it, and comes back from the bar on any
screen (`docs/spec-v2.md` §16). It needs no migration. Before that,
1.14.0: Phase 14, RCF Entries and the Approval Flow, merged as
[#30](https://github.com/adamdill-RE/rerostermanager/pull/30) —
the fourth feature to come from a real user and the first that is a
**workflow** rather than a screen: a Vice Chairman asks for one roster
change at a time, it goes up a chain of approvers an Admin has drawn, and
the account at the top of the chain cuts everything it approved into one or
more consolidated Roster Change Forms kept and tracked like every other
(`docs/spec-v2.md` §15).
The server carries whatever was last deployed with cPanel's **Deploy HEAD
Commit**; the footer of every screen and `/status` say which build that is.
**Phase 14 needs a migration**: `013_rcf_entries.sql` adds `rcf_approver`,
`rcf_entry` and `rcf_entry_step` and widens `rcf.source`; the four new
screens and Track RCFs say so with a sentence rather than a blank page
until it is applied — check with `php bin/migrate.php --status`, or
`/setup`, after the deploy. It was run twice against MariaDB 10.11 locally
and is a no-op the second time. **And it needs one Admin act before anybody
can use it**: on *Create Approval Flow*, draw who approves whom — until an
account has an approver or is marked top of the chain, its entries are
refused with a sentence, deliberately.

**What the eight RCF phases have left open**, in the order the owner is
likely to feel them (the reasoning is in each section's open-items table,
`docs/spec-v2.md` §15.7 through §21.7). Phases 14.1–14.7 were each one or
more requests from the owner after using the previous one, so the next is
most likely to arrive the same way; these are the ones already named:

- **V2-16, re-routing.** An entry waiting on an account that is later
  deactivated by an import, or removed from the flow, waits forever. The
  natural next write on *Create Approval Flow* is "move everything waiting
  on X to Y", audited; a list of stuck entries beside it.
- **V2-18 and V2-20, amend and resubmit.** An approver cannot fix a line
  before approving it, and a returned entry is retyped rather than copied
  back into the grid. The second is a GET with the row prefilled; the
  first needs a decision about keeping both versions. Phase 14.7's
  problems and second look make a returned-for-a-typo entry likelier, not
  rarer, so V2-20 has moved up.
- **V2-15, Captains.** The request said Vice Chairmen and above; widening
  `create_rcf_entries` to Officer is one line in `minimumLevel()` and the
  transcribed row, and the flow screen then lists Captains too (its floor
  is `ApprovalFlow::FLOOR`). The sponsor cell (§21.4) already excludes
  them, so nothing else changes.
- **V2-26, re-cutting.** Voiding a consolidated form does not restore its
  entries to approved, so a form generated with the wrong grouping is
  retyped. A *Regenerate* that voids and re-cuts in one transaction is
  the shape if it is asked for.
- **V2-39 and V2-38, the two 14.7 calls above** — who sponsors, and
  whether a title change on a team-headed form should also be asked "did
  you mean a team change?" (no, today: the question would land on nearly
  every request).
- **V2-35, telling the requester.** 14.6's email goes to the approver
  only; a returned entry and *In the roster* are read off the list. If a
  Vice Chairman asks, it is the same `ApprovalNotice` with a second
  message, behind the same interlocks.
- **A search over entries on Track RCFs**, so the member box there finds
  a request before it is a form. (The entries' "in the roster" once they
  are on one is Phase 14.2's, §17.1.)
- **A CSS tick counter** on the approvals and consolidate screens (the
  Assign pattern), so "Approve 11 ticked" reads the live count.

Done since they were first listed: V2-17 (an approver is told —
Phase 14.6's email), V2-28 (*request* everywhere a person reads — 14.4),
and the top-of-the-chain trap (14.5).

**How each phase was worked, and what to keep doing:** one branch per phase
restarted from `origin/main`; `php tests/run.php --strict` against a
reachable database (`RERM_DB_HOST`, `RERM_DB_NAME`, `RERM_DB_USER`,
`RERM_DB_PASS` — the docker database, or any MySQL 8 / MariaDB 10.11 with the
migrations applied); the three CI scripts locally before a commit
(`.github/check-no-pii.py`, `.github/check-deployment.py`,
`.github/check-mail-safety.php`); a PR against `main`; CI green on **both**
MySQL 8.0 and MariaDB 10.11; then the merge. In a cloud session with no
Docker daemon, `apt-get install mariadb-server`, `mysqld_safe --user=root &`,
create database `rerm` and user `rerm`/`rerm_dev`, export the four
`RERM_DB_*` variables (host `127.0.0.1`), run `php bin/migrate.php` twice,
and the whole suite runs in about two minutes — that is how 14.7 was
tested. A scratch script that calls a test file's fixture builder leaves
its rows behind unless it calls the teardown too, and every other file's
tests then fail on the count of divisions. Every phase bumps `app.version`
in `config/config.php` in the commit that closes it, adds a paragraph below
this one, a section to `docs/spec-v2.md`, and a row to `CLAUDE.md`'s phase
table. Tests are transcribed beside a generated fixture, never computed from
the code under test, and every new file's examples come from `example.com`
and `(555) 555-01xx` — the repository is public and the PII check fails the
build on anything else.

**What is next is a decision, not a backlog.** The candidates, all
documented and none started:

- **`docs/spec-v2.md` §11**, the open items. V2-11 (the Division
  Chairman's numbered form, generated from tracked lines) is half
  answered by Phase 14 — a consolidated form *is* the Division Chairman's
  one form, for requests made here — and what is left of it is the same
  cut over lines that arrived by upload (§14). The nearest to ready
  otherwise are V2-10 (a Vice Chairman seeing their Officers' forms), V2-3
  (which form follows the Roster Change Form — `/forms` is shaped for
  it), V2-7 and V2-8 (the team default and the Result column on View My
  Roster), and V2-6 (whether `import_change` is retained forever).
- **OI-12, multi-year contact history reporting.** The member card already
  shows every show year's contacts for one person (§9.1); what remains is the
  report across people, and `import_change` is the shape it should take.
- **`CLAUDE.md`'s 10.x row** — recruiting and retention automation — which
  has no design yet and should get a spec-v2 section before any code.

Whichever it is, the constraints that shaped the last three phases still
hold: no script, no framework, no build step, one template with two layouts
at 720px, every figure landing on exactly the people it counted, and nothing
that ever deletes a member or a contact.

**Phase 14.2 — After the form.** Testing Phase 14 raised two things at
once. The status an entry showed to everyone in the chain stopped at *On a
form*, though the form's own page already knew whether Rodeo Houston had
processed each line (§12.5); so `RcfEntries::shape()` now asks
`RcfTracking::landed()` about the line each generated entry became, every
list says *not yet in the roster* or **In the roster** with the import, the
green chip moved from "generated" to "HLSR processed it", and
`RcfEntries::trail()` spells the whole chain under it. And walking the
flow produces consolidated forms nobody meant to send, which a record that
never deletes kept for ever on every screen; so a consolidated form can be
**voided** — `RcfEntries::mayVoid()` (its generator or an Admin, holding
`generate_consolidated_rcf`, consolidated only) and `RcfEntries::void()`
(one transaction: `rcf.voided_at`, `rcf_entry.voided_at` on every entry
it was cut from, a `voided` step each, a required note, one
`void_consolidated_rcf` audit row). Every read in `RcfTracking` and
`RcfEntries` filters the stamp, both write paths included, so the form is
the same 404 as one the caller may not see. Migration `014_rcf_void.sql`.
Four open items in §17.4; the nearest to wanted is V2-26, re-cutting a
form generated with the wrong grouping without retyping it.

**Phase 14.1 — Sign In As.** Phase 14 could not be tested by one person:
a chain is three accounts, and "does the Division Chairman see the entry"
meant three people signing in. So **Sign In As** (`/sign-in-as`, Admin,
its own `sign_in_as` capability, on the menu under *Administer*) lists
every active, non-Admin account with its level, its team and — the reason
for the screen — where its RCF entries go, read from the same table
*Create Approval Flow* draws; one button per row and the session runs
**as that account**. Nothing is faked: `Rerm\Auth\Auth::currentUser()`
returns the account, built by the same loader as a real login, so its
scope, its tiles and its refusals are exactly the person's; the Admin is
`accountHolder()`, the bar on every screen says *Signed in as* and carries
**Back to \<Admin\>** (`/sign-out-as`, signed-in only, because it is
pressed as somebody the capability would refuse). Five rules
(`docs/spec-v2.md` §16.3): the holder's level is re-read on **every**
request before the session's key is honoured, so a revoked Admin falls out
of the other account's shoes at once; never another Admin, never a
deactivated account, never yourself, each a sentence; the `sign_in_as` /
`sign_out_as` pair is written as the Admin and every audit row in between
carries `acting_admin_user_id` beside the account's id; `/password` is
refused while acting and the forced first change does not pin the Admin;
and no screen asks whether it is being acted through. The menu reads the
flash now, so the two notices land. No migration.

**Phase 14 — RCF Entries and the Approval Flow.** Create Forms is one
officer producing one form and emailing it on; what a Division Chairman
actually does is receive several Vice Chairmen's forms and send Rodeo
Houston **one numbered form of their own**, retyping the lines. So the unit
is now the **entry** — one line of a future form — and the form is produced
at the end from whatever reached the top of the chain. Four screens, four
capabilities (`docs/spec-v2.md` §15.2). **Create RCF Entries** (`/rcf-entries`,
Senior Officer and above, scoped) is the RCF's own grid — one partial,
`app/views/rcf-grid.php`, drawn by both screens from one `RcfPage::page()`
— with Submit in place of Download: every filled row becomes one entry
(`rcf_entry`, migration 013) carrying the ten cells and the sub-committee,
routed where the flow says this account's entries go, which the screen says
in a sentence first. **Create Approval Flow** (`/approval-flow`, Admin) is
who approves whom (`rcf_approver`, `Rerm\Forms\ApprovalFlow`): *approved by
X*, *top of the chain*, or *not set* — whose entries are refused with a
sentence rather than routed to a default; a loop is refused by name with
nothing written, and the chain reads beside each row in names. **Approve
RCF Entries** (`/rcf-approvals`) is what is waiting on the caller, oldest
first, every row ticked, with where each goes next: approve and it moves to
the approver's own approver or becomes approved with the caller as final
approver; return and it needs a note the requester reads. **Consolidate
RCFs** (`/rcf-consolidate`) is everything that ended with the caller's
approval, cut by division (the Division Chairman's bundle) or by team into
forms of twenty-five lines, shown before it is made; Generate keeps each
form through the same `RcfStore::store()` with `source = 'consolidated'`
and lists them, and nothing is downloaded there — the form's own page is
where every kept form is downloaded from. Every hand an entry passes
through is a `rcf_entry_step` row and its own audit verb; a withdrawal is
the requester's while it is pending; Track RCFs lists the entries not yet
on a form, and a form's page says which entries it was cut from. An entry
never writes the roster. Design, with the open items: `docs/spec-v2.md` §15.

**Phase 13 — Upload RCFs.** Track RCFs kept every form *this application*
made, and most of the forms in circulation were not made here: a Vice
Chairman fills in the Excel template by hand and emails it, the Division
Chairman numbers it and forwards it, the Admin is copied. For those forms
"did Rodeo Houston process it" was still an email search. **Upload RCFs**
at `/rcf-upload` (Admin, its own `upload_forms` capability so it can be
widened to other officers on purpose; the card is on Track RCFs too) takes
several `.xls` or `.xlsx` files at once and reads each one **by its
labels** (`Rerm\Forms\RcfReader`, pure): the row holding `MEMBER NAME` and
`HLS&R NO` is the header on whichever sheet carries it, the ten columns are
wherever their words sit, the lines are the numbered ones, and the header
cells are the ones after *Date:*, *Sub-Committee:*, *Name & Title…* and
*CHANGE FORM #*. What people type is read as they meant it — `s&t`, `Yes`,
`4) Member Resigned`, Excel's `1234567.0`, a real date cell — and **every
reshaping is reported**; a code that is none of the five is kept as typed
and flagged; a file that is not a form, or an empty one, is refused by
name. The upload is **two steps** like every other load (a kept form is a
record and nothing deletes one): the batch is staged (`Rerm\Forms\RcfUpload`,
migration 012's `rcf_upload_batch` / `rcf_upload_file`, swept after a day),
the preview shows each file with its header, its lines, every doubt and a
tick box — a file byte-identical to a kept form is refused, a form with the
same date and members as one already kept starts unticked — and **Keep**
writes the ticked ones through the same `RcfStore::store()` with `source =
'uploaded'`, the file name and sha256 (the file is kept nowhere), and the
Division Chairman's number on every line, one `upload_form` audit row per
form. Track RCFs gains the table the request asked for, **every change
requested, line by line** — RCF date, member, was, becomes, RCF #, and the
import in which HLSR fulfilled it, with what that import recorded — opening
on the lines not yet fulfilled; and "in the roster" is measured from an
**uploaded form's own date**, so a February form uploaded in October reads
as fulfilled by March's import. Design, with the assumptions stated:
`docs/spec-v2.md` §14.

**Phase 12 — Look Up Members.** An Admin gets lists of member numbers from
outside — Rodeo Houston writing back about a dozen people, a Division
Chairman's email naming eight, a spreadsheet column of forty — and answering
"where does each of these stand" meant one member at a time through Import
History, the member card and Track RCFs. **Look Up Members** at `/lookup`
(Admin, its own `look_up_members` capability, Everywhere) takes the list
however it arrived and answers it on one screen, **in the order given**.
`Rerm\Admin\MemberNumbers` reads it the way a person meant it — commas,
spaces, new lines, semicolons; quotes and brackets; Excel's `1234567.0`,
`1.234567E+6` and `1,234,567`; full-width digits from a phone; a number
typed without its leading zeros matched to the one member who has them —
and **reports every decision** above the table: what was found, what the
roster does not hold with a hint about its shape, what was read as what,
what was repeated, what was a word. Nothing is dropped silently and nothing
is guessed: a fourteen-digit run is never split. Each row is the member's
number, name (to the card, with the list as the way back), title, team,
division, **Roster** (on it, dropped by which import, or purged), **First
seen** with the creating import, **Last change** — every field the last
import that touched them changed, or *None since they appeared*, or *None
recorded* for a member who predates the record — and **RCFs** as a fold:
each form that named them, the day it was generated, who generated it,
what the line asked for, its RCF number, the two tracked dates and whether
the roster shows it, through `RcfTracking::forMembers()`. Nothing writes;
`Rerm\Admin\LookupPage` is four queries for the whole list, capped at
three hundred with the rest listed. The list is POSTed (a query string will
not carry it) and a GET with `numbers` answers too, so a short list is a
link. Design: `docs/spec-v2.md` §13.

**Phase 11 — Track RCFs.** The first feature to come from a real user: a
member rings to say nobody has asked them to pay their dues, and "was an RCF
ever submitted for them, and where did it stop" meant sorting through months
of email. Every Roster Change Form produced is now **kept as it was printed**
(`rcf`, `rcf_row`, migration 011, `Rerm\Forms\RcfStore`) and can be
**downloaded again** byte for byte however the roster has moved since. **Track
RCFs** at `/rcfs` opens with a search for a member across every form, then
the caller's own forms and — for an Executive Officer, through the new
`view_all_forms` capability — everyone else's with who made each, every form
a row of *n of m* fractions: numbered, to the Division Chairman, to Rosters,
in the roster. One form at `/rcf?id=` is its lines with three controls each,
**per line** because the Division Chairman bundles lines from several forms
into one numbered form of their own: the RCF number, the day it went to the
Division Chairman, the day it went to Rosters — with an **every-line row that
wins over the lines** and two **today** buttons that date only the lines not
yet dated, so the whole-form case is one tap. **"In the roster" is derived,
never typed**: read out of `import_change` at read time, the first import
after the form that says what the line asked for. The member card lists the
forms a person is on; Create Forms' "your last form" now ends in Track it;
every tracking change is one audit row with before and after; nothing
deletes a form. Design, with the feedback quoted: `docs/spec-v2.md` §12.

**Phase 10.5 — the rest of the review.** The seven "later" items from the
UX review of 10.2, closing it: none a script, a framework, a schema change or
a second layout. The one new reader is `Rerm\Roster\SinceImport`, which
answers **what the last import did for the people on a screen** — how many of
them Rodeo Houston's file moved to Y on each requirement, read out of Phase
10's `import_change` through whatever predicate the screen is already using,
so the `+3 since the import of 4 Sep` under a card describes exactly the
people the card counts. My Roster Status prints it in the banner and under
every card; the Committee Dashboard carries it as a **Newly met** column that
sorts. The **import forms are tidied**: the roster import's three modes are
one `fieldset` with the question as its legend and the team chooser under the
Team option it belongs to; the contact import puts the **form first**, folds
the column manual below it, and keeps the officer and the team chosen after a
discard. **Manage Teams** groups its ninety-six rows under their areas, with
`(No area)` last, and gains a find box on the roster's word rule over name,
area and division. **Import History** counts and pages its list of imports and
links a member's history to their card; the **Audit Log** answers a member
number with every row about that member or their account. On the **Roster
Change Form**, Enter now downloads rather than reloading the team — a hidden
first submit, off the tab order — and the codes are open on a desktop and a
fold on a phone. The **Status page** says mail off is fine (it is the shipped
state), names `/setup` before the shell command this host does not have, and
ends with a way into the application. Design: `docs/spec-v2.md` §10.

**Phase 10.4 — the member card, and the rest of the review.** The sixteen
"next" items from the UX review of 10.2, again none of them a script, a
framework or a second layout. The one new screen is the **member card** at
`/member` — the single-member screen spec-v1 §8.2 named and nothing ever
built: one person, narrow column, Call / Text / Email as the page's largest
targets, the four chips and the Result word, the **log-contact form open**
rather than one row at a time, this show year's contact history, and every
earlier year's under a fold (OI-12's deferred report, now a query). Every list
links a name to it, carrying that list's state as `back` so the way back keeps
the drill-down, the search and the page; and it opens **dropped members** too,
whose contact — "they say they have moved" — now lands in `contact_log`
through `ScopedQuery::contactable()`. The log form gains **one answer for
everything open** — a radio row that applies to every requirement the roster
still shows unmet, with the per-metric selects folded under it — and the Text
and Email links **start themselves** from two configurable templates, sent by
the officer's own phone and never by this application. The Committee
Dashboard prints the **share complete** beside each count and can sort a
requirement by it; the Assign chooser starts on the **most unassigned** and
every column sorts; the roster's team filter is **tick boxes**, not a
`<select multiple>`; the menu is **three groups by job** with a line under
each screen; every timestamp is one `<time>` helper; a **print stylesheet**
puts the table back and opens every fold; the app is **installable** from a
web manifest with its own icons; Designate's buttons are absent rather than
disabled; the import, the contact import, forgot, reset and setup all
**post-redirect-get**; Export and Create Forms say what you **last
downloaded**; and a skip link, `aria-sort`, `aria-current` and `scope` land
where they were missing. Design: `docs/spec-v2.md` §9.

**Phase 10.3 — the call loop, and the shell.** Fifteen changes from a UX
review of the build at 10.2, none of them a script, a framework, a schema
change or a second layout. On a phone, My Roster Status now **folds** its four
cards and its controls behind 56px labels below 720px, so the first screen is
the first call to make; the lede offers a skip to the list and says how many
**days the show year has to go**, from the end date that was in the table and
on no screen. Chips carry a **short word** — Open, Reported, Handling — with
the owner's full word as the title, so four of them fit one line of a card.
A **search finds "John Smith"**: `RosterPage::searchClause()` splits the term
into words and every word must land, and Designate Users and Import History
now search through the same clause rather than a copy. The **log-contact
sheet carries Call, Text and Email** inside it and opens on its first control,
so the dial happens from the sheet and the return lands on the form; every
write that changes one row **303s back anchored to that row**, marked. The
shell gains a **nav** of the four working screens, filtered by capability,
**Sign out** on every screen, **one notice component** with one vocabulary
inside the sticky bar with `role="status"`, a **link token** that meets 4.5:1
on Dust Light, and `color-scheme` so native controls draw dark in the dark
theme; the forced-password screen no longer offers a Menu link that loops,
and a password change is confirmed. The Committee Dashboard gains **All
teams**, every team in scope on one sortable page — the comparison spec 1.2
promised a Division Chairman — and Assign Officers and Flagged for Purge read
**"12 selected" live through a CSS counter**. Consequential actions are gated
by consequence: applying an import asks to be told the diff was read, Make
active and Re-open are a step with a card, and a purge types its word on a
second page that names the ticked members and keeps them if the word is
wrong. The export is **one form**, so the file can never disagree with the
boxes. And the refusal page says which of three things it means. Design:
`docs/spec-v2.md` §8; the review it came from is the ledger there.

**Phase 10.2 — find, and log where you found them.** Two things an officer
kept having to leave a screen to do. My Roster Status now carries View My
Roster's **search box** — name or member number, from three characters, the
same clause and the same floor from `Rerm\Roster\RosterPage` — so one member
can be found on the working list under either half of the My members / My
team toggle without paging through fifty rows. It narrows the same predicate
the four cards and the list share, so the cards above a searched list
describe exactly the people in it; the term rides on every link, on the team
picker and on the log-contact sheet's return state, so nothing about the view
is lost by using it. And View My Roster, the screen that could always find
somebody by name, gains **Log contact** on the row: the same sheet, rendered
once by `Rerm\View::logContactSheet()` for both screens, posting to the same
route and the same per-member permission check, and coming back to the row it
was opened from with the search, filter, sort and page intact. Design:
`docs/spec-v2.md` §7.

**Phase 10.1 — what the call produced.** My Roster Status now answers the
question an officer rings back to find out. Each row carries the member's
**imported title** — Rodeo Houston's word, never the level derived from it —
and a **Result** column saying what the last contact actually produced:
*Reported Complete*, *Member Handling*, *No commitment yet*, or the em dash of
somebody nobody has reached. It is derived from the four status chips beside
it and nothing else, so it cannot claim a commitment none of them shows; a
test walks all 2,592 combinations to prove it. Under each row a closed
expansion holds the show year's whole contact history, the same move View My
Roster makes, on the screen where the calls are made. Design and the byte
measurements behind what it leaves out: `docs/spec-v2.md` §6.

**Phase 9 — Create Forms, complete.** The phrase that survived the whole of v1
undefined now means something: Create Forms produces the committee's own
paperwork, filled in from the roster the officer can already see, and downloads
it as a spreadsheet. `/forms` is the menu; the first form on it is the **Roster
Change Form** at `/form-rcf` — additions, removals, title changes and team
changes for one sub-committee, up to twenty-five people, `.xlsx` out. Officer
and above, scoped like every other member read.

The requirement is fidelity, and it is asserted rather than eyeballed: a blank
form this application generates was diffed against the workbook Rodeo Houston
sends out, cell by cell — **558 cells, style id and value, zero differences**,
all sixty merged ranges and every column width and row height identical. The
style sheet ships as `app/templates/rcf/styles.xml`, byte for byte, **with the
feature property bag it points at** — two of its cell formats index into that
bag and resolve to `CellControl -> Checkbox`, which is how the ROOKIE and WAIT
LIST columns turn out to be Excel tick boxes rather than the `y/n` text their
older printed instructions still ask for. Ship the style sheet alone and Excel
repairs the file on open. Everything else is transcribed in
`Rerm\Forms\RosterChangeForm` and transcribed a second time in
`tests/forms_test.php`. Design: `docs/spec-v2.md`.

A filled-in form names members and carries their member numbers, so it is
handled exactly like the export — built outside the document root, unlinked as
soon as it is sent, logged with the actor, the sub-committee and the row count,
and downloaded by POST rather than by a link.

**Phase 2 — Import, complete.** `docs/spec-v1.md` §6 in full: three modes, a
staged preview with a row-by-row diff, thirteen kinds of warning and absence
flagging that never deletes anybody. A 1,954-row roster stages and applies in
about a second against a limit of thirty, and a second import of the same file
reports 1,954 unchanged and nothing created — which is the assertion that
proves the diff is honest.

It runs two ways, because this host has **no SSH and no cPanel Terminal**, so a
CLI-only importer is one production could not use:

- **`/import`**, guarded for now by `app.setup_key` — the only thing that can
  load a roster onto the live site. Phase 3 replaces that guard with
  `Capability::IMPORT_ROSTER`; the marker is in `public/index.php`.
- **`bin/import-roster.php`**, for local work against a real file.

There is a **second, separate import** for contact history — contacts made
before this application existed (`docs/spec-v1.md` §6.7). `/import-contacts`
and `bin/import-contacts.php`, its own tables, its own capability
(`import_contact_history`), its own audit verb. Separate because it writes
`contact_log`, which the roster import may never touch; it is the counterpart
to §6.6's boundary rather than a hole in it. Rows land on the date they really
happened, attributed to the officer who really made them, and loading the same
file twice writes them once.

Both are two steps with a diff in between, and neither writes to `member` until
a second, explicit act naming a batch id. The rule underneath all of it is
`docs/spec-v1.md` §6.6: **an import refreshes what Rodeo Houston knows and
never overwrites what we know.** Allowed User grants, scope overrides,
passwords, contact history, officer assignments, tracked progress and a team's
area all survive it — with one deliberate exception, a metric moving `N` to `Y`
clearing that metric's progress, which is written to `audit_log` rather than
happening quietly.

**Phase 1 — Schema, complete.** Every table in `docs/spec-v1.md` §5.2 exists as
`db/migrations/001_schema.sql`, with the divisions, the seeded `(No Division)`
placeholder and the first show year in `002`, and a master administrator that
**ships locked** in `003` — no password hash is committed, and none ever may be,
because this repository is public.

Alongside them: `Rerm\Migrator` and `bin/migrate.php` (`--status`, `--dry-run`,
and a checksum registry that refuses to run if an applied migration changed),
`Rerm\Database`, and the composition root the rest of the application hangs off
— `app/bootstrap.php`, `Rerm\Config`, `Rerm\App`. CI applies the migrations
twice on **both** MySQL 8.0 and MariaDB 10.11 and runs `tests/schema_test.php`
against each.

**Phase 0's front controller, retrofitted.** `public/index.php` was never
built, so a deployed `/rerm/` answered **403**: `.htaccess` sets
`DirectoryIndex index.php` and `Options -Indexes`, and a mount directory with
no `index.php` is a forbidden directory listing rather than an empty
application. It now serves a holding page, and `/status` — guarded by
`app.status_key` — reports PHP, the database connection, the migration state
and whether `var/` is writable, which is how a bad deploy gets diagnosed on a
host with no shell to hand.

Phases 3 to 8.7 — authentication and the capability matrix, View My Roster,
My Roster Status, Assign Officers, the Committee Dashboard, the Admin
screens, and the fit-and-finish sub-phases — are complete and are described
screen by screen in `docs/spec-v1.md`; the paragraphs above pick up from
Phase 9, where `docs/spec-v2.md` begins.

```sh
php bin/migrate.php --status      # what is applied, what is pending
php bin/migrate.php --dry-run     # what would run, without running it
php bin/migrate.php               # apply
php tests/run.php --strict        # what CI runs

php bin/import-roster.php roster.xls        # parse, diff, stage — writes nothing
php bin/import-roster.php --apply=<id>      # the step that writes
php bin/import-roster.php --dry-run f.xls   # parse, diff, keep nothing
php bin/import-roster.php --list            # what is staged, and until when

# Contacts made before the app existed (spec 6.7). Same two steps.
php bin/import-contacts.php --officer=<number> --team="Bus Ops Team A" f.csv
php bin/import-contacts.php --apply=<id>
php bin/import-contacts.php --template      # a CSV header row it understands
```

## Getting started

```sh
docker compose up -d
open http://localhost:8081/
```

The local environment mirrors the server deliberately. `public/` is mounted
inside the document root at `/rerm/`, `site/index.html` is mounted at the
document root itself, application code is mounted at a *sibling* of the
document root, and `docker/php/php.ini` reproduces production's limits — down
to leaving the unsafe session defaults unsafe, so code that relies on a safe
one fails here rather than on the server.

Ports are 8081 and 3308 rather than 8080 and 3307, because RESM's compose file
uses those and both are often up at once.

## Layout

| Path | What it is |
| --- | --- |
| `app/` | Application code. **Never web-accessible** — see below. |
| `app/src/` | Classes, autoloaded as `Rerm\…` (no Composer). |
| `bin/` | CLI entry points: migrations, import, admin password. |
| `config/` | `config.php` is committed; `config.local.php` holds credentials and is not. |
| `db/migrations/` | Numbered `.sql` files, applied once each in order. |
| `public/` | The `/rerm/` document root — the only directory that reaches the web server. |
| `site/` | **Exactly one file**, `index.html`, which lands at the domain root. |
| `docs/` | The spec, the data analysis, the measured hosting environment. |
| `tests/` | A small runner and the suite. |

## This app shares a domain with RESM

`reshiftmanager.com` hosts two applications and a landing page. Only one
repository may own each path:

| Path | Owner |
| --- | --- |
| `public_html/resm/` | the **reshiftmanager** repository |
| `public_html/rerm/` | **this** repository |
| `public_html/index.html` | **this** repository |

`DOCUMENT_ROOT` is `public_html` itself. Three rules follow, and breaking any
of them takes RESM down during a shift:

1. **No `.htaccess` at `public_html/`.** A root rewrite rule is evaluated for
   `/resm/` requests too. This is why the landing page is a static `index.html`
   with inline CSS — `DirectoryIndex` picks it up and it introduces no
   configuration at all. `site/` is checked in CI to contain only that file.
2. **No recursive copy or delete at document-root level** in `.cpanel.yml`.
   The landing page is copied as a single named file. CI greps for violations.
3. **Separate everything.** Database `reshiftmanager_rerm`, session cookie
   `RERMSESS` scoped to `/rerm/`, env prefix `RERM_`. The two apps must be able
   to fail independently.

### Why `app/` sits outside the document root

Everything under `public_html` is reachable by URL, including anything placed
beside `rerm/`. Application code therefore lives in a sibling directory,
`/home/reshiftmanager/rerm-app/`, and is reached by filesystem path.
`public/index.php` finds it by probing, so the same file works locally and on
the server with nothing to configure.

Hiding code inside the document root behind an `.htaccess` rule would be
strictly weaker and easy to get wrong.

## Deploying

`git push`, then **Deploy HEAD Commit** in cPanel. `.cpanel.yml` copies
`public/` into `public_html/rerm/`, `site/index.html` to `public_html/`, and
the rest into `~/rerm-app/`, then fixes modes to 0755/0644.

**The database is not on the web server.** Ahosting runs it separately, so
`db.host` is the address cPanel shows under Remote MySQL — an IP rather than a
hostname — not `localhost` and not `127.0.0.1`. Point the app at this machine
and you reach a different MySQL instance, which answers
`SQLSTATE[HY000] [1524] Plugin 'unix_socket' is not loaded`. That reads like a
credentials problem and is not one — it is the local instance refusing an
account it has never heard of. No password reset will fix it.

`config.local.php` is the one file on the server the deploy does not own — it
holds the database password, is not in git, and must survive every deploy. The
deploy therefore never chmods `config/` recursively.

Migrations are **not** run automatically:

```sh
cd ~/rerm-app
php bin/migrate.php --status
php bin/migrate.php
```

## Working on this

**Never commit a roster.** A real export carries ~1,950 people's home
addresses, phone numbers and email addresses, and this repository is public.
`.gitignore` blocks `*.xls`, `*.xlsx`, `*.csv` and `/data/`, and CI fails the
build if one is tracked anyway.

**Migrations are immutable once applied.** The runner records a checksum and
refuses to run if an applied file has changed. Add a new migration instead. A
pure-data migration may opt into a transaction with a `-- rerm:atomic` line;
schema migrations cannot, because MySQL commits implicitly on DDL.

**Uniqueness keys over generated columns are `VIRTUAL`, never `STORED`.** Under
MySQL a column a STORED generated column reads cannot carry `ON DELETE
CASCADE` — error 1215, and the table will not create. MariaDB accepts the same
shape, which is exactly how RESM shipped one that production could not build.
CI runs both engines for that reason.

**Nothing hard-codes `/rerm/`** outside `config/config.php`. Build every URL
with `$app->url(…)` and `$app->asset(…)`. CI greps for violations.

**Escape every rendered value** with `e()`, and bind every query parameter.
There is no exception to either. A named PDO placeholder cannot be reused
within one statement — emulated prepares are off.

**Every POST checks `Csrf::check()`,** and every handler that needs a user asks
for one itself. Reaching a route proves nothing about permission.

**Scope is enforced in the query, not the view.** Every roster read goes through
`Rerm\Roster\ScopedQuery::forUser()`. A screen cannot forget to filter because
it never builds the `WHERE` clause itself.

**Imports never delete.** A complete roster *flags* members it did not see;
purging is a separate, explicitly confirmed, logged action. Every
`import_batch` keeps its row counts, warnings and the user who ran it, because
"why did Johnson's dues flip back to N" must stay answerable.
