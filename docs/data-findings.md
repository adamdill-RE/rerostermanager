# What the Rodeo Houston export actually contains

Measured 2026-08-26 against `Same_Full_Coommittee_Dataset.xls` — one sheet,
`Full Roster`, **1,954 data rows × 33 columns**, described by Rodeo Express as a
representative full-committee extract.

This document exists because the prose specification and this file disagree in
seven measured places, and every one of them would have become a defect. Read
it before writing import, permission or assignment code.

---

## 1. Column inventory

| # | Column | Non-null | Unique | Verdict |
| --- | --- | ---: | ---: | --- |
| 0 | `Title` | 1954 | 15 | **Drives access level.** See §3 |
| 1 | `Customer Number` | 1954 | **1954** | **Natural key.** 6–7 digits |
| 2 | `Name` | 1954 | 1951 | "Last, First M." — redundant |
| 3 | `Full Name` | 1954 | 1947 | display only, **not unique** |
| 4 | `Prefix` | 29 | 16 | ignore |
| 5 | `First Name` | 1954 | 1038 | import |
| 6 | `Last Name` | 1954 | 1223 | import |
| 7 | `Preferred Name` | 980 | 672 | **import — use it in every list** |
| 8 | `Legal Name Verified` | 1954 | 2 | import; **scored since Phase 15** (§11) |
| 9 | `Subcommittee 1` | 1954 | **96** | **Team** |
| 10 | `Subcommittee 2` | 1902 | 2 | **junk** — `Tba 9` ×1898, `Lifetime` ×4 |
| 11 | `Subcommittee 3` | 1882 | 4 | **Division** — 72 blank |
| 12–15 | `Address` `City` `State` `Zip` | 1954 | — | import; 1946 TX, 8 out of state |
| 16 | `Primary Phone` | 1954 | 1951 | uniform `(555) 555-0100`, 3 shared |
| 17 | `Primary Phone Type` | 1954 | 3 | **gates the `sms:` link.** See §5 |
| 18 | `Primary Email` | **1953** | 1951 | 1 missing, 2 shared |
| 19 | `Show Dues` | 1954 | 2 | **Metric 1 — HLSR Dues** |
| 20 | `Committee Dues` | 1954 | 2 | **Metric 2** |
| 21 | `Indemnity` | 1954 | 2 | **Metric 3** |
| 22 | `Background Check Completed` | 1954 | 2 | **Metric 4** |
| 23 | `Harassment prevention training` | **238** | 2 | **tri-state.** See §6 |
| 24 | `Rookie` | 1954 | 2 | 13 rookies — v2 recruiting |
| 25 | `Badge Released` | 1954 | **1** | dead (all `N`) |
| 26 | `Badge Released Date` | **0** | 0 | **dead — entirely empty** |
| 27 | `Badge Issue Date` | **0** | 0 | **dead — entirely empty** |
| 28 | `Badge Pickup Person` | 972 | 874 | free text, half populated |
| 29 | `Eligible for Service History` | **0** | 0 | **dead — entirely empty** |
| 30 | `Eligibility Updated By` | **0** | 0 | **dead — entirely empty** |
| 31 | `LTC Applied` | 1954 | **1** | dead (all `N`) |
| 32 | `In Other Committees` | 1954 | 2 | 270 `Y` — v2 recruiting |

Six columns carry no information at all in this export. Import them to columns
that exist, surface none of them, and revisit when a future export populates
one. Do not design a screen around a column that has never had a value.

---

## 2. Finding: the natural key is `Customer Number`

The specification calls it "member number". The column is **`Customer Number`**,
and the import must read that header.

- Range 151,696 – 2,089,937. 1,847 seven-digit, 107 six-digit.
- **1,954 distinct values in 1,954 rows** — the only column that is.
- The seeded master admin `987654321` is nine digits, safely outside the
  observed range, so it can never collide with a real member.

Store it as `VARCHAR(32)`. It is an identifier, never arithmetic, and a future
export with a leading zero must round-trip unchanged.

**Do not key on anything else.** `Full Name` has 7 collisions, `Name` has 3,
`Primary Phone` has 3, and `Primary Email` has 2 and is missing once.

---

## 3. Finding: title strings do not match the specification

Actual values and counts:

| Title (exact string) | Count | Level assigned |
| --- | ---: | --- |
| `Committee Member` | 1630 | Member — no login |
| `Lifetime Committeemen` | 115 | Member — no login |
| `Captain` | 82 | Officer |
| `Assistant Captain` | 66 | Officer |
| `Vice Chairman` | 21 | Officer |
| `Division Vice Chairman` | 8 | Senior Officer |
| `Lifetime Vice Presidents` | 8 | Member — no login |
| `Ambassador` | 7 | Senior Officer |
| `Coordinator` | 5 | Senior Officer |
| `Division Chairman` | 4 | Executive Officer |
| `Past Committee Chairman` | 4 | Member — no login |
| `Chairman` | 1 | Executive Officer |
| `Officer in Charge` | 1 | Executive Officer |
| `Vice President` | 1 | Executive Officer |
| `Lifetime Director` | 1 | Member — no login |

Four mismatches against the prose spec, each of which breaks an exact-string
comparison:

1. Spec writes **"Division Chairmen"**; data says `Division Chairman`.
2. Spec writes **"Divisional Vice Chairmen"**; data says `Division Vice Chairman`
   — not "Divisional".
3. Spec writes **"Lifetime Vice President"**; data says `Lifetime Vice
   Presidents`, plural.
4. Spec never mentions **`Lifetime Director`** at all. One person holds it.

And one ambiguity the spec creates itself: **`Coordinator` and `Ambassador`
appear in both the Senior Officer list and the Officer list.** **Confirmed as
Senior Officer** — the higher of the two, affecting 12 people (OI-2, closed).

**An unrecognised title imports as Member with no login and raises a named
warning.** It never defaults to officer. The spec's rule — "any title other
than Committee Member or Lifetime Committeemen is an officer" — would have
handed accounts to 8 Lifetime Vice Presidents, 4 Past Committee Chairmen and
1 Lifetime Director.

---

## 4. Finding: the topology is four levels, not three, and leadership breaks it

### 4a. Divisions

| `Subcommittee 3` | Members |
| --- | ---: |
| Satellites Division | 690 |
| Bus Ops Division | 675 |
| Logistics Division | 507 |
| *(blank)* | **72** |
| Member Services Division | **10** |

**72 members have no division.** 57 are `Lifetime Committeemen` parked in a
pseudo-team called `Lifetime`; the other **15 are ordinary Committee Members on
real teams** — `610 Parking Team J`, `Reed Road Ticket Team 1`,
`Administration-Support` and eight others.

**Decision: a real fifth division, `(No Division)`, seeded by migration and
flagged `is_placeholder`.** Not a `NULL`. `member.division_id` is `NOT NULL`,
so no query carries a null branch and no roll-up can quietly omit a bucket —
and a Senior Officer can be *scoped* to it, which gives those 15 members an
owner. A NULL could never do that.

It stays honest by three rules, each asserted by a test: every import
re-evaluates membership (a populated `Subcommittee 3` moves the member out), the
export writes it back as **blank** rather than the literal "No Division", and
the `no_division` import warning still fires. The bucket makes those members
reachable; it does not make them correctly placed. (OI-5, closed.)

**Member Services Division is not an operational division.** Its 10 people are
1 Officer in Charge, 8 Lifetime Vice Presidents and 2 Lifetime Committeemen —
**zero Committee Members.** The spec's carve-out ("anyone non-lifetime in
Member Services has Chairman permissions") therefore resolves to exactly one
person, the Officer in Charge, who is already an Executive Officer by title.
**The carve-out is redundant and is not implemented.**

### 4b. Teams span divisions

Seven of the 96 teams appear under more than one division:

| Team | Split |
| --- | --- |
| `Administration-Support` | Logistics 26 · Member Services 8 · none 1 |
| `Bus Ops Team A` | Bus Ops 84 · Logistics 1 |
| `Bus Ops Logistics` | Bus Ops 13 · Logistics 2 |
| `Bus Ops-Early Bird Team 1` | Bus Ops 22 · Logistics 1 |
| `610-Early Bird Parking Team C` | Satellites 18 · Logistics 1 |
| `Special Projects` | Logistics 2 · Member Services 1 |
| `Special Projects-Recruiting` | Logistics 3 · Member Services 1 |

So **`team` is not nested inside `division`.** Division is a property of the
*member*, not of the team. The schema stores both on `member` and the `team`
table's division is its modal value, for display only.

### 4c. Leadership placement is meaningless

`Administration` (4 people) is: the **Chairman** and **all three of the other
Division Chairmen** — and every one of them is filed under **Logistics
Division**. The Vice President is in `Administration-Support`, also Logistics.

**A Division Chairman's own `Subcommittee 3` does not name the division they
run.** This is why access level comes from the title map and only Senior and
Officer levels read the member's own placement. Executive Officers see
everything, so their placement never has to be interpreted.

### 4d. There is a fourth level in the team names

Team names encode an area that has no column of its own, and the area
leadership sits in a team named after the bare area:

| Area team | Roster |
| --- | --- |
| `Reed Road` (3) | Division Vice Chairman + 2 Vice Chairmen |
| `610` (3) | Division Vice Chairman + Vice Chairman + Past Chairman |
| `Emlr` (4) | Division Vice Chairman + 3 Vice Chairmen |
| `Bus Ops` (7) | 2 Division Vice Chairmen + 2 Vice Chairmen + Captain + 2 members |
| `Ost-Smith Lands` (2) | Division Vice Chairman + Vice Chairman |
| `Chuckwagon` (2) | Vice Chairman + Captain |
| `Administration` (4) | Chairman + 3 Division Chairmen |

**The eight Division Vice Chairmen run areas, not divisions.** The Division
Vice Chairman filed under `Reed Road` runs that area — five parking teams, five
ticket teams, four early-bird teams, roughly 210 people. Division scope shows
them all 690 in Satellites, including
610 and Ost-Smith Lands.

**Decision: divisions, as specified.** The over-broad visibility is accepted.
An `area` column is seeded on `team` by prefix heuristic for **dashboard
grouping only** — 96 flat teams is not a legible dashboard — and it is
forbidden from appearing in any access check. `tests/access_test.php` asserts
that. Revisiting this is open item **OI-1**.

---

## 5. Finding: 116 members cannot receive a text

| `Primary Phone Type` | Count |
| --- | ---: |
| `CELL PHONE` | 1838 |
| `HOME` | **111** |
| `BUSINESS` | **5** |

The spec makes tap-to-text a headline feature. Offering it on 116 numbers
produces a message that goes nowhere and an officer who believes they made
contact. **Render `sms:` only when the type is `CELL PHONE`;** otherwise show
the Call action alone with the type as a quiet label.

Every number in this export matches `(NNN) NNN-NNNN` exactly — zero
exceptions — so normalisation is cheap. Keep both forms: the imported string,
which is what the member recognises, and E.164 behind the link.

**One member has no email at all** — a Committee Member on one of the large Bus
Ops teams. Import must not reject the row, the Email action must be absent
rather than broken, and password recovery must fail with an explanation rather
than a silent no-op.

**Two email addresses are shared by four people.** Both pairs share a surname,
so a household inbox rather than a data error — and in both pairs the two
members hold **different titles**:

| Shared address | Members, by title |
| --- | --- |
| a consumer webmail address | Ambassador · Committee Member |
| an ISP address | Committee Member · Lifetime Committeemen |

The titles are the load-bearing part: the two people behind one inbox do not
have the same access, so a recovery email that does not name its member number
can hand the wrong account to whoever opens the mail first. This is the case
the spec's recovery-email wording exists for, and it is real but small.

*(Identities deliberately omitted — this repository is public. See §9.5.)* The email must name the member number it applies to, in the subject
and the first line of the body.

---

## 6. Finding: harassment training is a fifth, tri-state metric

| Value | Count |
| --- | ---: |
| *(blank)* | **1716** |
| `Y` | 146 |
| `N` | 92 |

88% blank. **Blank is not N** — it means the field was never reported, and
scoring it as a failure would show a committee at 7% compliance on something
nobody is tracking yet.

Imported and displayed as "Not reported / Complete / Outstanding". **Excluded
from the four-metric completion percentage** and from every dashboard total.
Promoting it to a scored metric is open item **OI-3**.

---

## 7. Finding: the assignment model does not fit the roster

The spec says: *"In our model every team has officers (generally 2, sometimes
3) assigned to each committeeman."* Officer counts per team, using the
title map from §3:

| Officers on the team | Teams |
| ---: | ---: |
| **0** | **7** |
| **1** | **34** |
| 2 | 34 |
| 3 | 9 |
| 4 | 3 |
| 5 | 2 |
| 6 | 4 |
| 7 | 2 |
| 20 | 1 |

**41 of 96 teams cannot supply two same-team officers. 432 members sit on
them.** The seven with none: `Administration-Office/It Team 5`, `Lifetime`,
`Bus Ops Safety`, `Bus Ops Logistics`, `E&M Special Projects`, `Special
Projects-Recruiting`, `Special Projects-Social Media`.

Worst member-to-officer ratios:

| Team | Members | Officers | Ratio |
| --- | ---: | ---: | ---: |
| `Bus Ops Team A` | 82 | 3 | 27.3 |
| `Reed Road-Early Bird Team 2` | 23 | 1 | 23.0 |
| `Reed Road Parking Team E` | 22 | 1 | 22.0 |
| `Reed Road-Early Bird Team 1` | 19 | 1 | 19.0 |
| `Emlr Team B` | 36 | 2 | 18.0 |

**Decision: assignment stays same-team.** Members on teams that cannot cover
them are not silently dropped — they land in an explicit **"No officer on this
team"** bucket on the Assign screen and are counted on the Committee Dashboard,
so leadership sees the gap as a number rather than discovering it in March.

Two consequences for the Assign screen, both non-negotiable:

- **It must be bulk.** One officer covering 27 people cannot be built one
  dropdown at a time, and `max_input_vars` is 1000 — an 85-person team posting
  three officer slots each is 255 inputs plus overhead, which is survivable
  only because it is chunked. Design for select-many-then-assign-one-officer,
  not per-member selects.
- **The outlier is `Administration-Support`** — 20 "officers" over 15 members,
  because it is where 8 Lifetime Vice Presidents, 3 Past Chairmen and 5
  Ambassadors are parked. Under the §3 title map only the 5 Ambassadors and 1
  Coordinator are assignable. The title map is what makes this team sane.

---

## 8. Finding: the workload is real

Percentage of the committee outstanding on each metric:

| Metric | `N` | `Y` | Outstanding |
| --- | ---: | ---: | ---: |
| Committee Dues | 1272 | 682 | **65.1%** |
| Background Check | 1246 | 708 | **63.8%** |
| Indemnity | 994 | 960 | 50.9% |
| HLSR Dues | 976 | 978 | 49.9% |

By division, outstanding Committee Dues: Bus Ops **479**, Satellites **474**,
Logistics 273. Bus Ops and Satellites are roughly twice as far behind as
Logistics on every metric.

Design consequences:

- A "show me everyone outstanding" view returns **~1,200 rows**. It must
  paginate or window — rendering 1,200 stacked mobile cards is not a page.
- The default filter is **outstanding-only**, not everyone. The 682 who have
  paid are not the working set.
- Sort order matters more than filtering: never-contacted first, then oldest
  contact, so the top of the list is always the next call to make.

---

## 9. Reading the file: what was verified, and how

The prose brief assumed a roster could just be read. It is a **legacy `.xls`** —
BIFF8 records inside an OLE2 compound file — and there is no Composer on this
host, so `Rerm\Roster` implements the readers directly. This section records
what was actually measured, because "we can read .xls" is a claim that deserves
evidence rather than confidence.

### 9.1 Method

Both binary readers were run over the **real 1,954-row export** and compared
**cell by cell** against an independent implementation (`xlrd` for `.xls`,
`openpyxl` for `.xlsx`), with that implementation's own value coercion turned
off so the comparison was of raw content.

| Reader | Rows | Cells compared | Differences |
| --- | ---: | ---: | ---: |
| `XlsReader` (real `.xls`) | 1,955 | 64,515 | **0** |
| `XlsxReader` (shared-string `.xlsx`) | 1,955 | 64,515 | **0** |

The `.xls` string table spans **32 CONTINUE records** across 261,671 bytes, so
the hardest path in the format — a string cut in half by a record boundary,
with the encoding re-declared on the far side — is exercised by the real file
rather than only by a fixture.

Performance against this host's limits (30s, 128M):

| File | Rows | Time | Peak memory |
| --- | ---: | ---: | ---: |
| Real export, `.xls`, 1.2M | 1,955 | 0.07s | 8.0 MB |
| Same data, `.xlsx`, 0.4M | 1,955 | 0.52s | 12.0 MB |
| 9,770-row `.xlsx`, 1.9M (at the upload ceiling) | 9,771 | 2.61s | 21.6 MB |

Roughly five times the headroom the real roster needs.

### 9.2 What the cross-check caught

Three defects, none of which would have thrown an error in production:

1. **Every second row and every second cell was dropped** in the `.xlsx`
   reader. Mixing `XMLReader::read()` with `readOuterXml()` + `next()` advances
   the cursor twice. Half a roster would have imported, silently.
2. **Every second shared string was dropped**, shifting every subsequent
   string index. This is worse than a blank: cells show *real text belonging to
   other people*. Nothing throws.
3. **Binary junk was read as a single enormous CSV cell**, because CSV is what
   format detection falls back to. The import would have rejected it for a
   missing `Customer Number` column — true, and useless. It now refuses any
   file containing a NUL byte, naming the likely cause.

Defect 2 is the one worth remembering, because the first cross-check **missed
it**. The `.xlsx` written by `openpyxl` contains no `xl/sharedStrings.xml` at
all — it writes every string inline — so a 64,515-cell comparison passed while
never executing the shared-string path. The bug was caught by a small
hand-written fixture that *does* use a string table, and only then re-verified
at scale against a purpose-built 16,614-string workbook.

**A green cross-check proves the paths it happened to execute, and nothing
else.** Both paths are now covered, and `tests/spreadsheet_test.php` pins each
one.

### 9.3 Sentinel text is not data

Six cells hold a literal string meaning "nothing":

| Column | Value | Count |
| --- | --- | ---: |
| `Prefix` | `N/A` | 2 |
| `Prefix` | `None` | 1 |
| `Prefix` | `none` | 1 |
| `Prefix` | `Na` | 1 |
| `Preferred Name` | `N/A` | 1 |

A member whose preferred name is `N/A` must not be greeted as "N/A Smith", so
the import normalises `N/A`, `NA`, `NONE`, `NULL` and `-` to blank **in those
two columns only** (`docs/spec-v1.md` §6.1). It is deliberately not applied to
the metric columns, where anything other than `Y` or `N` is a warning rather
than something to quietly discard.

This was found because `pandas` disagreed with the PHP reader on exactly these
six cells — its default `na_values` silently converts `"N/A"` and `"None"` to
NaN. **The PHP reader was correct and the reference implementation was lossy**,
which is its own argument for keeping every value a string and deciding what
"empty" means at the import layer rather than the parsing layer.

### 9.4 Fixtures are generated, never committed

A real roster carries ~1,950 people's home addresses, phone numbers and email
addresses, and this repository is public. CI fails the build if any `.xls`,
`.xlsx` or `.csv` is tracked.

`tests/BiffFixture.php` therefore writes a genuine BIFF8 workbook at runtime.
It deliberately exercises what the real export does **not** contain — the real
file uses only `LABELSST`, `RK` and `MULBLANK`, so `NUMBER`, `MULRK`,
`FORMULA`, `STRING`, `BOOLERR` and date-formatted cells would otherwise be
entirely untested.

Its own correctness is not taken on trust: the fixture is read back by `xlrd`,
which initially **rejected it** — OLE2 directory entries form a red-black tree
and the root entry's child pointer was unset. Our `CompoundFile` scans the
directory linearly and so never noticed, which is the more forgiving choice for
*reading* but would have made the fixture worthless as a test. A test fixture
only one reader accepts proves nothing.

### 9.5 Why none of this document names anybody

**The application's database is not the risk. This repository is.**

They are different places, and they are not equally protected:

| | Where it lives | Who can read it |
| --- | --- | --- |
| The roster | MySQL at a private host, behind the app's login | signed-in officers, scoped to what they may see |
| This repository | `github.com/adamdill-RE/rerostermanager` | **anyone, with no login** — it is public, and must stay public to deploy |

Storing 1,950 members' names, addresses, phones and emails in the database is
the entire purpose of the application. Putting a single one of them in git is a
different act with different reach, and **git keeps what it is given** — a
later `git rm` clears the working tree while the blob stays in history,
fetchable by anyone who can clone. Undoing it means rewriting history and
force-pushing, by which point it may already be cloned, forked or cached.

**This repository is public and stays public.** Making it private was
considered and abandoned: cPanel's Deploy HEAD Commit reads the repository over
HTTPS with no SSH key configured on this account, so a private repository
cannot be deployed. Deployment wins, and the repository is therefore treated as
what it is — world-readable.

**No member detail has ever existed in this repository's history.** It was
created fresh, from a checkout already scrubbed, after an earlier repository of
the same name was deleted outright. That distinction matters and is the reason
deletion was chosen over a history rewrite: a force-push leaves the old objects
on GitHub's servers, unreachable from any branch but still fetchable by direct
SHA until GitHub garbage-collects — and the SHAs were published in that
repository's own public Actions history. Deleting the repository removes the
objects rather than orphaning them.

The guards below exist because the mistake was made during development, in that
predecessor. Two paths get roster data into git, and both are ordinary rather
than careless:

1. **The export is dropped into the working directory** to test the importer,
   and `git add -A` sweeps it up with everything else.
2. **Rows are copied out of it** into documentation or a test fixture, because
   a real example is more convincing than an invented one.

**The second is the one that actually happened.** The spreadsheet guard caught
the file; then real names, member numbers, an email address and a member's home
street address were pasted by hand into `docs/` and `tests/`. The guard was
aimed at the file, and the leak came through the prose — which is why there is
now a guard aimed at the prose.

The reason all of this outlives any particular repository setting: **access to
the application is scoped per officer; access to a git checkout is not scoped
at all.** An Officer sees their team. Anyone who can read this repository would
hold the whole committee — which is why the roster lives in the database and
nothing that came out of it lives here.

So there are now three layers, in order of how early they stop it:

| Layer | Stops |
| --- | --- |
| `.gitignore` | `git add` on any `.xls`, `.xlsx`, `.csv` or `data/` |
| `.github/check-deployment.py` + the CI spreadsheet step | a spreadsheet forced past `.gitignore` with `git add -f` |
| `.github/check-no-pii.py` | an email address, street address or phone number typed into **any** tracked file |

Every finding in this document is therefore **aggregate** — counts,
distributions, ratios — or refers to people by **title and team**, which is
what the design questions actually turn on. "The Division Vice Chairman filed
under Reed Road" carries the same argument as a name and discloses nothing.

Where an example value is unavoidable, it comes from a reserved range:
`example.com` (RFC 2606) and `(555) 555-01xx` (the NANP block reserved for
fiction). Both are chosen so the rule needs no exceptions, and CI enforces it.

---

## 10. Open items

| # | Question | Assumed for v1 |
| --- | --- | --- |
| ~~OI-1~~ | Should Senior Officers scope to their area rather than their whole division? | **Closed: the whole division, deliberately.** Senior Officers help across the division, so seeing all of it is the job, not an over-grant. `area` stays display-only. |
| ~~OI-2~~ | Are `Coordinator` and `Ambassador` Senior Officers or Officers? The spec lists both in both. | **Closed: Senior Officer.** 12 people affected. |
| **OI-3** | Should harassment training become a fifth scored metric? | No. Imported and shown, excluded from scoring. |
| **OI-4** | What is the retention rule for a member flagged absent by a complete roster? | Flagged, never auto-deleted. Admin confirms a purge as a separate logged action. |
| ~~OI-5~~ | Do the 72 division-less members belong somewhere, or is blank correct? | **Closed: a real `(No Division)` row** — scopeable, groupable, exported as blank. See §4a. |
| **OI-6** | Is `Badge Pickup Person` (972 values) operationally useful? | Imported, not surfaced. |
| **OI-7** | Does a "team roster" import name its team in the file, or is it chosen in the UI? | Chosen in the UI and confirmed against the file's contents. |

---

## 11. Addendum: the 2026-27 export (measured 2026-12-18)

The roster Rodeo Houston sent for the 2026-27 show year, imported on
2026-12-18, was read for its header row and its value counts only — no row
was copied out and none is named here, for §9.5's reasons. What changed
against the 2025-26 file in §1:

| What | 2025-26 | 2026-27 |
| --- | ---: | ---: |
| Data rows | 1,954 | **1,828** |
| Columns | 33 | **34** |
| `Code of Conduct` | *(no column)* | **new**, between `Indemnity` and `Background Check Completed`: `Y` 1,704 · `N` 124 · blank 0 |
| `Legal Name Verified` | `Y`/`N`, not surfaced | `Y` 1,790 · `N` 38 — now a scored requirement |
| `Handbook Acknowledged` | *(no column)* | *(no column)* — promised, not delivered; see spec-v2 V2-51 |
| `Badge Released` | all `N` | `Y` 1,808 · `N` 20 |
| `Badge Released Date` | empty | 1,808 filled |
| `Badge Issue Date` | empty | 1,624 filled |
| `Subcommittee 1` blank | 0 | **1** row |
| `Subcommittee 2` blank | 52 | 110 |

Three consequences, all taken in Phase 15 (`docs/spec-v2.md` §25):

- **Seven scored requirements in two groups.** `Legal Name Verified`, `Code
  of Conduct` and the not-yet-delivered `Handbook Acknowledged` are the
  *Other Compliance Items*; the original four are the *Primary*. A
  requirement counts once any member has a `Y` or an `N` for it in the
  show year, so the Handbook's absence holds nobody back and Code of
  Conduct is chased from the day it arrived.
- **Three "dead" columns are alive.** `Badge Released`, `Badge Released
  Date` and `Badge Issue Date` carry data for the first time. They were
  always imported; §1's instruction — surface none until one carries data —
  now has its condition met for three of them, and no screen reads them yet
  (V2-54).
- **One member with no team.** A single blank `Subcommittee 1` is new. The
  import already stores a blank team as `NULL` and lists the row as
  `(no team)` in its diff, so nothing had to change; it is noted so the
  next reader of §4 knows the roster now contains one.

`Harassment prevention training` is still tri-state and still unscored
(OI-3); its counts were not re-measured.
