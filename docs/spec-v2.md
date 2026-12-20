# Rodeo Express Roster Management — Specification v2

v1 is complete (phases 0–8.7) and `docs/spec-v1.md` is its record: what was
decided, and why. **That document is not edited further.** This one carries v2,
cross-references it, and keeps its own open-items table.

Read `CLAUDE.md` first for the constraints and the ownership rules,
`docs/data-findings.md` for what the real Rodeo Houston export actually
contains, and `docs/hosting.md` for the measured runtime numbers. Every hard
constraint in those documents still applies here — nothing in v2 relaxes one.

---

## 1. Create Forms

### 1.1 What it means

"Create Forms" is named three times in v1 and defined in none of them
(`docs/spec-v1.md` §1.3, §11; `CLAUDE.md`'s phase table). It is now decided:

> **Create Forms produces the committee's own paperwork, filled in from the
> roster the officer can already see, and downloads it as a spreadsheet that
> looks exactly like the form they fill in by hand today.**

It is not a form *builder*, not a way to push data back to Rodeo Houston, and
not recruiting automation. Those remain out of scope. The first form is the
Roster Change Form (§2); the menu exists so the second and third have
somewhere to appear.

**"Looks exactly like" is the requirement, not a nicety.** These forms are
read by a Division Chairman and then by Rodeo Houston's membership office. A
generated form that differs visibly from the one they process is a form that
gets questioned instead of processed, and the officer who produced it is worse
off than if they had filled one in by hand. Fidelity is therefore asserted, not
eyeballed — see §2.5.

### 1.2 The screen

`/forms` — a list of the forms this application can produce, one card each,
with a sentence saying what the form is *for* before somebody picks it. Officer
and above.

### 1.3 The capability

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `create_forms` | Officer | Scoped |

The shape is `export_roster`'s, for `export_roster`'s reason (spec-v1 §4.5,
Phase 8 decided 3): a form names members and carries their member numbers, and
the picker that puts them on it reads through `ScopedQuery::forUser()` like
every other member read. Breadth is decided by who is asking rather than by
which button they pressed, so there is one code path rather than a scoped one
and a full one that have to agree.

The floor is Officer because filling in a Roster Change Form is an Officer's
job — they are the person who knows somebody has resigned — and because
everything the form shows them about a member, they already read row by row on
View My Roster.

It is **not** `export_roster` reused. That one means "may take the roster away
as a file"; this one means "may produce committee paperwork". Either should be
grantable without the other. Transcribed a second time in
`tests/access_test.php`, as every row of the matrix is.

### 1.4 A form is PII leaving the building

Identical handling to the export (spec-v1 §10, `CLAUDE.md`): the file is built
in `var/exports` (0700, outside the document root), sent with `readfile()`,
unlinked as soon as it has been sent — and by the writer's destructor if
anything throws first — and logged with the actor, the sub-committee and the
row count. The download is a **POST**, never a link: its body names members,
which is not something a GET an `<img src>` can send should produce.

`Rerm\Audit\Action::CreateForm` (`create_form`) is the second READ in the audit
vocabulary, and it is there for the first one's reason. **One verb for every
form**, not one per form type: what was produced is in the row's own details,
so a seventh form does not need a seventh verb and "which forms went out for
Bus Ops Team A" stays one filter.

---

## 2. The Roster Change Form (RCF)

`/form-rcf` — additions, removals, title changes and team changes for one
sub-committee, up to twenty-five people, downloaded as `.xlsx`.

Route names are flat and hyphenated (`form-rcf`, not `forms/rcf`) like every
other route in this application: `.htaccess` rewrites with a relative
substitution and no `RewriteBase`, and there is no reason for this to be the
first request that finds out how LiteSpeed resolves that from a subdirectory.

### 2.1 The form's own vocabulary

Printed on the paper AND offered on the screen, from one list in
`Rerm\Forms\RosterChangeForm` so the two cannot drift. A form whose printed
legend disagrees with its own dropdown collects answers nobody can act on.

**`*TYPE`** — the code goes in the cell, because the form says "Please Enter
The Appropriate Code":

| Code | Means |
| --- | --- |
| `A` | Addition |
| `R` | Remove |
| `T` | Title Change |
| `S` | Sub-Committee Change (Team Change) |
| `S & T` | Sub-Committee Change (Team Change) & Title Change |

`S & T` keeps its spaces. That is the form's spelling, and `S&T` is a form
somebody has to interpret.

**`**REMOVE REASON`** — the **number** goes in the cell. That is what the
instruction over the numbered list asks for, and what the 26-character column
can show without clipping: reason 3 is sixty-two characters long and the column
does not wrap.

| # | Reason |
| --- | --- |
| 1 | Deceased Member |
| 2 | Did Not Meet Requirements |
| 3 | Leadership Recommendation (please contact Division Chairman) |
| 4 | Member Resigned |
| 5 | No Response to Communications |
| 6 | No Show for All Assignments |

**`RE ROOKIE` and `WAIT LIST` are Excel CHECKBOXES**, and that had to be
discovered rather than read off the form. The blank workbook carries a numeric
`0` in both columns of all twenty-five rows, which reads like a leftover and is
not one: cell formats 60 and 61 — which is exactly those fifty cells and
nothing else — carry `<xfpb:xfComplement i="0"/>`, an index into the workbook's
feature property bag that resolves through `XFComplement -> XFControls ->
CellControl` to `Checkbox`. The `0` is an unchecked box.

So both columns carry a **boolean** — `t="b"`, `1` or `0` — on **every** row,
exactly as the blank form does, and both are tick boxes on the screen. The type
is not a detail: Excel draws a box for a boolean and prints the value for
anything else, so the same `0` written as a plain number is the character 0
sitting where an empty box belongs. Neither value counts towards
whether a row says anything (§2.6): an unticked box submits nothing, so if they
counted, all twenty-five rows would look filled in the moment the form was
drawn — and a tick with no name beside it is not a change request anyway.

The form's older printed instructions still say `y/n` under ROOKIE and 'Please
enter "Yes" or "No"' beside WAIT LIST. Those predate the conversion. **The
cells are what Rodeo Houston processes, so the cells win** — and writing "Yes"
into a checkbox-formatted cell is how Excel stops drawing the checkbox at all.

This took **two** goes to get right, and both failures are worth keeping:

1. The first version shipped `styles.xml` alone. Excel resolved
   `xfComplement i="0"` into a feature property bag that was not in the
   package and opened the form with *"Repaired Records: Format from
   /xl/styles.xml part (Styles)"* — the checkboxes gone, the user told their
   form was damaged.
2. The second shipped the bag but wrote the cells as plain numbers. Excel
   opened it without complaint and printed `1` and `0` in fifty cells that
   should have been boxes.

The rules that came out of them are in §2.5, and so is the reason the second
one was not caught by a comparison that had already reported zero differences.

### 2.2 What the screen offers, and to whom

Three lists, three different answers, on purpose. This is the whole permission
surface of the feature.

| List | Breadth | Why |
| --- | --- | --- |
| **Members** | **Scoped** | `ScopedQuery::forUser()` intersected with the chosen sub-committee. Producing a form is not a reason to widen who can enumerate 1,954 people's names and member numbers, and the free-text half of the same control already covers the member who is not in the list. |
| **Sub-committees** | Whole committee | A team list is not personal data — it is 96 names Rodeo Houston publishes — and "S = Sub-Committee Change" means moving somebody to a team that is by definition not the one the form is about. Only teams and divisions that actually hold somebody are offered: a list containing an empty team invites a move to nowhere. |
| **Officers** | Whole committee | The submitter defaults to whoever is signed in and may be changed to any officer; the sponsor for a new recruit "must be a VC or higher", which is frequently somebody outside the submitter's own team. What is exposed is a name, a title and a team, and nothing else — no address, no phone number, no email, no compliance status. The title travels with the name so the "VC or higher" rule can be checked by eye. |

"Officer" is `Rerm\Roster\EligibleOfficers`' own definition — a visible member
whose effective level (`granted_level ?? title_level`) is Officer or above —
read through that class so this list and the assignment picker cannot disagree
about who is one.

**`(No Division)` is never offered and never printed.** It is this
application's bookkeeping for the 72 members who arrive with a blank
`Subcommittee 3`, and the rule that it must not travel back to Rodeo Houston as
though it were their data (`CLAUDE.md`; spec-v1 §5.1a rule 2) applies to a form
at least as much as to the export — more, because a human reads a form. Its
**teams** are real and are offered, under their own names, with nothing
prefixed. A test asserts that nothing printed on any form says it.

### 2.3 Two cells for "pick them, or type them in"

*Revised in Phase 14.5 (§19.1). Until then the member was one field,
`1234567 - Jane Smith`, on the reasoning that picking somebody off the
roster and typing somebody not on it are the same gesture. The owner's
feedback was that one field invites formatting trouble for exactly the
person it was meant to help — a newcomer typed as "Bob" when the roster
will say "Robert" — and that the number, not the name, is the only thing
the tracking can trust. Both points stand, and the control is now two.*

The form has two columns, `HLS&R NO` and `MEMBER NAME`, and so does the
screen. Each is a text box with a shared `<datalist>` (§2.4): the number
list's **value is the number** and its label the name as the roster spells
it, with the name they are known by in brackets when that differs, so
typing either into the number cell finds the number; the name list offers
the same people by the roster's spelling. **The number decides**:

```
number on the roster            the roster's name goes on the form, whatever
                                was typed beside it — the two cells cannot
                                say two people
name alone, on the list         resolved to that person's number, when it
                                names exactly one of them; two is nobody
number and name, not on it      both as typed — a newcomer, or a member the
                                caller cannot read
name alone, not on the list     kept as typed; HLS&R NO is left for Rodeo
                                Houston, as before
```

The number cell is still read forgivingly — `1234567 - Jane Smith` in either
order, as the one-cell control took it — because a hand that has filled this
in before is not copying a format, and a bare name in it is the name when the
name cell is empty.

A member number is "unbroken, at least four characters, letters and digits
only, carrying at least one digit" — not `\d{6,7}`, though every real one is:
`member_number` is `VARCHAR(32)` because it is an identifier and never
arithmetic, the seeded master administrator is `987654321`, and leading zeros
have to survive a round trip. The digit requirement is what keeps "Jane
Sample-Smith" a name.

**Two things fill themselves in**, and both are things this application already
knows: the member's **name**, from the number; and their **previous title**,
when it was left blank — a title change is a request to replace a title we
are already holding, and making somebody retype it is how it ends up
disagreeing with the roster. A typed previous title still wins; a typed name
beside a known number does not, which is the whole of the revision.

The lookup by number runs through the caller's own scope, so it can only ever
fill in a member they could already read; a number belonging to somebody out
of scope fills in nothing and the row still goes on the form with what they
typed — the same answer every other screen gives them. The lookup by name
runs only over the list the screen offered — the chosen sub-committee, in
scope, under the picker cap — because that list is what "picking" means, and
because resolving a name against the whole committee is the thing
`CLAUDE.md` forbids.

### 2.4 The page, and the byte budget

Twenty-five rows of ten controls is the heaviest screen in the application, and
spec-v1 §10 sets first paint at under 100KB. Three decisions come out of that,
and all three were measured rather than assumed:

1. **Three of the controls are `<datalist>` rather than `<select>`**, because
   they repeat per row. A hundred teams drawn twenty-five times over is ~150KB
   of `<option>` on its own. A datalist is emitted **once** and shared by every
   row — and it is what the member field needs anyway (§2.3).
2. **The screen draws five rows and grows five at a time**, to a maximum of
   twenty-five. The paper form has twenty-five rows and so does the file; the
   screen does not have to, and a form usually carries three names. A row that
   was never drawn submits nothing and prints blank — exactly what an untouched
   row on the paper form does. The count never shrinks below what is already
   filled in.
3. **The member picker is capped at 300**, which is ~16KB. The largest real
   division is 675, which would be ~36KB — a third of the whole budget for one
   control. Past the cap the list is dropped and the field stays a text box
   that still accepts anything, so the feature degrades to "type it in" — which
   it can already do — rather than to a page that will not load in a parking
   lot. A team, which is what an RCF is normally about, is twenty people.

Measured, with the layout's inline CSS included:

| The page | Bytes | Over the wire |
| --- | --- | --- |
| Nothing chosen yet | ~37KB | ~9KB |
| A team, five rows — what this screen normally is | ~59KB | ~11KB |
| A 290-person division, five rows | ~74KB | ~12KB |
| All twenty-five rows drawn | ~115KB | ~14KB |

The budget is asserted where it applies — the page as it arrives — and the
fully expanded form is held to a stated ceiling rather than pretended about. It
takes four button presses to reach, by somebody deliberately filing a
twenty-five person change.

`max_input_vars` is 1000 and PHP truncates past it in silence (`CLAUDE.md`).
Twenty-five rows of nine fields is 225, plus the header and the token — inside
it by a factor of four, and the reason the form is one page rather than a
growing list.

**Changing the sub-committee re-submits the whole form.** The member list
depends on it, so it has to go back to the server, and going back with a plain
link would throw away twenty-five rows of typing. Both buttons post the same
form; only `action=download` builds a file.

There is no JavaScript, here or anywhere in this application: the host has no
build step, and the `Content-Security-Policy` `render()` sets forbids script
outright.

### 2.5 How the fidelity is held

`app/templates/rcf/styles.xml` is the Rodeo Houston workbook's own
`xl/styles.xml`, shipped **byte for byte** — fourteen fonts, eleven fills,
twenty-six border combinations and ninety-three `cellXfs` that
`RosterChangeForm` addresses by index. Rebuilding that by hand would be
ninety-three chances to be one shade off, and a form that is one shade off is a
form somebody has to check. It is safe to ship: a style sheet holds no cell
content, every colour is an explicit `rgb=` so no theme part is needed, and it
is XML rather than a spreadsheet — `.gitignore` refuses `*.xlsx` and CI fails
on a tracked one, both deliberately.

**Every part a shipped style sheet points at travels with it**, and that rule
was learnt the hard way. `app/templates/rcf/featurePropertyBag.xml` ships
beside it because two of those cell formats index into it (§2.1);
`FormSheet::create()` **refuses** to build a package whose style sheet
references a bag it was not given, so the pair cannot be half-shipped by
accident, and a test asserts that every relationship the generated workbook
declares resolves to a part actually in the archive.

`RosterChangeForm` carries the rest as transcription: every merge, width, row
height, style id and printed label, read out of that workbook's `sheet1.xml`.
`tests/forms_test.php` transcribes the labels, the style ids, the merges and
the widths **a second time**, independently — the discipline
`tests/access_test.php` applies to the permission matrix, and for the same
reason: drift here is invisible until Rodeo Houston queries a form.

A blank form generated by this application is diffed against that workbook
cell by cell — **558 cells, every attribute and the cell TYPE, zero
differences: 71 text, 437 blank and 50 boolean; all sixty merged ranges and
every row attribute identical**, and both shipped parts byte-identical inside
the package.

**"Cell by cell" has to mean every attribute.** The first comparison read the
style id and the value and ignored `t`, and reported 558 cells with zero
differences while all fifty checkbox cells were numbers where the workbook had
booleans — a difference that is invisible in the XML values and unmissable on
the printed page. `tests/forms_test.php` captures the type for that reason and
asserts `t="b"` on all fifty.

One difference is deliberate and is recorded rather than matched: the workbook
declares **fourteen** column runs and the generated form thirteen. The one left
out is `min="1026" max="1026" width="8.5"` with no style — a default-width run
Excel left behind at column AMK, carrying no formatting, and the only reason
that workbook's declared dimension reaches `AMK51`. Reproducing it would mean
copying a quirk without copying the dimension it explains.

**Everything a person typed is written as a string.** `FormSheet` has no
numeric cell writer at all — its one non-string method is `boolean()`, for the
fifty tick boxes — so there is no path by which Customer Number 1234567 becomes
1234567.0, which is the same rule `Spreadsheet::open()` enforces coming the
other way.

The sheet tab is called `Sheet1`, because that is what the tab on their form is
called. A better name would be a visible difference from the form officers
already know, which is the one thing this file may not be.

### 2.6 What lands where

| Form cell | Holds |
| --- | --- |
| `A2` | `Rodeo Express Roster Change Form  - RODEO {show year}`, from the active show year |
| `G4:L4` | the submitting officer, as `Name, Title` — the form asks for both |
| `D5` | the date, as `M/D/YYYY`, written as a string that already reads the way the cell's number format would render it |
| `G5:L5` | the sub-committee, **`Division - Team`** — six columns wide, and the heading names what the whole form is about |
| `B` | `*TYPE` — the code |
| `C` | `ROOKIE` — a **checkbox**: a boolean (`t="b"`), ticked or not, on every row |
| `D` | `MEMBER NAME` — **`Last, First`** from the roster's two name columns since Phase 14.6 (§20.3; `full_name` as Rodeo Houston spells it before that), never the preferred name: "Bud" is what an officer calls him and not what is on the membership record this form asks them to change |
| `E` | `HLS&R NO` |
| `F` | `CHANGE/ADD TITLE` |
| `G` | `PREVIOUS TITLE` |
| `H` | `WAIT LIST` — a **checkbox**: a boolean (`t="b"`), ticked or not, on every row |
| `I` | `**REMOVE REASON` — the number |
| `J:K` | `NEW SUB-COMMITTEE (New Team)` — **the team's own name, unprefixed**: the column is thirty characters wide and does not wrap, and the team name is exactly what Rodeo Houston's `Subcommittee 1` column holds. The division belongs on the heading at the top, where there is room for it. |
| `L` | `INTERVIEW REQUIRED or SPONSORED BY` |

Nothing submitted is taken at face value: the sub-committee, the submitter and
the type and reason codes are all looked up in the lists this application
built, so a POST naming a team that was not offered produces no sub-committee
rather than a sub-committee of the caller's choosing. Free text is collapsed,
trimmed and bounded at 120 characters — a title is a title, and a paragraph
pasted into one prints as a grey smear.

The one deliberate exception is the per-row **new sub-committee**, which is a
datalist rather than a select (§2.4) and therefore a text box wearing a list.
A value that matches nothing offered is kept **as typed** rather than dropped:
an older browser shows only the text box, and silently discarding what somebody
wrote into it is how a member gets left off a form.

---

## 3. Import History

### 3.1 The question Rodeo Houston's file cannot answer

Their export is a **snapshot**. It says who is on the committee at the moment
somebody pressed Export and carries nothing at all about how it got that way:
no revision, no effective date, no "changed by". So every question of the form
*when did this change, and which file changed it* had exactly one answer —
keep the old spreadsheets and diff them by hand — and the two that get asked
are the two that matter most:

* **somebody disappeared.** A member the last file did not list is flagged
  dropped (spec-v1 §6.5), and the flag is cleared the moment they reappear.
  The member row therefore answers "are they on the roster today" and can
  never answer "when did they go, and did they come back".
* **somebody changed in a way they were not supposed to.** A Captain arrives
  as a Committee Member; a member is on another team; dues that were `Y` come
  back `N`. Each is one cell of one row of a 1,954-row file, and each is
  invisible until an officer notices.

`import_batch` has answered the aggregate since Phase 2 — rows read, created,
updated, unchanged, dropped, warnings by kind, which requirements moved and by
how many, which teams the file introduced — and `summary_json` has held that
summary since 004. What was missing was somewhere to *read it back*, and the
field-level record to put beside it.

### 3.2 `import_change`, and why it is its own table

One row per changed field per member per import: which batch, which member,
which field, what it was, what it became, and when.

It is **written at apply time**, in the same transaction as the write it
describes. That is the property the whole record rests on: a row in it means
the roster really changed, never that a preview said it would. A file staged
and never applied writes nothing, and can still be discarded — which it could
not be if a permanent record already pointed at it.

The parsed diff it stores already existed, on `import_staged_row`.`changes`,
and that is the wrong place to keep it for two reasons:

* that table is documented as disposable — "a parse of a file, thrown away 24
  hours later", with `ON DELETE CASCADE` to prove it — and a permanent record
  must not be founded on a table that discards itself;
* it sits beside `payload`, the member's whole HLSR-owned record including
  their address, so answering "when did this team change" would mean reading
  and retaining everything else about them too.

It is also **not `audit_log`**. That records what a *person* did and every row
has an actor; this records what a *file* did, the actor is the same for all of
them and is already on `import_batch`.`uploaded_by`, and the interesting column
is the one `audit_log` has no room for — the field name. Keeping 1,954 create
rows out of the audit log is also what keeps the audit log readable.

Four kinds, and the first two are why it exists:

| Kind | Means |
| --- | --- |
| `dropped` | the file did not list them, so they were flagged |
| `returned` | a dropped member appeared again, and was un-flagged |
| `created` | the roster had nobody with this number, and now does |
| `updated` | an HLSR-owned field changed; `field` says which |

**Unchanged records nothing.** A second import of the same roster is ~1,954
unchanged rows, and writing "nothing happened" 1,954 times a month buries the
rows that say something did.

`field` stores the importer's own column name — `title`, `team`, `division`,
`metric:committee_dues` — and is labelled for display in PHP. The stored
vocabulary is therefore equal to the diff's, a label can be improved without
rewriting history, and a column a future phase adds to the import is legible
here the day it lands.

### 3.3 The screen

`/import-history`, Admin, through `Capability::ImportRoster` — the second half
of the same job, so not a seventh capability: whoever may rewrite 1,954 rows
from a file is exactly who needs to see what the last file did.

Three shapes, one screen:

* **Every import.** Applied and stopped-part-way both, newest first, each with
  the summary it wrote when it ran. A file uploaded and never applied changed
  nothing and is not listed — offering one beside imports that really happened
  is how somebody comes to believe a file was applied when it was only read.
* **One import.** Its counts, its stored summary, and what it changed grouped
  by kind and field with a count each — dropped first, because "somebody
  disappeared" is the sentence that brings people here — each group drilling
  down to exactly the people it counted.
* **One member.** Everything every import has ever done to them, newest first,
  each row naming the file that did it. A change with no import beside it is a
  fact with no cause, which is the state this table exists to end.

It is **not scoped**, deliberately. The value of the screen is watching a
member move *between* teams and divisions, and a scoped read would show half
of such a move and hide the other half — worse than not showing it.

The member box resolves a member number outright and refuses a name that
matches more than one person. Names are not unique in this roster (1,951
distinct of 1,954), and attributing one person's history to another is the
same failure the contact import refuses for the same reason (spec-v1 §6.7).

### 3.4 What it must never become

* **Read-only, in every sense.** No POST, no CSRF check, no write path — and a
  test refuses `INSERT`, `UPDATE`, `REPLACE` and `DELETE` in the reader. A
  record somebody can edit answers no question worth asking.
* **It never undoes an import.** A wrong import is fixed by importing the right
  file, which diffs against the roster as it now stands (spec-v1 §6.3). This
  answers *when did that happen*, which is the question being asked.
* **It never records what we own.** Contacts, assignments, grants, scopes,
  progress and `team.area` are ours and no import writes them (`CLAUDE.md`);
  the record of what a file did must not name one either, and a test reads the
  stored field names to hold it to that.

---

## 4. Which team, and where a roster starts

Two screens narrow a roster by team — My Roster Status and Export Roster — and
from this phase both **start narrowed**: a caller who has said nothing sees
the team they are on, with everything they can see one click away.

The reason is different on each screen and both are real. On the dashboard, a
Division Chairman's first screen was 400 rows of somebody else's team; the
roster somebody opens it to work is almost always the one they are on. On the
export, the screen exists to stop a file turning out to hold 1,954 home
addresses when somebody expected 82, and starting narrow makes the safe answer
the one nobody has to choose.

`Rerm\Roster\TeamFilter` resolves it once, for both, and three rules hold it
together.

### 4.1 A choice narrows; it can never widen

Whatever is chosen is ANDed onto `ScopedQuery::forUser()`, never substituted
for it. That is what makes it safe to take team ids straight from a query
string: an id outside the caller's scope intersects nothing and yields an
empty roster, which is the honest answer. Filtering the ids against the
offered options first would be *worse* — a list of out-of-scope ids would
filter down to nothing, and nothing means "every team" one line later.

The options themselves are read through the scope as well, so the picker
cannot offer a team the caller could not have seen anyway.

### 4.2 The absence of a value can only mean one thing

Before the default, an empty team filter meant "everything". With a default it
means "I have not said" — so wanting everything needs a token that survives a
link, a form, a page turn and a bookmark. `team=all` is that token, in both
shapes a query string can spell it (`team=all` from the dashboard's select,
`team[]=all` from the export's checkbox).

Two consequences, and each is a bug that would otherwise be invisible:

* **Every dashboard link carries the selection explicitly**, including when it
  is the default. A link that leaves it out re-derives it at the other end,
  and for somebody who asked for all teams that is their roster silently
  shrinking on the next page turn.
* **The export's download carries it too.** The POST resolves the same input
  through the same call as the screen, so the file holds what the count
  promised. Without the token, a POST carrying no team would come back as "I
  have not chosen" — the screen says 1,247 rows and the file holds 82.

### 4.3 A drill-down suppresses the default, and hides the control

Spec-v1 §7.3's rule is that every figure on the Committee Dashboard equals the
list it drills into. A default quietly ANDed onto a link that already said
`division=` or `contact=never` would break that for exactly the people the
figure counted, and break it invisibly. So while a drill-down is in force
there is no default and no picker; the banner's **Show my whole roster** is
the way out, and the picker is there once it is taken.

One team in scope is not a choice either. An Officer's team **is** their
scope, so they are offered no control and nothing on their screen claims to
have been narrowed.

---

## 5. The shell says which build it is

Two small things, on every screen including the signed-out ones.

**`app.version` in the footer.** There is no build step on this host and
nothing may require one, so there is no tag to read and no file to stamp: it
is a configured constant, edited on purpose. **Minor is the build phase** —
`1.9.0` is the application as Phase 9 left it, `1.10.0` is Phase 10 — so the
footer answers "which build are you looking at" in the vocabulary the specs
already use. It is on `/login` too, because that is exactly where somebody
reporting "it still does the old thing" is standing. `/status` repeats it, for
the case the footer cannot answer: the deploy landed and the page will not
render.

**RESM's "RE" tab icon, byte for byte.** The two applications share a domain,
a palette and, for most people, a phone; a committeeman checking dues has both
open in adjacent tabs, and a tab is sixteen pixels of icon. Two marks there
would read as two organisations rather than one product with two screens,
which is the reasoning the design system already applies to the colours,
applied to the one part of the interface that is visible when the page is not.
`bin/gen-icons.php` is RESM's generator with the PWA sizes removed, so the
mark stays reproducible rather than folklore.

Naming the icon in the page head matters for a second reason that has nothing
to do with branding: an unnamed favicon makes the browser probe the **document
root** for `/favicon.ico`, and the document root is not ours — it is the
domain, where the landing page sits and RESM is served from the directory
beside us.

---

## 6. What the call produced

My Roster Status is the screen an officer works from, and it could say who was
called, when, and by whom — and not the one thing they ring back to find out:
**what the member actually said.** Four chips carried it, per requirement, in
colour; nothing on the row carried it in a word. This phase adds three things
to that screen, and only to that screen.

### 6.1 The title, because a list of calls is a list of people

Each row's name cell now reads `number · title · team`. The title is
**`member.title`, Rodeo Houston's own word** — Captain, Committee Member,
Lifetime Committeemen — rewritten unconditionally by every import (spec-v1
§6.6), and never the level this application derived from it. The two are
different sentences and one of them is ours: `TitleMap` turns `Captain` into
Officer, an Allowed User grant can replace that, and none of it changes what
the roster calls the person. An officer working down a call list wants the
roster's word.

### 6.2 The Result column, derived and never stored

`contact_log` records that a conversation happened; it has no outcome column
and gains none. What a member committed to already lives in
`member_metric.progress`, written by the same `LogContact` call that writes
the contact — so the result is a **pure function of the four effective
statuses already on the row**, computed by `Rerm\Roster\ContactOutcome` and
rendered by `View::outcome()`.

That it is derived from the chips beside it is the whole safety property: the
word cannot claim a commitment none of them shows. A test walks all 2,592
combinations to assert exactly that, and the table itself is re-transcribed in
`tests/status_test.php`, the ritual the permission matrix and the
effective-status table already get.

Five words, of which two are the chips' own so a rename moves both at once:

| Word | When |
| --- | --- |
| **Nothing outstanding** | all four scored metrics Complete — the row's own Fully Complete, reached from the same statuses |
| **Reported Complete** | the member says at least one open requirement is done |
| **Member Handling** | the member says they are taking care of at least one |
| **No commitment yet** | reached this show year, and committed to nothing |
| **No contact yet** | not reached, and committed to nothing — rendered as the em dash the empty cells already use, because the cell beside it says "Never contacted" |

**The word is the FURTHEST the member committed, not the least.** Somebody who
said "dues are paid, I'll get to the background check" reads *Reported
Complete · 1 of 3*. Reporting the worst rung instead would make every partial
answer read as though the call had produced nothing, which is the single
distinction this column exists to draw; the coverage note is what keeps it
honest, and the four chips hold the detail. The note is drawn **only** when
the answer did not cover everything open — a "3 of 3" on every row qualifies
nothing and costs fifty rows of bytes.

**Open means "not Complete", exactly as the cards mean outstanding.** Not
reported is open here. A card's outstanding figure is every effective status
but Complete, and the working list deliberately keeps a member no import has
covered, "so nobody vanishes"; a Result reading *Nothing outstanding* beside
four grey chips would contradict, on the same row, the list that put them
there.

**What was said outranks whether a call was logged.** The two commitment
questions are asked before the contact question, so a member whose progress
says *Reported Complete* can never be labelled *No contact yet* — the one
contradiction this column must not produce. `contacted` then decides only
between the two ways of having committed to nothing, which is the same
question that separates `Contacted` from `Open/No Contact` in spec-v1 §5.4.

### 6.3 The expansion, and what it deliberately leaves out

Under every row is a closed `<details>` holding the show year's whole contact
history — every entry with its type, note, officer and timestamp, newest
first, and "loaded from history" on the ones a spreadsheet brought in (§6.7 of
spec-v1) — and the member's assigned officers. It is the same move View My
Roster makes, on the screen where the calls are actually made, and it opens
with no round trip and no JavaScript.

**It carries less than View My Roster's does, and the difference is the byte
budget rather than an oversight.** That screen's expansion opens with a facts
list: phone, email, division, harassment training. Here every one of those is
either already on the row — the name cell names the title and the team — or
one tap away, because Call, Text and Email are the row's own actions. Fifty
copies of that list measured **~16KB** against spec-v1 §10's 100KB
first-paint budget, and the reference view is one link away at the foot of the
page. Measured at the default page size of fifty rows, with every member
contacted and assigned: **55.6KB before, 84.3KB after**.

Harassment training is left out for a second reason that is not about bytes:
the four cards above the list are exactly the four **scored** metrics, and a
fifth appearing underneath them would be the first place in the application
that scored it.

---

## 7. Find, and log where you found them

Two screens, two small gaps, and each one had the other's answer. My Roster
Status is the working list — the cards, the toggle, the next call first, and
Log contact on every row — and it had no way to find one person in it but to
page. View My Roster is the reference view, and it could find anybody in
scope from three characters, and then offer nothing to do about them but
Call, Text and Email. An officer ringing somebody back was leaving one screen
for the other and carrying a name across by hand. Phase 10.2 closes both gaps
by borrowing, not by inventing.

### 7.1 The search box, on the working list

My Roster Status gains spec-v1 §7.2's search — **name or member number,
matching from the third character**, against preferred name, first name,
last name and member number — as a GET form under the toggle and the team
picker. Three rules, and each is a rule the screen already had:

- **It is the same search.** `RosterPage::searchClause()` and
  `RosterPage::SEARCH_MIN_CHARS` are now public and both screens call them;
  a word finds the same people on either, and the LIKE escaping that keeps
  a member named `100%` findable is spelled once.
- **It narrows the same predicate everything else does.** The clause is
  ANDed onto the `$where` the cards and the list share, so spec-v1 §7.1's
  rule — every figure equals the list filtered to it — survives a search:
  the four cards above a searched list describe exactly the people in it.
  It narrows *within* the toggle, never around it: "Smith" on My members
  finds the Smiths assigned to the caller, and on My team the Smiths in
  scope. It is offered under a Committee Dashboard drill-down too, unlike
  the team picker, because it can only subtract and the term is printed
  beside the box — nothing about the group is altered quietly.
- **It never widens `show`.** A match who is fully complete still falls out
  of the default outstanding-only list, and the list's own empty state says
  so with "show everyone anyway" beside it. Quietly switching to `show=all`
  because a search was typed would be a filter the officer did not set, and
  V2-7's concern — a search that finds nobody must never look like a member
  who is gone — is met by the banner counting the match and the sentence
  saying why the row is not drawn.

The term travels everywhere the toggle does: on every `$href` link, in the
team picker's hidden fields, and in the log-contact sheet's return state,
through `dashboard_return_query()` as bounded text (the rule Designate Users'
own search already used). An officer who finds one member, logs the call and
lands back on fifty rows has lost the thing they typed; a test reads the
rendered screen for the term on both halves of the toggle and in the sheet.

The empty states are ordered so the truest one wins: with a term in the box,
"no members are assigned to you" would be false and "your roster is empty"
would send an officer to an Admin over a search they can clear themselves.
"Nobody matches" comes first, and offers the wider place to look — My team
from My members, all teams from one — and the way out.

### 7.2 Log contact, on the reference view

View My Roster gains **Log contact** as the fourth action on every row, on
exactly My Roster Status's terms: a link that re-renders the page with *this*
row's sheet open (`?log=id`, one row at a time — the sheet is ~1.6KB of
repeated `<option>` text, and a hundred copies would be spec-v1 §10's whole
first-paint budget by themselves), absent on a closed show year, and a
`<tbody id="m…">` anchor the link scrolls to.

**One sheet, one write.** The sheet moved out of `dashboard.php` into
`View::logContactSheet()` and both screens render it, because a sheet that
posted different fields from two screens would be a contact that logs from
one and 404s from the other. Both post to `/log-contact`; `LogContact`
re-checks `Access::allows()` with a Subject built from the member's own row,
whichever screen the form came from, so View My Roster's rows gaining a
write does not relax anything — the guard the route table already carried
and the per-member check the handler already made are what decide it. A
test reads both views and fails on one that builds a `contact_type` select
of its own.

**The 303 comes back to the screen that sent it.** The form carries a
`screen` field — `roster`, or anything else for the dashboard, which is what
every older form says by saying nothing — and `log_contact_act()` picks the
return path from it. View My Roster gets its own whitelist,
`roster_return_query()`: the search term as bounded text, `team[]` as ints,
the sort key from `RosterPage`'s own four, the direction, the page and the
size. Not `log`: the sheet just submitted must not come back open. The flash
that says "Contact with … is logged" is read by the roster screen too, so
the confirmation lands where the officer is.

What it deliberately does not do: put the Result column on View My Roster
(V2-8 stands — the expansion already carries the history the word
summarises), or move the team default there (V2-7 stands, for the reason
above). The reference view is still the reference view; it has simply
stopped being read-only on the one row an officer has just found.

---

## 8. The call loop, and the shell

Phase 10.3 is fifteen changes from a UX review of the build at 10.2, read
against spec-v1 §1.2's two people: the Captain in a parking lot and the
Division Chairman at a desk. Each is HTML, CSS, a query or wording. None is
a script — the CSP still forbids one — a framework, a schema change or a
second layout, and the 100KB first-paint budget is unchanged by every one of
them. The review's own ledger, with the evidence behind each item, is kept
with the session that produced it; what follows is what was decided and why.

### 8.1 The first screen is the first call

On a 360px phone, My Roster Status put the working list under the lede, the
toggle, the team picker with its hint, the search box with its hint, the
banner and four cards each with a legend — roughly two screens of scroll
before "The next calls to make", on the screen spec 1.2 describes as "one
screen: who is outstanding, and a button that dials them".

Below 720px the four cards and the two controls each **fold** behind a 56px
label; above it nothing folds. The fold is a checkbox and a label, not
`<details>`, because `<details>` cannot be open at one width and closed at
another without a script, and a checkbox can — the CSS ignores it above the
breakpoint. Not a byte of the folded content changes. The cards' label is
the four outstanding counts in one line, so the fold is itself the summary;
and the controls' fold is **open whenever something inside it is in force**
— a search term, a chosen team — because a narrowed list must never hide the
control that narrowed it. The lede offers a skip to the list.

The lede also says **how many days the show year has to go**, from
`show_year.ends_on`, which was in the table and on no screen. `View::daysLeft()`
derives it in the display zone; a year with no date says nothing.

### 8.2 A chip's word

Spec 8.3 set one word per status. The owner's renaming at Phase 5 made three
of them three words — Open/No Contact, Reported Complete, Member Handling —
and four such chips with their metric prefixes wrap a phone card to three
lines. `MetricStatus::chipLabel()` is the chip's word: Open, Reported,
Handling, and the same as `label()` for the rest. The full word rides in the
chip's `title` and is spelled everywhere else — legend, popover, Result.
`label()` is still the only place the owner's words are spelled; this is a
shorter form of one vocabulary, not a second one.

### 8.3 A search is words

`RosterPage::searchClause()` tested the whole typed term against four
columns separately, so "John Smith" — the natural thing to type — matched
nothing, on four screens, and the empty state's honest sentence made it read
as "this member is gone". The term is now split on whitespace and commas,
every word must match one of the four columns, and the words are ANDed:
"John Smith", "Smith, John" and "Zeb Fin" find the same person. Designate
Users and Import History, which each carried a copy of the old clause, call
the one clause. Four placeholders per word, six words at most, wildcards
literal in every one.

### 8.4 Call, then log

Spec-v1 §8.4 wanted a Call tap to "offer to log the contact on return", and
without a script the page cannot know a tap happened. The nearest thing:
the open sheet **carries the row's Call, Text and Email inside it**, as its
first and largest targets, on the row's own terms — Text only for a cell
phone, Email only with an address, absent never disabled — so the order
becomes open the sheet, dial from it, return to a page already open on this
row with the form waiting. The sheet's first control takes `autofocus`.

Every write that changes one row **comes back anchored to it**: log-contact
to `#m<id>`, Designate to `#m<id>` with the row still open (the return
carries `member`), Manage Teams to `#t<id>`. `:target` draws a rule down the
row's edge and `scroll-margin-top` keeps it out from under the bar.

### 8.5 The shell

**One notice component.** Fourteen views each spelled six lines, and the same
danger level read Refused, Failed or Stopped by screen. `View::notice()`
renders every notice with one vocabulary — Done, Note, Stopped — and the
layout places it: inside the sticky bar for a signed-in person, with
`role="status"`, so a landing further down the page still shows the word;
at the top of the column for anybody else.

**A nav of the four working screens** — Status, Roster, Assign, Committee —
filtered by capability exactly as the menu filters its tiles, the current
one marked `aria-current`, and **Sign out** beside the name on every screen.
The ad-hoc link rows at the foot of twelve screens are gone. While a
password change is forced the bar offers Sign out and nothing that loops:
the Menu link 303'd straight back. A password change is now confirmed on
landing, as its lede promised.

**A link token.** Action Orange is 4.9:1 on white and 4.1:1 on Dust Light,
under spec-v1 §10's 4.5:1, and the links that matter sit on Dust Light —
menu tiles, empty states, notices, hints. `--link` is `#9C4512` in light
(6.4:1 on white, 5.4:1 on the surface) and Rodeo Orange in dark (5.9:1).
Buttons keep Action Orange, where white text is what is measured.

**`color-scheme: light dark`**, declared in a meta and on `:root`, so a
`<select>`'s drop-down, the date picker, the checkboxes and the scrollbars
draw dark on the dark page; and a `theme-color` per scheme for the phone's
own chrome.

### 8.6 All teams on one page

The Committee Dashboard opens one division and one area at a time, for a
sound byte reason (§7.3). The cost was that "a Division Chairman comparing
25 teams" could never see them side by side. §7.3 measured the fully
expanded tree at 75.4KB, inside the budget, so a single flat level was never
the bytes' problem. **`level=teams`** is every team in scope as one sortable
list: the same nine columns, drill-downs and sort whitelist, the division
and area as words under the name, a team spanning two divisions once per
division exactly as in the tree. The tree stays the default and out of the
URL.

### 8.7 Selected, counted

Spec-v1 §7.4 wanted the sticky bar to read "12 selected"; the CSS said that
was impossible without a script. CSS counters count ticked boxes in document
order, and the bar sits after the table: `counter-reset` on the form,
`counter-increment` on `:checked`, `counter(sel)` in the button. Assign
Officers and Flagged for Purge both read it. `:has()` only dims the button
while nothing is ticked; the server still answers a bare press.

### 8.8 Gating by consequence

Typing `CONFIRM` was required to purge one dropped member, close a year and
carry assignments forward, while applying a 1,954-row import, making a year
active for every officer and re-opening one were each one press. The gating
did not track consequence. Two tiers, applied:

- **Reaches everyone, or is hard to reverse.** Applying an import asks for a
  ticked "I have read the diff above", required by the browser and refused
  again by the handler. Make active and Re-open are a **step**: a link to
  `?confirm=activate&year=` draws a card saying what will happen, and the
  button is on the card. Close and Carry keep their typed word, in place.
- **One person, reversible.** Purge, Restore, Revoke, Reset and Grant stay
  a press. A purge's word is typed on a **second page that names the ticked
  members** and carries their ids, so a wrong word re-renders that page with
  the names still on it — before, it 303'd to a fresh list and forty ticks
  were gone.

### 8.9 One form for the export

The year and the team boxes sat in a GET form under "Update the count", and
Download was a second POST form carrying hidden copies of the *last loaded*
selection: tick two more teams, press Download, get the file for the boxes
as they were before — with no error, on the screen §4 built so that "the
screen says 1,247 rows and the file holds 82" could not happen. One POST
form, two buttons named by action: count re-renders from the posted boxes,
download streams from them. The count card is advisory and says so.

### 8.10 Which of three things "not found" means

One sentence — "There is nothing at this address" — served a real 404, a
capability refusal, a member outside scope, a wrong key, and a roster
screen with no active show year. It was wrong for two of the people reading
it: an Officer who tapped a leadership link, and an Admin on a fresh install
reading it on their own dashboard. The page now says which: a signed-in
capability refusal reads "Not open to your level" with a 403 — the menu
already shows which screens exist, so nothing is given away; no active show
year reads what it is and links an Admin to Show Year; everything else, a
member outside scope and a wrong key included, stays the incurious 404.

---

## 9. The member card, and the rest of the review

Phase 10.4 is the sixteen "next" items from the review Phase 10.3 came
from. The same rules hold: nothing is a script, a framework, a schema
change or a second layout, and the 100KB budget is untouched.

### 9.1 One person, one screen

Spec-v1 §8.2 names "single-member screens" among those that keep the
narrow column, and none existed: every mention of a person was a row, and a
name on Assign Officers, Dropped Members or Designate Users had nowhere to
link. `/member?id=` renders `Rerm\Roster\MemberPage`: name, number, the
imported title and team; Call, Text and Email as 64px targets; the four
chips, harassment training and the Result word; the log-contact form OPEN
on an open year; this show year's contacts; every earlier year's under a
closed `<details>` — OI-12's deferred report, which spec-v1 §5.5 retained
the data for so that it would be a query and not a migration; and who is
assigned. Roughly 5KB against a fifty-row list's fifty-five.

It reads through `ScopedQuery::forUser()` and, failing that,
`droppedForUser()`, so Dropped Members can open the person it wants rung
and the card says they are dropped. Out of scope, purged or missing is
null, and the route answers the same 404 a typed URL would. Every derived
value comes from the functions the lists use — `MetricStatus::derive`,
`ContactOutcome::summarise`, the CELL PHONE rule — and a test holds the
card to the row.

**The way back keeps the list.** Each list links a name with `from=` and
its own return state as `back=`, and the card re-whitelists `back` through
that list's own rule (`dashboard_return_query`, `roster_return_query`)
before it becomes a link. A drill-down's forty people, a search term and a
page survive the trip to the card and back — the same reason every link on
My Roster Status carries them. The log form's `screen=member` returns to
the card with both.

### 9.2 One answer for everything open

The sheet offered one select per open metric, four options each. A member
outstanding on all four who says "I'll sort it all this week" is one
answer. With more than one requirement open, `View::logContactForm()` draws
a radio row — No change · Member Handling · Reported Complete — for
everything still open, and the per-metric selects under a closed
`<details>` for the exceptional case; `LogContact` applies `progress_all`
to every scored metric the roster shows unmet, and a per-metric choice
wins where one was made. Imported Y is never overwritten; one open
requirement is its own select as before.

### 9.3 A text that starts itself

`View::contactLinks()` is now the one place `tel:`, `sms:` and `mailto:`
are built — the CELL PHONE rule in one function rather than four views —
and it fills `contact.sms_body` and `contact.mail_subject` from config with
`{first}`, `{officer}` and `{team}`. `?&body=` is the spelling both iOS and
Android accept. Nothing is sent by this application; the officer's own
phone opens Messages or Mail with the text in place. The mail-safety design
of spec-v1 §3.3a is untouched: no message leaves this host.

### 9.4 Dropped Members can record the answer

The screen exists so an officer can ring somebody and find out whether
they left, and it had no way to write the answer down. Log contact on the
row opens the member card; `ScopedQuery::contactable()` — present or
dropped, never purged, never the system row — is what `LogContact` reads
by, so the contact lands. Scope is still the matrix's question with a
Subject. A row with no way to reach the person now says so.

### 9.5 Installable

`public/manifest.webmanifest`, relative `start_url` and `scope` so the
mount point is not spelled twice, `display: standalone`, and the two sizes
`bin/gen-icons.php` now writes — 192 and 512 — without touching the two
shared icons. `manifest-src 'self'` in the CSP, because `default-src 'none'`
blocked the fetch silently, and `AddType` in `.htaccess`, because a manifest
served as text is no manifest. No service worker: nothing is cached and
nothing can go stale.

### 9.6 Print

`@media print`: the sticky bar, the forms, the action bars and the dial
buttons go; the table layout comes back whatever the width; every
`<details>` opens; black on white. The chips already carry words, so the
page survives monochrome. A Division Chairman prints the roll-up for a
meeting; a Captain prints their twenty names.

### 9.7 One way to write a time

`View::time()` — relative words, the local absolute as the title, the UTC
instant in `datetime` — and `View::timeFull()` for the screens where the
absolute is the point, in one spelling: `7 Sep 2026, 2:14 pm`. Four formats
coexisted, including bare UTC strings in cells; a test reads every view
for one.

### 9.8 The menu, by job

Three groups — Chase, Lead, Administer — each a heading and one 56px link
row per screen with a line on what it is for. Each tile stays one line
with its route, because tests read the menu a line at a time.

### 9.9 The share beside the count

A bar three characters wide carries no scale. Each requirement cell now
prints `12/40 · 30%`, and `by=share` sorts a requirement column by the
share complete rather than the outstanding count — a whitelist of two,
the count still the default, the sort keys unchanged.

### 9.10 The chooser, sorted by work

Assign Officers' team chooser starts on the most unassigned, then the most
re-pointing, then the name, and every column sorts from a whitelist. The
lede that apologised for the alphabet is gone with the alphabet. The
scope-wide "no officer on this team" count left the bucket toggle, where it
read as a bucket of this team; it stays as a column on the chooser and a
section at the foot.

### 9.11 Post, redirect, get

The import, the contact import, forgot, reset and setup re-rendered on
their POST, so a reload re-submitted and the browser asked whether to
resend — on the two screens that write the most rows. Each now redirects:
the imports to `?batch=`, forgot to its two result states, reset to `?done=`
or back to its link with the reason, setup back to itself with the key in
the address, which a POST used to lose. `View::joinNotices()` folds a
handler's several notices into the one the flash holds, at the loudest
level. The contact import keeps one column width for the whole flow.

### 9.12 A download that says it happened

A download streams from a POST and the page cannot change. Export and
Create Forms now open with the caller's most recent download of that kind,
from the audit row written before the body was sent: "Your last export: 82
rows for show year 2026, 3 minutes ago." The Roster Change Form's
truncated sentence names the show year.

### 9.13 The rest

Designate Users renders no disabled button: where a revoke or a reset is
not permitted the sentence stands alone (spec-v1 §8.4, applied). View My
Roster's team filter is a fold of tick boxes, the Export screen's pattern,
rather than a `<select multiple>`. A skip link to `#content`, `aria-sort`
on every sortable header, `aria-current` on every toggle, `scope="col"` on
every header cell, focus rings on links and selects, and no empty
`data-label`.

---

## 10. The rest of the review

Phase 10.5 closes the UX review that began at 10.2: the seven "later" items,
R32 to R38. As before, none of them is a script, a framework, a schema change
or a second layout, and every figure lands on exactly the people it counts.

### 10.1 What the last import did

An officer chasing twenty people for weeks never saw whether it was working:
the only feedback was the next roster, read as a whole. Phase 10's
`import_change` records every metric flip per member per import, so "how
many of mine moved to Complete in the last file" is a count and not a
migration. `Rerm\Roster\SinceImport` answers it three ways — the last
applied batch, the flips to Y per scored metric, and the flips per member —
and every one reads through the caller's predicate over `m`: the scope, the
toggle, a drill-down, a search. The number under a card therefore describes
exactly the people the card counts, the rule every other figure on My Roster
Status obeys (§4.4).

Three rules bound it. A **first appearance is not a flip**: somebody who
arrives with a Y was never chased. A **flip to N is a loss**, never counted as
met. And it reads only what an import wrote — never a contact, a progress
value or an assignment — so it can never claim credit for a call the roster
has not yet confirmed. My Roster Status prints the total in the banner
(`+3 requirements met since the import of 4 Sep`) and each metric's figure
under its card; the Committee Dashboard tallies the per-member flips into a
**Newly met** column per division, area and team, sortable like the rest.
Before the first applied import, nothing is printed rather than a zero.

### 10.2 The import forms

The roster import asked "what this import is" with a bare label above three
radios and a team select beneath all three, as though it applied to each. It
is now one `fieldset` with the question as its `legend`, and the team chooser
sits indented under the Team option it belongs to. The contact import (§8.7)
opened with the column manual and put the form beneath it; the form is now
first — choose the file, the officer and the team — and the manual folds
below under "What the file needs to contain", linked from the file field.
After a discard, or a file that would not stage, the officer and the team come
back chosen: the next file is nearly always for the same pair.

### 10.3 Manage Teams, grouped and findable

Ninety-six rows in a flat list, captioned "grouped by area" of a list that
was not. The rows are now one `<tbody>` per area, named areas first and
`(No area)` last, each under a heading row that counts its teams; and a find
box on the roster's word rule (`RosterPage::searchTokens()`, §7.1) over the
team's name, its area and its division, filtered in PHP over rows already
read. The count of everything is kept for the sentence beside the box, and a
find that lands on nothing says what it looked for.

### 10.4 Import History paged, and the Audit Log asked about one member

The list of imports stopped at fifty with no count and no way past it. It is
now counted and paged on its own `bpage`, so it never collides with a change
list's `page`; a member's history links to their card (§9.1). The Audit Log
gained the question it could not answer — "everything that happened to
1234567" — as a member-number filter that resolves the number to the member
row and, where one exists, the account row, because a purge names the member
and a grant names the account. A number nobody holds matches nothing, not
everything; the filter narrows the others rather than replacing them.

### 10.5 The Roster Change Form's Enter key, and its codes

Enter in any field submits the first submit button in a form, and on the RCF
that was "Load the team", which threw away every row typed so far. A
visually hidden Download button now comes first, `tabindex="-1"` and hidden
from assistive technology, so Enter downloads and a keyboard reaches only
the visible one. The "What the codes mean" legend, shut behind a `<details>`
on every width, follows §8.1's fold: open beside the rows on a desktop, a
56px label on a phone.

### 10.6 The Status page's words

Mail off is the shipped state (`CLAUDE.md`), so the health check says
**Disabled** in green rather than amber; its migration hint names `/setup`
before `php bin/migrate.php`, because this host has no shell; and the page
ends with a way into the application and to Setup instead of nowhere.

---

## 11. Open items

Carried from spec-v1 §12 where they bear on v2, plus those this document
raises.

| # | Question | Assumption today |
| --- | --- | --- |
| V2-1 | Should a produced form be **kept**, rather than only downloaded and logged? A `form_batch` row would answer "what did we send them in March", and the audit row currently answers only "that we sent one". | **Answered by Phase 11 (§12): kept.** Somebody asked the question the log cannot answer — "was an RCF ever submitted for this member, and where did it stop" — within a month of the feature reaching them. `rcf` and `rcf_row` hold what was printed; the file is still unlinked. |
| V2-2 | Should an RCF be able to **apply itself** to the roster once Rodeo Houston has processed it? | No. An import refreshes what Rodeo Houston knows and this application never writes their columns from anywhere else (`CLAUDE.md`). A form is a request, and the next roster import is the answer. |
| V2-3 | Which form is next? | Undecided. The menu at `/forms` is shaped for it. |
| V2-4 | Should the officer lists be **scoped** rather than committee-wide (§2.2)? | Committee-wide, because the sponsor for a new recruit must be a VC or higher and is frequently on another team. Names and titles only. One line to narrow if it is ever unwanted. |
| V2-6 | ROOKIE and WAIT LIST are checkboxes in the cells but the form's printed instructions beside them still say `y/n` and 'Please enter "Yes" or "No"'. Which does Rodeo Houston actually read? | The cells, because that is what their workbook now holds and what a reader ticks. Worth one question to the membership office; if they want text, it is a two-line change and the checkbox formats stay. |
| V2-5 | Should the sub-committee heading at `G5` carry the division (`Division - Team`) or the team alone, as `Subcommittee 1` does? | It carries the division. The field is six columns wide, it names what the whole form is about, and the per-row column — the one Rodeo Houston reads as `Subcommittee 1` — carries the team alone. |
| V2-6 | Should `import_change` be **retained forever**, or aged out with the show year? A full first import writes 1,954 rows and a monthly refresh a few hundred; ten years is comfortably inside a table this shape. | Retained forever, like every other import record. Revisit only if it is measured to be a problem, and a roll-up would then have to keep `dropped` and `returned` in full — they are the reason it exists. |
| V2-8 | Should the **Result** column (§6.2) appear on View My Roster too? | Not yet. That screen is a reference view sorted by name, not a working list, and its expansion already carries the history the word summarises. The column earns its width where the next call is being chosen. Unchanged by §7, which gave that screen the write and not the word. |
| V2-9 | Should a search on My Roster Status (§7.1) **include the complete** automatically, so a found member is always drawn? | No. The banner counts the match and the list's empty state says why the row is not there, with the way to draw it beside the sentence. Widening `show` because a word was typed is a filter the officer did not set. Revisit if the sentence is measured to be missed. |
| V2-7 | Should the team default apply to **View My Roster** as well? Its team filter is Senior Officer and above, and unchanged by this phase. | Not yet. That screen is a search over a roster rather than a working list, and starting it narrowed would make a search that finds nobody look like a member who is gone. |
| OI-12 | Multi-year contact history reporting (spec-v1 §12) | Still deferred; the data is retained unconditionally. `import_change` is the shape the answer will take when it lands. |
| OI-4 | Retention rule for dropped members (spec-v1 §12) | Flag only; an Admin confirms the purge. |
| V2-10 | Should a **Senior Officer** — a Division Vice Chairman — see the forms made by the Officers on their teams, between "mine" and "everyone's" (§12.3)? | Not yet. The request named Admins and Executive Officers, and a Vice Chairman marking their own form sent is the ordinary case. It is one more group on `/rcfs` and one scope predicate when somebody asks. |
| V2-11 | Should the **Division Chairman's numbered form** be generated here, from the tracked lines — pick lines from several officers' forms, number them, download one RCF? The feedback that produced §12 asked exactly this: a forwarded form will not do because theirs must be numbered. | Not yet; the tracking has to exist first, and it now does. The shape is clear — a picker over `rcf_row` where `sent_to_rosters_on IS NULL`, the same writer, the serial written back to every line it took — and it would make `serial` a fact this application produced rather than one it was told. Worth doing when the Division Chairmen say so. |
| V2-12 | Should "in the roster" (§12.5) compare the **value** the import wrote to the value the line asked for — the new title, the new team — rather than the field alone? | Not yet. A title change that landed as a different title is rarer than the spellings differing, and a line that reads "yes" against a different title is checked in one tap on the member card. Revisit if a false "yes" is reported. |
| V2-13 | Should `upload_forms` (§14.1) be **widened** below Admin — to the Executive Officers, or to every officer for their own forms? | Admin, as the request said, and its own row so the widening is one line. A Division Chairman uploading the numbered forms they send would be the natural next holder; an officer uploading would see their own under *Your RCFs* and nothing else, since `mayView()` is unchanged. |
| V2-14 | Should the **uploaded file itself** be kept, so Download again on an uploaded form returns the original bytes rather than this application's rendering of what was read? | No. A filled-in form is personal data and nothing here keeps one on disk (§1.4); the record holds what was read, the sha256 recognises the file, and the rendering is the template cell for cell. Revisit if a Division Chairman needs the exact original back. |

---

## 12. Track RCFs

Phase 11. The first feature to come out of a real user rather than a review,
and the one the v2 handoff said to expect: **"revisit when somebody asks the
question the log cannot answer"** (§11 V2-1). Somebody did, within a month of
Create Forms reaching them.

### 12.1 The question

An RCF travels. A Vice Chairman generates it and emails it to their Division
Chairman; the Division Chairman numbers it — the box at `J1`, "CHANGE FORM #
(DC USE ONLY)" — and sends their own numbered form to Rodeo Houston's
membership office ("Rosters"); Rosters process it, and the next roster
import shows the change. The Chairman is copied on most of it.

The feedback, with names replaced by titles:

> The goal would be to have an easy way to see whether an RCF was submitted
> for a particular member, especially after that member reaches out because
> they haven't received an email to pay dues or complete their background
> check. Right now, when something falls through the cracks, I have to figure
> out what happened and often end up sorting through tons of RCF emails to
> track down the status of one member.

and, on the second half of the same process:

> Some DCs take forever to send in RCFs after the VCs send them in. … each RCF
> sent by the DC has to be numbered, so simply forwarding the VC's RCF won't
> work.

So the thing to build is the pile of emails, sorted: every form this
application produced, who made it, and **where each line of it has got to**
— because the question is asked about a *member*, and a member is a line.

### 12.2 What is kept

Phase 9 built the file, sent it, unlinked it and kept one audit row. Phase 11
keeps the form: `rcf` is one generated form and `rcf_row` one filled line of
it, written in the same request that sends the file, after the file is built
and before its body goes out. A row there means a form really left; a form
that cannot be kept is not sent.

**What is kept is what was PRINTED, not what was picked.** The submitter as
`Name, Title`, the sub-committee as `Division - Team`, every cell of every
filled row exactly as `RosterChangeForm::draw()` wrote it. So a form can be
downloaded again, byte for byte, without the roster having to still say what
it said then — and it will not, if the form was a removal and it worked. A
form is a request; the roster changes because the request was granted, and
the record of the request must not change with it. A test draws the sheet
from the original input and from the kept rows and holds the XML equal, after
changing the member's title in between.

Blank rows are not stored: a three-person form is three rows, at the
positions they were typed in, and regeneration prints blank between them
exactly as the original did. `member_id` is resolved from the number the
officer typed, once, unscoped, so the member card can list the forms about a
person — it is a link, and the card re-checks scope like every other read.

Both tables are **records** in the `CLAUDE.md` sense: no import writes them,
nothing deletes a row, and `tests/admin_test.php`'s list of tables that must
never lose one names both. The file itself is still built in `var/exports`,
unlinked as soon as it is sent, and downloaded by POST (§1.4). Nothing about
"PII leaving the building" is relaxed by keeping the request.

### 12.3 Who sees what

Two groups on one screen, and one new row in the matrix:

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `create_forms` (existing) | Officer | Scoped — and it now also means *may see the forms they made* |
| `view_all_forms` | Executive Officer | **Everywhere** |

`/rcfs` opens on **the caller's own forms**, for anybody who may make one.
Below them, for a holder of `view_all_forms`, **everybody else's**, with who
made each — the request's "show the ones I generate at the top and the ones
I have access to in a subgroup below". `view_all_forms` is the first
capability with an Executive Officer floor and an Everywhere scope, and both
halves are deliberate: the question is committee-wide by nature — it is
asked about a member who fell between a Vice Chairman, a Division Chairman
and Rodeo Houston, and a scope would hide exactly the hand-off that failed —
and Executive Officer is who the forms already pass through, because a
Division Chairman numbers and forwards them. Transcribed a second time in
`tests/access_test.php`, as every row is.

**Whoever may see a form may track it.** A Vice Chairman marks their own
form sent to the Division Chairman; the Division Chairman numbers anybody's
and marks it sent to Rosters. A form the caller may not see is `null` from
`RcfTracking::one()` and the route's 404 — the same answer an out-of-scope
member gets, for the same reason.

`RcfTracking::mayView()` is the whole rule, in one place, so the list, the
form, the search and the member card cannot disagree about it.

### 12.4 The screens, and why they are shaped this way

The request said to spend some time on the UX. These are the decisions.

**The list opens with a search box**, before either group. The question that
brought the screen into being is about one member and is asked with a phone
in one hand; the groups are what you scroll to when you are the Chairman
with a Tuesday to spend. It finds a member by name or number **on any form
the caller may see**, every word landing (§8.3), over the printed name and
the number — the same rule as the roster's search, on the columns this table
has. A newcomer typed in by name is found by that name.

**Each form is a row of fractions.** `RCF #`, `To the DC`, `To Rosters` and
`In the roster` each read *n of m* lines, in a chip whose colour says done,
part done or not started — always with the numbers, never the hue alone
(spec-v1 §8.3). A form whose lines have gone different ways is visible as
such from the list, which is where "where did the breakdown occur" is
answered without opening anything.

**One form is a table of its lines with three controls each**: an RCF number
box and two date boxes. Per LINE and not per form, because the request said
so and because it is right: the Division Chairman bundles lines from several
officers' forms into one numbered form of their own, so the number belongs
to the line, and a form the Division Chairman split in two has two numbers.

**But the ordinary case is that the whole form went at once**, so the table
has an **Every line** row above the lines, and two **today** buttons above
the table:

* A value typed into the Every-line row is written to every line and **wins
  over the lines below it**. Otherwise each line's own field is written as it
  came back, and a date box emptied clears that date. Stated once on the
  screen, once in `RcfTracking::track()`, and held by a test that types both
  at once. The alternative — the line winning — would make the whole-form
  row useless the moment any line carried a value, because every line's box
  arrives filled in with what it already has.
* **"Sent to the Division Chairman today — every line not yet dated"** and
  its Rosters twin date only the lines that have no date on that step. Lines
  already dated keep their day, so the button is safe to press twice and safe
  to press after one line was dated by hand. Each button is its own form, so
  pressing one never submits the table below half filled in. "Today" is
  Houston's today (`app.display_timezone`), not UTC's: after seven in the
  evening those are different days.

**Enter saves.** The tracking form has one submit button, so there is nothing
for the Enter key to reach first (§10.5's lesson).

**Download again** rebuilds the file from the kept rows (§12.2), logs it as
`regenerate_form` — its own verb, so "how many went out" and "how many were
re-sent" are different questions — and counts it on the form's page. A POST,
for the reason the first download is.

**Every line links its member to the member card**, with `from=rcf` and the
form's id as `back`, re-whitelisted through the card's own rule (§9.1), and
**the member card lists every form the member is on** — newest first, each
with its change, who made it, and the four facts — because the question is
asked about a person and that is the person's page. Lines are shown to anyone
who can see the member; a Captain reading that the Vice Chairman sent a form
about one of their people is the point. Each line says whether *this* caller
may open the form it is on, and links only then.

**Create Forms says where the last form went.** §9.12's "Your last form"
sentence now ends in **Track it**, because there is finally somewhere for a
streamed download to lead.

The tables transform at 720px like every other (spec-v1 §8.2): a stacked card
per line on a phone with 56px controls, the paper form's row order at a desk
with the controls at 40px, as the RCF grid already does and for the same
reason. Both screens are asserted under spec-v1 §10's 100KB.

### 12.5 The fourth step is derived, never typed

Generated, to the Division Chairman, to Rosters — and then **in the
roster**, which nobody types. `RcfTracking::landed()` reads it out of
`import_change` (§3) at read time: a line has landed when an applied import
*after the form was generated* says what the line asked for —

| `*TYPE` | landed when `import_change` holds, for that member number |
| --- | --- |
| `A` | `created` or `returned` |
| `R` | `dropped` |
| `T` | `updated` on `title` |
| `S` | `updated` on `team` |
| `S & T` | `updated` on `team` or `title` |

— and the day it landed is the **first** such import. A line with no member
number cannot land, and the screen says so beside it: an addition typed in
by name alone has nothing for the import to be filed under yet.

A stored flag would be somebody's opinion of what the roster says. The roster
says it itself, on exactly the day the import ran, and §3's record was built
to be read this way. One query for however many lines, on every list.

### 12.6 What it never does

* **A form never writes the roster.** §11 V2-2 stands. Nothing reads `rcf`
  to change a member, and the import never writes `rcf`.
* **Nothing deletes a form or a line.** Both are on the protected list.
* **A serial is what somebody typed.** Free text, thirty-two characters,
  bounded rather than refused: the Division Chairmen's numbering is theirs
  (V2-11 is the day it becomes ours).
* **Every tracking change is audited** — `track_form`, one row per save,
  the lines that changed with before and after — and a save that changed
  nothing writes nothing, not even the audit row. Who last tracked a line,
  and when, is also on the line, so the screen can say "tracked by Erin
  Delta, 3 days ago" without a join to a log.

### 12.7 The rest of the feedback

The second paragraph — Division Chairmen forwarding rather than re-typing,
and the numbering that stops them — is V2-11, and this phase is its
prerequisite rather than its answer: the numbered form is produced *from*
tracked lines, and there were no tracked lines. The per-line serial is the
half of it that lands now.

---

## 13. Look Up Members

Phase 12. The second feature to come from a real user, and the first for the
Admin's desk rather than an officer's phone: **paste a list of member numbers
and see where each one stands**, on one screen, in the order pasted.

### 13.1 The question

Lists of member numbers arrive from outside this application all the time.
Rodeo Houston's membership office writes back about a dozen people; a
Division Chairman forwards an email naming eight; a spreadsheet has a
column of forty. For every one of them the Admin wants the same things —
who are they and where are they filed, are they on the roster or not, when
did we first see them, what did the last import change about them, and was
a Roster Change Form ever made that named them, by whom and when — and until
now that meant one member at a time through Import History, the member card
and Track RCFs. Forty people was forty round trips.

Everything the screen shows already existed: the member row (spec-v1 §5.2),
`import_change` (§3) and `rcf_row` (§12). This phase reads them together,
for a list, and adds no table, no column and no write.

### 13.2 Reading the list

The box asks for "comma-separated", and what arrives is whatever the last
place the numbers lived produced. The reading is therefore **generous and
the report exact** — `Rerm\Admin\MemberNumbers`, pure, with every case
transcribed in `tests/lookup_test.php`:

* **Separators.** Commas, spaces, new lines, tabs, semicolons, pipes and
  slashes all separate, so a column copied out of a spreadsheet, a
  sentence from an email and a list typed with the spaces in the wrong
  places are all the same list. Quotes, brackets, a `#` or `№` before a
  number and the punctuation a sentence leaves behind are read past.
* **What Excel does.** A General cell holding a member number as a float
  arrives as `1234567.0`, or as `1.234567E+6` when the column is narrow, or
  as `1,234,567` when it was formatted with separators. Each is read as the
  digits it meant and **reported as read** (`1234567.0 → 1234567`), so
  nothing is reshaped silently. A fraction that is not zero is left as it
  came: `1234567.5` is nobody's number.
* **Leading zeros are kept.** The natural key is a string (CLAUDE.md), and
  `0123456` is not `123456`. But a person reading a number off a screen
  that dropped the zeros meant the member who has them, so a digits-only
  number the roster does not hold is matched against the roster's numbers
  with *their* leading zeros removed — **exactly one match** is taken and
  the row says `typed 43101`; two would be a guess, and neither is taken.
* **Words are set aside and named.** A pasted column heading, an "and", a
  note: anything with no digit in it is listed under Ignored, never
  silently dropped. Repeats are counted and the number is listed once.
  Case does not make two numbers of one.
* **A run of digits is never split.** Fourteen digits is two numbers run
  together to a person and one unreadable number to this application,
  which does not know where the split goes. It is looked up as typed,
  found nowhere, and printed with the hint that says so. Every number the
  roster does not hold is listed with what its shape suggests — too short,
  not all digits, run together — or with nothing, when nothing does.
* **Three hundred at a time.** The Roster Change Form's picker draws the
  same line (§2.4) and for the same reason: past it, the page stops being
  a thing somebody reads and becomes an export, and the export is a
  different screen with its own audit row. Numbers past the cap are listed
  as not looked up, ready to paste on their own; a whole spreadsheet pasted
  by mistake is cut at 64KB and the screen says so.

### 13.3 The capability

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `look_up_members` | Admin | Everywhere |

Its own row rather than a second use of `import_roster`, for the reason
`import_contact_history` is: it reads what the imports recorded (§3) *and*
what the forms recorded (§12), across the whole committee, and neither of
those powers implies the other. Admin because the request said so, and
because the screen is unscoped by nature — the member being asked about is
the one whose team is not known, which is exactly what a scope would hide
(the same decision Import History made, §3.3). An Admin holds
`view_all_forms`, so every form line on the screen is one they may open.

### 13.4 The screen

`/lookup`, the box and then the answer. The decisions:

**The rows are in the order given.** The list was pasted from somewhere,
and a table in the same order reads across against it. Sorting would be a
second order the person did not choose; the number is the first column so
the cross-reference is one glance.

**The report comes before the table**, in a card, so the table can be
trusted: how many numbers were read, how many members found, how many not
on the roster, how many repeats set aside, how many words ignored — each
then listed by name. What was typed stays in the box, so a wrong number is
fixed in place rather than pasted again.

**One row is nine things**: number, name (a link to the member card), title
as imported, team, division, **Roster** (On the roster / Dropped, by which
import / Purged, when — three words, purged winning over dropped, because a
purge is deliberate and a drop is undone by the next file), **First seen**
(`first_imported_at`, with the `created` import as a link when the record
reaches back that far), **Last change** and **RCFs**.

**Last change is the last *import*, not the last cell.** One file can move a
member's team and title at once, so the column shows every field the most
recent import that touched them changed — labelled as Import History
labels them, before → after — with that import as a link to the member's
whole history. Three other answers are three different sentences, because
they are three different facts: *None since they appeared* when the only
row is their `created`; *None recorded* when there are no rows at all,
which means they predate the record (every member created since §3 has a
`created` row); and *Dropped from the roster* or *Back on the roster* when
that is what the last import did.

**RCFs are a fold on the row.** "Was a form ever made for them" is answered
by the count in the summary — *1 form*, *None* — and "by whom, and when"
by opening it: each line with the day the form was generated (a link to the
form), who generated it, what the line asked for, the sub-committee, the
RCF number and the two tracked dates, and whether the roster shows it —
the same facts the member card lists (§12.4), read through the same
`RcfTracking` class in one query for the whole page.

**The list is POSTed, and a GET looks it up too.** Three hundred numbers is
longer than a query string the server will carry, so the box posts; the
POST is CSRF-checked like every other, and re-renders rather than
redirecting because nothing was written and a 303 would have to carry the
whole list to draw the same page (§9.11 is for writes). The same route
answers a GET with `numbers`, which is how a short list is a link and how
**the way back from a member card keeps the list**: a name links to the
card with `from=lookup`, the numbers ride in `back`, bounded and
re-whitelisted like every other way back (§9.1).

The table transforms at 720px like every other (spec-v1 §8.2): a card per
member on a phone, with a cell that holds a date, a link and a list drawn
as one block so the card's label/value row has one thing to place. The
page is asserted under spec-v1 §10's 100KB with the fixture's rows.

### 13.5 What it never does

* **Nothing writes.** No table, no column, no `INSERT`, `UPDATE` or
  `DELETE` anywhere in `LookupPage` or `MemberNumbers`, and a test reads
  both for exactly that. A lookup is not audited, for the reason a roster
  view is not: it leaves nothing but the screen.
* **Nothing is dropped silently.** Every token that was not looked up as a
  member is on the screen with why.
* **Nothing is guessed.** A digit run is not split; a number matching two
  members by leading zeros is matched to neither; a word is a word.

---

## 14. Upload RCFs

Phase 13. The third feature to come from a real user, and the other half of
§12: Track RCFs keeps every Roster Change Form **this application** made,
and most of the forms in circulation were not made here. A Vice Chairman
fills in the Excel template by hand and emails it; the Division Chairman
numbers it and forwards it; the Admin is copied on all of it. For those
forms the question of §12.1 — "was an RCF ever submitted for this member,
and did Rodeo Houston process it" — is still an email search. So: **upload
the forms that came in by email, read them into the same record, and show
every change requested, however it got here, with the import that fulfilled
it.**

### 14.1 Who may upload

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `upload_forms` | Admin | Everywhere |

Its own row, because the request said "Admins, and we might include other
officers later": widening it is one line in `Capability::minimumLevel()`
and the transcribed row in `tests/access_test.php`, and nothing else moves.
Everywhere rather than Scoped because an uploaded form names whoever its
author put on it, from any team — the uploader did not pick them from a
scoped list, and a scope check per line would refuse exactly the forms
worth keeping. What the level decides is **who may add a form to the
record**; who may *see* a kept form is still §12.3's rule
(`RcfTracking::mayView()`: the account that kept it, and every holder of
`view_all_forms`), so widening this capability to an officer gives them
their own uploads under *Your RCFs* and nothing of anybody else's.

### 14.2 Two steps, because a kept form is permanent

`rcf` and `rcf_row` are records (§12.6): nothing deletes a row. A form read
wrongly and kept is therefore kept for good, and the only chance to notice
a wrong column, a misread date or a file that is not an RCF at all is
**before** it is written. The upload is the same two steps as every other
load in this application (spec-v1 §6.3, §6.7):

1. **Read.** `/rcf-upload` takes several `.xlsx` or `.xls` files at once —
   the form on Track RCFs posts straight to it — and stages what it read in
   `rcf_upload_batch` and `rcf_upload_file` (migration 012). Nothing is
   written to `rcf`. The files themselves are read from PHP's own temporary
   upload and **not kept**: a filled-in RCF is personal data (§1.4), and the
   sha256 recorded on the staged file answers "have we kept this one
   already" without keeping a byte of it.
2. **Keep.** The preview shows each file's header and lines exactly as they
   were read, every doubt the reader had, and a tick box per readable file.
   *Keep these forms* writes the ticked ones to `rcf` and `rcf_row` through
   the same `RcfStore` the generator uses, in one transaction, and logs one
   `upload_form` audit row per form. *Discard* throws the batch away. A
   batch nobody keeps is swept after `import.stage_ttl_hours`, like the
   other two.

The staging tables are **not records** — they are the preview, and `tests/
admin_test.php`'s protected list does not name them, for the reason it does
not name `app_user_team`: what they hold has never been in the record, and
a stale preview that could not be deleted would offer a Keep button for a
file somebody decided against.

### 14.3 Reading a form that a person filled in

`Rerm\Forms\RcfReader` is pure — no database — and every case below is
transcribed in `tests/rcf_upload_test.php` over generated fixtures. It
reads the Rodeo Houston template as people actually fill it in:

* **The file is read by its bytes, not its name** (`Spreadsheet::open()`,
  spec-v1 §6.1): `.xls`, `.xlsx`, and the same grid saved as CSV all read.
* **The columns are found by their labels, not assumed.** Every sheet is
  scanned for the row holding `MEMBER NAME` and `HLS&R NO`; the ten entry
  columns are taken from where `*TYPE`, `ROOKIE`, `CHANGE/ADD TITLE`,
  `PREVIOUS TITLE`, `WAIT LIST`, `REMOVE REASON`, `NEW SUB-COMMITTEE` and
  `INTERVIEW REQUIRED or SPONSORED BY` sit in that row or the two under it
  (the template splits them across three). A form with a column inserted,
  a row deleted or the header moved still reads; a label missing is said.
* **The entry rows are the numbered ones**: the rows under the header whose
  first column reads `1)` to `25)`, at the position printed. Without a
  numbering column, the twenty-five rows after the header block. A line is
  blank by `RosterChangeForm::entryIsBlank()`'s rule — the two tick boxes
  do not count.
* **The header cells are the ones after their labels**: the submitter after
  *Name & Title of whom is submitting this form:*, the date after *Date:*,
  the sub-committee after *Sub-Committee:*, the Division Chairman's number
  after *CHANGE FORM #* (in that cell, or the next non-empty one to its
  right), and the show year from `RODEO <year>` in the title.
* **What a person types is read as they meant it, and every reshaping is
  reported** beside the line, under *read as*: `s&t`, `S+T`, `T & S`,
  `ST` → `S & T`; `Add`, `Addition` → `A`; `Remove` → `R`; `Title` → `T`;
  `Team`, `Sub` → `S`. `4)`, `4.`, `4) Member Resigned` and `Member
  Resigned` → `4`. `Yes`, `Y`, `X`, `1`, `TRUE`, `√` tick a box; `No`,
  `N`, `0`, `FALSE` and blank leave it clear. A member number arriving as
  Excel's `1234567.0`, `1,234,567` or `1.234567E+6` is the digits it meant,
  and leading zeros survive (§13.2's rules, through the same code). A date
  typed as `3/1/2027`, `3-1-27`, `March 1, 2027` or `1 Mar 2027`, or stored
  as a real date cell, is the day it says. A name cell holding `Jane Sample
  - 1234567` with the number column blank is read the way the generator's
  own picker reads it (`RcfPage::parseMember()`).
* **What it cannot read it keeps and says, never guesses.** A type that is
  none of the five codes, or a remove reason that is none of the six, is
  kept **as typed** and the line is flagged — the form is a record of what
  was asked, and a line silently corrected to a code the author did not
  write would be a different request. An unreadable date leaves the form
  undated and says so. A file with no header labels, no sheet, or no filled
  line is **refused** by name, not staged, and never kept.

### 14.4 What the stage resolves, and what Keep writes

At stage time, once, exactly as the generator does at generation time:

* `member_id` from each line's number, unscoped (§12.2: it is a link, and
  the card re-checks scope). A line with a number and no name takes the
  name from the roster, and says so.
* `team_id` / `division_id` from the sub-committee label — `Division -
  Team`, or the team's name alone, or the division's — matched by name,
  case insensitively. Unmatched is `NULL` with the label kept as printed,
  as a generated form keeps a destination typed into a datalist (§2.6).
* `show_year_id` from the year in the title when a show year carries that
  label, else the active year, reported as assumed.
* **Duplicates.** A file byte for byte the same as one already kept is
  refused and names the form it is. The same file twice in one upload is
  refused the second time. A file whose date and member numbers match a
  form already kept — the Division Chairman forwarding the numbered copy
  of a form the Vice Chairman generated here — is flagged *looks like form
  #N* and its box is **unticked**; the Admin ticks it if it really is a
  second form.

Keep writes, per ticked file, one `rcf` with `source = 'uploaded'`, the
file's name and sha256, the uploader as `generated_by` and the moment of
keeping as `generated_at`; its lines as `rcf_row` through
`RcfStore::store()`, so an uploaded form and a generated one are the same
shape in every query that follows; and, when the form carried the Division
Chairman's number, that number as every line's `serial`, tracked by the
uploader — the form arrived numbered, so the number is a fact about every
line on it. The two sent-dates stay empty: the file does not say when it
went where, and a date nobody knows is not written.

**"In the roster" reads from the form's own date for an uploaded form.**
§12.5 counts an import *after the form was generated*; a form dated in
February and uploaded in October was fulfilled by March's import, which is
before it was kept here. So `RcfTracking::landed()` measures an uploaded
form from `form_date` (falling back to the keeping moment when the date
could not be read) and a generated form from `generated_at`, as before.

**Download again** on an uploaded form rebuilds the form from the kept
lines — the application's own rendering of what was read, cell for cell the
template, not the file that was uploaded, which was not kept. The page says
so. A generated form still regenerates byte for byte.

### 14.5 Every change, line by line

The request was for a table of **the tracked RCFs, generated here or
uploaded, by line**: the RCF date, the member, what they were, what the form
asks them to become, and — most importantly — **the import in which Rodeo
Houston fulfilled it**. Track RCFs gains that table between the search and
the per-form groups, over every line of every form the caller may see
(§12.3's rule, the same clause the search uses), newest form first:

| Column | Holds |
| --- | --- |
| **RCF date** | the day written on the form, as a link to it; under it, *made here by* or *uploaded by* whom, and the file it came from |
| **Member** | the printed name (to the member card, when the number resolved) and number; *rookie* and *wait list* when ticked |
| **Was** | what the roster held when the form was written: the previous title for a title change, the form's own sub-committee for a team change, both for `S & T`, *on the roster* for a removal, *not on the roster* for an addition |
| **Becomes** | what the line asks for: the new title, the new sub-committee, both, *Removed* with the reason, *Added* with the title and the sponsor |
| **RCF #** | the Division Chairman's number, with the two tracked dates under it |
| **Fulfilled by HLSR** | the day of the first applied import since the form that says what the line asked for (§12.5), as a link to that import on Import History, with what the import recorded — `Title: Committee Member → Captain`; else *not yet*, and *no member number to watch for* where there is nothing to match |

It opens on the lines **not yet fulfilled**, because that is the list of
requests still sitting with somebody; *Fulfilled* and *All* are one tap
away, and the search box above it still finds one member across every
form. It pages at `roster.page_size_desktop` and transforms at 720px like
every other table (spec-v1 §8.2).

### 14.6 What it never does

* **An uploaded form never writes the roster.** §11 V2-2 stands for a form
  that arrived by email exactly as for one made here: it is a request, and
  the next import is the answer. Nothing in `RcfReader` or `RcfUpload`
  touches `member`, and a test reads both for it.
* **Nothing deletes a kept form or a line.** `RcfUpload` deletes only its
  own staging rows, and only for a batch that was never kept; a kept batch
  stays as the record of what was uploaded, with each file's form beside
  it.
* **The uploaded file is not kept.** Parsed from PHP's temporary upload,
  never copied under `var/`, identified afterwards only by its sha256.
* **Nothing is guessed.** An unknown code is kept as typed and flagged; an
  unreadable date is blank and flagged; a likely duplicate is unticked and
  named; a file that is not a form is refused by name.
* **Nothing is silently dropped.** PHP accepts at most `max_file_uploads`
  files in one request and says nothing about the rest, so the screen
  states the number and the Admin uploads in batches of that many.

---

## 15. RCF Entries and the Approval Flow

Phase 14. The fourth feature to come from a real user, and the first that is
a **workflow** rather than a screen: a Vice Chairman asks for a change, the
request goes up a chain of approvers the Admin has drawn, and the person at
the top of the chain turns everything they have approved into one or more
Roster Change Forms that are kept and tracked exactly like the ones Create
Forms makes. The request, in the owner's words: *"individual RCF entries that
go up the chain for approval before finally being consolidated in to a single
giant RCF that will be treated the same as the ones we generate."*

### 15.1 Why it is a second workflow and not a change to the first

Create Forms (§2) is one officer producing one form for one sub-committee and
sending it on themselves. That is what a Captain does, and it stays exactly as
it is. What a Division Chairman actually does is different: they receive
several Vice Chairmen's requests, decide which to forward, and send Rodeo
Houston **one numbered form of their own** (§12.1, §11 V2-11). Today that
means re-typing lines out of several emailed forms into a new one. So the unit
here is the **line** — an *entry* — and the form is produced at the end, from
whatever reached the top of the chain, by the person whose signature it goes
out under.

Three words, used exactly:

* An **entry** is one requested change — one line of a future RCF, in the
  form's own vocabulary (§2.1): the ten cells, plus the sub-committee the
  line is about.
* An **approver** is the account that signs off another account's entries.
  The **flow** is the table of who approves whom, drawn by an Admin on
  *Create Approval Flow*. The **chain** for an entry is requester → their
  approver → that approver's approver → … → an account whose approver is
  *nobody — the top of the chain*. The **final approver** is that last
  account.
* An entry is **approved** when the final approver has approved it, and
  **generated** when the final approver has put it on a consolidated form.
  The form is then an ordinary kept form (§12.2), with `source =
  'consolidated'`.

### 15.2 The capabilities

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `create_rcf_entries` | Senior Officer | Scoped |
| `approve_rcf_entries` | Senior Officer | Everywhere |
| `generate_consolidated_rcf` | Senior Officer | Everywhere |
| `manage_approval_flow` | Admin | Everywhere |

**Senior Officer is the floor on the first three** because the request said
"Vice Chairmen and above": a Vice Chairman is a Senior Officer (`CLAUDE.md`,
the title map), and a Captain is not. A Captain still fills in a Roster
Change Form on Create Forms and sends it to their Vice Chairman by hand;
whether they should be able to submit entries instead is §11 V2-15.

**`create_rcf_entries` is Scoped** for `create_forms`' reason (§1.3): the
member picker reads through `ScopedQuery::forUser()`, so a Vice Chairman
picks from the team they are scoped to and nobody else. The free-text half
of the same control still takes a member who is not on the list, exactly as
on the form (§2.3).

**`approve_rcf_entries` and `generate_consolidated_rcf` are Everywhere**
because what they cover is decided by the **flow**, not by the roster: an
entry routed to an approver is theirs to approve wherever the member sits,
and the flow is an Admin's deliberate act (the shape `upload_forms` has, for
the same reason — "whoever its author put on it"). The level says who may
hold the power; the flow says which entries it reaches. An account outside
every chain holds both capabilities and has nothing to approve and nothing
to generate, which is the honest answer.

**`manage_approval_flow` is Admin**, its own row, because the flow decides
whose signature a request goes out under. It is not `designate_admin` reused:
drawing the chain and granting levels are different powers, and the owner
may want a Chairman to hold one without the other.

Transcribed a second time in `tests/access_test.php`, as every row is.

### 15.3 The flow

`rcf_approver` (migration 013): one row per account, `approver_user_id` and
`is_top`. Three states, and all three are shown on the screen in words:

| State | Means | An entry submitted by this account… |
| --- | --- | --- |
| not set | no row, or neither value | **is refused**, with a sentence naming the screen that fixes it. A Vice Chairman whose approver was never drawn must not have their requests silently approved, and must not have them silently lost either. |
| approver = X | X signs off their entries | waits on X |
| top of the chain | nobody is above them | is **approved the moment it is submitted**, with themselves as final approver, and goes straight to *Consolidate RCFs* |

An **Admin with no row is treated as top of the chain**: an Admin who files
an entry is the person who would otherwise draw their own approver.

**A cycle is refused**, at save time, naming the accounts in it. The whole
save is one transaction and a refused save writes nothing: a chain that
loops is a request that never reaches anybody. The walk is a pure function
(`ApprovalFlow::walk()`) over the proposed table, so the test can hand it a
loop without a database. The chain is also walked again at approval time
with the accounts the entry has already passed through, and an account seen
twice ends the chain there rather than looping — the flow can be redrawn
while an entry is in flight. One asymmetry is deliberate: an **approver**
with nothing drawn above them ends the chain for the entries they approve
(`ApprovalFlow::nextAfter()`), where a **requester** with nothing drawn is
refused. A half-drawn table is the Admin's to finish, and an approver who
cannot act on what is in front of them helps nobody; the approvals screen
says "then ready for you to generate" beside the row, so nothing happens
unannounced.

**The flow is current state, not a record**, like `app_user_team` (the
reasoning in `tests/admin_test.php`): a redrawn approver replaces the old
one, and the history is in `audit_log` as `set_approver`, before and after.
Nothing deletes a row; "not set" is written as both values empty.

Only accounts at Senior Officer and above, and active, are listed on either
side of the table. An account deactivated by an import after being named
somebody's approver leaves their entries waiting on nobody who can act;
re-routing is §11 V2-16.

### 15.4 An entry's life

`rcf_entry` carries the ten cells as `rcf_row` does, the sub-committee the
line is about (`division_id` / `team_id` and the printed label), who
requested it and when, and one of five states. `rcf_entry_step` is the
record of every hand it passed through — submitted, approved, returned,
withdrawn, generated — with the actor, the moment and the note, so a screen
can say *approved by Bob 2 Oct, waiting on Carl* without parsing the audit
log.

```
submitted ──► pending (with the first approver)
                 │  approve: next approver, or…
                 ├──────────────────────────► approved (final approver named)
                 │  return, with a note                  │  generate
                 ├──────────────► returned               └──► generated (rcf_id, rcf_row_id)
                 │  the requester withdraws
                 └──────────────► withdrawn
```

* **Submitting** is the Roster Change Form's own grid — the same five rows,
  the same ten controls, the same member picker, drawn by the same partial
  (`app/views/rcf-grid.php`) from the same `RcfPage::page()`, so the two
  screens cannot drift. Every filled row becomes one entry, resolved by
  `RcfPage::formFromInput()` exactly as a line of a form is (§2.6): nothing
  typed reaches the record unresolved. The sub-committee chosen for the grid
  is written on every entry it produces, because an RCF is about one
  sub-committee and a removal or a title change does not say which team the
  member is on — the heading does.
* **Approving** advances the entry to the approver's own approver, or marks
  it approved when there is none. One tick box per entry and one button, so
  a Division Chairman with eleven waiting approves them in one tap; a
  returned entry takes a **note**, because "no" without a reason is a
  request the Vice Chairman has to ring about.
* **Returning** ends the entry. The requester reads the note on their own
  list and submits a corrected one; the returned one stays, as the record
  of what was asked and what was said.
* **Withdrawing** is the requester's, while an entry is still pending — a
  resignation that was withdrawn, a name typed wrong. It ends the entry the
  same way.
* **Generating** is §15.5. An entry on a form is `generated` and names the
  form and the line, so the entry's own list links to the form, and the
  form's page says which entries it was made from.

Every state change is one `rcf_entry_step` row and one audit row
(`submit_rcf_entry`, `approve_rcf_entry`, `return_rcf_entry`,
`withdraw_rcf_entry`, `generate_consolidated_rcf`), and nothing deletes an
entry or a step: the two tables join `tests/admin_test.php`'s protected list.

**Who sees an entry**: its requester; the account it is waiting on; every
account that has acted on it; its final approver; and every holder of
`view_all_forms` — `RcfEntries::mayView()`, one rule. Track RCFs (§12)
gains a section, **RCF entries not yet on a form**, listing every pending or
approved entry the caller may see with where it is sitting, because the
question §12.1 asks — "where did it stop" — is now asked about a request
before it is a form.

### 15.5 Consolidating

*Consolidate RCFs* shows the final approver every entry that ended with
their approval and is not yet on a form (an Admin sees every such entry),
grouped the way the forms will be cut, with a tick box each — all ticked,
because the request is to take **all** of them — and one choice:

| Group by | Heading at `G5` | When |
| --- | --- | --- |
| **Division** (default) | the division's name | the Division Chairman's bundle: one numbered form for the division, however many teams the lines came from — §12.1's second paragraph, and the reason this phase exists |
| **Team** | `Division - Team` | the Vice Chairman at the top of a short chain, whose form is about one team |

Within a group, lines are ordered by team then by name, and **a group of
more than twenty-five is cut into as many forms as it needs** — the paper
form has twenty-five rows and so does the file (§2.4). The cut is a pure
function (`RcfEntries::cut()`) and the test hands it fifty-one entries. An
entry under the placeholder division groups under its team, unprefixed:
`(No Division)` is still never printed (§2.2).

*Generate* writes each form through the same `RcfStore::store()` as Create
Forms, with `source = 'consolidated'`, the generator as submitter (`Name,
Title`, read from their member row), today in Houston as the date, and the
active show year; marks every entry it took as `generated` with the form's
id and its line's id; writes one `generate_consolidated_rcf` audit row per
form naming the entries; and lands back on the screen with the forms listed
under *Forms you have generated*. **It does not download anything.** One
POST cannot send three files, and a form that is kept before it is sent is
the record §12.2 wanted; the download is the form's own page, where every
other kept form is downloaded from, so the generator reads the form over
before it goes. A consolidated form's download is logged like a
regeneration (`regenerate_form`), because that is what it is: the file
rebuilt from the kept lines.

A consolidated form is then an ordinary kept form in every query that
follows — numbered, dated, searched, listed line by line, watched for in
the roster (§12.5, §14.5) — and `Track RCFs` and the form's page say
*Consolidated* beside it with how many entries it was made from.

### 15.6 What it never does

* **An entry never writes the roster**, approved or not, generated or not.
  §11 V2-2 stands for the third time: a form is a request, and the next
  import is the answer. Nothing in `ApprovalFlow` or `RcfEntries` touches
  `member`, and a test reads both for it.
* **Nothing deletes an entry, a step, an approver row, a form or a line.**
* **Nothing is sent.** Approvers are not emailed: `mail.enabled` is false by
  design (`CLAUDE.md`) and the menu tile says how many are waiting. A
  notification is §11 V2-17, and it has to be designed through the
  interlocks.
* **Nothing is guessed about who approves whom.** An account whose approver
  is not drawn is told so and refused; it is never routed to a default.
* **A refused save of the flow writes nothing.** A cycle is named, not
  partially applied.

### 15.7 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-15 | Should **Captains** submit entries too, so a Vice Chairman approves them instead of receiving a form by email? | Not yet; the request said Vice Chairmen and above. Widening `create_rcf_entries` to Officer is one line in `minimumLevel()` and the transcribed row — the flow and the screens need no change. |
| V2-16 | What happens to entries **waiting on an account that is deactivated** or removed from the flow? | They wait. An Admin can see them on Track RCFs; re-routing them (to the account's own approver, or to a named one) is the natural next write on *Create Approval Flow*. |
| V2-17 | Should an approver be **told** something is waiting? | No. Mail cannot send (`CLAUDE.md`), and a count on the menu tile and the approvals screen is what a signed-in person sees. If the owner wants mail, it is designed through the four interlocks of spec-v1 §3.3a. |
| V2-18 | Should an approver be able to **edit** a line before approving it — fix a title, tick rookie? | No. What was asked is the record; an approver returns it with a note and the requester resubmits. An "amend and approve" that keeps both versions is the shape, if it is wanted. |
| V2-19 | Should the **grouping** offer a third cut — one form for the whole committee, for a Chairman at the top of every chain? | Not yet. A form's heading names one sub-committee; a committee-wide heading would be `Rodeo Express`, which is not a sub-committee Rodeo Houston recognises. Group by division and send several. |
| V2-20 | Should a **returned** entry be editable and resubmitted in place rather than typed again? | Typed again, through the grid. One tap less would be "copy this into the grid", which is a GET with the row prefilled — cheap when asked for. |

---

## 16. Sign In As

Phase 14.1. The first thing the owner asked for after Phase 14 landed was
not a change to the approval flow but a way to **test** it: a flow of three
accounts cannot be walked by one person without three logins, and asking a
Vice Chairman, a Division Vice Chairman and a Division Chairman to each
sign in and press a button is how a feature goes untested. So an Admin may
run their session **as another account** — seeing exactly what that account
sees, doing what it may do — and come back.

### 16.1 What it is, and what it is not

It is the Admin's own login, unchanged underneath, with the application
told to answer every question for a different `app_user` row. The PHP
session holds one more thing beside the auth token id — the id of the
account being acted as — and `Rerm\Auth\Auth::currentUser()` returns that
account, built by the same `loadUser()` the real login is built by. Its
level is its own effective level, its scope resolves through
`User::fromRow` exactly as it would for the person, every route guard and
every `Access` check and every `ScopedQuery` reads it, and the menu draws
that account's tiles. The Admin is `Auth::accountHolder()`, and the bar on
every screen says *Signed in as*, names the account, and carries **Back to
\<Admin\> (Admin)**.

It is not a second login: no token row is issued, no cookie changes, and
the acting-as cannot outlive the PHP session (1,440 seconds idle on this
host, `docs/hosting.md`) or a Sign out, which ends both. It is not
read-only: the whole point is to submit an entry, approve it and generate
the form, and a tool that could only look would not have answered the
request. And it is not a way to become another Admin.

### 16.2 The capability

| Capability | Minimum level | Scope | Why |
| --- | --- | --- | --- |
| `sign_in_as` | Admin | Everywhere | No member is the subject; the whole committee's data is seen under somebody else's name, and Admin is who the record already trusts with all of it. Its own row so it can be reasoned about and taken away on its own. |

Transcribed a second time in `tests/access_test.php`, like every row. Two
routes carry it: `/sign-in-as` (the screen and the start, guarded by the
capability) and `/sign-out-as` (the way back, **signed-in only**, POST with
a token, a no-op unless the session is acting). The second cannot be behind
the capability because it is pressed while the request runs as an Officer,
whom the capability guard would refuse — and all it can do is give an Admin
their own account back.

### 16.3 Five rules

1. **The holder's level is re-read on every request, never trusted from the
   session.** Before the acting-as key is honoured, `Auth` loads the real
   login and asks whether it is still an Admin and whether the target is
   still an active, non-Admin account. A grant revoked underneath, a target
   deactivated by an import, a target promoted to Admin by a designation —
   each ends the acting-as on the next request, with the key forgotten
   rather than ignored. A test plants the key under an Officer's session
   and reads the Officer back.
2. **Never another Admin, never a deactivated account, never yourself.**
   Each refusal is a sentence on the screen, each is asked again by
   `signInAs()` whatever the screen offered, and none of them writes the
   key. There is nothing an Admin would see as another Admin that they
   cannot already see, and anything done would be recorded under the wrong
   name.
3. **Every row written in between carries the Admin's id.** The pair
   `sign_in_as` / `sign_out_as` is written as the Admin, naming the account,
   and brackets the window; and every `audit_log` row written through
   `Rerm\Audit\AuditLog` while acting carries `acting_admin_user_id` in its
   payload beside the account's id in `actor_user_id`. The actor column
   keeps the account, because that is who the application ran as and what
   every screen, filter and `rcf_entry_step` records; the marker says whose
   hand it was. Switching straight from one account to another signs out of
   the first on the record first, so every in has its out.
4. **The account's password is not the Admin's to choose.** The forced
   first change (spec-v1 §3.2) pins the person themselves to `/password`;
   while acting it does not apply — a granted account nobody has signed in
   to yet is exactly the one an Admin walks a flow with — and `/password`
   itself is refused with a sentence pointing at Designate Users, where a
   reset is an Admin's act under the Admin's name.
5. **Nothing else changes.** No screen asks whether it is being acted
   through. A Senior Officer's roster is their division whoever is looking;
   an entry submitted as a Vice Chairman routes where the flow says a Vice
   Chairman's entries go. That is what makes what the Admin sees the truth
   about what the account would see.

### 16.4 The screen

`/sign-in-as` is on the menu under *Administer*. It lists every active,
non-Admin account other than the caller — broadest level first, then by
name, searched by `RosterPage::searchClause()` with the three-character
floor, capped at three hundred with a sentence — and beside each one the
title, the level in force and whether it was granted, the team and
division, and **where that account's RCF entries go**, read from the same
`rcf_approver` table *Create Approval Flow* draws: *Abe Second*, *Top of the
chain* or *Not set*. That last column is the reason the screen exists: it
says which three accounts to step through to walk a chain. One form, one
token, a button per row (the Assign pattern, spec §10's budget). Starting
lands on the menu **as the account**, with a notice saying so and that the
record keeps the Admin's name beside it.

### 16.5 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-21 | Should `sign_in_as` be **widened** to Executive Officers, so a Chairman can see a Captain's phone screen while on the phone with them? | Not yet. Admin, as the request said, and its own row so the widening is one line in `minimumLevel()` and the transcribed row. Everything else — the re-check, the marker, the refusal of Admin targets — holds at any floor. |
| V2-22 | Should there be a **read-only** mode, for looking without being able to write under the account's name? | No. The request was to walk a flow, which is writes, and the marker on every row is the protection. A second mode would be a second thing for every write path to ask. |
| V2-23 | Should the Audit Log screen **show** the marker as a word — "by Ada Admin, signed in as" — rather than as a key in the payload fold? | Not yet. The payload is behind a details on that screen and the key is plain; a column is worth adding when somebody reads the log for it. |

---

## 17. After the form: HLSR's answer, and the void

Phase 14.2. Two housekeeping requests from the owner, both about what
happens to an RCF entry **after** it is on a consolidated form — the part of
the workflow Phase 14 could not show, because no entry had yet been through
a roster import, and Phase 14.1 made unavoidable, because walking the flow
to test it produces forms nobody meant to send.

### 17.1 The entry's status ends with Rodeo Houston, not with the form

Phase 14 tracked an entry as far as *On a form* and stopped, because a form
is "an ordinary kept form in every query that follows" (§15.5) and the
form's own page already derives "in the roster" per line (§12.5). That was
true and not enough: the Vice Chairman who asked for the change reads
**their** list, not the Division Chairman's form, and their list said *On a
form* for ever. The owner asked that the status shown to everyone in the
chain carry "the final confirmation by HLSR when the roster updates to
reflect the change".

So `RcfEntries::shape()` asks `RcfTracking::landed()` about the `rcf_row`
each generated entry became — **the same derivation, from the same
`import_change` rows, that the form's page and Track RCFs use**, so the
entry and its line cannot disagree — and every list of entries carries it:

| Entry | Chip | Sentence |
| --- | --- | --- |
| on a form, no import since says what it asked for | *On a form* (blue) | *On form #44 — not yet in the roster* |
| on a form, and an import since recorded it | **In the roster** (green) | *On form #44 — in the roster, import of 3 Mar 2026* |

Green moved. Before this phase *On a form* was the green chip, as if
generating the form were the end; it is not, and a terminal colour on a
request still sitting with Rodeo Houston was the wrong word in the wrong
hue. Now the only green a generated entry gets is HLSR's.

Under the chip, one line carries **the whole chain** (`RcfEntries::trail()`):
*Asked by Erin Delta · Approved by Bob Approver · Approved by Carl Chair · On
form #44 by Carl Chair · In the roster — HLSR processed it*. Every hand the
entry passed through, read from `rcf_entry_step`, and then what the roster
said, read from the import. It is on *Your entries* and on *Decided by you*,
the two lists where somebody in the chain looks for an entry they are no
longer holding. Nothing here is typed and nothing is stored: `landed` is
derived at read time exactly as §12.5 insisted, and `whereabouts()` remains
a pure function of the row it is handed.

### 17.2 Voiding a consolidated form

Sign In As (§16) exists so that one person can walk vc → dvc → dc and
generate the form. The form that walk produces is kept, tracked, listed on
Track RCFs, on the requester's list, on each approver's *Decided by you*
and on every named member's card — for ever, because nothing deletes a kept
form (§12.2, §15.6). The owner's request: for this one case, "the entry,
and its tracking, to be fully removable from view for every person in the
sequence".

The honest way to remove a record from view without deleting it is the way
this application already removes a member: a stamp, and a filter on the
stamp everywhere the record is read. So:

* **`rcf.voided_at`, `voided_by`, `void_note`** (migration 014), and
  **`rcf_entry.voided_at`** on every entry the form was cut from, written
  in one transaction by `RcfEntries::void()`. The entry keeps `status =
  'generated'` and its `rcf_id` — what happened to it is still true — and
  the stamp is what hides it. `rcf_entry_step` gains a `voided` action, so
  the entry's own record says it in order, with the note.
* **Every read filters the stamp.** `RcfTracking` filters `voided_at IS
  NULL` on the forms (mine, everyone else's, one form, the change table and
  its counts) and on the lines through the one join every line read goes
  through, which covers the search, the member card and Look Up Members
  without each of them knowing; `rowsForWrite()` filters it too, so a
  voided form cannot be tracked. `RcfEntries` filters it on all seven lists
  and the counts, and in `forWrite()`, so a voided entry cannot be acted
  on. A voided form is the same `null`, and the same 404, as a form the
  caller may not see: this application does not discuss what exists with
  people who cannot see it, and nobody can see a voided one.
* **Who may void**: `RcfEntries::mayVoid()`, one rule. Only a form with
  `source = 'consolidated'` that is not already voided; only by **the
  account that generated it** — the one whose signature it would have gone
  out under, which is also the account an Admin is signed in as when they
  walk the flow — **or an Admin**; and only while holding
  `generate_consolidated_rcf`. A Division Vice Chairman in the chain may
  not void the Division Chairman's form, and `view_all_forms` is seeing,
  not voiding. **A form made on Create Forms, or uploaded, is never
  voidable by anybody**: it was sent, or it arrived, and the record of that
  stands. No new capability: voiding is the generator unmaking their own
  act, and the capability that made it is the one that unmakes it.
* **A note is required**, exactly as a return's is. A form taken out of the
  record without a reason is a hole in it; *"Test run of the approval
  flow; not sent."* is the ordinary one.
* **One audit row**, `void_consolidated_rcf`, as the actor (with the
  acting Admin's id beside it when Sign In As is in play, like every row),
  naming the form, the sub-committee, the entries and the note. It is the
  only place a voided form is still visible, and that is deliberate: the
  request was removal from view, and the Audit Log is where an Admin goes
  to see what was removed.

The control is a fold at the foot of the form's own page — the page every
other consequential thing about a kept form is done from — offered only
where `mayVoid()` says yes, with the note box and one button that says what
it will do to other people's screens. The route re-asks `mayVoid()` through
`void()` whatever the screen offered, and lands the generator back on
*Consolidate RCFs*, where the form is no longer listed. *Forms you have
generated* says in its caption that this is where a test run is voided.

### 17.3 What it never does

* **Delete.** `rcf`, `rcf_row`, `rcf_entry` and `rcf_entry_step` all keep
  every row; `tests/admin_test.php`'s protected list is unchanged and
  `tests/rcf_entries_test.php` reads both classes for a `DELETE`.
* **Write the roster.** Neither the fulfilment nor the void touches
  `member` or `import_change`; one reads the second, the other reads
  neither.
* **Put the entries back.** A voided entry does not return to *approved* to
  be generated again. The form was a test, and so were its entries; a
  change that is still wanted is asked for again through the grid, which
  is one tap more and keeps "what was asked" a straight line.
* **Void a form that went out.** Create Forms and uploaded forms are not
  offered the control and `void()` refuses them by source.

### 17.4 The download, one tap nearer

Phase 14.3. The first thing the owner noticed on generating as a Division
Chairman: *"there is no link to download the RCF when I generate it.
Instead I have to go to the RCF and hit download again."* §15.5's rule —
Generate keeps, it does not download — stands, for its two reasons (one
POST cannot send three files; a form kept before it is sent is the record).
What changed is the distance from the rule to the file:

* **One form generated lands on the form's own page**, with the Done
  notice, where the download, the RCF number and the two *sent* buttons
  are. A list of one was a detour. Several forms still land on *Forms you
  have generated*.
* **Every row of *Forms you have generated* carries a Download button** —
  the same POST the form's page makes, one small form per row, so the file
  is one tap from the list and still never a link: a filled-in form is
  personal data, and each download is logged with the caller's name.
* **"Again" is earned.** A consolidated form that has never been downloaded
  reads *Download it* and *Download the form*; once `regenerated_count` is
  above zero, *again*. Every other kind of form left as a file when it was
  made, so for those it always was again.

### 17.5 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-24 | Should an Admin be able to **see voided forms** somewhere — a *Voided* group on Track RCFs — rather than only in the Audit Log? | Not yet. The request was removal from view, and the Audit Log, filtered to *Consolidated RCF voided*, lists them with the note. A group is one more `WHERE` when somebody asks. |
| V2-25 | Should a single **entry** be voidable before it is on a form — a test submission that was returned or withdrawn, say? | Not yet. Returned and withdrawn entries already leave every in-flight list and only the requester's own list shows them; the request named the generated form. The stamp and the filters are in place if it is wanted. |
| V2-26 | Should voiding **restore the entries to approved**, so a form generated with the wrong grouping can be re-cut without retyping? | No, for §17.3's reason. If regrouping turns out to be the common case, the answer is a *Regroup* on the form's page that voids and regenerates in one transaction, not a void that leaves entries live. |
| V2-27 | Should the **trail** (§17.1) carry each step's moment, not only its hand? | Not yet. The line is already the widest thing on a phone card; the steps' moments are on the form's page and in the Audit Log. |

## 18. The menu by the owner's groups, and the shell

Phase 14.4. Two requests arrived together after Phase 14.3: the menu
reordered into the owner's groups, with three screens renamed; and a pass
over the application's look on a phone and at a desk, with a drop-down
menu "in addition to the main menu we already have". The first is §18.1
and §18.2; the second is §18.3 and §18.4, and it was done by walking every
screen in a real browser at 360×740 and 1280×900, light and dark, signed
in as a Captain, as an Admin and as an Admin acting as somebody else.

### 18.1 The groups

The owner's list, transcribed:

| Group | Screens, in order |
| --- | --- |
| **RCFs** | Create RCF Requests · Approve RCF Requests · Export Approved Requests to RCF Forms · Track RCFs |
| **Dues & Compliance** | My Roster Status · View My Roster · Dropped Members |
| **Team Functions** | Assign Officers · Committee Dashboard · Create Forms · Export Roster |
| **Administer** | unchanged: not in the list, so not moved |
| **Account** | unchanged |

Three rules were stated with it and all three hold:

* **The structure does not supersede a permission.** Every tile is still
  behind the capability it was behind, and every route still re-checks.
  A Captain's RCFs group holds Track RCFs alone, because `create_forms` is
  theirs and `create_rcf_entries` is not; an Officer never sees
  Administer. A test transcribes the capability behind each renamed tile.
* **What the list did not name did not move.** Administer keeps its
  eleven screens in their order; Account keeps Change password.
* **The word in the menu is the word on the page.** *Create RCF Entries*,
  *Approve RCF Entries* and *Consolidate RCFs* are retitled on their own
  screens, in the browser tab, and in the member card's way back, because
  a menu item that lands on a page headed something else reads as the
  wrong page. The headings carry no trailing colon (the owner's list had
  them on two; a heading is not a label).

What did **not** change is everything a person does not read: the routes
(`/rcf-entries`, `/rcf-approvals`, `/rcf-consolidate`), the capabilities
(`create_rcf_entries` …), the tables (`rcf_entry` …), the audit verbs'
stored values (`submit_rcf_entry` …) and the class names all keep *entry*.
Everything a person **does** read says *request*, on the owner's word
(V2-28, decided the same day): the body copy of the three screens, the
strip above them (*Your requests · Waiting for you · Ready to generate*),
the flash messages, the refusal sentences, Track RCFs' *RCF requests not
yet on a form*, the form page's *The requests this form was made from*,
Create Approval Flow, Sign In As, and the Audit Log's verb labels (*RCF
request submitted* …). Comments and this specification keep the old word
where they record what was built, so the history still reads.

### 18.2 One table, two renderings

The tiles moved out of `app/views/menu.php` into **`Rerm\Menu`**: the
groups in order (`GROUPS`), the tiles one per line (`tiles()`), and
`forUser()`, which filters by `Access::mayUse()` and drops a group that
has nothing in it for the caller. The menu page draws it with the line
under each screen; the drop-down (§18.3) draws the names alone. A screen
added to the table is on both; a screen renamed there is renamed on both;
the two cannot disagree. Tests that read the menu a line at a time now
read this file, and the format of a line is unchanged so that they could.

### 18.3 The drop-down, and the bar it lives in

**The measurement that decided it.** On a 360×740 phone the sticky bar
was three lines for an Officer and four for an Admin — the brand, the
working screens wrapped under it, then the name and Sign out: 130 to
185px, a quarter of the screen, pinned over every list the application
exists to show. At a desk the same bar was one line and fine.

**One line on a phone.** The bar is now the brand and a **Menu** button,
56px, and nothing else. The four working screens, the name, Change
password, Sign out and the way to the menu page are all in the
drop-down. At a desk the strip of working screens stays beside the brand
— a desk user hops between Status, Roster and Committee all day and one
click is worth the width — and the name sits beside the button. The
**brand is a link** to the landing screen, as it is on every site.

**A `<details>`, not a script.** The application ships no JavaScript and
its CSP allows none (`default-src 'none'`), which is why the status words
already open their definitions with the native `popover` attribute. The
drop-down is the other native disclosure: the button is the `<summary>`,
the panel is the element's content, the browser opens and closes it, and
a keyboard works it with Space and Enter. It closes on the tap that opens
the next screen, which is the only way out of it anybody takes; a second
tap on Menu closes it otherwise. What it does not do is close on a tap
outside it or on Escape — that is the `popover` API's light dismiss, and
`popover` cannot be anchored under a button without CSS anchor
positioning, which is not yet safe to rely on (V2-29).

**Where it hangs.** The panel is positioned against the bar's inner box,
`top: 100%`, so it hangs from the bar's bottom edge — under the notices
too, when a 303 has put one there, which is why the notices moved inside
that box. Edge to edge on a phone, scrolling inside itself when an
Admin's twenty-two screens outrun the height; a 26rem sheet under the
button at a desk, **two columns** when there are more than two groups to
show, so an Admin reads RCFs, Dues & Compliance and Team Functions down
the left and Administer down the right without scrolling. The bar's inner
box is the wide column on every screen, narrow ones included: at 34rem
the brand, four screens, a name and the button did not fit on one line,
and the button dropped under the brand on the menu, the member card and
every form. The bar is the application's chrome rather than the page's
content; the content column stays the page's choice, and the footer
still follows it.

**What it carries, and when it is withheld.** The account line (name,
level, member number), the groups with the **current screen marked**
(`aria-current`, a rule down its left edge), then *Full menu*, *Change
password* and *Sign out*. While a password change is forced on the
person themselves there is no drop-down and no strip: every other route
303s back to `/password` until the change is made, so a menu there is a
menu of loops. Sign out, the one other thing a person half signed-in may
do, sits in the bar for that case alone. An Admin signed in as such an
account is not pinned and gets the menu — that account is exactly the
one worth walking a flow with. While acting, the *Signed in as* word and
the way back stay in the bar on every screen as §16 requires, on their
own row under the button on a phone; the panel's account line names the
account, never the Admin.

### 18.4 What the audit found

Four defects, each fixed where it lived and each pinned by a test:

* **The segmented toggles ran the full width of a desktop page.** *My
  members / My team*, *By division / All teams*, *Your entries / Waiting
  for you / Ready to generate* were three 1,248px slabs on a 1280px
  screen. Phase 8.6 had written the desktop sizing (`flex: 0 1 auto;
  min-width: 10rem`) inside the 720px block near the buttons — earlier in
  the file than the base rule Phase 7 later added for Assign's wrapping
  row (`flex: 1 1 10rem`), which therefore won. The desktop rule now sits
  after the base rule, once.
* **A 56px select beside a 48px button on every desktop form.** Buttons
  came down to 48px at a desk in Phase 8.6; inputs, selects, textareas
  and the quiet button never did. One token, `--control`, 56px on a
  phone and 48px at a desk, and every control height reads it. The RCF
  grid's own 40px is untouched.
* **The bar wrapped on narrow-column screens at a desk** — above.
* **The member card's progress select ran out of its card** on a 360px
  phone: a flex child keeps its intrinsic width without `min-width: 0`.

### 18.5 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-28 | Should **entry** become **request** everywhere a person reads it — the body copy of the three screens, the strip, the flash messages, Track RCFs' *RCF entries not yet on a form* — now that the menu says *Requests*? | **Yes — decided by the owner and done in the same phase.** Every word a person reads says *request*; the routes, capabilities, tables, audit verb values and class names keep *entry*, and a test holds the line between the two. |
| V2-29 | Should the drop-down **close on a tap outside it or on Escape**? | Not without a script or the `popover` API; `popover` light-dismisses but cannot be anchored under the button without CSS anchor positioning, which is not yet safe to rely on. Revisit when it is. |
| V2-30 | Should the desk **strip** carry a Vice Chairman's *Create RCF Requests* beside Status and Roster, now that the RCF screens are the first group? | Not yet. The strip is the four screens a person works in all day; the drop-down is one click. |
| V2-31 | On a phone the acting-as row is three lines when the Admin's name is long (*Back to Master Administrator (Admin)*). | Left as it is: an Admin's testing tool, and the row has to say whose session it is. |

---

## 19. Two cells for one person, and the top of the chain

Phase 14.5. Two pieces of feedback on Phase 14 from the owner, walking the
flow as a Division Chairman through Sign In As (§16).

### 19.1 The member is two cells

*"I have concerns about the Member - number and name because this invites
formatting issues when adding new members. Would it be possible to split
these cells; if the user selects an existing member number or name they
both auto populate [and] the user can't break the relationship. If they are
typing in a new member not yet on the roster and known to you they type both
the name and number. It would be important to make sure your track RCF
functions all use the member number only as it is the source of truth.
Names can be problems with new users (i.e. Robert, Bob, Bobby, Rob vs. what
is actually on the roster / the member's legal name)."*

Done, and §2.3 now reads as the rule. Three decisions in it:

* **The number decides, server-side.** There is no script in this
  application (`CLAUDE.md`; the CSP forbids it), so the cells cannot fill
  each other in as somebody types. They fill in where it matters instead:
  when the row is read, in `RcfPage::entry()`, which is the one place a row
  becomes a line of a form or an entry. A known number carries the roster's
  name whatever was typed beside it, so a kept form or an entry about a
  known member can never carry a name the roster does not. That is what
  "can't break the relationship" means for a record, and it is stronger
  than a screen that fills a box in and then lets the box be edited.
* **A name picks, a name never keys.** A name typed with the number blank
  is matched against the list the screen offered — the chosen
  sub-committee, in the caller's scope, under the picker cap — exactly,
  case- and space-insensitively, against the roster's spelling and the
  known-as name the list showed. It takes that person's number when it
  names exactly one of them. Two people with that name is nobody: the row
  goes on as typed with the number blank, as a name alone always did. The
  rule is the contact import's (`CLAUDE.md`): a name resolved within one
  list, once, into a number, and refused where it is not decisive.
* **Tracking was already number-only, and now a test says so.**
  `RcfTracking::landed()` and `LANDED_WHEN` join `import_change` on
  `member_number` and ignore a line with none; `forMember()` reads
  `member_id` or the number; Look Up Members reads numbers. The member
  search on Track RCFs matches names as well, because it is a search box
  and "Alpha" is how a person asks; it decides nothing.

The grid is eleven controls a row rather than ten: 275 of this host's 1,000
`max_input_vars`, still comfortably inside. The name list is values only, so
the picker's cap costs ~10KB more at 300 people than it did; the three
measured pages in §2.4 are unchanged in shape and the test still holds them
under budget.

### 19.2 The top of the chain is drawn, and the screen now says so

*"Division chairmen are the final approver on RCFs, however, it appears they
cannot create their own entries for a consolidated RCF. Am I missing where
they would import this information?"*

They were not missing a screen; they were missing a row. §15.3's three
states are *approved by X*, *top of the chain* and *not set*, and being
drawn as somebody **else's** approver is none of them. A Division Chairman
the Vice Chairmen route to, whose own row was never opened, is the end of
everybody's chain (`ApprovalFlow::nextAfter()` ends a chain at an account
with nothing drawn above it, deliberately — §15.3) and is refused their own
requests, because `routeFor()` reads only their own row. The fix was one
save on Create Approval Flow — their row, *Nobody — top of the chain* —
and nothing on either screen said that was the fix. The sentence on Create
RCF Requests said "nobody is set as your approver", which sends a final
approver looking for an approver.

The rule is unchanged, on purpose: the flow is drawn, never inferred, and an
account approving other people's requests is not evidence that its own
should be approved on submission — a Vice Chairman drawn as a peer's
approver, with the Division Chairman not yet drawn above them, is the
ordinary half-finished table, and inferring "top" from it would approve
their requests unannounced, which is the one thing §15.3 forbids. What
changed is that the screens now say which of the two fixes is wanted:

* `ApprovalFlow::accounts()` and `RcfEntries::routeFor()` carry
  **`approves`** — how many accounts are drawn as approved by this one.
* **Create RCF Requests**, for an account that is not set and that others
  route to, says so in those words: *N accounts route their requests to
  you, but your own row on Create Approval Flow is not set … an Admin marks
  you Top of the chain there*. For an account nobody routes to, the sentence
  names both fixes — an approver, or top of the chain.
* **Create Approval Flow** flags the same row — *approves N — set to top of
  the chain?* — beside *requests refused until set*, and the card at the top
  says that being somebody's approver places nobody.

### 19.3 What the phone showed

Rendering the grid at 390px for the two cells found that the stacked card
was about a hundred pixels wide, and had been since Phase 9: the eleven
`<col>` widths were inline styles, and an inline width on a column still
applies when every row is a `display: block` card, so the card took the
first column's 3%. The widths now live in the stylesheet under the 720px
breakpoint, where the table is a table, and a test reads the partial for an
inline width. Below 720px the card is the full column, as spec-v1 §8.2 says
every table is.

### 19.4 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-32 | Should an account that is somebody's approver, with nothing drawn above it, be **treated as the top** for its own requests, so the Admin draws one row fewer? | No (§19.2): the flow is drawn, never inferred, and the half-drawn table is the case the inference gets wrong. The screens name the missing row instead. |
| V2-33 | Should a known number with a **different name typed** beside it be flagged on the screen, rather than silently carrying the roster's name? | Not yet. The roster's name is the right answer and the row shows it as soon as the grid comes back; a notice per row is a second thing to read on a screen whose job is twenty-five names. Revisit if an officer reports surprise. |
| V2-34 | Should the picker resolve a name typed with **first name only**, or `Smith, Jane`? | No. A name picks only when it is the list's own spelling, because anything looser is a guess about a person; the number cell is where a person is found by part of a name, since the browser matches labels. |

## 20. The menu on sign-in, the approver's email, and the name on the form

Phase 14.6. Three requests from the owner after walking the flow end to
end, each small on its own and each a rule worth writing down.

### 20.1 A sign-in lands on the menu

*"On login have the user land on the main menu page."*

Phase 5 had swapped My Roster Status onto the landing path for anyone who
could use it, on the reasoning that an officer signing in to chase people
should already be looking at who to chase (spec-v1 §7.0). That was right
when chasing dues was the whole product. Since Phase 14 the account signing
in is as likely to be a Vice Chairman with a request to make, a Division
Chairman with three to approve, or an Admin here to draw the flow, and the
dashboard is the wrong first screen for all of them — and for the Captain
it was built for, it is one tap away under *Dues & Compliance* and in the
bar's drop-down.

So the landing arm renders the menu for every level, and a successful login
303s there (or to `/password`, for the forced first change, as before).
`/dashboard` is unchanged. The menu already reads the flash, since Sign In
As lands on it, so nothing a 303 carries is lost. A test reads the arm.

### 20.2 The approver is emailed, and nobody else

*"Wire in email alerts ONLY for assigned RCFs and ONLY for VCs and above —
people get email when they have an RCF request to approve."*

This is the application's second email ever, and the first the owner has
asked for; password recovery (spec-v1 §3.3) was the only message for
fourteen phases, and the interlocks in §3.3a were written on the assumption
that it would stay that way. They all still stand. What changed:

* **One message, to one kind of person, for one reason.** `Rerm\Forms\
  ApprovalNotice` is told by `RcfEntries` when requests have just been
  **routed to** an account — on submission, the requester's approver; on an
  approval that passes them up the chain, the next approver — and it emails
  that account. Nothing else in the flow emails anybody: an approval that
  ends the chain tells nobody (the approver is the one who generates, and
  they are standing at the screen); a return goes to the requester's list,
  not their inbox; a withdrawal and a generation are silent; and HLSR's
  answer is read off the screen as before. The person pressing the button
  already knows what they did. The person who has to act next is the one
  who does not.
* **Vice Chairman and above, re-checked.** The flow only ever draws
  accounts at `ApprovalFlow::FLOOR` — Senior Officer, the level a Vice
  Chairman holds (`TitleMap`) — and above, so an approver is a Vice
  Chairman or above by construction. The notice re-reads the recipient's
  **effective level** against the same floor anyway, so widening who may be
  drawn, or a grant withdrawn while an entry is in flight, never widens who
  is emailed by accident. A Captain is `ineligible`, and so is an account
  that no longer exists.
* **One message per recipient per request**, however many entries moved.
  "3 requests are waiting" and not three emails; it is also what keeps a
  fifty-entry approval under `mail.max_per_request`, whose comment and
  exception now say so.
* **No member's details are in it.** The body carries a count, who sent
  them on, and a link to Approve RCF Requests; the names, numbers and
  titles are on the screen, behind the recipient's sign-in. An email is PII
  leaving the building exactly as an export is (`CLAUDE.md`), and an inbox
  is forwarded, searched and synced to places the roster is not. A test
  reads the class for `rcf_entry` and `member_name` and the body's
  signature for a parameter an entry could travel in, and the end-to-end
  test reads the message for the member's name, number, team and change.
* **It never blocks the write.** The entries are committed first, a thrown
  mail error is logged and swallowed, and every outcome comes back to the
  handler as one word — `sent`, `no_email`, `blocked`, `off`, `ineligible`
  — which the flash spells in one sentence: *Bob Approver has been
  emailed*; *Bob Approver has no email address on the roster, so let them
  know yourself*; *Email notices are switched off here, so let Bob Approver
  know yourself*. The screen never says "emailed" when it was not.
* **Behind the interlocks, and behind its own switch.** Delivery is
  `Rerm\Mail\Mailer`'s, and §3.3a's four interlocks and the `app.debug`
  override all apply; on top of them `mail.rcf_approval_notices` is this
  message's own switch, shipped `true` so a production box that arms mail
  gets the notice without a second edit, and there so it can be turned off
  without turning off password recovery. The committed configuration still
  cannot send (CI's check is unchanged), and a test holds that line with
  the switch on.
* **The link is absolute, from `app.canonical_url`**, never from the Host
  header — the recovery email's rule, for the recovery email's reason.

Going live is the §3.3a procedure, with one more thing to verify: send
yourself a notice through Sign In As before telling a Division Chairman the
feature exists. `docs/hosting.md` carries the cPanel steps.

### 20.3 The member's name on the form is `Last, First`

*"On the RCF display the member name as lastname, firstname."*

`RcfPage::memberName()` builds the MEMBER NAME cell from the roster's
`last_name` and `first_name` — `Alpha, Robert` — never the preferred name,
for §2.6's reason. It is what the grid fills in for a known number, what
the name list offers (in last-name order, so typing `Alpha` offers the
Alphas), what a picked name resolves through, and therefore what a kept
line and an entry carry and what column `D` prints. The number list's
label reads the same way, with the known-as name beside it when it
differs: `Alpha, Robert (Bob Alpha)`.

Three edges, each decided:

* **A name typed either way round still picks.** `matchMember()` matches
  the list's own spelling (`Alpha, Robert`), the name as Rodeo Houston
  spells it (`Robert Alpha`) and the known-as name (`Bob Alpha`), exactly
  and case- and space-insensitively, and still refuses two people with one
  name. A person who is not copying the list types a name forwards; the
  form should not punish that.
* **The officer's own name stays `First Last, Title`** — `G4` and the
  sponsor list. That cell is read as a signature and never looked up in a
  list, and `Alpha, Robert, Captain` reads as two people.
* **What was printed stays printed.** A form kept before this phase keeps
  `Robert Alpha` on its lines (§12.1), and an uploaded form keeps whatever
  the person typed. Tracking joins on the number (§19.1), so the two
  spellings sit in one table without anything failing to match; the member
  search ANDs its words, so *Robert Alpha* finds both.

### 20.4 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-35 | Should the **requester** be emailed when an entry is **returned** or when it lands **in the roster**? | Not now. The owner's rule was "only for assigned RCFs", and the requester's list carries both with the note. Revisit if a Vice Chairman asks. |
| V2-36 | Should the notice **digest** — one email a day — rather than one per routing? | No. Routing is a handful of events a week, each one is one message, and a Division Chairman who approves in one sitting gets one email for the sitting. If volume ever says otherwise, the per-recipient grouping is the seam. |
| V2-37 | Should `Last, First` carry the **middle initial** Rodeo Houston's `Name` column holds? | Not yet: `Name` is not imported (`docs/data-findings.md` §1 calls it redundant), and importing one column for one cell is a roster change for a form change. Revisit if Rodeo Houston questions a form. |

## 21. The team on every line, and four rules the paper form only implied

Phase 14.7. Five requests from the owner after a round of real RCF
requests, each about the same thing from a different side: a line of a
Roster Change Form has to say which **team** it is about, and the cells
that decide that were free text.

### 21.1 Every list says the team, and says where it got it

*"Anywhere we show RCFs — in progress, approved, tracking — display a team
for the member impacted by the RCF; start with what is on the RCF and if
nothing then use the roster team with a note that you got that info
there."*

A form headed with a division — the Division Chairman's bundle, which is
what consolidation produces by default (§15.5) — names no team on its
lines: a removal or a title change on it reads *Alpha, Robert — Committee
Member → Captain* and nothing more, and the first question anybody reading
it asks is "which team is that". So every list that shows a kept line or a
request carries a **Team** column, decided by one pure function,
`RcfTracking::teamFor()`, from four facts the two shapers already read or
now join:

* **What is on the form wins.** An addition's NEW SUB-COMMITTEE (§21.2: the
  team they are added to); otherwise the team the heading named, when it
  named one (`rcf.team_id`, `rcf_entry.team_id`).
* **Otherwise the roster's, marked.** The member's `team_id` today, joined
  live through `member_id` and never kept — *AF Bus Ops Team A — from the
  roster, not on the form*. The note is load-bearing: what the roster says
  today and what the form said then are two facts, and they differ exactly
  when the form worked. A test moves the member and reads both.
* **Nothing, in words.** A newcomer on a division-headed form kept before
  this phase has no team anywhere: *no team on the form, and not on the
  roster*, never a blank cell.

`View::rcfTeam()` draws it, with the note, on Create RCF Requests, Approve
RCF Requests, Export Approved Requests, Track RCFs (the search, the
requests not yet on a form, every change line by line), one form's page,
the member card and Look Up Members — a test reads all seven views for it.
An addition's *Becomes* now reads *Added as Committee Member to AF Bus Ops
Team A* for the same reason.

### 21.2 An addition names the team they will join

*"When processing an addition, force the user to select a Team the user
will be added to."*

On the paper form an addition's team is the heading, which works until the
heading is a division. So an `A` row's NEW SUB-COMMITTEE is **the team they
will be added to**, and it is required: on a form headed with a team it is
filled in from the heading when left blank — the courtesy the previous
title already gets — and on a form headed with a division it has to be
picked. `RcfPage::problems()` refuses, by row number and in a sentence, an
addition with no team, with a division as its team, or with a team that is
not on the roster (`matchOption()` says which of the three). A refusal
re-renders with everything still typed in, on both grid screens, and
`RcfEntries::submit()` refuses the same problems again — after the route,
so an account with nothing drawn still learns that first — because a
request is a record and the rule is the record's.

### 21.3 The second look

*"When the user is submitting an RCF and didn't specify a team, give them a
popup that shows them what's on the roster (if anything) and asks them to
confirm that is correct — this is to catch people thinking they are
submitting a team change RCF and then omitting that detail."*

There is no JavaScript in this application (spec-v1 §10; the CSP forbids
it), so the popup is a **server round trip**: the POST comes back with the
grid intact and a card above it — `app/views/rcf-confirm.php`, drawn inside
both screens' forms, `role="alertdialog"`, the confirming button focused —
listing each row that needs the look with what the roster says their team
is, *on the roster as AF Bus Ops Team A*, *not on the roster you can see*,
or *on the roster with no team*. Two buttons: the screen's own action
again, carrying a key, or **Go back and change the rows**, which is the
Load button.

`RcfPage::needsConfirming()` is the rule, and it is two shapes of the one
mistake: a filled row about somebody that names **no team anywhere** — the
heading is a division and NEW SUB-COMMITTEE is blank — and a **team change
with no destination** (`S`, `S & T`), whatever the heading. An addition is
never here (§21.2 refuses it); a team heading answers the first shape for
every other row, so a Vice Chairman on their own team is not asked.

The key (`confirmKey()`) is a hash of exactly the rows asked about, on
exactly this heading. Edit a row after answering and the key no longer
fits, so the question is asked again about the row as it now is; an answer
never travels to a different set of rows; `confirmed()` compares it in
constant time. The hold is the handler's (`rcf_held()` in `public/
index.php`, one function for both screens), not `submit()`'s: the screen
asked, and a request is what was confirmed.

### 21.4 The sponsor's cell is a Division Vice Chairman's

*"Disable the interviewer input for now except for DVC and above
originating a request."*

INTERVIEW REQUIRED OR SPONSORED BY is filled in by a **Division Vice
Chairman or above**. The level cannot say that alone — a Vice Chairman and
a Division Vice Chairman are both Senior Officers — so `User` now carries
the member's **title**, read by the same loader as everything else, and
`RcfPage::maySponsor()` reads the title's *breadth* (`TitleMap::BREADTH`):
an Admin, an Executive Officer, and a Senior Officer whose title's breadth
is the division — which is every Senior Officer title but `Vice Chairman`.
A granted Senior Officer with a member's title has the division's breadth
and may. The title is never a level and never a scope; this is the one rule
that reads it.

For everybody else the cell is drawn **disabled**, with the reason in its
label and tooltip and *DVC or above* as its placeholder — greyed, never
absent, so the column still lines up with the paper form — and whatever
arrives in it is dropped when the row is resolved, because a control hidden
on a screen hides nothing. The rule is read on the signed-in user on both
grid screens: Create Forms too, since it is one partial and one resolver,
and "for now" was the owner's word.

### 21.5 The title is a list

*"Add a title drop-down list and force its use. Use all the titles on our
roster currently to populate that drop-down."*

CHANGE/ADD TITLE is a `<select>` of `RcfPage::titles()` — every distinct
title on the roster today, and every title the export is known to spell
(`TitleMap::MAP`), sorted, once each. The map is there so a committee with
no Officer in Charge this week can still appoint one, in the spelling the
next import will carry. A typed value not on the list is dropped and
**named** (*"Asst Captain" is not a title on the roster*), never written;
a title is **required** for an addition, a title change and a team-and-title
change, and a removal or a team change needs none.

It is a `<select>` and not a datalist — the opposite of the sub-committee
decision in §2.4 — because a datalist is a text box wearing a list and the
point here is that the cell cannot hold a spelling Rodeo Houston does not
use. The cost was measured: seventeen short options on each of twenty-five
rows, written once per option (`<option>Captain</option>`, no value
attribute), is 138KB fully expanded against 122KB before, 81KB against 76KB
on first paint, and 20.9KB against 20.2KB on the wire. The first-paint and
wire budgets hold unchanged; the ceiling on the deliberate full expansion
moves from 128KB to 160KB, recorded in the test.

### 21.6 What it never does

* A form still never writes the roster, and neither does a request: the
  team on a line is read for display and compared for a question, and
  nothing here changes `member.team_id`.
* The roster's team is never kept on a line or an entry. A kept form is
  what was printed (§12.1); the roster's answer is read live every time.
* Nothing is deleted and no migration is needed: the two joins, the title
  on `User`, and one new partial.

### 21.7 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-38 | Should the second look also ask on a **team-headed** form when the type is a title change — "did you mean a team change?" | No. A team heading names the team on every row, and asking on every title change on every team form is the question nobody reads. The two shapes in §21.3 are the ones that lose information. |
| V2-39 | Should **Coordinator** and **Ambassador** sponsor? They are Senior Officers with the division's breadth, so today they may. | Yes, until the owner says otherwise: "DVC and above" was read as the level above a Vice Chairman, and those two titles sit there (`TitleMap`). One line in `maySponsor()` narrows it to the title. |
| V2-40 | Should the title list be **narrowed by type** — only officer titles on a title change, say? | Not now. The roster's own list is short, and Rodeo Houston accepts any of them on any line. |
| V2-41 | Should an **uploaded** form's additions be read for a team the same way? | They are shown the same way (§21.1) — `RcfReader` already keeps NEW SUB-COMMITTEE — and nothing is required of a form somebody else filled in. |

## 22. The email log, and the people a team is waiting for

Phase 14.8. Two requests from the owner, neither large, both of them
questions the application could answer and did not: *did the email go*, and
*who is on the way to this team*.

### 22.1 Every email, logged

Phase 14.6's approval notice was the first message anyone would ask about —
"I never got the email" is a sentence a Division Chairman says to an Admin —
and the only record of what became of it was `error_log`, which on shared
hosting is not the Admin's to read. So:

- **`email_log`** (`015_email_log.sql`) carries one row per attempt: when;
  **what prompted it** — a purpose (`password_reset`, `rcf_approval_notice`)
  and a sentence (*3 RCF requests submitted by Erin Delta*, *Password reset
  requested for member 1234567*); **who it went to** — the account and the
  address as handed to the Mailer, both, because an address changes with
  every import and the question is about the person; the subject; and
  **what became of it** — the transport in force and an outcome word, with
  the interlock or the error beside it. The body is never kept: a recovery
  link is a credential.
- **The Mailer writes it**, not the caller. `Rerm\Mail\Mailer::send()`
  takes a `$context` — the caller's half: purpose, reason, recipient's
  account, actor — and writes the row itself after the attempt, because it
  is the one place that knows what happened. The outcomes are its own
  words: `sent` (handed to `mail()`, which accepted it), `failed` (it did
  not, or threw), `filed` (the file transport; the `.eml`'s name is the
  detail), `logged`, `blocked` (interlock 1 or 3, named), `refused`
  (interlock 4, and then thrown as before). The one row a caller writes is
  `no_email`, from `ApprovalNotice`: the attempt the Mailer never sees
  because the roster holds no address — which is exactly the case the Admin
  is asked about.
- **It can never fail the send.** `Rerm\Mail\EmailLog::record()` swallows
  and `error_log`s its own failure; a message that went must not come back
  as an error page, and neither must one an interlock blocked. A Mailer
  built without a log — a test's, the CLI's — writes none.
- **The screen** is `/email-log`, Admin, read-only, on the **Audit Log's
  row** (`view_audit_log`) rather than a row of its own: it is the second
  record of what the application did, and who may read the first may read
  it. Three columns answer the three questions; the outcome pairs a word
  with a colour, and **only Sent is green** — filed and logged read as
  warnings, so a development transport can never be mistaken for delivery.
  Filters: outcome, purpose, dates, and a recipient's member number.
- **It is a record**: on `tests/admin_test.php`'s protected list, every
  key `RESTRICT`.

Nothing about the interlocks moves. Every one of them still blocks a real
send on its own; the log says which one did.

### 22.2 The people a team is waiting for

A Captain whose new recruit's RCF went in three weeks ago opens View My
Roster and sees nobody: the roster is Rodeo Houston's, and until their
import lists the person, the person is not on it. The owner's word was
**ghost** — show them, say they are pending, and make it plain they are not
on the HLSR roster yet.

`Rerm\Roster\PendingAdditions` reads them, and one partial
(`app/views/pending-rcf.php`) draws them on View My Roster and My Roster
Status, after the list and its paging:

- **Who is a ghost.** Every **addition** (type `A`) asked for on a kept
  form's line — made here, uploaded or consolidated, not voided — that the
  roster has not yet answered, by `RcfTracking`'s own `LANDED_EXISTS` (the
  first `import_change` after the form saying the number was `created` or
  `returned`); and every addition in a **request** still in the chain,
  `pending` or `approved`. A `generated` request is a line already and is
  not read twice; a returned or withdrawn one is nobody's. One ghost per
  number — a line and a request about the same person are one person on
  the way, the line first.
- **Which team.** The line's NEW SUB-COMMITTEE first (an addition's
  destination since §21.2, matched to a team by name), the form's own team
  heading second — `teamFor()`'s order. A line naming no team is nobody's
  ghost. A number the roster already shows on that team is a member, not a
  ghost, whatever a form still says.
- **When.** Whenever the screen is a **team view**: the teams ticked, the
  picker's choice or default, or the team the caller's scope *is* — an
  Officer's own, or the team set an Admin gave them or a Vice Chairman
  (`ScopedQuery::teamIdsOf()`). A whole division or the whole committee is
  not a team view and draws none. **Never under a drill-down** on My
  Roster Status, for §7.3's reason: a figure's link lands on exactly the
  people it counted, and a ghost is not one of them.
- **Scope is the roster's.** The team ids are intersected with
  `ScopedQuery::forUser()` before a form is read, so a team typed into the
  URL from outside the scope yields nothing — the same rule `team[]` obeys.
- **Counted nowhere.** No metric chips, no contact, no actions, no
  assignment: not on the four cards, not in *Showing 1–50 of 212*, not on
  the Committee Dashboard. The heading says so. The search box narrows
  them as it narrows members — every word has to land on the number or
  the name — so a search for the recruit finds them as a ghost rather than
  as nobody.
- **How it reads.** A dashed Rodeo Orange border and muted text, and the
  chip **Pending RCF** beside the name — the word first, as everywhere;
  orange is a border here and never text. The name is the form's
  `Last, First` read the roster's way; the row carries the number (or *no
  member number yet*), the title asked for, rookie, the team, when it was
  asked, and where it stands in one sentence (*On an RCF #7 by Erin Delta,
  sent to the Division Chairman 3 Sep 2026 — not yet in the roster*;
  *RCF request by Erin Delta, waiting on Alexis Captain*), with a link to
  the form for whoever may see it, or to the requester's or the approver's
  own list.
- **Nothing writes.** Two record tables read; a form still never writes the
  roster, and a roster screen never writes a form.

### 22.3 What it never does

- Email anybody it did not before. The log records; it sends nothing.
- Keep a message body. The subject, the address, the outcome — never the
  link.
- Put a ghost in a count, a card, an export or a form. They are not on the
  HLSR roster, and every figure says what the HLSR roster says.
- Read `team.area`, or widen a scope. The teams in view are the roster's
  own, intersected with the same predicate.

### 22.4 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-42 | Should a **removal** pending on an RCF mark the member's roster row too — "leaving, RCF in"? | Not yet. The request was additions; a removal's member is still on the roster and still chased until the import drops them. The same reads would answer it. |
| V2-43 | Should the email log carry its own capability, so a non-Admin could read it? | Not until somebody asks. It sits on `view_audit_log` so that one row governs both records; its own row is one line if that changes. |
| V2-44 | Should ghosts appear on a **division** view for a Division Chairman? | Not now: "viewing a roster for a team" was the request, and a division's forty teams' pending additions is Track RCFs' table (§14.5), which already lists them. |


---

## 23. Routed by an Admin: a request started on somebody else's chain

Phase 14.9. One request from the owner: *"allow Admin users (and admin
users only) to create an RCF and route it to someone on an approval flow.
Once there it would trigger that person to approve the RCF and then carry on
with their upstream routing. Ideally this interface would show them
approvers in the approval flow for the team they selected when creating the
RCF flow. If the admin is a member of an approval flow they would need the
ability to select themselves."*

### 23.1 What it is, and what it is not

An Admin already creates RCF requests: `create_rcf_entries` is Senior
Officer and above, and an Admin with no row on Create Approval Flow is the
top of the chain (§15.3), so everything they submit is approved the moment
they submit it. That is right for an Admin acting as the final word, and
wrong for the case the owner named: an Admin filling in a request **on
behalf of a team** — a resignation a Captain emailed, an addition a Vice
Chairman asked for by phone — that the team's own chain should still see
and sign off. Today that means signing in as the Vice Chairman (§16) and
typing it as them, which puts the Vice Chairman's name on a request they
did not make.

So the Admin's grid gains a second way out. **Route to**: a choice, under
Submit, of an account in the approval flow. The rows are written exactly as
a submission writes them — one request each, resolved by `RcfPage` like a
line of a form, the sub-committee on every one — but **pending with the
chosen account** instead of approved on the Admin's own route. From there
the request is an ordinary one: that account approves or returns it on
Approve RCF Requests, an approval sends it to *their* approver, and so on up
to the top, where it is generated onto a consolidated form like any other.
Nothing after the first step knows the difference, on purpose.

It is **not** a new screen, a new route or a change to anybody else's
screen. The control is drawn only for a holder of the new capability; left
blank it does nothing, and the Admin's own route is exactly what it was.
It is not a way to approve as somebody else — the account routed to still
presses the button — and it is not a way round the flow: only an account
**in** a flow can be chosen, and what happens after their approval is the
flow's, not the Admin's.

### 23.2 The capability

| Capability | Minimum level | Scope |
| --- | --- | --- |
| `route_rcf_entries` | Admin | Everywhere |

**Its own row**, rather than a second reading of `manage_approval_flow`:
drawing who approves whom and choosing where one request starts are
different powers, and the owner may one day want a Division Chairman to
hold this without being able to redraw the table. Widening it is one line
in `minimumLevel()` and the transcribed row in `tests/access_test.php`, and
nothing else moves. **Admin today** because the request said so.

**Everywhere** because the destination is an account, not a member, and
what the request reaches after that is the flow's business (the shape
`approve_rcf_entries` has, §15.2). The members on the grid still come
through `create_rcf_entries`' scoped picker, which an Admin's scope makes
the whole committee.

The route guard on `/rcf-entries` is unchanged — `create_rcf_entries` —
and this capability is asked twice: when the control is drawn
(`RcfEntries::destinations()` is null for anyone who may not route, so the
view draws nothing) and at the write (`RcfEntries::route()` refuses in
words), so a `route_to` posted by anybody else is simply their own
submission.

### 23.3 Who may be chosen, and what happens then

**In the flow** means drawn — an approver set, or the top of the chain — or
named as somebody's approver (`ApprovalFlow::inFlow()`). An account with
nothing drawn that approves nobody is on no chain: a request handed to it
would be approved once and go nowhere, which is what the Admin's own route
already does, so it is not offered and `route()` refuses it by name with a
sentence pointing at Create Approval Flow. An inactive account, or one that
does not exist, is refused the same way. A Captain is never listed: the
flow is Senior Officer and above (§15.3).

**The groups** (`ApprovalFlow::destinations()`), drawn as three option
groups once a sub-committee is loaded:

1. **Yourself** — the Admin, only when they are in a flow. A request routed
   to oneself waits on one's own approval and then goes up one's own
   chain, which is how an Admin who is also a Vice Chairman asks as a Vice
   Chairman. An Admin on no chain is not offered to themselves: that would
   be their own route with an extra tap.
2. **On the chain for *sub-committee*** — the accounts a request *from* that
   sub-committee would pass through: every account in the flow the roster
   places on that team (their own team, or a team set on Designate Users
   that holds it) or in that division, nearest level first and then by
   name, followed by everybody on their chains in the order first met. So
   for a team the list reads *the Vice Chairman → her Division Vice
   Chairman → the Division Chairman*, and each option says where it goes
   from there: *Erin Delta — Vice Chairman → Bob Approver → Carl Chair*. A
   team nobody in the flow is placed on falls back to its division's
   accounts; the hint says when the list is the whole flow.
3. **Elsewhere in the flow** — everybody else, by name.

Placement here is the roster's own and the team sets', read for grouping
only: it decides what is offered first, never what is allowed. `team.area`
is not read (CLAUDE.md), and the access matrix is untouched.

**What is written** is what `submit()` writes, through the one shared
`create()`: `rcf_entry` rows `pending` with `current_approver_id` the chosen
account and `requested_by` the Admin; a first step `submitted` by the
Admin, whose note says *Routed to Erin Delta*; one audit row per request
under its own verb, **`route_rcf_entry`**, naming the account (`routed_to`,
`routed_to_name`) beside everything `submit_rcf_entry` records; and, after
the commit, the approver's notice (§20.2) with a third wording — *Ada
Admin routed them to you* — through the same interlocks and the same log.
No migration: the tables, the step actions and the states are Phase 14's.

**The Admin stays the requester.** The request is on their list with
*Asked by Ada Admin — routed to Erin Delta* as its trail, they may withdraw
it while it is pending, and Approve RCF Requests says *by Ada Admin · routed
to Erin Delta by an Admin* beside it, so the Vice Chairman knows whose hand
it was. One consequence follows from §15.3's walk: the chain is walked at
each approval with the accounts the request has already passed through,
and **the requester counts as passed through**. A request the Admin routes
to an account whose chain leads back to the Admin therefore ends with the
account *before* the Admin — they are the final approver and generate it,
and the Admin, who generates every approved request anyway, sees it as
ready too. The person who asked has already said yes; nobody approves
their own request. Routing to oneself is the exception that proves it: the
Admin's approval there is the first hand, and the walk goes on up from
them.

### 23.4 The screen

Create RCF Requests, for a holder of the capability only:

- The *Where your requests go* card gains a sentence saying that requests
  can also be routed, and where to choose.
- The Submit card gains **Route to**, a `<select>` whose blank first option
  spells the Admin's own route in words — *approved on submission; you are
  at the top of the chain*, or *your approver, X*, or *not set, so these
  would be refused: choose somebody below* — so a screen that never knew
  about the control behaves as it always did. The three groups follow.
  The choice rides along on Load and Add rows, like every other cell.
- An Admin whose own row is *not set* still sees the grid, because they
  can route; a blank choice is refused by `submit()` with §15.3's sentence.
- The flash says *Routed to Erin Delta: they approve first, and the
  requests go up their chain from there*, then what the email did.

Nobody below Admin sees any of it, and a test renders a Vice Chairman's
screen to prove it. The page with the control stays inside spec-v1 §10's
budget: the whole flow is a few dozen options.

### 23.5 What it never does

- Approve anything. The account chosen presses the button, or returns it.
- Widen who may be chosen past the flow, or let a request skip a hand: what
  follows the first approval is `ApprovalFlow::nextAfter()`, unchanged.
- Write the roster, or delete a row. `route()` is `create()`, which is
  `submit()`'s write; the no-DELETE and never-writes-member tests read it.
- Change a Vice Chairman's screen, route, list or email by one byte.

### 23.6 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-45 | Should a request routed to an account whose chain leads back to the Admin **come back to the Admin** to approve, rather than ending with the account before them? | No: the Admin asked, and §15.3's walk already says an account that has handled a request does not see it again. If the Admin wants to be the last hand, they route to themselves where they are drawn, or generate it as an Admin. |
| V2-46 | Should the **account routed to** be able to see that it was routed on their own *Your requests* list, or be the requester instead of the Admin? | The Admin is the requester: it was their hand, and a request under somebody else's name that they did not make is the thing §23.1 set out to avoid. The approvals screen names the Admin and says *routed*. |
| V2-47 | Should **Executive Officers** hold `route_rcf_entries`? | Not until asked; it is its own row so that it can be. |

## 24. The member cells, and the reason that never arrived

Phase 14.10. Three reports from a Division Chairman, after a round of real
requests had reached him: *"When the officers created the RCF I had one that
had 2 names on it, no member numbers. Then, another one had a member number,
but no names on it. Also when I populated an RCF with a resignation on it,
the drop code is not publishing. Every time I went to add it back in, it
would not allow it to be added in so I just recreated the RCF on my
computer, in an excel spreadsheet, like we did before starting to use the
app."* The screen capture beside it was Approve RCF Requests on a phone: one
request with no member at all — the Member cell holding nothing but the
*rookie* chip — and one whose Member cell read one person's first and last
name beside a second, different name in the monospace the number is drawn
in: two names, and no number anywhere.

### 24.1 The drop code

A bug, and as old as Create Forms. `RosterChangeForm::REMOVE_REASONS` is
keyed by the numbers the paper form prints, `'1'` to `'6'`. PHP stores a
numeric string key as an int, so `array_keys()` hands back `1` to `6`; the
`<select>` posts the string `"4"`; and `RcfPage::oneOf()` compared the two
with `in_array(..., true)`, which never matched. Every removal's reason was
therefore blanked between the grid and the resolved row — on the form's
column I, on the request, on every list that prints *Removed — Member
Resigned* — from Phase 9 to this one. The grid re-drew the `<select>` from
the raw POST, so the reason looked kept on the screen that refused or held
the form, and vanished only once the form or the request existed; which is
exactly "it is not publishing" and "it would not allow it to be added back
in". Nothing in the test suite had posted a valid reason through
`formFromInput()`: the sheet test wrote `'4'` straight into an entry, and
the resolution test posted `'99'` and asserted it was dropped.

`oneOf()` compares as strings on both sides now — strict still, because
`0 == "anything"` is the other way this goes wrong — and a test posts each
of the six through `formFromInput()` and reads it back out, and one more
reads *Removed — Member Resigned* off the resolved row. Nothing kept
changes: a form or a request written before this carries the blank it was
given, and the officer who retyped the form in Excel has the only copy of
that reason.

### 24.2 Who the row is about

The other two were rows the screen accepted and should not have. §19.1 made
the member two cells, number and name, with the number deciding, and
`RcfPage::entry()` kept that promise where it could: a number the caller can
see carries the roster's name; a name alone picks off the list or goes on as
a newcomer's. Three shapes fell through it, each of them the report:

- **A filled row with neither cell.** `problems()` asked for a title and a
  team and never for a person, so a row with a type, a tick and a title was
  a request about nobody — the first card in the capture.
- **A name in `HLS&R no.` beside a name in `Member name`.** `memberCells()`
  treated a bare name in the number cell as the name when the name cell was
  empty, and otherwise kept it *as the number*, on the reasoning that
  dropping it loses what somebody wrote. It then printed that name in the
  number column of a form Rodeo Houston reads — the second card, two names
  and no number. Keeping the text was right; keeping it silently was not.
- **A number the visible roster does not answer, with no name typed.**
  `memberInScope()` is scoped on purpose, and the row went on with the bare
  number, because the officer "typed it". But the screen had told them the
  number would carry the roster's name, so they left the name blank — and a
  member who resigned and was dropped by the next import, or one on a team
  outside a Vice Chairman's one-team scope, is exactly who a removal is
  about. The number went up the chain with nothing beside it.

All three are now refused, by row and in words, through the same
`problems()` both grid screens already hold a form on (§21.2, §21.5) and
`RcfEntries::submit()` asks again before it writes. The sentences name the
cell and the two things the officer can do:

| Shape | Refused with |
| --- | --- |
| Neither cell | *Row 1: say who this is about — their member number under HLS&R no., or, for somebody not on the roster yet, their name under Member name.* |
| A name where the number belongs, and a name beside it | *Row 2: "Kristen Sample" under HLS&R no. is not a member number. Put the number there, or leave it blank and put the name under Member name.* |
| A number nobody visible has, no name | *Row 3: 1234567 is not on the roster you can see, so there is no name to fill in. Check the number, or type their name under Member name if they are not on the roster yet.* |

What still goes on as typed, deliberately: a name alone in either cell (a
newcomer, or an officer who typed into the first cell they saw), and a
number with a name beside it, whether or not the roster answers (a transfer
from another committee, or a member the caller cannot see and has named).
`entry()` reports whether the lookup landed (`on_roster`) and
`formFromInput()` hands it to `problems()`; the pure rule is tested without
a database and the round trip with one, against a Vice Chairman whose
one-team scope does not reach the number she typed.

### 24.3 What it never does

- Widen `memberInScope()`. A dropped member, a purged one and one outside the
  caller's scope all read the same — *not on the roster you can see* — and
  the officer types the name. The roster they can see is the only roster
  this screen speaks for.
- Change a kept form, a kept line or a request already in the chain. The
  requests in the capture stand as they were written; their approver returns
  them with a note, and the officer asks again under the new rules.
- Touch `memberCells()`, `parseMember()` or `matchMember()`. The forgiving
  reading is kept; what changed is that one of its outcomes is now named
  instead of printed.

### 24.4 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-48 | Should the number cell be **numeric-only on a phone** (`inputmode`), so a name cannot be typed into it at all? | No: §19.1 lets a name typed into the number cell find the number through the list's labels, and that is how an officer who knows a name and not a number works. The refusal names the cell instead. |
| V2-49 | Should a number the roster does not answer be **looked up committee-wide**, name filled in, for a removal of somebody who has already been dropped? | Not yet: it would show a Vice Chairman a name outside her scope. The officer who is removing them knows the name. |
| V2-50 | Should the two existing requests in the capture be **corrected in place** by an Admin? | No: a request is a record (§15). Return and resubmit. |

---

## 25. Seven requirements in two groups, and the filter under the cards

Phase 15. One request from the owner, on the day the 2026-27 roster was
imported: *"Up to this point we have cards throughout the app that track
Fully Complete and the four attributes. We need to rethink this and instead
show Fully Complete on seven attributes — the four existing plus Legal Name
Verified, Code of Conduct Acknowledged and Handbook Acknowledged — and then
figure out a way to display a stat on Primary Compliance Items (the four
existing) and Other Compliance Items (the three new). We also need to update
our table to show status. Whenever we show cards and a list of stats for
people we need to add seven buttons under the cards to allow someone to set a
team up top and then filter down to those people who haven't done a certain
thing."* UX, he said, is critical, and the design below was researched before
it was built.

### 25.1 What the 2026-27 export carries

Measured against the roster imported on 2026-12-18 (counts only, as
`docs/data-findings.md` §11 records them): 1,828 rows and **34 columns**.
One column is new — **`Code of Conduct`**, between `Indemnity` and
`Background Check Completed`, `Y` for 1,704 members and `N` for 124, never
blank. **`Legal Name Verified`** has been in every export (`Y` 1,790, `N`
38) and was imported to a column on `member` that no screen read. **There
is no Handbook column.** Rodeo Houston has said one is coming; what it will
be called is a guess (`Handbook Acknowledged`, OI V2-51) until a file
carries it.

So the application has to be right about three requirements with three
different histories: one it has always carried and never scored, one that
arrived this week, and one that does not exist yet. The rule in §25.2 is
the answer to all three.

### 25.2 A requirement counts once Rodeo Houston reports it for anyone

`Rerm\Roster\Metric::scored()` is now **seven**, in two groups, and the group
is a property of the metric (`Metric::group()`, `Rerm\Roster\MetricGroup`):

| Group | Requirements | Export columns |
| --- | --- | --- |
| **Primary Compliance Items** | HLSR Dues · Committee Dues · Indemnity · Background Check | `Show Dues` · `Committee Dues` · `Indemnity` · `Background Check Completed` |
| **Other Compliance Items** | Legal Name Verified · Code of Conduct · Handbook Acknowledged | `Legal Name Verified` · `Code of Conduct` · `Handbook Acknowledged` |

Harassment training stays the unscored eighth (OI-3 is unchanged).

If Fully Complete simply meant "Complete on all seven", nobody on the
committee would be fully complete until Rodeo Houston added a Handbook
column, every member would be one short, and the figure would read 0% for
a reason no officer could do anything about. If instead the three new ones
were left out until all three existed, Code of Conduct — already reported
for every member — would be chased on no screen. So the rule is neither:

> **A scored requirement is in effect for a show year once any member has a
> `Y` or an `N` for it in that year.** Everything that counts iterates the
> requirements in effect, and says in words which ones it left out.

`Rerm\Roster\Scoring` is the one place it is decided. `forYear()` is one
`GROUP BY metric` over `member_metric` for the year, filtered to `Y`/`N`;
`metrics()` is the list in effect in display order, `missing()` the rest,
`inGroup()` a group's slice; `complete()`, `fully()` and `open()` count a
member's statuses over that list and nothing else; `phrase()` is the
headline's words — *all seven requirements*, *all six requirements Rodeo
Houston reports*, *both requirements Rodeo Houston reports*. Before the
first import of a year nothing has a value and an empty answer falls back
to all seven, which is the honest reading of an empty roster. The class is
pure apart from `forYear()`, so a test proves the counting with `of()` and
no database.

Two things do **not** change. A member with no row for a requirement that
*is* in effect is still `unknown` → *Not reported* → outstanding: decided 4's
rule that nobody vanishes holds, and the exclusion is committee-wide, never
per member. And `MetricStatus::derive()` is untouched — the five words and
the effective-status table (spec-v1 §5.4) are exactly what they were; there
are simply more of them per person.

Every figure the application prints now goes through it: Fully Complete and
the cards on My Roster Status, the group figures (§25.3), the Fully column on
the export, `ContactOutcome::summarise()`'s Result word (open means not
Complete *among the requirements in effect*), the log sheet's *For
everything still open* and its per-requirement selects (`LogContact`
iterates `Scoring::forYear()`, so an answer is never written for a
requirement nobody is reported on), the Committee Dashboard's columns, and
the member card. A requirement not in effect appears on exactly two
screens, as a thing that is missing: a muted card on My Roster Status
(*Not in the roster Rodeo Houston sends yet. Not counted until it is.*)
and a muted chip on the member card with the same note. The day the column
appears in an export it is read, stored, scored and drawn with no code
change.

### 25.3 My Roster Status: one headline, two bands, seven cards

The cards had always been one strip of four under one Fully Complete
banner. Seven of them in one strip is a wall, and it answers neither of
the two questions a Captain actually asks — *is the gap dues or paperwork?*
and *who do I call?* — so the dashboard is now three layers:

1. **Fully Complete**, the one headline, unchanged in shape: *N of M members
   have met all six requirements Rodeo Houston reports*, the outstanding
   count, the `SinceImport` line, the two-segment bar. Its definition names
   the requirements in effect and the ones left out.
2. **Two bands**, one per group, each a bordered section: the group's name
   (a `<details>` popover with its definition), *N of M complete on all four
   requirements* / *all three*, the outstanding count, a two-segment bar, and
   then the group's cards — exactly the cards there have always been, with
   their status breakdown, their `+n since the import` line and their links
   into the list. The Other band's three cards sit three across at a desk
   where the Primary band's four sit four across, and a requirement not in
   effect keeps its place as a muted card, so the omission is read rather
   than wondered about.
3. **The filter buttons** (§25.5), and then the list.

On a phone the two bands are inside the fold Phase 10.3 drew (`fold-cards`):
the Fully Complete banner stays above it, the strip beside the *Show* label
names each requirement in effect with its outstanding count, and the
buttons sit **outside** the fold, because on a 360px screen the buttons are
how the list is worked and the cards are what somebody opens to understand
why. Everything folds back on the next page turn exactly as before.

`StatusPage::page()` returns the same `dashboard` array with `groups` beside
`cards`: per group, the in-effect metric values, how many of the group's
requirements are in effect and how many there are, the fully-complete
count and the outstanding count (zero, deliberately, for a group nothing is
reported on — nobody is outstanding on it). Each card carries `group` and
`in_effect`; a card not in effect counts its outstanding as zero.

### 25.4 Every list: two cells, open items only, the requirement in the chip

Four chip columns became seven, and seven chips per row fit neither a 360px
card nor the 78rem table — a row of seven *Complete* chips is also seven
things to read that say nothing. So every list that showed the four
(My Roster Status, View My Roster, Assign Officers) shows **two cells,
Primary and Other**, and each cell lists **only what is open** in its
group, in order, or one green **All complete**. A row's width is now its
problems rather than its successes, which is what an officer scanning a
list is looking for; a group with nothing in effect yet reads *not
reported yet* rather than claiming completion.

A chip therefore has to say *which* requirement as well as *what state*, so
`View::metricChip()` draws the requirement's shortest name in bold inside
the chip beside the chip word Phase 10.3 chose — **Indem** Open, **Cmte**
Handling, **Conduct** Reported — and carries the full name and the full
word in its `title`. The names are `Metric::abbr()`: HLSR, Cmte, Indem,
BG Chk, Legal, Conduct, Handbook, every one eight characters or fewer so
three of them share one line of a phone card. `Metric::shortLabel()` is
the medium form (HLSR, Committee, Indemnity, Bg Check, Legal Name,
Conduct, Handbook) for buttons, the fold strip and the Committee
Dashboard's headers; `label()` is still the only place the full name is
spelled. The chip word is unchanged — the same one vocabulary, one level
shorter where it has to be, never a second one. `View::groupCell()` is the
one function every list calls, handed the row's statuses, the group and
the `Scoring`, so the cell and the figures beside it cannot disagree.

The member card (`/member`) is the one screen that lists the complete ones
too: all seven, by group, each as the same chip, with the harassment
training row beneath as before.

### 25.5 The buttons: *set a team up top, then who has not done a thing*

Under the cards, above the list, one row of buttons: **Any requirement**
and one per requirement in effect, each carrying its outstanding count in
the view — the card's own figure. They are links in a GET (`open=<metric>`
or `open=<group>`), styled as the toggle buttons the screen already has,
wrapping two to a row on a phone at the control height; the one in force
is the solid one with `aria-current`. Pressing one narrows the list to the
members open on that requirement, forces the working set (`show=
outstanding` — a requirement filter is never an "include the complete"
view), retitles the list *Open on Code of Conduct*, and leaves the cards
alone: the cards describe the view the team picker set, the button
describes the list under them. A group band's headline is also a button,
in effect: `open=primary` or `open=other` lists everyone not complete on
every in-effect requirement of that group.

Five rules, each tested:

- **It narrows only.** `StatusPage` applies it after scope, mode, team,
  contact and assignment, as one more `array_filter` over the candidates,
  so it can never reach a member the view could not. A term that is not a
  requirement in effect or a group with something in effect is no filter
  at all — ignored, not an error — so a bookmarked `open=handbook_acknowledged`
  degrades to the plain list the day before the column exists and works the
  day after.
- **The count on the button is the card's.** Both are `outstanding` of the
  same card array, derived from the same statuses, so the number a Captain
  taps is the number of rows they get.
- **It rides on every link.** `$href` carries it on the mode toggle, the
  team picker, the search form's hidden fields, the pager and the card
  links; the log-contact sheet's `return` carries it through the 303 so an
  officer lands back on the filtered list at the row they logged; and
  `dashboard_return_query()` whitelists it as the enum's values and the
  groups' names, nothing else.
- **No button for a requirement nobody is reported on.** The buttons are
  `Scoring::metrics()`, so Handbook has none until it has a column.
- **Outside the fold.** On a phone the cards fold and the buttons stay.

The team is set where it always was: the team picker above (spec-v2 §4),
which narrows the scope the cards, the buttons and the list all describe.

### 25.6 The Committee Dashboard: seven columns under two headers

The roll-up gains three columns and its header gains a row: *Primary
Compliance Items* spans four and *Other Compliance Items* spans the in-effect
Other columns, the requirement names (`shortLabel()`) beneath, and the
fixed columns (Group, Members, Newly met, Unassigned, No officer, Never
contacted) `rowspan` both. Seven figures across a 78rem table leave each
about four characters, so a cell is now the **share first**, bold, with the
fraction small beneath it and the two-segment bar under both — the same
three facts as before, stacked instead of in a line. On a phone every
cell already became a labelled block; the label is the requirement's
short name, two blocks to a row. Only requirements in effect get a
column (`CommitteePage` reads `Scoring::forYear()` and the tally is keyed
by it), the sort keys cover all seven, the share sort and the drill-downs
are unchanged, and the definitions fold names both groups and what, if
anything, is not yet reported.

### 25.7 The import, the export and the schema

`HeaderMap` gains `CODE_OF_CONDUCT` (`Code of Conduct`, where the file
puts it) and `HANDBOOK_ACKNOWLEDGED` (`Handbook Acknowledged`, a guess —
V2-51); both are known, exported and **optional**, so the 2025-26 header
row still imports and so does the current one without a Handbook column.
`RowNormaliser::METRICS` is eight and `SCORED_METRICS` seven, and a test
holds them equal to the enum. `legal_name_verified` is read as a metric
now and no longer written to `member.legal_name_verified`; the column
stays (a migration never drops one) and `Importer::OWNED_FIELDS` no longer
names it, so `import_change` records it under the metric like the other
six. Migration `016_compliance_groups.sql` widens the `member_metric.metric`
ENUM by the three values; it is schema, so not atomic, and the first
import after it writes the new rows for everybody it lists. The export
writes all three from the metric rows (`Y`, `N`, or blank for unknown) in
the file's own column order — 33 columns out, as 33 come in.

### 25.8 What it never does

- Score harassment training. OI-3 stands.
- Count a requirement for one member and not another. In effect is a
  property of the show year.
- Change what a chip word means, or add a sixth status. More chips, the
  same five words.
- Widen a list. `open=` is a filter under scope, mode and team, and the
  outsider a Senior Officer cannot see is not in any of them.
- Touch `contact_log`, progress, or anything we own. A metric that arrives
  for the first time is `imported` only; its progress row starts where
  every other one does.

### 25.9 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-51 | What will Rodeo Houston **call the Handbook column**? | `Handbook Acknowledged`, matched by name like every header. If the file spells it otherwise, `HeaderMap::HANDBOOK_ACKNOWLEDGED` is one constant to change, and until then the column reads as absent — unknown for everybody, scored for nobody — which is the designed state. |
| V2-52 | Should the Committee Dashboard's **default sort** stay *never contacted* now that there are seven requirement columns? | Yes. The call list is still the job; a requirement column sorts by its outstanding count or share on request, as before. |
| V2-53 | Should `member.legal_name_verified` be **dropped** now that the value lives in `member_metric`? | Not by migration: columns are never dropped. It is simply no longer written, and nothing reads it. |
| V2-54 | The badge columns (`Badge Released`, `Badge Released Date`, `Badge Issue Date`) are **populated** in the 2026-27 export for the first time (§25.1). Surface them? | Not in this phase. They are imported as they always were; a badge screen is a separate request. |
| V2-55 | Should **Any requirement** be the default button, or should the list open on the Primary group? | Any requirement: the working set has always been "outstanding on anything", and a Captain's first call is the person with the most open, whichever group it is in. |

## 26. The rookie on every list, and who is in this view

Phase 15.1. One more request from the owner, the same week: *"You will
notice there is a Rookie Y/N field. Whenever we display team/division/etc
lists we need to show those with Rookie=Y as 'Committee Member, Rookie'
instead of just 'Committee Member'. Also, if you can come up with a clean
way to do it it would be nice to highlight those rows — maybe a different
color? While we are at it, modify the Committee Dashboard to add a column
for Rookies next to Members, so Members is inclusive of everyone and
Rookies is the number of just rookies. On the Roster and Status view add a
tile that shows Total Members, Total Officers (Assistant Captain and
above), Total Rookies and Total Lifetime."*

The data was always there. `Rookie` is column 24 of the export
(`docs/data-findings.md` §3), imported to `member.is_rookie` since Phase 2
and owned by HLSR — every import overwrites it (§6.6 of spec-v1) — and
until now read by nothing but the RCF grid's tick box. Thirteen of the
1,954 in the measured export; a rookie is the person a Captain most needs
to notice, because they have not done any of this before and nobody has
chased them for it before.

### 26.1 The word, and the mark

**The title is a sentence, and Rookie is its second half.**
`View::memberTitle(string $title, bool $rookie)` is the one place the
title of a member is printed on a list: the title as the export spells
it, escaped, and when `is_rookie` is set, `, ` and the word **Rookie** in
a `<span class="rk">`. A rookie with a blank title reads *Rookie* alone
rather than *, Rookie*. Six views print it — My Roster Status, View My
Roster, Assign Officers, the member card's lede, Dropped Members and Look
Up Members — and a test reads them all for the call. View My Roster had
never shown the title under the name; it does now, because *Committee
Member, Rookie* needs its first half, and a roster that read *Rookie*
under one name and nothing under the others would have been a second
vocabulary.

**The mark is a rule and a wash, and the word is always beside it.** On the
two rosters — the screens with a `tbody.member` per person — a rookie's
`tbody` carries the class `rookie`: an inset rule of Rodeo Orange, four
pixels wide, down the left of the row's first cell, and a seven per cent
orange wash over the row's cells. The card below 720px and the table above
it draw the same two rules, because they are the same markup. Rodeo Orange
is the accent colour, 2.9:1 on white and never text, which is exactly what
a rule and a wash are allowed to be; the word in the row is Action Orange,
which text may wear, and bold. The mark alone is never the message —
status colours always pair with a word (§2 of spec-v1), and this one
does too: a colour-blind Captain reads *Rookie* in the row, and a sighted
one reads it twice. `:target` on a rookie row keeps its wash under the
anchored highlight, so the row an officer just logged a contact against
does not lose its mark for being landed on.

### 26.2 Rookies on the Committee Dashboard, and `rookie=yes`

**Members is everyone; Rookies is the rookies within them.** The
Committee Dashboard gains a **Rookies** column beside Members at every
level of the tree — division, area, team — tallied by
`CommitteePage::apply()` from `m.is_rookie` on the one member read, summed
up the tree like every count, sortable (`rookies`, descending first, on
`SORTS` like the others) and drawn as a link when it is more than nought.
A team of four with two rookies reads *4* and *2*, never *2* and *2*.

**The figure lands on exactly the people it counted**, like every number
on that screen since Phase 7: the link is the row's drill-down with
`show=all&rookie=yes`, and My Roster Status reads `rookie=yes` as a filter
under scope, mode and team — `AND m.is_rookie = 1`, after everything else,
so it can only ever narrow. It is a **drill-down** in the sense §4 gave
`contact=never` and `assigned=none`: the banner reads *Filtered*, the
team picker stands aside, *rookies only* is one of the words in the
banner, *Show my whole roster* drops it, and it rides on every link and
through the log sheet's return (`dashboard_return_query` whitelists
`rookie=yes` and nothing else for the key). Any value but `yes` is no
filter at all. The cards describe the filtered people, so the headline on
a rookies view is *of 2 members* — which is what a Division Vice Chairman
asking "how are the rookies doing" wants to read.

### 26.3 The headcount tile

**Four figures, one query, the same predicate as the list.**
`Rerm\Roster\Headcount::count()` takes the WHERE and bindings the page has
already built and returns `members`, `officers`, `rookies` and `lifetime`
in one `SELECT` over `member m`: everyone the predicate matches, those
whose `title_level` is Officer or above (`Headcount::OFFICER_LEVELS` —
Assistant Captain is the lowest Officer title in `TitleMap`, so *Assistant
Captain and above* is the level, not a list of titles), those with
`is_rookie = 1`, and those whose title is one of `TitleMap::LIFETIME` —
`Lifetime Committeemen`, `Lifetime Vice Presidents`, `Lifetime Director`,
the three Lifetime titles the export spells, all Member level with no
login. The figures are headcounts of people who may overlap: the Captain
is a member and an officer; a Lifetime Director who is also a rookie would
be both, and no figure is anyone's complement.

`View::headcount()` draws it: a `role="group"` labelled *Who is in this
view*, four cells across at every width — a 360px phone fits four
two-digit figures over four short uppercase words, which is why the words
are Members, Officers, Rookies, Lifetime and not *Total Members* — each
cell carrying its definition in a `title`, and a figure drawn as a link
only when the screen has a filter that lands on exactly those people and
the figure is more than nought. On **My Roster Status** the tile sits
between the find box and the Fully Complete card, over the same WHERE as
the cards (scope, mode, team, search and the drill-downs), and *Rookies*
links to `rookie=yes` on the current view. On **View My Roster** it sits
between the filter panel and the *Showing* line, over the same WHERE as
the list, so a search for one name is a tile reading *1*, and nothing on
it links — the roster has no rookie filter, and a figure that linked to
the page it is on would be a lie. Members always equals the list's total;
a test holds it.

### 26.4 What it never does

- Write anything. `is_rookie` is HLSR's; the next import says who is a
  rookie, and nothing here can.
- Score. A rookie is not a requirement, is not outstanding, and enters no
  percentage. The tile is a headcount beside the cards, not a card.
- Count a rookie somewhere Members does not. Rookies is within Members on
  the dashboard and on the tile; the two never add.
- Change a chip, a status word or the legend. The word is on the title,
  not on a status.
- Widen a list. `rookie=yes` is a predicate added after scope, mode and
  team, and a Senior Officer's rookies are the rookies they could already
  see.
- Treat a Lifetime title as a login or a level. `TitleMap::LIFETIME` is
  three titles counted on a tile; `TitleMap::MAP` still files them as
  Member with no login, and `Access` does not know the constant exists.

### 26.5 Open items raised

| # | Question | Assumption today |
| --- | --- | --- |
| V2-56 | Should **Officers** on the tile count by title (Assistant Captain and above) or by effective level (an Allowed User granted Officer)? | By title level: the owner's words were "Assistant Captain and above", which is a statement about titles, and `member.title_level` is the title's level before any grant. A granted Committee Member runs a roster and is not counted as an officer of the team; if that reads wrong on a real team, `Headcount::count()` is one query to change. |
| V2-57 | Should the **Committee Dashboard** also carry Officers and Lifetime columns? | Not asked for. Members and Rookies were; a dashboard already eighteen columns wide gets a column when somebody needs the figure, and the tile answers it per team one tap away. |
| V2-58 | Should a rookie **sort first** on My Roster Status? | No. The order is still the next call to make (§7.1 of spec-v1); the mark makes the rookies visible in that order, which is the order the calls are made in. The `rookie=yes` filter is the list of only them. |
| V2-59 | Should the tile appear on the **Committee Dashboard** drill-down target, under a division or the whole committee? | It does, because it is My Roster Status's tile and that is where a drill-down lands, over the drill-down's predicate — the division's four figures over the division's people. The dashboard itself has the figures as columns. |
