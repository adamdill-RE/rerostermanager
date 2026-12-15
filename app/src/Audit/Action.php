<?php

declare(strict_types=1);

namespace Rerm\Audit;

/**
 * Every action `audit_log.action` may hold, as a type (Phase 8, open 2).
 *
 * Before this file the vocabulary was twelve string literals typed into five
 * PHP files and a migration, which was survivable while nothing READ them.
 * The Audit Log screen reads them: it filters by action, and a filter over a
 * free-text column is a filter that silently matches nothing the first time
 * somebody writes `password_change` where the rest of the application writes
 * `password_changed`. `Rerm\Auth\Capability` and `Rerm\Roster\MetricStatus`
 * are the precedent — a vocabulary that crosses a boundary is a type — and
 * this is the same shape of thing for the same reason.
 *
 * The backing values are EXACTLY the strings already in the column, so no
 * migration is needed and no history is rewritten: existing rows keep
 * matching, and the filter's list is now the same list the writers use.
 *
 * **Reading is deliberately tolerant, writing is not.** `label()` and the
 * filter go through the enum, so a screen can only offer an action that
 * exists; but a row already in the table carrying a string this enum does not
 * know — written by a version of this application that predates the enum, or
 * by a migration a future phase adds — still renders, as itself, through
 * `describe()`. An audit log that throws on its own history is an audit log
 * nobody can open, and the one thing this table must never do is become
 * unreadable.
 */
enum Action: string
{
    // Identity (spec 3). Written by public/index.php, Rerm\Auth\Auth and
    // bin/set-admin-password.php.
    case SetMasterPassword       = 'set_master_password';
    case PasswordChanged         = 'password_changed';
    case PasswordResetRequested  = 'password_reset_requested';
    case PasswordResetCompleted  = 'password_reset_completed';
    case AuthTokenRefused        = 'auth_token_refused';

    // The import (spec 6). Written by Rerm\Import\Importer.
    case ImportApplied           = 'import_applied';
    case ImportFailed            = 'import_failed';
    case ImportResetProgress     = 'import_reset_progress';

    /**
     * A bulk load of contacts that happened before this application existed
     * (spec 6.7). Deliberately NOT `import_applied`: that one means Rodeo
     * Houston's roster was refreshed, and this one means eighty rows were
     * added to the permanent contact record and attributed to officers who
     * were not the person pressing the button. They are different questions
     * and they get different verbs, so a filter can ask either.
     */
    case ImportContactHistory    = 'import_contact_history';

    // Assignment (spec 7.4). Written by Rerm\Roster\AssignOfficers.
    case AssignOfficer           = 'assign_officer';
    case RemoveAssignment        = 'remove_assignment';

    // Designation (spec 4.4). `grant_level` existed from Phase 1 but only
    // migration 003 had ever written it; Phase 8's Designate Users is the
    // first code to, and the first to revoke or to set a scope override.
    case GrantLevel              = 'grant_level';
    case RevokeLevel             = 'revoke_level';
    case SetScopeOverride        = 'set_scope_override';

    /**
     * The teams a Senior Officer is narrowed to (Phase 8.5). Distinct from
     * set_scope_override because it answers a different question — "which
     * teams", not "which division" — and because widening somebody from one
     * team to five is the change most worth being able to find later.
     */
    case SetTeamScope            = 'set_team_scope';

    /**
     * An Admin resetting somebody ELSE's password (Phase 8.5). Distinct from
     * password_reset_completed, which is the person themselves finishing an
     * emailed recovery: this one has an actor who is not the account holder,
     * and that difference is the whole reason it is worth being able to
     * filter for.
     */
    case PasswordResetByAdmin    = 'password_reset_by_admin';

    // Purge and restore (spec 6.5). Both soft: purge stamps `purged_at`,
    // restore clears it, and neither deletes anything.
    case PurgeMember             = 'purge_member';
    case RestoreMember           = 'restore_member';

    // Show years (spec 5.1). Closing FREEZES — there is no action here that
    // clears a metric, a contact or an assignment, and that absence is the
    // rule rather than an omission.
    case CreateShowYear          = 'create_show_year';
    case SetActiveShowYear       = 'set_active_show_year';
    case OpenShowYear            = 'open_show_year';
    case CloseShowYear           = 'close_show_year';
    case CarryAssignments        = 'carry_assignments';

    // Admin edits and the one read worth recording.
    case SetTeamArea             = 'set_team_area';

    /**
     * An export is PII leaving the building, so it is logged like a write
     * even though it changes nothing: the actor, the scope and the row count
     * (spec 10, Phase 8 "encode these"). It is the only READ in this
     * vocabulary, and it is here on purpose.
     */
    case ExportRoster            = 'export_roster';

    /**
     * A form was produced (spec-v2 §2). The second READ in this vocabulary,
     * and here for the first one's reason: a filled-in Roster Change Form
     * names members and carries their member numbers, so it is the same data
     * leaving by a different door and it is recorded the same way — the
     * actor, the sub-committee it covers and how many people are on it.
     *
     * One verb for every form rather than one per form type. What was
     * produced is in the row's own details, so a seventh form does not need a
     * seventh verb, and "which forms went out for Bus Ops Team A" stays one
     * filter.
     */
    case CreateForm              = 'create_form';

    /**
     * A kept form was downloaded AGAIN (spec-v2 §12). The third READ here,
     * and its own verb rather than a second create_form: the file that left
     * is the same personal data, so it is logged like the first time, but
     * "how many forms went out" and "how many times was one re-sent" are
     * different questions and the filter should be able to ask either.
     */
    case RegenerateForm          = 'regenerate_form';

    /**
     * A form's tracking changed (spec-v2 §12): an RCF number, or the day a
     * line went to the Division Chairman or to Rosters. One row per save,
     * with what changed on which lines, before and after — it is the record
     * of who said a form had gone where, which is exactly the thing the
     * screen exists to stop being an email search.
     */
    case TrackForm               = 'track_form';

    /**
     * A form that arrived by email was uploaded and kept (Phase 13, spec-v2
     * §14). Its own verb rather than a second create_form: that one means
     * this application PRODUCED a form and sent it out; this one means a
     * form somebody else produced was read in and added to the record. One
     * row per form kept — the file it came from, the sub-committee, how many
     * lines, the upload batch — so "what did Tuesday's upload add" is one
     * filter, and "how many forms went out" still is.
     */
    case UploadForm              = 'upload_form';

    // RCF entries and the approval flow (spec-v2 §15). One verb per hand an
    // entry passes through, so "what did Bob approve in October" and "what
    // was returned, and why" are each one filter; and one for the flow
    // itself, because who approves whom decides whose signature a request
    // goes out under and is worth being able to find later.
    case SubmitRcfEntry          = 'submit_rcf_entry';
    case ApproveRcfEntry         = 'approve_rcf_entry';
    case ReturnRcfEntry          = 'return_rcf_entry';
    case WithdrawRcfEntry        = 'withdraw_rcf_entry';
    case GenerateConsolidatedRcf = 'generate_consolidated_rcf';
    case SetApprover             = 'set_approver';

    /**
     * A consolidated form was VOIDED (Phase 14.2, spec-v2 §17): taken out
     * of view, with the entries it was cut from, because it was a test run
     * of the flow and not a request. Its own verb rather than a second
     * generate_consolidated_rcf with a flag, because "which forms went out"
     * and "which forms were taken back, by whom and why" are different
     * questions. The row names the form, the entries and the note; nothing
     * is deleted, and this row is the only place the form is still visible.
     */
    case VoidConsolidatedRcf     = 'void_consolidated_rcf';

    /**
     * An Admin ROUTED RCF requests to a named account in the approval flow
     * (Phase 14.9, spec-v2 §23) rather than taking their own route. Its own
     * verb rather than a submit_rcf_entry with a flag, because "which
     * requests did an Admin start on somebody else's chain, and whose" is
     * a question the Audit Log should answer with one filter: the row
     * names the account the requests were handed to.
     */
    case RouteRcfEntry           = 'route_rcf_entry';

    /**
     * An Admin signed in as another account, and came back (Phase 14.1,
     * spec-v2 §16). Two verbs rather than one, because the pair brackets a
     * window: every row the ACCOUNT's id wrote between them was the Admin's
     * hand, and each such row also carries `acting_admin_user_id` in its
     * payload (Rerm\Audit\AuditLog). "What did the Admin do under other
     * names in October" is one filter; "was anybody ever signed in as this
     * account" is the other.
     */
    case SignInAs                = 'sign_in_as';
    case SignOutAs               = 'sign_out_as';

    /** What the filter and the log's own rows call it. */
    public function label(): string
    {
        return match ($this) {
            self::SetMasterPassword      => 'Master password set',
            self::PasswordChanged        => 'Password changed',
            self::PasswordResetRequested => 'Password reset requested',
            self::PasswordResetCompleted => 'Password reset completed',
            self::AuthTokenRefused       => 'Session token refused',

            self::ImportApplied          => 'Import applied',
            self::ImportFailed           => 'Import failed',
            self::ImportResetProgress    => 'Progress reset by import',
            self::ImportContactHistory   => 'Contact history imported',

            self::AssignOfficer          => 'Officer assigned',
            self::RemoveAssignment       => 'Assignment removed',

            self::GrantLevel             => 'Level granted',
            self::RevokeLevel            => 'Level revoked',
            self::SetScopeOverride       => 'Scope override set',
            self::SetTeamScope           => 'Team scope set',
            self::PasswordResetByAdmin   => 'Password reset by an administrator',

            self::PurgeMember            => 'Member purged',
            self::RestoreMember          => 'Member restored',

            self::CreateShowYear         => 'Show year created',
            self::SetActiveShowYear      => 'Show year made active',
            self::OpenShowYear           => 'Show year opened',
            self::CloseShowYear          => 'Show year closed',
            self::CarryAssignments       => 'Assignments carried forward',

            self::SetTeamArea            => 'Team area changed',

            self::ExportRoster           => 'Roster exported',
            self::CreateForm             => 'Form created',
            self::RegenerateForm         => 'Form downloaded again',
            self::TrackForm              => 'Form tracking changed',
            self::UploadForm             => 'Form uploaded',

            self::SubmitRcfEntry          => 'RCF request submitted',
            self::ApproveRcfEntry         => 'RCF request approved',
            self::ReturnRcfEntry          => 'RCF request returned',
            self::WithdrawRcfEntry        => 'RCF request withdrawn',
            self::GenerateConsolidatedRcf => 'Consolidated RCF generated',
            self::SetApprover             => 'Approver set',
            self::VoidConsolidatedRcf     => 'Consolidated RCF voided',
            self::RouteRcfEntry           => 'RCF request routed by an Admin',

            self::SignInAs                => 'Signed in as another account',
            self::SignOutAs               => 'Returned to own account',
        };
    }

    /**
     * The word for a row already in the table, whether or not this enum knows
     * it. An unknown string comes back as itself rather than throwing — see
     * the class comment: the log has to stay readable.
     */
    public static function describe(string $stored): string
    {
        return self::tryFrom($stored)?->label() ?? $stored;
    }

    /**
     * The filter's options, alphabetical by label so a list of twenty-two is
     * scannable. The screen adds whatever ELSE the table actually holds, from
     * a DISTINCT read, so a historical string is filterable too.
     *
     * @return array<int, self>
     */
    public static function forFilter(): array
    {
        $cases = self::cases();
        usort($cases, static fn (self $a, self $b): int => strcmp($a->label(), $b->label()));

        return $cases;
    }
}
