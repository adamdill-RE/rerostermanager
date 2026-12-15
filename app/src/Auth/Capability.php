<?php

declare(strict_types=1);

namespace Rerm\Auth;

/**
 * Everything a route or a button can require (spec 4.5), with the minimum
 * level and the scope each one carries.
 *
 * This is the matrix, written down once. tests/access_test.php transcribes it
 * a second time, row by row, so that widening a capability has to be done
 * twice, on purpose — the same discipline TitleMap uses, for the same reason:
 * a one-character change here decides who can read 1,954 people's home
 * addresses.
 *
 * The backing values are the strings routes declare (Rerm\Routes) and the
 * audit log records, so a capability crosses those boundaries as ->value and
 * comes back through from().
 *
 * What the three scopes mean is Access's business, in one sentence each:
 *
 *   Own         the subject must be the signed-in user's own member row
 *   Scoped      the subject must fall inside the user's division or team
 *   Everywhere  no subject; the level alone answers the question
 */
enum Capability: string
{
    // Anybody with a login, about themselves only.
    case ViewOwnRecord     = 'view_own_record';
    case ChangeOwnPassword = 'change_own_password';

    // Officer and above, inside their scope.
    case ViewRoster          = 'view_roster';
    case LogContact          = 'log_contact';
    case SetMetricProgress   = 'set_metric_progress';
    case AssignOfficers      = 'assign_officers';
    case ViewStatusDashboard = 'view_status_dashboard';

    // Officer and above, inside their scope — MOVED HERE BY PHASE 8, from
    // Admin / Everywhere, deliberately (Phase 8 decided 3).
    //
    // There is ONE export and every row of it comes through
    // ScopedQuery::forUser(), exactly like every other roster read, so
    // breadth is decided by who is asking rather than by which button they
    // pressed: an Admin gets the committee, a Senior Officer their division,
    // an Officer their team. Kept at Admin / Everywhere the capability would
    // have needed a second, scoped code path beside it — and two paths that
    // must agree about who may read 1,954 home addresses is the arrangement
    // this matrix exists to avoid.
    //
    // The floor is Officer because an Officer exporting their own team
    // exports data they already read, row by row, on View My Roster. The
    // shape is view_roster's, for view_roster's reason: the route guard
    // answers "may they use this screen" and ScopedQuery answers "which
    // rows". Spec 4.5 and 7.5 were updated in the same commit.
    case ExportRoster        = 'export_roster';

    /**
     * Create Forms (spec-v2 §2) — Officer and above, SCOPED, and the first
     * capability of v2.
     *
     * The shape is `export_roster`'s, for `export_roster`'s reason. A Roster
     * Change Form names members and carries their member numbers, and the
     * picker that puts them on it reads through `ScopedQuery::forUser()` like
     * every other member read: an Officer fills one in for their team, a
     * Division Chairman for their division. Breadth is decided by who is
     * asking rather than by which button they pressed, so there is one code
     * path rather than a scoped one and a full one that have to agree.
     *
     * The floor is Officer because filling in an RCF is an Officer's job —
     * they are the person who knows somebody has resigned — and because
     * everything the form shows them about a member, they already read row by
     * row on View My Roster.
     *
     * It is NOT `export_roster` reused. That one means "may take the roster
     * away as a file"; this one means "may produce committee paperwork". They
     * are different powers over different documents, and either should be
     * grantable without the other.
     */
    case CreateForms         = 'create_forms';

    // Senior Officer and above, inside their scope.
    case ViewCommitteeDashboard = 'view_committee_dashboard';
    case DesignateAllowedUser   = 'designate_allowed_user';

    /**
     * Track RCFs (spec-v2 §12) — every Roster Change Form anybody produced,
     * with who made it and where each line has got to. Executive Officer and
     * above, EVERYWHERE, and the first capability with that shape.
     *
     * Everywhere rather than Scoped because the question it answers is
     * committee-wide by nature: the Chairman is copied on every form, and
     * "was an RCF ever submitted for this member" is asked about somebody
     * who has fallen between a Vice Chairman, a Division Chairman and
     * Rodeo Houston — a scope would hide exactly the hand-off that failed.
     * The floor is Executive Officer because that is who the forms already
     * pass through: a Division Chairman numbers and forwards them.
     *
     * It is NOT what lets an officer see their OWN forms. /rcfs is guarded
     * by `create_forms`, and everybody who may make a form may see the ones
     * they made; this is the second half of that screen — everybody else's.
     */
    case ViewAllForms           = 'view_all_forms';

    // Admin, everywhere.
    case ImportRoster   = 'import_roster';

    /**
     * Loading a contact history from a file (spec 6.7) — Admin, everywhere,
     * and its OWN capability rather than a second use of import_roster.
     *
     * Two reasons, and the second is the real one. First, import_roster means
     * "may refresh what Rodeo Houston knows"; this means "may write rows into
     * the permanent contact record", and CLAUDE.md keeps those two ownerships
     * apart everywhere else in the application. Second, and unlike anything
     * else here, it ATTRIBUTES WORK TO OTHER PEOPLE: every row it writes says
     * a named officer contacted a named member on a named day. A capability
     * that says so by name can be reasoned about, and can be taken away on
     * its own.
     */
    case ImportContactHistory = 'import_contact_history';
    case ManageShowYear = 'manage_show_year';
    case DesignateAdmin = 'designate_admin';
    case ManageTeams    = 'manage_teams';
    case ViewAuditLog   = 'view_audit_log';

    /**
     * Look Up Members (Phase 12, spec-v2 §13) — Admin / Everywhere. A
     * pasted list of member numbers answered with where each one stands:
     * placement, when they first appeared, what the last import changed,
     * and every Roster Change Form that named them.
     *
     * Its own capability rather than a second use of import_roster, for
     * the reason import_contact_history is: it reads what the imports
     * recorded (§3) AND what the forms recorded (§12), across the whole
     * committee, and neither of those two powers implies the other. Admin
     * because the request said so, and because the screen is unscoped by
     * nature — the member being asked about is the one whose team is not
     * known, which is exactly what a scope would hide.
     */
    case LookUpMembers  = 'look_up_members';

    /**
     * Upload RCFs (Phase 13, spec-v2 §14) — Roster Change Forms that arrived
     * by email, read into the same record as the ones made here. Admin /
     * Everywhere today, and ITS OWN ROW on purpose: the request said "Admins,
     * and maybe other officers later", so widening it is one line in
     * minimumLevel() and the transcribed row in tests/access_test.php, and
     * nothing else has to move.
     *
     * Everywhere rather than Scoped because an uploaded form names whoever
     * its author put on it, from any team — the uploader did not pick them
     * from a scoped list, and a scope check per line would refuse exactly
     * the forms worth keeping. What this level decides is who may ADD a form
     * to the record; who may SEE a kept form is still RcfTracking::mayView()
     * — the account that kept it, and every holder of view_all_forms — so
     * widening this to an officer gives them their own uploads under "Your
     * RCFs" and nothing of anybody else's.
     */
    case UploadForms    = 'upload_forms';

    /**
     * RCF entries and the approval flow (Phase 14, spec-v2 §15). Four rows.
     *
     * `create_rcf_entries` — Senior Officer / SCOPED. A Vice Chairman asks
     * for one change at a time, picking the member through
     * `ScopedQuery::forUser()` exactly as the Roster Change Form's picker
     * does (§1.3's reason). Senior Officer because the request said "Vice
     * Chairmen and above": a Captain is an Officer and still fills in the
     * form on Create Forms (§11 V2-15 is the day that changes).
     *
     * `approve_rcf_entries` and `generate_consolidated_rcf` — Senior Officer /
     * EVERYWHERE. What they reach is decided by the FLOW — the table of who
     * approves whom that an Admin draws — and not by the roster: an entry
     * routed to an approver is theirs wherever the member sits. The level
     * says who may hold the power; the flow says which entries it covers.
     * An account outside every chain holds both and has nothing to act on.
     *
     * `manage_approval_flow` — Admin / Everywhere, its own row: the flow
     * decides whose signature a request goes out under, which is a
     * different power from granting a level, and either may be held alone.
     */
    case CreateRcfEntries        = 'create_rcf_entries';
    case ApproveRcfEntries       = 'approve_rcf_entries';
    case GenerateConsolidatedRcf = 'generate_consolidated_rcf';
    case ManageApprovalFlow      = 'manage_approval_flow';

    /**
     * Sign In As (Phase 14.1, spec-v2 §16) — Admin / Everywhere, its own
     * row. An Admin runs their session as another account to see the
     * application exactly as that account sees it: which tiles, which
     * members, which RCF entries are waiting on them. It exists to check a
     * scope or walk an approval flow without asking five people to sign in,
     * and it is the one capability whose holder's own level is read on
     * EVERY request rather than once — Rerm\Auth\Auth re-asks it before
     * honouring the session's acting-as key, so a revoked Admin falls out of
     * the other account's shoes on the next request.
     *
     * Everywhere because the question is not about a member. Admin because
     * it is the whole committee's data seen under somebody else's name, and
     * because the audit row for anything done while acting carries the
     * Admin's id beside the account's.
     */
    case SignInAs                = 'sign_in_as';

    /**
     * Route RCF requests (Phase 14.9, spec-v2 §23) — Admin / Everywhere,
     * its own row. An Admin fills in the Create RCF Requests grid and,
     * instead of taking their own route (an Admin with no row is the top of
     * the chain, so their requests are approved on submission), hands the
     * requests to a named account in the approval flow — the Vice Chairman
     * whose team it is, their Division Vice Chairman, or themselves where
     * they are drawn in a chain — and the requests go up that account's
     * chain from there exactly as if that account had asked.
     *
     * Its own row rather than a second reading of `manage_approval_flow`
     * because drawing the table and choosing a starting point on it for
     * one request are different powers, and because the owner may one day
     * want an Executive Officer to hold this without being able to redraw
     * the flow: widening it is one line in minimumLevel() and the
     * transcribed row. Everywhere because the destination is an ACCOUNT, not
     * a member, and what the request reaches is the flow's business; the
     * members on the grid still come through `create_rcf_entries`' scoped
     * picker, which an Admin's scope makes the whole committee.
     */
    case RouteRcfEntries         = 'route_rcf_entries';

    /**
     * The floor. Levels include everything below them (spec 4.1), so the
     * check is always atLeast(), never equality.
     */
    public function minimumLevel(): Level
    {
        return match ($this) {
            self::ViewOwnRecord,
            self::ChangeOwnPassword       => Level::Member,

            self::ViewRoster,
            self::LogContact,
            self::SetMetricProgress,
            self::AssignOfficers,
            self::ViewStatusDashboard,
            self::ExportRoster,
            self::CreateForms             => Level::Officer,

            self::ViewCommitteeDashboard,
            self::DesignateAllowedUser,
            self::CreateRcfEntries,
            self::ApproveRcfEntries,
            self::GenerateConsolidatedRcf => Level::SeniorOfficer,

            self::ViewAllForms            => Level::ExecutiveOfficer,

            self::ImportRoster,
            self::ImportContactHistory,
            self::ManageShowYear,
            self::DesignateAdmin,
            self::ManageTeams,
            self::ViewAuditLog,
            self::LookUpMembers,
            self::UploadForms,
            self::ManageApprovalFlow,
            self::SignInAs,
            self::RouteRcfEntries         => Level::Admin,
        };
    }

    public function scope(): Scope
    {
        return match ($this) {
            self::ViewOwnRecord,
            self::ChangeOwnPassword       => Scope::Own,

            self::ViewRoster,
            self::LogContact,
            self::SetMetricProgress,
            self::AssignOfficers,
            self::ViewStatusDashboard,
            self::ViewCommitteeDashboard,
            self::DesignateAllowedUser,
            self::ExportRoster,
            self::CreateForms,
            self::CreateRcfEntries        => Scope::Scoped,

            self::ViewAllForms,
            self::ImportRoster,
            self::ImportContactHistory,
            self::ManageShowYear,
            self::DesignateAdmin,
            self::ManageTeams,
            self::ViewAuditLog,
            self::LookUpMembers,
            self::UploadForms,
            self::ApproveRcfEntries,
            self::GenerateConsolidatedRcf,
            self::ManageApprovalFlow,
            self::SignInAs,
            self::RouteRcfEntries         => Scope::Everywhere,
        };
    }
}
