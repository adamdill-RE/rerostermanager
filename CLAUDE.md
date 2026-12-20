# Rodeo Express Roster Management (RERM)

Tracks the ~1,950 members of the Rodeo Express Committee against four
compliance metrics, and gives every officer a scoped, phone-first view of the
people they are responsible for chasing.

`docs/spec-v1.md` is the authoritative screen-by-screen specification for v1
and is now closed — it is the record of what was decided and why, and is not
edited further. `docs/spec-v2.md` carries v2 and cross-references it.
`docs/data-findings.md` records what the real Rodeo Houston export actually
contains — read it before writing any import or permission code, because it
contradicts the original prose spec in seven measured places.

---

## Deployment target

Ahosting Reseller Gold — cPanel, LiteSpeed (LSAPI), CloudLinux+CageFS.
PHP 8.2.33, MySQL 8.0.41. **NO Node build step. NO Composer deps.**
Code deploys by file copy — nothing may require a build to run.
Server sh193 · cPanel 136.0 · EL9 · x86_64.

The database is MySQL 8.0.41 on a **separate host (152.160.193.196)**, not the
MariaDB cPanel reports — that one belongs to the web server and answers
`SQLSTATE[HY000] [1524] Plugin 'unix_socket' is not loaded` to anything that
reaches it. That error means the wrong server, never a wrong password.
No `RETURNING`. Full runtime measurements: `docs/hosting.md`.

### This app shares a domain with RESM

`reshiftmanager.com` now hosts three things, and only one repository may own
each path:

| Path | Owner | Deployed from |
| --- | --- | --- |
| `public_html/resm/` | **reshiftmanager** repo | its `public/` |
| `public_html/rerm/` | **this repo** | our `public/` |
| `public_html/index.html` | **this repo** | our `site/index.html` |

Live URL: `https://www.reshiftmanager.com/rerm/`
App code: `/home/reshiftmanager/rerm-app/` (a sibling of `public_html`)

Three rules follow, and breaking any of them takes RESM down during a shift:

1. **Never deploy a `.htaccess` to `public_html/` itself.** `DOCUMENT_ROOT` is
   `public_html`, so a root rewrite rule is evaluated for `/resm/` too. The
   landing page is therefore a single static `index.html` picked up by
   `DirectoryIndex` — no rewrites, no root config, nothing to interfere.
2. **Never `rm -rf` anything at `public_html/` level** in `.cpanel.yml`. Clear
   only `$WEB_DIR` (`public_html/rerm`), which this repo owns outright.
3. **Separate database, separate cookie, separate everything.** DB is
   `reshiftmanager_rerm`, session cookie is `RERMSESS` scoped to `/rerm/`,
   env prefix is `RERM_`. RESM must be able to fail without taking this with
   it, and a migration here must not be able to touch its tables.

The app is served from the `/rerm/` subpath, never the domain root. Never
hard-code a site-root path: every internal link, form action, redirect, asset
URL and cookie path is built from `app.base_path` (`/rerm/`) via
`$app->url()` / `$app->asset()`.

---

## Hard constraints

- **No WebSockets or SSE** — CloudLinux LVE caps entry processes. Polling only,
  and this app barely needs it: nothing here is real-time.
- **No localStorage for auth state.** Sessions are HttpOnly cookies. Host
  defaults are unsafe — `cookie_httponly`, `cookie_secure`, `samesite` and
  `use_strict_mode` are all off and `cookie_path` is `/`. Set every one
  explicitly before `session_start()`; path must be `/rerm/`.
- **Long sessions cannot be PHP sessions.** `gc_maxlifetime` is 1440s and GC is
  not ours on shared hosting. Use a DB-backed rotating selector/verifier token.
- **Every DB call via PDO prepared statements.** No string-built SQL, ever.
- **Role + scope enforced server-side on EVERY request.** Hiding a menu tile
  hides nothing.
- **`app/` is never web-accessible.** Only `public/` ships to `public_html/rerm/`,
  and `site/` ships one file to `public_html/`. `DOCUMENT_ROOT` is
  `/home/reshiftmanager/public_html`, so `app/` must sit outside it entirely.
- **Server dirs 0755, files 0644.** A 0700 dir yields 404, not 403.
- **The app cannot send email until somebody deliberately lets it.**
  `mail.enabled` ships `false` and `mail.transport` ships `file`; an allowlist
  and a per-request ceiling stand behind them, and `app.debug === true` forces
  `file` whatever config says. CI fails the build if the committed defaults
  could deliver. An import loads ~1,950 real addresses — a stray loop reaches
  real people and cannot be recalled. Full design: `docs/spec-v1.md` §3.3a.
  **Two messages exist and no bulk path**: password recovery, and since
  Phase 14.6 the note to the account RCF requests have just been routed to
  (`Rerm\Forms\ApprovalNotice`, spec-v2 §20.2) — a Vice Chairman or above,
  re-checked against the recipient's effective level; one message per
  recipient per request; **no member's details in it**; sent after the
  commit and never able to fail the write; behind the interlocks and its own
  switch, `mail.rcf_approval_notices`. A return, a withdrawal and a
  generation email nobody. **Every attempt is logged** (Phase 14.8,
  spec-v2 §22.1): the Mailer writes one `email_log` row per `send()` —
  what prompted it, who it went to, what became of it and which interlock
  stopped it — read at `/email-log` on the Audit Log's capability. The log
  can never fail the send and never keeps a body.
- **Nothing ever deletes a member or a contact.** Purge is `purged_at`; every
  foreign key referencing `member` is `RESTRICT`, never `CASCADE`. Contact
  history must still be queryable years from now (`docs/spec-v1.md` §5.5).
  Closing a show year **freezes**; a rollover **copies**; a revoked grant
  **deactivates**. A test names the tables that must never lose a row —
  `member`, `contact_log`, `assignment`, `member_metric`, `audit_log`,
  `import_batch`, `import_warning`, `import_change`, `show_year`,
  `email_log` — and reads every admin write path for a `DELETE` against
  them.
- **"Dropped" is the word for a member an import did not list**, in the schema
  as well as on screen (`dropped_since_import_id`). It is not "purged": a drop
  is automatic and the next import undoes it, a purge is deliberate and only
  Restore undoes it. Keeping the two distinct on every screen is a rule, not a
  preference.
- **An export is PII leaving the building.** It is built in `var/exports`
  (0700, outside the document root), unlinked as soon as it has been sent, and
  logged with the actor, the scope and the row count. Every cell is written as
  a **string** — `Customer Number` 1234567 must not become 1234567.0, which is
  the same rule `Spreadsheet::open()` enforces coming the other way.
- **No member data in git — not the export, and not a row copied out of it.**
  **This repository is public and must stay public**, because cPanel's Deploy
  HEAD Commit reads it over HTTPS and this account has no SSH key. The database
  is where the roster belongs; a git checkout is not scoped per officer, so
  anyone who can read the repository holds the whole committee.
  Three layers enforce it: `.gitignore` refuses the spreadsheet, CI fails on a
  tracked one, and `.github/check-no-pii.py` fails on an email address, street
  address or phone number typed into any file. Examples come from reserved
  ranges — `example.com` and `(555) 555-01xx`. Full reasoning:
  `docs/data-findings.md` §9.5.
- `max_input_vars` is **1000** and PHP truncates silently past it. A bulk
  assignment form covering an 85-person team must chunk or paginate.
- `max_execution_time` is 30s and `upload_max_filesize` is 2M. A 1,954-row
  import must stream and batch — see Phase 2.
- **`.xls`, `.xlsx` and `.csv` are all read natively**, by `Rerm\Roster`, with
  no Composer and no build step. `Spreadsheet::open()` chooses by **magic
  bytes, never by extension**. Rodeo Houston sends a legacy `.xls`, so this is
  load-bearing, not a nicety. Every cell comes back as a **string** — a float
  would turn Customer Number 1234567 into 1234567.0.

---

## Design system

Inherited from RESM verbatim so the two apps read as one product.

```
Rodeo Orange  #EF7622   accent only — 2.9:1 on white, never white text on it
Action Orange #B85416   buttons, white text OK
Rodeo Brown   #7F5E46   body text
Rodeo Dust    #C9B29B   surfaces and borders, never text
Dust Light    #F2EAE2   page and callout surfaces
Ink           #2B2018   primary text, and text on orange
```

Status colours (`--ok` #2F6B3A, `--warn` #8A5A00, `--danger` #A32B1C) always
pair with a word, never hue alone. Dark theme is required and follows the
device. Min touch target 56px, primary 64px.

### Where RERM departs from RESM

RESM is one screen used outdoors at 02:00 in February. RERM is a
data-comprehension tool used year-round, at a desk as often as on a phone.

- **`--page-max` is `34rem` in RESM and is wrong here.** Roster and dashboard
  screens use a wide container (`--page-wide: 78rem`) and become genuinely
  two-dimensional on a desktop. Menu, login and single-member screens keep the
  narrow phone column.
- **Every data table is responsive by transformation, not by scrolling.** Below
  720px a roster row becomes a stacked card with the four metric chips on one
  line and the call/text/email actions as 56px targets. Above 720px the same
  data is a real table with sortable columns. One template, one query, two
  layouts — never two codebases.
- **Contact actions are the mobile priority.** `tel:`, `sms:` and `mailto:`
  links are first-class targets, and `sms:` is suppressed when the member's
  phone type is not `CELL PHONE` (116 members in the sample — see below).
- **A roster starts on the caller's own team**, on My Roster Status and on the
  export, for anyone whose scope holds more than one. `Rerm\Roster\TeamFilter`
  resolves it once for both. A choice can only ever narrow the scope predicate,
  never widen it; `team=all` is how somebody asks for everything, because with
  a default an absent value means "I have not said" rather than "everything";
  and a Committee Dashboard drill-down suppresses both the default and the
  control, because §7.3's figures have to survive the trip. Full design:
  `docs/spec-v2.md` §4.
- **The shell says which build it is.** `app.version` in the footer of every
  screen, signed out included, with **minor as the build phase**; and RESM's
  "RE" tab icon, byte for byte, because the two applications sit in adjacent
  tabs on the same phone (`docs/spec-v2.md` §5).
- **The bar is one line on a phone, and the menu is one table.** Since
  Phase 14.4 (`docs/spec-v2.md` §18) the sticky bar is the brand and a
  **Menu** button on a phone — a `<details>` drop-down, no script, because
  the CSP allows none — with the four working screens beside the brand at
  a desk. `Rerm\Menu` is the one place the screens, their groups (RCFs,
  Dues & Compliance, Team Functions, Administer — the owner's, in the
  owner's order) and their capabilities are written; the menu page and the
  drop-down both draw it, filtered by `Access::mayUse()`. Hiding a tile
  still hides nothing. Control height is one token, `--control`: 56px on
  a phone, 48px at a desk.

---

## Committee topology

Four levels exist in the export; the app models **three** and treats the fourth
as display grouping only.

```
Committee                     1,954 members
  Division                    Subcommittee 3 — 4 values, plus (No Division)
    [Area]                    NOT in the data — derived from team-name prefix,
                              display grouping ONLY, never an access check
      Team                    Subcommittee 1 — 96 values
```

`Subcommittee 2` is junk (`Tba 9` ×1,898) and is not imported.

**`(No Division)` is a real division row, not a NULL.** 72 members arrive with
a blank `Subcommittee 3` and they land here, so `member.division_id` is
`NOT NULL` and no query carries a null branch. Three things follow from it
being a placeholder rather than a fact, and all three are load-bearing:

- It is flagged `is_placeholder = 1`. An officer **can** be scoped to it, so
  those 72 people have an owner — which a NULL could never give them.
- **Every import re-evaluates it.** A member whose `Subcommittee 3` arrives
  populated moves out to the real division; one that arrives blank moves in.
  Membership is never sticky.
- **The export writes it back as blank, never as "No Division".** It is our
  bookkeeping, not Rodeo Houston's data, and it must not travel back to them
  as though it were. A test asserts that.

The `no_division` import warning still fires. The bucket makes those members
reachable; it does not make them correctly placed.

**The `area` column on `team` is nullable, seeded by prefix heuristic, and
editable by an Admin. It must never appear in `Rerm\Auth\Access`.** A test
asserts that, and covers `ScopedQuery`, `EligibleOfficers` and `AssignOfficers`
too — the files that decide who may hold twenty people. It exists so a 96-team
dashboard is legible, nothing more.

The column is **seeded by `006_seed_team_area.sql`** (Phase 7): the seven bare
area team names — `Reed Road`, `610`, `Emlr`, `Bus Ops`, `Ost-Smith Lands`,
`Chuckwagon`, `Administration` — are the area list, and every other team takes
the longest of those its name starts with. A team matching none keeps `NULL`
and groups under **(No area)**, the same honest-placeholder pattern as
`(No Division)`. Phase 8's **Manage Teams** makes it editable, one team at a
time (`docs/spec-v1.md` §7.3).

### Scope is derived from title, not from placement

The Chairman, the Vice President and all four Division Chairmen are filed under
`Logistics Division / Administration` in the export. Their own `Subcommittee 3`
value is therefore meaningless as a scope. This is why scope comes from the
**title-to-level map** below and only Senior and Officer levels read the
member's own division or team.

---

## Access levels

Five levels. `Rerm\Auth\Level` is the enum; `Rerm\Auth\Capability` and
`Rerm\Auth\Access` are the matrix, transcribed once and re-transcribed in
`tests/access_test.php` so a change has to be made twice on purpose.

Two capabilities are **scoped rather than Admin-only, and deliberately**:
`export_roster` and `create_forms` are both Officer / Scoped (§4.5, spec-v2
§1.3). There is one export and one form builder, and every row either of them
touches goes through `ScopedQuery::forUser()`, so breadth is decided by who is
asking rather than by which button they pressed — the same shape as
`view_roster`, for the same reason. They are separate capabilities because
taking the roster away as a file and producing committee paperwork are
different powers over different documents, and either should be grantable
without the other.

One capability is **Executive Officer / Everywhere, and it is the only one
with that shape**: `view_all_forms` (spec-v2 §12.3). Look Up Members
(Phase 12, spec-v2 §13) is `look_up_members`, Admin / Everywhere and its
own row: it reads what the imports recorded and what the forms recorded,
committee-wide, and neither power implies the other. Upload RCFs (Phase 13,
spec-v2 §14) is `upload_forms`, Admin / Everywhere and its own row **because
it is expected to be widened**: who may add a form to the record is this
row; who may see a kept form is still `RcfTracking::mayView()`. `create_forms` also
means "may see the forms they made"; this is the second half of `/rcfs`,
everybody else's, with who made each. Everywhere because the question is
committee-wide by nature — a member who fell between a Vice Chairman, a
Division Chairman and Rodeo Houston — and Executive Officer because that is
who the forms already pass through.

Four more rows arrived with Phase 14 (spec-v2 §15.2): `create_rcf_entries`
(Senior Officer / Scoped), `approve_rcf_entries` and
`generate_consolidated_rcf` (Senior Officer / Everywhere — what they reach
is decided by the approval flow, not the roster) and `manage_approval_flow`
(Admin / Everywhere, its own row because drawing who approves whom and
granting levels are different powers).

| Level | Sees | Titles that map here |
| --- | --- | --- |
| **Admin** | Everything, plus import/export/show-year | none — designated only |
| **Executive Officer** | Whole committee | Chairman, Vice President, Officer in Charge, Division Chairman |
| **Senior Officer** | Their whole Division | Division Vice Chairman, Coordinator, Ambassador, Vice Chairman* |
| **Officer** | Their Team only | Captain, Assistant Captain |
| **Member** | No login | everything else |

\* **`Vice Chairman` is a Senior Officer who sees ONE team by default.** A
title carries a default scope *breadth* as well as a level, and this is the
only one where the two differ: the 21 of them need the level's capabilities
without the level's usual whole-division visibility. An Admin widens each to
the teams they really cover, in `app_user_team`. Nobody's visibility grows by
accident, and the 20 Senior Officers who predate the change keep their
division — a test asserts it. Both halves live in `Rerm\Auth\TitleMap`.

**Scope is resolved once**, in `Rerm\Auth\User::fromRow`: an explicit team
set, else an explicit division override, else the title's breadth. `Access`
and `ScopedQuery` both read the answer, so they cannot disagree — a scope one
narrows and the other does not is a member an officer can act on and cannot
see.

**A team set is offered to Officers as well as Senior Officers**, and to
nobody else. A Captain runs their own team and helps with another, which a
single `scope_team_id` cannot say; an Executive Officer and an Admin already
see everything, and a Member has no roster to narrow. Two rules hang off it:

- **It widens sight, never assignability.** `EligibleOfficers` decides who may
  be assigned a member from the officer's own `member.team_id` and never reads
  scope, so somebody helping chase a second team does not become one of its
  assignable officers. Assignment stays same-team.
- **The division override is read only at Senior Officer and above.** Both
  scope readers consult team at Officer level and never division, so Designate
  Users renders that control only where it does something. A control that
  saves and changes nothing is a screen lying to an Admin.

**Titles with no login:** `Committee Member`, `Lifetime Committeemen`,
`Lifetime Vice Presidents`, `Lifetime Director`, `Past Committee Chairman`.
An individual may still be granted a login as an **Allowed User** (below).

Match title strings **exactly as the export spells them** — `Division Chairman`
(singular), `Division Vice Chairman` (not "Divisional"), `Lifetime Vice
Presidents` (plural), `Lifetime Committeemen` (plural). An unrecognised title
imports as **Member with no login** and raises an import warning naming it. It
never silently becomes an officer.

### Sign In As

Phase 14.1 (spec-v2 §16). An Admin may run their session **as another
account** — `sign_in_as`, Admin / Everywhere, its own row — to see exactly
what that account sees and to walk an approval flow as each person in it.
It is the Admin's own login underneath: the PHP session holds the acted-as
`app_user` id beside the token id, `Rerm\Auth\Auth::currentUser()` returns
that account built by the same loader as a real login, and
`accountHolder()` is the Admin. Four things hold it: the holder's level is
**re-read on every request** before the key is honoured; never another
Admin, never a deactivated account, never yourself; the `sign_in_as` /
`sign_out_as` pair is audited as the Admin and every `AuditLog` row in
between carries `acting_admin_user_id`; and `/password` is refused while
acting. `/sign-out-as` is signed-in only, because it is pressed as somebody
the capability guard would refuse. No screen asks whether it is being acted
through — that is what makes what the Admin sees the truth.

### Allowed Users

An Admin, Executive Officer or Senior Officer may grant any imported member a
level **at or below their own**. A grant:

- creates a login if the member has none (initial password `1234`, forced reset);
- is **durable** — it survives every subsequent import regardless of what the
  member's title becomes;
- records who granted it and when, in `audit_log`;
- is revocable by anyone who could have granted it.

A granted level *replaces* the title-derived level. Scope for a granted Senior
Officer is still their own division, and for a granted Officer still their own
team, unless an Admin sets an explicit scope override.

---

## The seven requirements in two groups, and the eighth

| Group | App name | Export column | Values |
| --- | --- | --- | --- |
| Primary Compliance Items | HLSR Dues | `Show Dues` | Y / N |
| Primary Compliance Items | Committee Dues | `Committee Dues` | Y / N |
| Primary Compliance Items | Indemnity | `Indemnity` | Y / N |
| Primary Compliance Items | Background Check | `Background Check Completed` | Y / N |
| Other Compliance Items | Legal Name Verified | `Legal Name Verified` | Y / N |
| Other Compliance Items | Code of Conduct | `Code of Conduct` | Y / N (since the 2026-27 export) |
| Other Compliance Items | Handbook Acknowledged | `Handbook Acknowledged` | **not in any export yet** (V2-51) |
| — | *Harassment Training* | `Harassment prevention training` | Y / N / **blank** |

Phase 15 (spec-v2 §25). `Rerm\Roster\Metric::scored()` is the seven, the
Primary group then the Other; the group is a property of the metric
(`Metric::group()`, `Rerm\Roster\MetricGroup`) and is spelled nowhere else.
**Fully Complete is all seven — of those in effect.** A scored requirement
is **in effect for a show year once any member has a Y or an N for it**
(`Rerm\Roster\Scoring::forYear()`), so the Handbook's missing column holds
nobody back and Code of Conduct was chased from the day it arrived. Every
figure — the banner, the two group bands, the cards, the export's Fully
column, the Result word, the log sheet's "everything still open", the
Committee Dashboard's columns, the filter buttons — iterates
`Scoring::metrics()` rather than `Metric::scored()`, and says in words which
requirements it left out. The exclusion is committee-wide: a member with no
row on a requirement that *is* in effect is still Not reported, and
outstanding. A requirement not in effect is a muted card on My Roster
Status and a muted chip on the member card, and the day its column appears
it is scored with no code change.

Harassment training is **tri-state** — 1,716 of 1,954 rows are blank, which is
not the same as N. It is imported and displayed but is **not** one of the
seven scored metrics and does not enter any completion percentage. Blank
renders as "Not reported", never as a failure.

### Imported truth vs. tracked progress

The official roster lags reality. Every metric therefore carries two values:

- **`imported`** — `Y`/`N` from the last import that covered this member. Never
  written by a user.
- **`progress`** — ours: `not_started` → `in_progress` → `claimed_complete`.
  Set by an officer after contact. `in_progress` means "they told me they are
  paying/signing".

The **effective status** shown everywhere is a pure function of the two:

```
imported = Y                       -> Complete   (green)
imported = N, progress = claimed   -> Reported    (blue)  awaiting next import
imported = N, progress = in_prog   -> In Progress (amber)
imported = N, progress = none, contacted -> Contacted  (amber outline)
imported = N, progress = none, never contacted -> Outstanding (red)
```

An import that flips `imported` to `Y` **clears** the progress row — the thing
being tracked has happened, and the clearing is written to `audit_log` with the
batch that caused it. An import that leaves it `N` **keeps** progress, so an
officer's work is not erased by a roster refresh.

**Log contact is one sheet and one write, wherever it is offered.** Two
screens carry it — My Roster Status, and since Phase 10.2 View My Roster —
and both render `View::logContactSheet()` and post to `/log-contact`, where
`Rerm\Roster\LogContact` re-checks `Access::allows()` with a Subject per
member. The screens differ only in where the 303 lands, which the form's
`screen` field decides and each screen's own return whitelist bounds. A test
reads both views for a sheet of their own and fails on one. In the other
direction, the **search** is one clause: `RosterPage::searchClause()` and its
three-character floor serve both screens — and Designate Users and Import
History since Phase 10.3 — so the same word finds the same people on any of
them. **A term is words, and every word has to land**: "John Smith", "Smith,
John" and "Zeb Fin" all find one person, because each word must match one of
the four name columns and the words are ANDed. One pattern against four
columns separately found nobody for a full name, which read as "gone".

**A chip carries a short word; the legend carries the owner's.**
`MetricStatus::chipLabel()` is Open, Reported and Handling where `label()` is
Open/No Contact, Reported Complete and Member Handling, so four chips fit one
line of a phone card (spec 8.2); the full word rides in the chip's title and
is spelled everywhere else. It is a shorter form of one vocabulary, never a
second one — `label()` is still the only place the owner's words are spelled.
**And since Phase 15 a chip names its requirement**: `View::metricChip()`
draws `Metric::abbr()` in bold inside it (HLSR, Cmte, Indem, BG Chk, Legal,
Conduct, Handbook — eight characters at most) beside the chip word, with the
full name and word in the title. **Every list shows two cells, Primary and
Other, and only what is open**: `View::groupCell()` lists the open
requirements of the group as those chips, or one green *All complete*, or
*not reported yet* for a group nothing is reported on — seven chips per row
fit neither a 360px card nor the 78rem table, and the ones that need reading
are the open ones. The member card is the one screen that lists all seven.
`Metric::shortLabel()` (HLSR, Committee, Indemnity, Bg Check, Legal Name,
Conduct, Handbook) is for buttons and table headers; `label()` for
everything else.

**A rookie reads "Committee Member, Rookie", and the row is marked**
(Phase 15.1, spec-v2 §26). `View::memberTitle()` is the one place a list
prints a member's title: the export's word, and `, Rookie` after it when
`member.is_rookie` is set — HLSR's column, overwritten by every import,
read by nothing else before this. Six views call it and a test reads them
for the call; View My Roster shows the title under the name for the first
time because the sentence needs its first half. On the two rosters the
rookie's `tbody.member` carries `rookie`: a four-pixel inset rule of Rodeo
Orange and a seven per cent wash — accent, never text — with the bold word
always beside it, because a colour is never the message on its own. The
Committee Dashboard has a **Rookies** column beside Members (within it,
never beside it: four members and two rookies read 4 and 2), summed up the
tree, sortable, drilling to `rookie=yes` on My Roster Status, which is a
drill-down filter like `contact=never`: applied after scope, mode and team,
*rookies only* in the banner, the picker stood aside. And both rosters
carry **the headcount tile** — `Rerm\Roster\Headcount::count()`, one query
over the page's own WHERE: Members (everyone in the view), Officers
(`title_level` Officer and above — *Assistant Captain and above*), Rookies,
and Lifetime (`TitleMap::LIFETIME`, the export's three Lifetime titles).
They are headcounts that may overlap, never complements; Members equals the
list's total; a figure links only where a filter lands on exactly those
people, so Rookies links on My Roster Status and nothing links on View My
Roster. None of it scores, counts toward a card, or writes.

**Under the cards, one button per requirement in effect** (spec-v2 §25.5):
`open=<metric>` or `open=<group>` on My Roster Status narrows the list to
the members open on it, forces the working set, and leaves the cards alone;
the count on each button is the card's own; it rides on every link and
through the log sheet's return; a value not in effect is no filter at all;
and on a phone the buttons sit outside the fold the cards are in. It can
only ever narrow — it is applied after scope, mode and team.

**Every notice comes through `View::notice()`**, with one vocabulary — Done,
Note, Stopped — rendered by the layout inside the sticky bar with
`role="status"`, so a 303 that lands on the row it changed (`#m<id>`) still
shows the word. No view renders a notice loop of its own; a test reads them
all for one.

**A team's roster shows who is on the way to it** (Phase 14.8, spec-v2
§22.2). Whenever View My Roster or My Roster Status is a **team view** —
the teams ticked or defaulted, or the team the caller's scope is
(`ScopedQuery::teamIdsOf()`) — `Rerm\Roster\PendingAdditions` draws every
**addition** asked for on an RCF that Rodeo Houston's roster does not list
yet as a **ghost** row under the list, through one partial
(`app/views/pending-rcf.php`): a kept form's line not yet landed by
`RcfTracking::LANDED_EXISTS`, or a request still `pending` or `approved`.
A ghost is dashed, muted, carries the chip **Pending RCF**, and is
**counted nowhere** — not a card, not a total, not a figure — because it
is not on the HLSR roster. Never under a drill-down, never for a division
or the committee, never outside the roster's own scope, and nothing writes.

**One person is one screen** (Phase 10.4): `/member?id=` renders
`Rerm\Roster\MemberPage`, which reads through `ScopedQuery::forUser()` and
then `droppedForUser()` — out of scope is null and the route's 404 — and
derives every status, the Result and the contact flags with the functions
the lists use, so the card cannot disagree with the row it was opened from.
It carries every show year's contacts (OI-12: a query, because §5.5 kept the
data) and the log form open. Every list links a name to it with that list's
state as `back`, re-whitelisted on the way back by the list's own rule. A
**dropped** member takes a contact through `ScopedQuery::contactable()` —
present or dropped, never purged — because the person rung to ask "have you
left?" is exactly the dropped one; scope is still the matrix's question.

**The text and the email start themselves**: `View::contactLinks()` is the
one place `tel:`, `sms:` and `mailto:` are built, on the CELL PHONE rule, with
`contact.sms_body` and `contact.mail_subject` from config filled in per
member. Nothing is sent by this application; the officer's phone sends it.

**One member's four statuses also read as one word**, in My Roster Status's
Result column: what the last contact actually produced. `Rerm\Roster\
ContactOutcome` derives it from the four effective statuses already on the row
and nothing else, so it can never claim a commitment the chips beside it do
not show. Three rules decide it, and `docs/spec-v2.md` §6 carries the
reasoning: the word is the **furthest** the member committed rather than the
least, with a `2 of 3` note when their answer covered only part of what is
open; **open means "not Complete"**, Not reported included, exactly as the
cards mean outstanding; and **what was said outranks whether a call was
logged**, so a member whose progress says Reported Complete is never labelled
"No contact yet".

`contact_log` is untouched by any of this, ever. Progress is a status flag;
the contact history is the record, it is retained across every show year, and
producing a member's history going back years is a v2 feature that v1 exists
to keep possible.

---

## Data contract with the Rodeo Houston export

Measured against `Same_Full_Coommittee_Dataset.xls`, 1,954 rows × 33 columns.
Full analysis in `docs/data-findings.md`. The load-bearing facts:

- **`Customer Number` is the natural key**, not "Member Number". 6–7 digits,
  1,954/1,954 unique. Stored `VARCHAR(32)` — it is an identifier, never
  arithmetic, and leading zeros must survive a round trip. The seeded master
  admin uses `987654321`, safely outside the observed range.
- **Names are not unique.** 1,951 unique of 1,954. Never key on a name.
- **Email is not unique and may be absent.** Two addresses are shared by four
  people; one member has none at all. Email is contact and recovery only,
  never a login and never a key.
- **Phone type matters.** 1,838 `CELL PHONE`, 111 `HOME`, 5 `BUSINESS`.
  Suppress `sms:` for the 116 non-cell numbers rather than offering a text
  that silently fails.
- **7 teams span two divisions** and **72 members have no division**, 15 of
  them ordinary Committee Members on real teams. They land in the real
  `(No Division)` row above, so a division-scoped officer can be given them
  rather than them belonging to nobody.
- **41 of 96 teams have fewer than two officers**, 7 have none, covering 432
  members. Assignment is same-team only (decided), so those members surface in
  an explicit **"No officer on team"** bucket rather than silently vanishing.
- **Dead columns in this export** — `Badge Released` (all N), `Badge Released
  Date`, `Badge Issue Date`, `Eligible for Service History`, `Eligibility
  Updated By` (all empty), `LTC Applied` (all N). Imported to columns that
  exist but are not surfaced in any screen until they carry data. **The
  2026-27 export populates the three badge columns** (`docs/data-findings.md`
  §11); they are still not surfaced (V2-54). That export also adds `Code of
  Conduct` (34 columns, 1,828 rows) — see the requirements table above.

Phone numbers arrive uniformly as `(555) 555-0100`. Keep the imported string
for display and an E.164 form for `tel:`/`sms:` — same two-column pattern as
RESM's `PhoneNumber`.

---

## What an import owns, and what it must never touch

The single most important rule in this application. An import refreshes what
**Rodeo Houston** knows and never overwrites what **we** know. Full column
table in `docs/spec-v1.md` §6.6.

**HLSR owns — every import overwrites, unconditionally:**
title · team · division · names · address · phone · phone type · email ·
the seven metric `imported` values (legal-name-verified among them since
Phase 15) · harassment training · rookie · in-other-committees · badge pickup

**We own — no import ever writes these:**
Allowed User grants and who made them · scope overrides · passwords and
must-change flags · `contact_log` in full · officer assignments ·
metric `progress` and its note and author · `team.area` · `audit_log`

That boundary is what makes a designation **durable**: an import rewrites
`member.title` and the title-derived level, and never `app_user.granted_level`.
Effective level is `granted_level ?? title_level`, so a Committee Member made
a Senior Officer stays one no matter what the next roster calls them.

### Every import leaves a record of what it changed

Rodeo Houston's export is a snapshot with no audit trail in it: it says who is
on the committee today and nothing about how it got that way. So the apply
writes `import_change` — one row per changed field per member, plus a row for
each member it **created**, **dropped** or saw **return** — in the same
transaction as the write it describes. A row there means the roster really
changed; a file staged and never applied writes none.

It is read at **`/import-history`** (spec-v2 §3), Admin, read-only: every
import with the summary it stored when it ran, one import grouped by what it
changed, and one member's whole history. It is the answer to "when did this
person disappear" and "when did their team change", which previously meant
keeping every spreadsheet and diffing it by hand.

Two rules hold it: an **unchanged** member records nothing (a second import of
the same roster is ~1,954 of them), and it may never name anything **we** own
— a contact, an assignment, a grant, a scope, a progress value or `team.area`.
A test reads the stored field names for exactly that.

### Contact history is loaded by its own import, not by this one

Contacts that predate the application come in through **`/import-contacts`**
(spec 6.7) — a separate screen, separate tables, separate capability
(`import_contact_history`), separate audit verb. It is the only thing in the
application that writes `contact_log` from a file, and it is the counterpart to
the boundary above rather than an exception to it: the roster import may never
write a contact, and this one may never write a roster.

Three rules make it safe to hand eighty permanent rows to a file:

- **It back-dates, which is the entire point.** §7.1 sorts by never-contacted
  then oldest-first, so a load that stamped everything "today" would be worse
  than not loading at all. A date with no time lands at local noon — midnight
  UTC is the previous evening in Chicago.
- **The same file applied twice writes its rows once.** Member, moment and
  type together identify a contact; a match is recognised at stage time and
  again at apply time. `contact_log` is append-only forever, so recognising a
  duplicate is the only protection there is.
- **It refuses rather than guesses.** A name matching two members of the team,
  an officer with no account, an unreadable date, a closed show year — each is
  listed with its row number and skipped. Attributing one person's work to
  another is a false entry in a permanent record, so a named officer is never
  silently replaced by the batch default.

Names are resolved **within one team**, once, at stage time, into an id. That
is not a loosening of "never key on a name" — the name never becomes the key,
and where it is not decisive the row is refused.

### The one exception, and it is deliberate — confirmed

**When an import flips a metric's `imported` value from `N` to `Y`, that
metric's `progress` resets to `not_started`.** The thing being chased has
happened, so "in progress" is now false. Without it, a later correction back
to `N` would resurface a months-old status as though it were current.

The reset is recorded, never silent: the prior value goes to `audit_log` with
the batch that cleared it. **`contact_log` is never touched by it** — the
record of who called whom, and when, and what was said survives every import
unconditionally. That is what answers "why did Johnson's dues flip back to N".

### Two consequences worth designing for

- **A demotion by import revokes login.** Captain → Committee Member drops the
  title level to Member, so `app_user.is_active` goes to 0 — unless a
  `granted_level` holds it open. The row is deactivated, never deleted; the
  audit trail outlives the account.
- **A demotion orphans assignments.** Members assigned to an officer who is no
  longer an officer, or no longer on the team, surface on the Assign screen as
  **"officer no longer eligible"** and need reassignment. The rows are not
  deleted — a silently emptied assignment is how 20 people stop being chased
  without anyone noticing.

---

## Create Forms, and what a form may not do

Phase 9 answers a phrase that survived the whole of v1 undefined: **Create
Forms produces the committee's own paperwork, filled in from the roster the
officer can already see, and downloads it as a spreadsheet that looks exactly
like the form they fill in by hand today.** Not a form builder, not a push back
to Rodeo Houston, not recruiting automation. Full design: `docs/spec-v2.md`.

Four rules, and the first is the whole feature:

- **"Looks exactly like" is a requirement, not a nicety.** These forms are read
  by a Division Chairman and then by Rodeo Houston's membership office, and one
  that differs visibly from the form they process gets questioned instead.
  `app/templates/rcf/styles.xml` is that workbook's own style sheet shipped
  byte for byte; every merge, width, row height, style id and printed label is
  transcribed in `Rerm\Forms\RosterChangeForm` and **transcribed a second time
  in `tests/forms_test.php`**, the same ritual the permission matrix gets. A
  generated blank form was diffed against the original cell by cell: 558 cells,
  style id and value, zero differences.
- **Every part a shipped style sheet points at travels with it.** Cell formats
  60 and 61 — the twenty-five ROOKIE cells and the twenty-five WAIT LIST cells
  — carry an `xfComplement` indexing into
  `app/templates/rcf/featurePropertyBag.xml`, which resolves to
  `CellControl -> Checkbox`: **those columns are Excel tick boxes, and the `0`
  in every row of the blank form is an unchecked one, not a leftover.** Ship
  the style sheet without the bag and Excel opens the form with "Repaired
  Records: Format from /xl/styles.xml part" and drops the checkboxes;
  `FormSheet::create()` refuses to build that package. Write those fifty cells
  as numbers rather than booleans (`t="b"`) and Excel prints `1` and `0` where
  the boxes belong — which is why the comparison against the source workbook
  reads the cell TYPE and not only its style and value.
- **A form is PII leaving the building**, handled exactly like the export —
  built in `var/exports`, unlinked as soon as it is sent, logged with the
  actor, the sub-committee and the row count, and downloaded by POST rather
  than by a link.
- **A form never writes the roster.** It is a request; the next import is the
  answer. The ownership boundary above is not relaxed by a screen that produces
  paperwork.
- **`(No Division)` is never offered on one and never printed on one.** The
  export already writes it back blank; a form is worse, because a human reads
  it. Its teams are real and are offered, under their own names.

The screen also carries the application's only genuine byte-budget tension —
twenty-five rows of eleven controls against spec §10's 100KB — and the three
measured decisions that resolve it (shared datalists, five rows drawn at a
time, a 300-member picker cap) are in spec-v2 §2.4 with the numbers.

**A member on the grid is two cells, and the number decides** (Phase 14.5,
spec-v2 §19.1). `HLS&R no.` and `Member name` are the paper form's two
columns; there is no script, so `RcfPage::entry()` is where they fill each
other in. A number on the roster, in the caller's scope, carries the
roster's name whatever was typed beside it, so a kept line about a known
member can never carry a name the roster does not. A name typed with the
number blank picks one person off the list the screen offered — exact,
unique, the chosen sub-committee only — and takes their number; two people
with that name is nobody. A newcomer is typed in both cells and goes on as
typed. Tracking joins on the number and never a name, and a test reads
`RcfTracking` for it. **The name is `Last, First`** (Phase 14.6, spec-v2
§20.3): `RcfPage::memberName()` builds it from the roster's two name
columns, never the preferred name, and it is what the grid fills in, the
name list offers, and a kept line carries; a name typed forwards still
picks. The officer's own name on `G4` stays `First Last, Title`, and a form
kept before the change keeps what it printed. **The two cells are refused
in words where the promise cannot be kept** (Phase 14.10, spec-v2 §24.2),
by `RcfPage::problems()` on both grid screens: a filled row with neither
cell is a request about nobody; a bare name standing in `HLS&R no.` beside
a name in `Member name` is named back rather than printed in the number
column; and a number the roster the caller can see does not answer, with
the name cell blank, is refused with the two things it can mean, because
"a number carries the roster's name" is the promise the screen makes and
that is the row it cannot keep it on. A dropped member, a purged one and
one outside the caller's scope all read the same way. **And the remove
reason survives** (§24.1): `REMOVE_REASONS` is keyed by its numbers, PHP
stores those keys as ints, and a strict comparison against the posted
`"4"` blanked every removal's reason from Phase 9 to Phase 14.10;
`RcfPage::oneOf()` compares as strings, and a test posts all six.

**A line says which team it is about** (Phase 14.7, spec-v2 §21). Four
rules hang off the grid's cells, and `RcfPage::formFromInput()` returns
them with the entries as `problems` (refused, by row) and `confirm` (held
for a second look, with a key): an **addition** carries the team it joins
in NEW SUB-COMMITTEE — filled from a team heading, required under a
division one, and a team rather than a division; CHANGE/ADD TITLE is one
of `RcfPage::titles()` (the roster's titles and `TitleMap`'s spellings) or
nothing, required on an addition and a title change; INTERVIEW REQUIRED OR
SPONSORED BY is kept only when `maySponsor()` says so — a Division Vice
Chairman or above, read off the title's *breadth* through `User::$title`,
the one rule that reads a title — and drawn disabled otherwise; and a row
that names no team anywhere, or a team change with no destination, is
shown back with what the roster says before either grid screen goes on
(`rcf_held()`, `app/views/rcf-confirm.php`). Every list then prints the
team through `View::rcfTeam()` — the form's first, the roster's second
with a note — and a test reads all seven views for it.

### Every form is kept, and every line of it is tracked

Phase 11 (spec-v2 §12) answers the first request to come from a real user:
"was an RCF ever submitted for this member, and where did it stop" used to
mean sorting through months of email. So `Rerm\Forms\RcfStore` keeps every
form as it was **printed** — `rcf` and `rcf_row`, written after the file is
built and before it is sent — and `Rerm\Forms\RcfTracking` reads it back at
`/rcfs` (the caller's own forms, then everyone else's for an Executive
Officer, and a member search across every form) and `/rcf?id=` (one form,
its lines, Download again). Five rules:

- **What is kept is what was printed, not what was picked.** A regenerated
  form is byte for byte the original however the roster has moved since —
  and it will have moved, if the form worked. A test holds the sheet XML
  equal after changing the member's title in between.
- **Tracking is per line**: the Division Chairman's RCF number, the day the
  line went to the Division Chairman, the day it went to Rosters. The
  Division Chairman bundles lines from several forms into one numbered form
  of their own, so the number belongs to the line. An **every-line row wins
  over the lines below it**, and two **today** buttons date only the lines
  not yet dated, so the whole-form case is one tap and one line can still be
  the exception.
- **"In the roster" is derived, never typed** — read out of `import_change`
  at read time, the first applied import after the form that says what the
  line asked for (an addition `created`, a removal `dropped`, a title or
  team change `updated` on that field). The roster says it itself.
- **Whoever may see a form may track it**, and a form the caller may not see
  is the same 404 an out-of-scope member is. `RcfTracking::mayView()` is the
  whole rule.
- **`rcf` and `rcf_row` are records.** No import writes them, nothing
  deletes a row, both are on `tests/admin_test.php`'s protected list, and
  every tracking change is one `track_form` audit row with before and after.
  A form still never writes the roster.

### Forms that arrived by email are uploaded into the same record

Phase 13 (spec-v2 §14): most RCFs in circulation were not made here, and
for those "did Rodeo Houston process it" was still an email search. An
Admin — `upload_forms`, Admin / Everywhere, **its own row so it can be
widened on purpose** — uploads several `.xls` or `.xlsx` forms at once at
`/rcf-upload`. `Rerm\Forms\RcfReader` reads each one **by its labels, not
by cell positions** (a hand-filled copy has had columns moved and rows
deleted), reads what people type the way they meant it (`s&t`, `Yes`, `4)
Member Resigned`, Excel's `1234567.0`, a real date cell) and **reports every
reshaping**; what it cannot read it keeps as typed and flags, and a file that
is not a form is refused by name. `Rerm\Forms\RcfUpload` stages the batch
(`rcf_upload_batch` / `rcf_upload_file`, disposable like the other two
stagings), resolves members, the team and the show year, notices duplicates
(the same bytes as a kept form are refused; a form with the same date and
members as one already kept starts unticked), and **Keep** writes the ticked
files through the same `RcfStore::store()` with `source = 'uploaded'`, the
file name and sha256 (the file itself is kept nowhere), and the Division
Chairman's number from the `CHANGE FORM #` box on every line. One
`upload_form` audit row per form. **"In the roster" is measured from an
uploaded form's own date**, not the day it was kept — a form dated in
February and uploaded in October was fulfilled by March's import. Track
RCFs then lists **every change, line by line** — RCF date, member, was,
becomes, RCF #, and the import in which HLSR fulfilled it — opening on the
lines not yet fulfilled. An uploaded form never writes the roster either.

---

## RCF entries go up a chain and come out as one form

Phase 14 (spec-v2 §15) is the first **workflow** rather than a screen, and
it is a second way of producing a Roster Change Form that leaves the first
exactly as it is. Create Forms is one officer, one form, sent on by hand —
a Captain's job, and it stays. **Create RCF Entries** — titled *Create RCF
Requests* on the menu and the screen since Phase 14.4, as *Approve RCF
Entries* is *Approve RCF Requests* and *Consolidate RCFs* is *Export
Approved Requests to RCF Forms*, and *request* is the word in every line a
person reads; the routes, capabilities, tables, audit verb values and class
names keep *entry* (spec-v2 §18.1) — is for Vice Chairmen
and above: one requested change at a time, through the RCF's own grid
(`app/views/rcf-grid.php`, one partial drawn by both screens from one
`RcfPage::page()`), routed up a chain of approvers and cut by the account at
the top into one or more **consolidated** forms kept through the same
`RcfStore::store()` with `source = 'consolidated'`. Five rules:

- **The flow is drawn, never inferred.** `rcf_approver` says who approves
  whom (`Rerm\Forms\ApprovalFlow`), in three states that are all spelled on
  the screen: *approved by X*, *top of the chain*, and *not set* — whose
  entries are **refused** with a sentence naming Create Approval Flow,
  never routed to a default. An Admin with no row is the top. A save that
  would make a loop is refused by name and writes nothing. The table is
  current state like `app_user_team`; its history is `set_approver`.
  **Being somebody's approver places nobody**: a Division Chairman the
  Vice Chairmen route to still needs their own row drawn *top of the
  chain*, or they approve everybody's requests and can submit none. Both
  screens say so beside the row (`approves`, Phase 14.5, spec-v2 §19.2).
- **An entry is a record.** `rcf_entry` carries the ten cells as `rcf_row`
  does plus the sub-committee it is about; `rcf_entry_step` is every hand
  it passed through. Both are on `tests/admin_test.php`'s protected list,
  with `rcf_approver`. A returned entry stays, with the approver's note,
  as what was asked and what was said.
- **The level says who may hold the power; the flow says which entries it
  reaches.** `approve_rcf_entries` and `generate_consolidated_rcf` are
  Senior Officer / Everywhere for `upload_forms`' reason; `create_rcf_entries`
  is Scoped for `create_forms`' reason. `RcfEntries::mayView()` is the one
  visibility rule: requester, the account it waits on, anyone who acted on
  it, the final approver, and `view_all_forms`.
- **Generating keeps, it does not download.** One POST cannot send three
  files, and a form kept before it is sent is the record §12.2 wanted. The
  cut (`RcfEntries::cut()`, pure) is one form per division by default or
  per team, twenty-five lines each; each form opens on its own page where
  every kept form is downloaded from, numbered and tracked.
- **An entry never writes the roster**, approved or not. A form is a
  request; the next import is the answer. A test reads both classes for it.

### Routed by an Admin

Phase 14.9 (spec-v2 §23). An Admin's own route is the top of the chain,
so their requests are approved on submission; **Route to**, under Submit
on Create RCF Requests, is the second way their grid can go — the rows
written **pending with a named account in the flow** (`RcfEntries::route()`,
the same `create()` as `submit()`), and from there up *that* account's
chain through `approve()` exactly as if they had asked. `route_rcf_entries`
is Admin / Everywhere and its own row, asked when the control is drawn
(`destinations()` is null for anybody else, so no control) and again at
the write. Only an account **in** a flow — drawn, or somebody's approver
(`ApprovalFlow::inFlow()`) — may be chosen, the Admin included where they
are drawn; the select groups them as *Yourself*, *On the chain for* the
loaded sub-committee (placed on the team or in the division, then their
chains, each option saying where it goes next) and *Elsewhere in the flow*
(`ApprovalFlow::destinations()`), placement read for grouping only. The
Admin stays the requester; the first step's note says *Routed to X*, the
audit verb is `route_rcf_entry`, the notice's wording is *routed them to
you*, and a chain that would come back to the Admin ends with the account
before them (`nextAfter()`'s rule: the requester has already said yes).
No migration, and a Vice Chairman's screen is unchanged by a byte.

### After the form: HLSR's answer, and the void

Phase 14.2 (spec-v2 §17). **A generated entry is not done when it is on a
form; it is done when the roster shows the change.** `RcfEntries::shape()`
asks `RcfTracking::landed()` about the line each generated entry became —
the same `import_change` derivation the form's page uses, never typed — so
every list in the chain says *On form #44 — not yet in the roster* or **In
the roster**, and the only green a generated entry gets is HLSR's. Under
the chip, `trail()` spells the whole chain: asked by, approved by, on form
by, and what the roster said.

**A consolidated form can be voided**, by the account that generated it or
an Admin, holding `generate_consolidated_rcf` — `RcfEntries::mayVoid()` is
the one rule, and only `source = 'consolidated'` qualifies; a Create Forms
or uploaded form went out and the record stands. `void()` stamps
`rcf.voided_at` and `rcf_entry.voided_at` on every entry it was cut from in
one transaction, with a required note, a `voided` step per entry and one
`void_consolidated_rcf` audit row. **Every read in `RcfTracking` and
`RcfEntries` filters the stamp** — the lists, the search, the member card,
Look Up Members, the change table, the counts and both write paths — so a
test run of the flow is gone from view for everybody in the chain, and the
Audit Log is the only place it is still named. Nothing is deleted; the
protected-table test is unchanged.

---

## Build phases

Each phase ends shippable. `docs/spec-v1.md` carries the detail through 8.7,
`docs/spec-v2.md` from 9 on.

| Phase | What lands | Done when |
| --- | --- | --- |
| **0 · Foundation** | Repo, `.cpanel.yml`, docker, CI, migrator, config layering, root landing page, `/status` | `git push` + Deploy HEAD serves `/rerm/` and `/` |
| **1 · Schema** | All tables, show years, reference data, master admin seed | `php bin/migrate.php` clean on MySQL 8.0 **and** MariaDB 10.11 |
| **2 · Import** | Three import modes, dry-run preview, title mapping, warnings report, purge flagging | 1,954 rows import inside 30s with a diff shown before commit |
| **3 · Auth** | Login by member number, forced first reset, email recovery, rotating tokens, rate limit, the permission matrix | `tests/access_test.php` green; every route guarded |
| **4 · View My Roster** | Scoped roster, predictive search, team filter, contact links, expandable contact history | An Officer sees their team and nothing else, on a phone |
| **5 · My Roster Status** | The dashboard, the member list, log-a-contact, progress statuses, mine/team toggle | Effective-status table above is provably correct |
| **6 · Assign Officers** | Unassigned isolation, bulk assign, thin-team flagging | Every assignable member has 1–3 officers or a named reason |
| **7 · Committee Dashboard** | Roll-up by division, area and team with drill-down; `team.area` seeded; §7.1 gains the group, `contact=never` and `assigned=none` filters | An Executive can find the worst team in two taps, and every figure lands on exactly the people it counted |
| **8 · Admin** | Designate Admins and Allowed Users, export by show year, show-year start/stop | A full round trip: import → work → export |
| **8.5 · Fit and finish** | Admin password reset, absent→dropped, import Team column, top nav, scoped Dropped Members, Vice Chairmen + team-set scope | Nobody's visibility changed who did not need it to |
| **8.6 · Scope and controls** | Officer team sets, division control gated to the levels that read it, Grant opens on the level in force, desktop control sizing | An Admin cannot downgrade somebody by opening a row |
| **8.7 · Contact history** | Bulk load of contacts made before the app existed: aliased headers, back-dated rows, per-row officer, two-step apply | Eighty real contacts land on their real dates, and loading the file twice writes them once |
| **9 · Create Forms** | The forms menu, and the Roster Change Form: officer and sub-committee pickers, twenty-five rows, `.xlsx` out | A generated blank RCF is the Rodeo Houston workbook cell for cell — 558 cells, zero differences |
| **10 · History and scope** | `import_change` and the Import History screen; the team default on My Roster Status and the export; the version footer; the RE tab icon | "When did this person disappear" is answered without keeping a single spreadsheet |
| **10.1 · What the call produced** | My Roster Status carries the imported title, a Result column saying what the last contact produced, and a per-row expansion holding the show year's contact history | An officer reads what a member actually said without opening anything, and the whole conversation by opening one row |
| **10.2 · Find and log** | My Roster Status gains spec 7.2's search box, under either half of the toggle; View My Roster gains Log contact on the row, through the one sheet and the one write | An officer finds one member on the working list without paging, and logs a call from the screen that found them by name |
| **10.3 · The call loop, and the shell** | Phone folds and a days-to-go on My Roster Status; short chip words; a search that finds a full name; dial buttons in the log sheet; anchored returns; a shell nav, Sign out and one notice component; link contrast and colour-scheme; All teams on the Committee Dashboard; CSS-counter selection counts; gating by consequence on import, Show Year and purge; a one-form export; a refusal page that says which of three things it means | A Captain on a 360px phone sees the first call without scrolling, finds a member by full name, and lands back on the row they logged |
| **10.4 · The member card, and the rest** | `/member`: one person, narrow column, the log form open, every year's history; one answer for everything open; text and email templates; dropped members take a contact; share complete and its sort on the roll-up; the Assign chooser sorted by work; roster team tick boxes; a grouped menu; one `<time>` helper; print; a web manifest; absent-not-disabled; post-redirect-get on five screens; the last download named; the accessibility pass | One person's whole record is one narrow page every list can reach, and the way back keeps the list |
| **10.5 · The rest of the review** | `SinceImport`: what the last import did for the people on a screen, in the banner, under every card and as a Newly met column on the roll-up; the import forms tidied; Manage Teams grouped by area with a find box; Import History paged; the Audit Log asked about one member; the RCF's Enter key downloads and its codes are a fold; the Status page's words | An officer sees whether the chasing worked, on exactly the people they chase |
| **11 · Track RCFs** | Every Roster Change Form produced is kept and can be downloaded again; `/rcfs` and `/rcf`: the caller's own forms, everyone else's for an Executive Officer, a member search across every form; per line, the Division Chairman's RCF number and the day it went to the Division Chairman and to Rosters, with an every-line row and two today buttons; "in the roster" derived from `import_change`; the member card lists the forms about a person; `view_all_forms` | "Was an RCF ever submitted for this member, and where did it stop" is answered on one screen instead of in a pile of emails |
| **12 · Look Up Members** | `/lookup`, Admin, `look_up_members`: paste a list of member numbers, read the way a person meant it (spreadsheet columns, Excel's `1234567.0`, thousands separators, dropped leading zeros, stray words — every one reported, none dropped), answered in the order given with placement, on the roster or not, first seen, what the last import changed, and every RCF that named them as a fold | Forty member numbers from an email are forty rows on one screen, and nothing typed was silently lost |
| **13 · Upload RCFs** | `/rcf-upload`, Admin, `upload_forms` (its own row, so it can be widened): several `.xls` / `.xlsx` forms that came in by email read by their labels, shown back with every reshaping and doubt, kept into `rcf` / `rcf_row` with `source = 'uploaded'` and the DC's number on every line; Track RCFs gains **every change, line by line** — RCF date, member, was, becomes, RCF #, and the import that fulfilled it — opening on the lines not yet fulfilled | A Division Chairman's numbered form from an email is tracked line for line beside the ones made here, and "which requests has HLSR not fulfilled yet" is one table |
| **14 · RCF Entries and the Approval Flow** | `/rcf-entries`, `/rcf-approvals`, `/rcf-consolidate` (Senior Officer and above: `create_rcf_entries`, `approve_rcf_entries`, `generate_consolidated_rcf`) and `/approval-flow` (Admin, `manage_approval_flow`): one requested change at a time through the RCF's own grid, up a chain of approvers an Admin draws, approved or returned with a note, and cut by the final approver into one or more consolidated Roster Change Forms kept with `source = 'consolidated'` and tracked like every other; Track RCFs lists the entries not yet on a form | A Vice Chairman's request reaches Rodeo Houston on the Division Chairman's one form without anybody retyping it, and "where did it stop" is answered before it is a form |
| **14.1 · Sign In As** | `/sign-in-as` (Admin, `sign_in_as`, under Administer): every active non-Admin account with where its RCF entries go, one button per row; the session runs as that account through the same loader a real login uses; *Signed in as* and **Back to** in the bar on every screen (`/sign-out-as`); the holder re-checked every request; the audit pair and the marker on every row between | An Admin walks a three-account approval chain alone, and the record still says whose hand every step was |
| **14.2 · After the form** | A generated entry carries HLSR's answer on every list in the chain — *not yet in the roster* or **In the roster**, with the import — and one trail line spelling every hand it passed through; a consolidated form can be **voided** by its generator or an Admin, with a note, taking it and its entries out of view for everybody and deleting nothing (`014_rcf_void.sql`) | A Vice Chairman reads on their own list that Rodeo Houston processed their request, and a test run of the flow leaves no trace on anybody's screen but the Audit Log's |
| **14.3 · The download, one tap nearer** | One generated form lands on its own page; every row of *Forms you have generated* carries a Download button, the same logged POST as the form's page; a consolidated form says *again* only once it has been downloaded | A Division Chairman has the file in hand the moment the form is generated, and the rule that Generate keeps rather than downloads is unchanged |
| **14.4 · The menu by the owner's groups, and the shell** | The menu reordered into RCFs, Dues & Compliance, Team Functions and Administer, three RCF screens retitled on the menu and the page, written once in `Rerm\Menu`; a `<details>` drop-down of every screen the caller may use in the bar of every signed-in screen, the bar one line on a phone; the brand a link home; and the audit's four fixes — the desktop toggle sizing, one control-height token, the bar on narrow columns, the member card's select | A Captain on a 360px phone sees 56px of bar instead of 130, reaches any screen in two taps, and an Admin reads all twenty-two in two columns without scrolling |
| **14.5 · Two cells for one person, and the top of the chain** | The RCF grid's member control split into `HLS&R no.` and `Member name`, the number deciding: a known number carries the roster's name, a picked name takes its number, a newcomer is typed in both; tracking held to the number by a test; Create RCF Requests and Create Approval Flow name *top of the chain* as the missing row for a final approver whose own row was never drawn | A Division Chairman learns from the screen which one row an Admin has to draw, and a newcomer typed as "Bob" cannot stand beside a number the roster spells "Robert" |
| **14.6 · The menu on sign-in, the approver's email, and `Last, First`** | A sign-in lands on the menu for every level, `/dashboard` one tap away; the application's second email — `Rerm\Forms\ApprovalNotice`, to the Vice Chairman or above that RCF requests have just been routed to, on submission and on an approval that passes them on, one message per recipient, no member's details in it, after the commit, behind the interlocks and `mail.rcf_approval_notices`; the flash says emailed or why not; the MEMBER NAME cell is `Last, First` from the roster, matched either way round | A Division Chairman learns from their inbox that three requests are waiting, opens the link, and reads every name last name first |
| **14.7 · The team on every line, and four rules the form implied** | Every list of RCF lines and requests carries a **Team** column — the form's (an addition's destination, or the heading's team) first, the roster's second with a note saying so, from one `RcfTracking::teamFor()`; an addition's NEW SUB-COMMITTEE is the team they will join, filled from a team heading and required under a division one; a row naming no team is held for a **second look** that shows what the roster says and takes a key for exactly those rows (no script: a server round trip); INTERVIEW REQUIRED OR SPONSORED BY is a Division Vice Chairman's cell and above, disabled and dropped for everybody else, read off the title's breadth (`User::$title`); CHANGE/ADD TITLE is a `<select>` of the roster's titles and the export's spellings, required on an addition and a title change | A Division Chairman reads which team every request is about without opening a card, a request cannot carry a misspelled title or an addition with nowhere to go, and a forgotten team change is caught before it is a request |
| **14.8 · The email log, and the people a team is waiting for** | `email_log` (`015_email_log.sql`) written by the Mailer on every attempt — purpose, reason, recipient, subject, transport, outcome and the interlock or error — and `/email-log` (Admin, on `view_audit_log`, read-only) to read it; and **ghost rows** on View My Roster and My Roster Status whenever the screen is a team view: every RCF addition the roster has not yet answered, from a kept form's line or a request in the chain, dashed and chipped *Pending RCF*, counted nowhere | An Admin answers "did Bob get the email" from a screen, and a Captain sees the recruit whose RCF went in last month beside the team they are joining, marked as not yet on the HLSR roster |
| **14.9 · Routed by an Admin** | `route_rcf_entries` (Admin / Everywhere, its own row) and **Route to** on Create RCF Requests: an Admin's grid written pending with a chosen account in the approval flow — grouped as the Admin themselves where drawn, the chain for the loaded sub-committee, and the rest of the flow — and carried up that account's chain by the same approve; its own audit verb, its own notice wording, the Admin still the requester | An Admin files a Captain's emailed resignation under their own name and the team's Vice Chairman, Division Vice Chairman and Division Chairman still sign it off in turn, without anybody being signed in as |
| **14.10 · The member cells, and the reason that never arrived** | Three refusals on both grid screens, by row and in words: a filled row about nobody, a name standing in `HLS&R no.` beside a name in `Member name`, and a number the visible roster does not answer with no name typed; and the **remove reason** kept — it had been blanked on every removal since Phase 9 by a string-against-int comparison — on the form, on the request and on every list | A Division Chairman never again receives a form with two names and no number, a number and no name, or a resignation with no reason, and the officer learns which row and why before it goes anywhere |
| **15 · Seven requirements in two groups** | `Legal Name Verified`, `Code of Conduct` and `Handbook Acknowledged` scored beside the four as the **Other Compliance Items** (`016_compliance_groups.sql`); a requirement counts once Rodeo Houston reports it for anyone (`Rerm\Roster\Scoring`); My Roster Status gains a band per group with its own figure and a row of filter buttons under the cards, one per requirement in effect; every list shows two cells of open items as chips that name their requirement; the Committee Dashboard gains three columns under a two-row header; the member card lists all seven | A Captain sets a team, taps *Conduct 4*, and is looking at exactly the four people who have not acknowledged it — and nobody is held back by a column Rodeo Houston has not sent yet |
| **15.1 · The rookie on every list, and who is in this view** | `Committee Member, Rookie` on every list through one `View::memberTitle()`, the row marked with an orange rule and wash beside the word; a **Rookies** column beside Members on the Committee Dashboard, within it and drilling to `rookie=yes`; a four-figure headcount tile — Members, Officers (Assistant Captain and above), Rookies, Lifetime — on My Roster Status and View My Roster over the same people as the list | A Captain scrolling their team sees the three people who have never done any of this before, and a Division Chairman reads how many rookies each team took on without opening one |
| **10.x · v2** | Recruiting and retention automation; multi-year contact history (OI-12) | see `docs/spec-v2.md` |

Phases 4 and 5 are the product. Everything before them is plumbing and
everything after is leverage — if the schedule slips, it slips at 7 and 8.

---

## Commands

```sh
docker compose up -d                 # http://localhost:8081/
docker compose exec web php bin/migrate.php
docker compose exec web php tests/run.php

# The import is ALWAYS two steps, with a diff in between (spec 6.3).
php bin/import-roster.php path/to/roster.xls   # parse, diff, stage — writes nothing
php bin/import-roster.php --apply=<batch id>   # the step that writes
php bin/import-roster.php --dry-run f.xls      # parse, diff, keep nothing

# Contacts made before the app existed (spec 6.7). Two steps for the same
# reason: contact_log is append-only, so a duplicate cannot be taken back out.
php bin/import-contacts.php --officer=<number> --team="Bus Ops Team A" f.csv
php bin/import-contacts.php --apply=<batch id>
php bin/import-contacts.php --template        # a CSV header row it understands
```

On the server there is no shell, so the roster goes in through **`/import`**,
which is the same two steps behind `app.setup_key` until Phase 3 puts it behind
`Capability::IMPORT_ROSTER`.

Deploy: `git push`, then **Deploy HEAD Commit** in cPanel. Migrations are never
automatic — run `php bin/migrate.php --status` first.

---

## Working on this

- **Escape every rendered value** with `e()`. Bind every query parameter. No
  exceptions to either. A named PDO placeholder cannot be reused within one
  statement — emulated prepares are off.
- **Every POST checks `Csrf::check()`.** Reaching a route proves nothing.
- **Migrations are immutable once applied.** The runner checksums them. Add a
  new file instead. Pure-data migrations may opt into a transaction with
  `-- rerm:atomic`; schema migrations cannot, because MySQL commits implicitly
  on DDL.
- **Nothing hard-codes `/rerm/`** outside `config/config.php`.
- **Imports are append-only in their record.** Every `import_batch` keeps its
  row counts, warnings and the user who ran it. "Why did Johnson's dues flip
  back to N" must stay answerable.
- **Never destructively purge on import.** A complete roster flags absent
  members; an Admin confirms the purge as a separate, logged action.
